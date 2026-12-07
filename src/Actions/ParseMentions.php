<?php

namespace Filament\TeamChat\Actions;

use Filament\TeamChat\FilamentTeamChatPlugin;
use Filament\TeamChat\Models\Channel;
use Filament\TeamChat\Models\Conversation;
use Filament\TeamChat\Models\Mention;
use Filament\TeamChat\Models\Message;
use Filament\TeamChat\Notifications\NewMentionNotification;
use Filament\TeamChat\Support\MessageNotifications;
use Filament\TeamChat\Support\MessageRenderer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class ParseMentions
{
    /**
     * Record bounded mentions with membership applied in SQL, and notify after commit.
     */
    public function execute(Message $message, string $bodyHtml, bool $isEditing = false): string
    {
        $message->loadMissing(['user', 'messageable']);
        $messageable = $message->messageable;
        $mentionedUsers = [];
        $existingMentions = $isEditing ? $message->mentions()->get() : collect();

        if (! $messageable || ! $message->isWritableBy($message->user)) {
            return app(MessageRenderer::class)->render($message->body);
        }

        preg_match_all('/(?<![A-Za-z0-9_.\-\/@])@([\p{L}\p{N}_]+)/u', $message->body, $matches);
        $names = collect($matches[1] ?? [])->unique();
        $broadcastTypes = $messageable instanceof Channel ? $names->intersect(['channel', 'here'])->values() : collect();
        if ($existingMentions->isNotEmpty()) {
            $message->mentions()->whereIn('type', ['channel', 'here'])->whereNotIn('type', $broadcastTypes)->delete();
        }

        if ($messageable instanceof Channel) {
            foreach (['channel', 'here'] as $type) {
                if ($names->contains($type) && ! $existingMentions->contains('type', $type)) {
                    Mention::create(['message_id' => $message->id, 'type' => $type]);
                }
            }

            if (! $isEditing && $broadcastTypes->isNotEmpty()) {
                $type = $names->contains('channel') ? 'channel' : 'here';
                DB::afterCommit(fn () => rescue(fn () => $messageable->members()
                    ->whereKeyNot($message->user_id)
                    ->chunkById(500, fn ($users) => Notification::send($users, new NewMentionNotification($message, $type))), report: true));
            }
        }

        $names = $names->reject(fn (string $name): bool => in_array($name, ['channel', 'here'], true))->take(50);
        $maximum = max(0, (int) config('team-chat.mentions.max_per_message', 20));

        if ($names->isNotEmpty() && $maximum > 0) {
            $query = FilamentTeamChatPlugin::get()->getAvailableUsersQuery($message->user);
            $key = $query->getModel()->getQualifiedKeyName();

            if ($messageable instanceof Channel && $messageable->isPrivate()) {
                $members = $messageable->members();
                $query->whereIn($key, $members->select($members->getRelated()->getQualifiedKeyName()));
            } elseif ($messageable instanceof Conversation) {
                $participants = $messageable->participants();
                $query->whereIn($key, $participants->select($participants->getRelated()->getQualifiedKeyName()));
            }

            $users = $query->whereIn('name', $names->all())->orderBy($key)->limit($maximum)->get();
            $newUsers = $users->whereNotIn($query->getModel()->getKeyName(), $existingMentions->where('type', 'user')->pluck('user_id')->all());
            $notifyUsers = $isEditing
                ? $newUsers->whereNotIn($query->getModel()->getKeyName(), MessageNotifications::forMessage($message->id)->pluck('notifiable_id')->map(fn ($id): string => (string) $id)->all())
                : $newUsers;
            $records = [];
            foreach ($users as $user) {
                $mentionedUsers[$user->getKey()] = $user->name;
            }
            foreach ($newUsers as $user) {
                $records[] = ['message_id' => $message->id, 'user_id' => $user->getKey(), 'type' => 'user', 'created_at' => now(), 'updated_at' => now()];
            }
            if ($records !== []) {
                Mention::insert($records);
            }
            if ($notifyUsers->isNotEmpty()) {
                DB::afterCommit(fn () => rescue(fn () => Notification::send($notifyUsers, new NewMentionNotification($message, 'user')), report: true));
            }
        }

        if ($existingMentions->isNotEmpty()) {
            $message->mentions()->where('type', 'user')->whereNotIn('user_id', array_keys($mentionedUsers))->delete();
        }
        $message->unsetRelation('mentions');

        return app(MessageRenderer::class)->render($message->body, $mentionedUsers);
    }
}
