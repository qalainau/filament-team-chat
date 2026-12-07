<?php

namespace Filament\TeamChat\Commands;

use Filament\TeamChat\Models\Attachment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class SecureAttachments extends Command
{
    protected $signature = 'team-chat:secure-attachments {--force} {--dry-run}';

    protected $description = 'Move legacy attachments to private storage and quarantine dangerous files';

    public function handle(): int
    {
        $moved = 0;
        $quarantined = 0;
        $conflicts = false;
        $dryRun = ! $this->option('force') || $this->option('dry-run');
        $target = config('team-chat.uploads.disk', 'local');

        if ($target === 'public') {
            $this->warn('WARNING: Attachments remain publicly reachable on the public disk. Configure a private disk.');
        }

        Attachment::query()->chunkById(100, function ($attachments) use (&$moved, &$quarantined, &$conflicts, $target, $dryRun): void {
            foreach ($attachments as $attachment) {
                $path = $attachment->file_path;
                if ($target !== 'public' && Storage::disk($target)->exists($path) && Storage::disk('public')->exists($path)) {
                    if ($this->fileHash('public', $path) !== $this->fileHash($target, $path)) {
                        $this->warn('Conflicting copies for attachment '.$attachment->id.': '.$path);
                        $conflicts = true;

                        continue;
                    }

                    $this->line('Remove identical public copy: '.$path);
                    if (! $dryRun && ! Storage::disk('public')->delete($path)) {
                        throw new RuntimeException('Unable to remove original attachment '.$path);
                    }
                }

                $extensions = array_map(fn ($name) => strtolower(pathinfo($name, PATHINFO_EXTENSION)), [$attachment->file_name, $path]);
                $dangerousExtensions = ['html', 'htm', 'xhtml', 'xht', 'shtml', 'svg', 'svgz', 'xml', 'xsl', 'xslt', 'js', 'mjs', 'swf'];
                $mime = strtolower(trim(explode(';', $attachment->mime_type ?? '')[0]));

                if (array_intersect($extensions, $dangerousExtensions) !== []
                    || in_array($mime, ['text/html', 'application/xhtml+xml', 'image/svg+xml', 'text/xml', 'application/xml', 'application/x-shockwave-flash'], true)
                    || str_contains($mime, 'javascript')) {
                    $this->line('Quarantine: '.$path);
                    if (! $dryRun) {
                        $quarantineDisk = $target === 'public' ? 'local' : $target;
                        foreach (array_unique([$target, 'public']) as $source) {
                            if (Storage::disk($source)->exists($path)) {
                                $destination = 'team-chat-quarantine/'.($source !== $target && Storage::disk($quarantineDisk)->exists('team-chat-quarantine/'.$path) ? 'public/' : '').$path;
                                $this->moveFile($source, $quarantineDisk, $path, $destination);
                            }
                        }
                        $attachment->delete();
                    }
                    $quarantined++;

                    continue;
                }

                if ($target === 'public' || Storage::disk($target)->exists($path) || ! Storage::disk('public')->exists($path)) {
                    continue;
                }

                $this->line('Move to '.$target.': '.$path);
                if (! $dryRun) {
                    $this->moveFile('public', $target, $path, $path);
                }
                $moved++;
            }
        });

        $this->info(($dryRun ? 'Dry run: ' : '')."Moved: {$moved}; quarantined: {$quarantined}");

        return $conflicts ? self::FAILURE : self::SUCCESS;
    }

    protected function fileHash(string $disk, string $path): string
    {
        $stream = Storage::disk($disk)->readStream($path);
        try {
            if (! is_resource($stream)) {
                throw new RuntimeException('Unable to read attachment '.$path);
            }
            $hash = hash_init('sha1');
            if (hash_update_stream($hash, $stream) === false) {
                throw new RuntimeException('Unable to hash attachment '.$path);
            }

            return hash_final($hash);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    protected function moveFile(string $source, string $target, string $path, string $destination): void
    {
        if (Storage::disk($target)->exists($destination)) {
            throw new RuntimeException('Refusing to overwrite quarantined attachment '.$destination);
        }

        $stream = Storage::disk($source)->readStream($path);
        try {
            if (! is_resource($stream) || ! Storage::disk($target)->put($destination, $stream)) {
                throw new RuntimeException('Unable to move attachment '.$path);
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if (! Storage::disk($source)->delete($path)) {
            throw new RuntimeException('Unable to remove original attachment '.$path);
        }
    }
}
