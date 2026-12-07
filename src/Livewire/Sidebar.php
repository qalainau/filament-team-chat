<?php

namespace Filament\TeamChat\Livewire;

use Filament\TeamChat\Enums\Feature;
use Filament\TeamChat\FilamentTeamChatPlugin;
use Filament\TeamChat\Models\Channel;
use Filament\TeamChat\Models\Conversation;
use Filament\TeamChat\Models\Message;
use Filament\TeamChat\Support\ChatRateLimiter;
use Filament\TeamChat\Support\ValidatesChatInput;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Isolate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

#[Isolate]
class Sidebar extends Component
{
    use ValidatesChatInput;

    #[Locked]
    public ?string $activeType = null;

    #[Locked]
    public ?int $activeId = null;

    public string $newChannelName = '';

    public bool $showCreateChannel = false;

    public bool $showStartDm = false;

    public int|string|null $dmUserId = null;

    public function selectChannel(int $channelId): void
    {
        abort_unless(Feature::Channels->isEnabled(), 403);

        $channel = Channel::find($channelId);
        abort_unless($channel?->isAccessibleBy(auth()->user()), 403);

        // Auto-join public channels on first access
        if ($channel->isPublic() && ! $channel->isArchived() && ! $channel->members()->where('user_id', auth()->id())->exists()) {
            $this->attachMember($channel);
        }

        $this->activeType = 'channel';
        $this->activeId = $channelId;
        $this->dispatch('channel-selected', channelId: $channelId);
    }

    #[On('message-sent')]
    #[On('channel-updated')]
    public function refreshSidebar(): void
    {
        // Triggers re-render to update unread badges and channel names
    }

    public function selectConversation(int $conversationId): void
    {
        $conversation = Conversation::find($conversationId);
        abort_unless($conversation?->hasParticipant(auth()->user()), 403);

        $this->activeType = 'conversation';
        $this->activeId = $conversationId;
        $this->dispatch('conversation-selected', conversationId: $conversationId);
    }

    public function toggleCreateChannel(): void
    {
        $this->showCreateChannel = ! $this->showCreateChannel;
        $this->newChannelName = '';
    }

    public function createChannel(): void
    {
        abort_unless(Feature::Channels->isEnabled(), 403);

        $this->validate([
            'newChannelName' => 'required|string|max:80',
        ]);

        if (! ChatRateLimiter::attempt($this, 'channels', 'newChannelName')) {
            return;
        }

        $channel = Channel::createWithUniqueSlug([
            'name' => $this->newChannelName,
            'type' => 'public',
            'created_by' => auth()->id(),
        ]);

        $channel->members()->attach(auth()->id(), [
            'role' => 'owner',
        ]);

        $this->selectChannel($channel->id);
        $this->showCreateChannel = false;
        $this->newChannelName = '';
    }

    public function toggleStartDm(): void
    {
        $this->showStartDm = ! $this->showStartDm;
        $this->dmUserId = null;
    }

    public function startDirectMessage(): void
    {
        $this->validate([
            'dmUserId' => 'required',
        ]);

        if (! FilamentTeamChatPlugin::get()->canMessageUser(auth()->user(), $this->dmUserId)) {
            $this->addError('dmUserId', __('validation.exists', ['attribute' => 'user']));

            return;
        }

        if (! ChatRateLimiter::attempt($this, 'direct_messages', 'dmUserId')) {
            return;
        }

        $conversation = auth()->user()->findOrCreateDirectMessage($this->dmUserId);

        $this->selectConversation($conversation->id);
        $this->showStartDm = false;
        $this->dmUserId = null;
    }

    public bool $showBrowseChannels = false;

    public function toggleBrowseChannels(): void
    {
        $this->showBrowseChannels = ! $this->showBrowseChannels;
    }

    public function joinChannel(int $channelId): void
    {
        abort_unless(Feature::Channels->isEnabled(), 403);

        $channel = Channel::where('type', 'public')
            ->whereNull('archived_at')
            ->findOrFail($channelId);

        $this->attachMember($channel);

        $this->selectChannel($channel->id);
        $this->showBrowseChannels = false;
    }

    protected function attachMember(Channel $channel): void
    {
        try {
            $channel->members()->syncWithoutDetaching([auth()->id()]);
        } catch (UniqueConstraintViolationException $exception) {
            if (! $channel->hasMember(auth()->user())) {
                throw $exception;
            }
        }
    }

    public function leaveChannel(int $channelId): void
    {
        auth()->user()->channels()->detach($channelId);

        if ($this->activeType === 'channel' && $this->activeId === $channelId) {
            $this->activeType = null;
            $this->activeId = null;
        }
    }

    public function getChannelsProperty(): Collection
    {
        if (! Feature::Channels->isEnabled()) {
            return collect();
        }

        $joinedChannels = auth()->user()->channels()->whereNull('archived_at')->get();

        $publicChannels = Channel::where('type', 'public')
            ->whereNull('archived_at')
            ->whereNotIn('id', $joinedChannels->pluck('id'))
            ->orderBy('name')
            ->limit(200)
            ->get();

        return $joinedChannels->merge($publicChannels)->sortBy('name')->values();
    }

    public function getBrowsableChannelsProperty(): Collection
    {
        if (! Feature::Channels->isEnabled()) {
            return collect();
        }

        $joinedIds = auth()->user()->channels()->pluck('tc_channels.id');

        return Channel::where('type', 'public')
            ->whereNull('archived_at')
            ->whereNotIn('id', $joinedIds)
            ->limit(200)
            ->orderBy('name')
            ->get();
    }

    public function getConversationsProperty(): Collection
    {
        return auth()->user()->conversations()->with('participants')->latest('tc_conversations.updated_at')->get();
    }

    public function getAvailableUsersProperty(): Collection
    {
        return FilamentTeamChatPlugin::get()
            ->getAvailableUsersQuery(auth()->user())
            ->orderBy('name')
            ->limit(200)
            ->get();
    }

    #[Computed]
    public function unreadCounts(): array
    {
        $counts = [];
        foreach ([(new Channel)->getMorphClass() => $this->channels, (new Conversation)->getMorphClass() => $this->conversations] as $type => $models) {
            if ($models->isEmpty()) {
                $counts[$type] = [];

                continue;
            }

            $counts[$type] = Message::query()
                ->leftJoin('tc_read_receipts as receipts', function ($join) use ($type): void {
                    $join->on('receipts.readable_id', '=', 'tc_messages.messageable_id')
                        ->where('receipts.readable_type', $type)
                        ->where('receipts.user_id', auth()->id());
                })
                ->where('tc_messages.messageable_type', $type)
                ->whereIn('tc_messages.messageable_id', $models->modelKeys())
                ->whereNull('tc_messages.parent_id')
                ->whereRaw('tc_messages.id > COALESCE(receipts.last_read_message_id, 0)')
                ->groupBy('tc_messages.messageable_id')
                ->selectRaw('tc_messages.messageable_id, COUNT(*) as unread_count')
                ->pluck('unread_count', 'messageable_id')->all();
        }

        return $counts;
    }

    public function render()
    {
        return view('team-chat::livewire.sidebar');
    }
}
