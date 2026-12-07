<?php

namespace Filament\TeamChat\Actions;

use Filament\TeamChat\Models\Attachment;
use Filament\TeamChat\Models\Conversation;
use Filament\TeamChat\Models\Message;
use Filament\TeamChat\Notifications\NewDirectMessageNotification;
use Filament\TeamChat\Support\MessageRenderer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

class SendMessage
{
    /**
     * @param  array<UploadedFile>  $files
     */
    public function execute(Model $messageable, int|string $userId, string $body, ?int $parentId = null, array $files = []): Message
    {
        if ($parentId !== null && ! Message::query()->whereKey($parentId)
            ->where('messageable_type', $messageable->getMorphClass())
            ->where('messageable_id', $messageable->getKey())
            ->whereNull('parent_id')->exists()) {
            throw new AuthorizationException;
        }

        $stored = [];
        $messageId = null;
        $disk = config('team-chat.uploads.disk', 'local');

        try {
            return DB::transaction(function () use ($messageable, $userId, $body, $parentId, $files, $disk, &$stored, &$messageId): Message {
                $bodyHtml = app(MessageRenderer::class)->toHtml($body);

                $message = Message::create([
                    'messageable_type' => $messageable->getMorphClass(),
                    'messageable_id' => $messageable->getKey(),
                    'user_id' => $userId,
                    'parent_id' => $parentId,
                    'body' => $body,
                    'body_html' => $bodyHtml,
                ]);
                $messageId = $message->id;

                // Parse and store mentions, update body_html with styled spans
                $updatedHtml = app(ParseMentions::class)->execute($message, $bodyHtml);

                if ($updatedHtml !== $bodyHtml) {
                    $message->updateQuietly(['body_html' => $updatedHtml]);
                }

                // Store file attachments
                foreach ($files as $file) {
                    $fileName = mb_substr($file->getClientOriginalName(), 0, 255);
                    $mimeType = $file->getMimeType();
                    $fileSize = $file->getSize();

                    $path = $file->store(
                        config('team-chat.uploads.directory', 'team-chat-attachments'),
                        $disk,
                    );

                    if (! is_string($path) || $path === '') {
                        throw new \RuntimeException('Unable to store attachment.');
                    }
                    $stored[] = $path;

                    Attachment::create([
                        'message_id' => $message->id,
                        'file_name' => $fileName,
                        'file_path' => $path,
                        'mime_type' => $mimeType,
                        'file_size' => $fileSize,
                    ]);
                }

                // Notify DM participants (excluding the sender)
                if ($messageable instanceof Conversation) {
                    $message->load('user');

                    $participants = $messageable->participants()->where('user_id', '!=', $userId)->get();
                    DB::afterCommit(fn () => rescue(fn () => Notification::send($participants, new NewDirectMessageNotification($message, $messageable)), report: true));
                }

                return $message;
            });
        } catch (\Throwable $exception) {
            if ($messageId !== null && Message::withTrashed()->whereKey($messageId)->exists()) {
                throw $exception;
            }

            foreach ($stored as $path) {
                Storage::disk($disk)->delete($path);
            }

            throw $exception;
        }
    }
}
