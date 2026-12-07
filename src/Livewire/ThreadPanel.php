<?php

namespace Filament\TeamChat\Livewire;

use Filament\TeamChat\Actions\SendMessage;
use Filament\TeamChat\Enums\Feature;
use Filament\TeamChat\Models\Message;
use Illuminate\Support\Collection;
use Livewire\Attributes\Isolate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

#[Isolate]
class ThreadPanel extends Component
{
    #[Locked]
    public ?int $parentMessageId = null;

    #[Locked]
    public ?Message $parentMessage = null;

    public string $replyBody = '';

    public function mount(?int $parentMessageId = null): void
    {
        if ($parentMessageId) {
            $this->loadThread($parentMessageId);
        }
    }

    #[On('open-thread')]
    public function loadThread(int $messageId): void
    {
        $message = Message::with(['user', 'mentions.user'])->find($messageId);

        if (! $message?->isAccessibleBy(auth()->user())) {
            $this->parentMessageId = null;
            $this->parentMessage = null;

            return;
        }

        $this->parentMessageId = $messageId;
        $this->parentMessage = $message;
        $this->replyBody = '';
    }

    public function getRepliesProperty(): Collection
    {
        if (! Message::find($this->parentMessageId)?->isAccessibleBy(auth()->user())) {
            return collect();
        }

        return Message::where('parent_id', $this->parentMessageId)
            ->with(['user', 'mentions.user'])
            ->orderBy('created_at')
            ->get();
    }

    public function sendReply(): void
    {
        $parent = Message::find($this->parentMessageId);
        abort_unless($parent?->isAccessibleBy(auth()->user()), 403);

        if (! Feature::Threads->isEnabled() || ! $this->parentMessage || trim($this->replyBody) === '') {
            return;
        }

        app(SendMessage::class)->execute(
            messageable: $parent->messageable,
            userId: auth()->id(),
            body: $this->replyBody,
            parentId: $this->parentMessageId,
        );

        $this->replyBody = '';
        $this->dispatch('message-sent');
    }

    public function render()
    {
        return view('team-chat::livewire.thread-panel');
    }
}
