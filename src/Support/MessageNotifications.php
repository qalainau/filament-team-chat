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
            ->get(['id', 'data'])
            ->filter(fn ($notification): bool => (string) (json_decode($notification->data, true)['message_id'] ?? '') === (string) $messageId);
    }
}
