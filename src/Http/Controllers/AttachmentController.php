<?php

namespace Filament\TeamChat\Http\Controllers;

use Filament\TeamChat\Models\Attachment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttachmentController
{
    /**
     * The attachment is read from the named route parameter, because under tenant routes the
     * {tenant} parameter comes first and positional binding would pass the tenant instead.
     */
    public function __invoke(Request $request): StreamedResponse
    {
        $attachmentKey = $request->route('attachment');
        $attachment = is_scalar($attachmentKey) ? Attachment::find($attachmentKey) : null;

        abort_unless($attachment !== null && auth()->check() && $attachment->message?->isAccessibleBy(auth()->user()), 404);
        $disk = Storage::disk($attachment->getDisk());
        abort_unless($disk->exists($attachment->file_path), 404);
        $name = str_replace(["\r", "\n", "\0", '/', '\\', '"'], '', $attachment->file_name) ?: 'attachment';

        return $disk->response($attachment->file_path, $name, [
            'Content-Type' => $attachment->isImage() ? $attachment->mime_type : 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
        ], $attachment->isImage() ? 'inline' : 'attachment');
    }
}
