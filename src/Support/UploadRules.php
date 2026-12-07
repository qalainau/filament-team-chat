<?php

namespace Filament\TeamChat\Support;

class UploadRules
{
    /** @return array<string> */
    public static function allowedExtensions(): array
    {
        return config('team-chat.uploads.allowed_extensions', [
            'jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'txt', 'csv', 'zip',
            'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'mp3', 'mp4', 'mov',
        ]);
    }
}
