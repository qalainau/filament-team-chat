<?php

namespace Filament\TeamChat\Livewire;

use Filament\TeamChat\Enums\Feature;
use Filament\TeamChat\Models\Channel;
use Filament\TeamChat\Models\Conversation;
use Filament\TeamChat\Support\ValidatesChatInput;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class ChannelHeader extends Component
{
    use ValidatesChatInput;

    #[Locked]
    public ?string $headerType = null;

    public ?string $headerName = null;

    public ?string $headerDescription = null;

    #[Locked]
    public ?int $headerModelId = null;

    #[Locked]
    public int $memberCount = 0;

    #[Locked]
    public bool $isOwner = false;

    public bool $isEditing = false;

    public string $editName = '';

    public ?string $editTopic = '';

    public string $editType = 'public';

    public function mount(?string $initialType = null, ?int $initialId = null): void
    {
        if ($initialType === 'channel' && $initialId) {
            $this->loadChannel($initialId);
        } elseif ($initialType === 'conversation' && $initialId) {
            $this->loadConversation($initialId);
        }
    }

    #[On('channel-selected')]
    public function loadChannel(int $channelId): void
    {
        $channel = Channel::withCount('members')->find($channelId);

        if ($channel?->isAccessibleBy(auth()->user())) {
            $this->headerType = 'channel';
            $this->headerModelId = $channelId;
            $this->headerName = $channel->name;
            $this->headerDescription = $channel->topic;
            $this->memberCount = $channel->members_count;
            $this->isOwner = $channel->isOwnedBy(auth()->user());
            $this->isEditing = false;
        }
    }

    #[On('conversation-selected')]
    public function loadConversation(int $conversationId): void
    {
        $conversation = Conversation::with('participants')->find($conversationId);

        if ($conversation?->hasParticipant(auth()->user())) {
            $this->headerType = 'conversation';
            $this->headerModelId = $conversationId;
            $this->headerName = $conversation->getDisplayNameForUser(auth()->user());
            $this->headerDescription = $conversation->is_group ? __('team-chat::messages.group_dm') : __('team-chat::messages.direct_message');
            $this->memberCount = $conversation->participants->count();
            $this->isOwner = false;
            $this->isEditing = false;
        }
    }

    public function startEditing(): void
    {
        abort_unless(Feature::Channels->isEnabled() && $this->headerType === 'channel', 403);

        $channel = Channel::find($this->headerModelId);

        abort_unless($channel?->isOwnedBy(auth()->user()), 403);

        $this->editName = $channel->name;
        $this->editTopic = $channel->topic ?? '';
        $this->editType = $channel->type;
        $this->isEditing = true;
    }

    public function cancelEditing(): void
    {
        $this->isEditing = false;
    }

    public function saveChannel(): void
    {
        abort_unless(Feature::Channels->isEnabled() && $this->headerType === 'channel', 403);

        $channel = Channel::find($this->headerModelId);

        abort_unless($channel?->isOwnedBy(auth()->user()), 403);

        $this->validate([
            'editName' => 'required|string|max:80',
            'editType' => 'required|in:public,private',
            'editTopic' => 'nullable|string|max:255',
        ]);

        $channel->updateWithUniqueSlug([
            'name' => $this->editName,
            'topic' => $this->editTopic ?: null,
            'type' => $this->editType,
        ]);

        $this->headerName = $channel->name;
        $this->headerDescription = $channel->topic;
        $this->isEditing = false;
        $this->dispatch('channel-updated');
    }

    public function showMembers(): void
    {
        if ($this->headerType && $this->headerModelId) {
            $this->dispatch('show-members', type: $this->headerType, id: $this->headerModelId);
        }
    }

    public function archiveChannel(): void
    {
        abort_unless(Feature::Channels->isEnabled() && $this->headerType === 'channel', 403);

        $channel = Channel::find($this->headerModelId);

        abort_unless($channel?->isOwnedBy(auth()->user()), 403);

        $channel->update(['archived_at' => now()]);
        $this->dispatch('channel-archived');
    }

    public function render()
    {
        return view('team-chat::livewire.channel-header');
    }
}
