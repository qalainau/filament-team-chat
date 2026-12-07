<?php

namespace Filament\TeamChat\Models;

use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class Attachment extends Model
{
    protected $table = 'tc_attachments';

    protected $fillable = [
        'message_id',
        'file_name',
        'file_path',
        'mime_type',
        'file_size',
    ];

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function getUrl(): string
    {
        $parameters = ['attachment' => $this->getKey()];

        if ($tenant = Filament::getTenant()) {
            $parameters['tenant'] = $tenant;
        }

        return Filament::getCurrentOrDefaultPanel()->route('team-chat.attachments.show', $parameters);
    }

    public function isImage(): bool
    {
        return in_array($this->mime_type, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true);
    }

    public function getFormattedFileSize(): string
    {
        $bytes = $this->file_size;

        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1).' MB';
        }

        if ($bytes >= 1024) {
            return round($bytes / 1024, 1).' KB';
        }

        return $bytes.' B';
    }

    public function getDisk(): string
    {
        $disk = config('team-chat.uploads.disk', 'local');

        return Storage::disk($disk)->exists($this->file_path) ? $disk : 'public';
    }

    public function deleteFiles(): void
    {
        foreach (array_unique([config('team-chat.uploads.disk', 'local'), 'public']) as $disk) {
            Storage::disk($disk)->delete($this->file_path);
        }
    }
}
