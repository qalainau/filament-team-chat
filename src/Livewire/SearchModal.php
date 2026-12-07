<?php

namespace Filament\TeamChat\Livewire;

use Filament\TeamChat\Actions\SearchMessages;
use Filament\TeamChat\Enums\Feature;
use Filament\TeamChat\Models\Channel;
use Filament\TeamChat\Models\Message;
use Filament\TeamChat\Support\ChatRateLimiter;
use Illuminate\Support\Collection;
use Livewire\Attributes\On;
use Livewire\Component;

class SearchModal extends Component
{
    public bool $isOpen = false;

    public string $query = '';

    #[On('open-search')]
    public function open(): void
    {
        if (! Feature::Search->isEnabled()) {
            return;
        }

        $this->isOpen = true;
        $this->query = '';
    }

    public function updatedQuery(): void
    {
        $this->query = mb_substr(trim($this->query), 0, 100);
    }

    public function close(): void
    {
        $this->isOpen = false;
        $this->query = '';
    }

    public function getResultsProperty(): Collection
    {
        $this->query = mb_substr(trim($this->query), 0, 100);

        if (! Feature::Search->isEnabled() || strlen(trim($this->query)) < 2) {
            return collect();
        }

        if (! ChatRateLimiter::attempt($this, 'search', 'query')) {
            return collect();
        }

        return app(SearchMessages::class)->execute(auth()->id(), $this->query);
    }

    public function goToMessage(int|string $messageId): void
    {
        $message = Message::find($messageId);

        if (! $message?->isAccessibleBy(auth()->user())) {
            return;
        }

        if ($message->messageable_type === (new Channel)->getMorphClass()) {
            $this->dispatch('channel-selected', channelId: $message->messageable_id);
        } else {
            $this->dispatch('conversation-selected', conversationId: $message->messageable_id);
        }

        $this->close();
    }

    public function render()
    {
        return view('team-chat::livewire.search-modal');
    }
}
