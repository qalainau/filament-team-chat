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
                        $this->warn('Conflicting copies for attachment '.$attachment->id.': '.$path.' (the public copy is still public; compare the two files and remove the wrong one)');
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
                        $this->recordQuarantine($quarantineDisk, $attachment);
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

    /**
     * Append the attachment's metadata to the quarantine manifest so the file can be traced back to its message.
     */
    protected function recordQuarantine(string $disk, Attachment $attachment): void
    {
        $line = json_encode([
            'attachment_id' => $attachment->getKey(),
            'message_id' => $attachment->message_id,
            'file_name' => $attachment->file_name,
            'file_path' => $attachment->file_path,
            'mime_type' => $attachment->mime_type,
            'quarantined_at' => now()->toIso8601String(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $manifest = 'team-chat-quarantine/manifest.jsonl';
        $existing = Storage::disk($disk)->exists($manifest) ? Storage::disk($disk)->get($manifest) : '';

        if (! Storage::disk($disk)->put($manifest, $existing.$line.PHP_EOL)) {
            throw new RuntimeException('Unable to write the quarantine manifest');
        }
    }

    protected function moveFile(string $source, string $target, string $path, string $destination): void
    {
        if (Storage::disk($target)->exists($destination)) {
            if ($this->fileHash($target, $destination) === $this->fileHash($source, $path)) {
                if (! Storage::disk($source)->delete($path)) {
                    throw new RuntimeException('Unable to remove original attachment '.$path);
                }

                return;
            }

            $suffix = 1;
            while (Storage::disk($target)->exists($destination.'.'.$suffix)) {
                $suffix++;
            }
            $destination .= '.'.$suffix;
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
