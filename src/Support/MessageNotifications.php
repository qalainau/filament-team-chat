<?php

namespace Filament\TeamChat\Support;

use Filament\TeamChat\Notifications\NewDirectMessageNotification;
use Filament\TeamChat\Notifications\NewMentionNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MessageNotifications
{
    /**
     * Narrow candidates in SQL before verifying the decoded message ID.
     */
    public static function forMessage(int $messageId): Collection
    {
        return DB::table('notifications')
            ->whereIn('type', [NewMentionNotification::class, NewDirectMessageNotification::class])
            ->where('notifiable_type', (new (config('team-chat.user_model')))->getMorphClass())
            ->where(fn ($query) => $query
                ->where('data', 'like', '%"message_id":'.$messageId.',%')
                ->orWhere('data', 'like', '%"message_id":'.$messageId.'}%'))
            ->get(['id', 'notifiable_id', 'data'])
            ->filter(fn ($notification): bool => (string) (json_decode($notification->data, true)['message_id'] ?? '') === (string) $messageId);
    }

    /**
     * Refresh the body preview of every notification about the message, one query per distinct payload.
     */
    public static function updatePreview(int $messageId, string $body): void
    {
        $preview = str($body)->limit(100)->toString();

        foreach (static::forMessage($messageId)->groupBy('data') as $data => $notifications) {
            $payload = json_decode($data, true);
            $payload['body_preview'] = $preview;
            DB::table('notifications')->whereIn('id', $notifications->pluck('id')->all())->update(['data' => json_encode($payload)]);
        }
    }

    public static function deleteFor(int $messageId): void
    {
        static::forMessage($messageId)->pluck('id')->chunk(500)->each(
            fn (Collection $ids) => DB::table('notifications')->whereIn('id', $ids->all())->delete(),
        );
    }
}
