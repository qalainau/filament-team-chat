<?php

namespace Filament\TeamChat\Livewire;

use Filament\TeamChat\Models\Channel;
use Filament\TeamChat\Models\Conversation;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class MemberList extends Component
{
    public bool $isOpen = false;

    #[Locked]
    public ?string $messageableType = null;

    #[Locked]
    public ?int $messageableId = null;

    #[Locked]
    public int $totalCount = 0;

    #[On('show-members')]
    public function open(string $type, int $id): void
    {
        $messageable = match ($type) {
            'channel' => Channel::find($id),
            'conversation' => Conversation::find($id),
            default => null,
        };

        if (! ($messageable instanceof Channel
            ? $messageable->isAccessibleBy(auth()->user())
            : $messageable instanceof Conversation && $messageable->hasParticipant(auth()->user()))) {
            return;
        }

        $this->messageableType = $type;
        $this->messageableId = $id;
        $this->isOpen = true;
    }

    public function close(): void
    {
        $this->isOpen = false;
    }

    public function getMembersProperty(): Collection
    {
        $this->totalCount = 0;
        if (! $this->messageableType || ! $this->messageableId) {
            return collect();
        }

        if ($this->messageableType === 'channel') {
            $channel = Channel::find($this->messageableId);

            if (! $channel?->isAccessibleBy(auth()->user())) {
                return collect();
            }

            $this->totalCount = $channel->members()->count();

            return $channel->members()->with('userStatus')->orderBy('name')->limit(200)->get();
        }

        if ($this->messageableType !== 'conversation') {
            return collect();
        }

        $conversation = Conversation::find($this->messageableId);

        if (! $conversation?->hasParticipant(auth()->user())) {
            return collect();
        }

        $this->totalCount = $conversation->participants()->count();

        return $conversation->participants()->with('userStatus')->orderBy('name')->limit(200)->get();
    }

    public function showProfile(int|string $userId): void
    {
        $this->dispatch('show-profile', userId: $userId);
    }

    public function render()
    {
        return view('team-chat::livewire.member-list');
    }
}
