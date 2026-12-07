<?php

namespace Filament\TeamChat\Livewire;

use Filament\TeamChat\Actions\SendMessage;
use Filament\TeamChat\Enums\Feature;
use Filament\TeamChat\Models\Message;
use Filament\TeamChat\Support\ChatRateLimiter;
use Filament\TeamChat\Support\ValidatesChatInput;
use Illuminate\Support\Collection;
use Livewire\Attributes\Isolate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

#[Isolate]
class ThreadPanel extends Component
{
    use ValidatesChatInput;

    #[Locked]
    public ?int $parentMessageId = null;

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

        if (! Feature::Threads->isEnabled() || ! $message?->isAccessibleBy(auth()->user()) || $message->parent_id !== null) {
            $this->parentMessageId = null;

            return;
        }

        $this->parentMessageId = $messageId;
        $this->replyBody = '';
    }

    public function getRepliesProperty(): Collection
    {
        $parent = Message::find($this->parentMessageId);

        if (! Feature::Threads->isEnabled() || ! $parent?->isAccessibleBy(auth()->user()) || $parent->parent_id !== null) {
            return collect();
        }

        return Message::where('parent_id', $this->parentMessageId)
            ->with(['user', 'mentions.user'])
            ->latest('id')
            ->limit(200)
            ->get()->reverse()->values();
    }

    public function sendReply(): void
    {
        $parent = Message::find($this->parentMessageId);
        abort_unless($parent?->isWritableBy(auth()->user()) && $parent->parent_id === null, 403);

        if (! Feature::Threads->isEnabled() || trim($this->replyBody) === '') {
            return;
        }

        $this->validate(['replyBody' => 'required|string|max:10000']);

        if (! ChatRateLimiter::attempt($this, 'messages', 'replyBody')) {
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
        $parent = Feature::Threads->isEnabled() ? Message::with(['user', 'mentions.user'])->find($this->parentMessageId) : null;

        return view('team-chat::livewire.thread-panel', [
            'parentMessage' => $parent?->isAccessibleBy(auth()->user()) && $parent->parent_id === null ? $parent : null,
        ]);
    }
}
