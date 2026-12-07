<?php

namespace Filament\TeamChat\Actions;

use Filament\TeamChat\Enums\Feature;
use Filament\TeamChat\Models\Channel;
use Filament\TeamChat\Models\Conversation;
use Filament\TeamChat\Models\Message;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class SearchMessages
{
    public function execute(int|string $userId, string $query, int $limit = 20): Collection
    {
        $query = mb_substr(trim($query), 0, 100);

        if (trim($query) === '') {
            return collect();
        }

        $userModel = config('team-chat.user_model');
        $user = $userModel::find($userId);

        if (! $user) {
            return collect();
        }

        $channelIds = Feature::Channels->isEnabled() ? $user->channels()->pluck('tc_channels.id') : collect();
        $conversationIds = $user->conversations()->pluck('tc_conversations.id');

        return Message::whereRaw("body LIKE ? ESCAPE '!'", ['%'.strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_', '\\' => '!\\']).'%'])
            ->where(function (Builder $q) use ($channelIds, $conversationIds) {
                $q->where(function (Builder $q) use ($channelIds) {
                    $q->where('messageable_type', (new Channel)->getMorphClass())
                        ->whereIn('messageable_id', $channelIds);
                })->orWhere(function (Builder $q) use ($conversationIds) {
                    $q->where('messageable_type', (new Conversation)->getMorphClass())
                        ->whereIn('messageable_id', $conversationIds);
                });
            })
            ->with(['user', 'messageable'])
            ->latest('id')
            ->limit($limit)
            ->get();
    }
}
