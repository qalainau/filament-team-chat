<?php

namespace Filament\TeamChat\Livewire;

use Filament\TeamChat\Actions\MarkAsRead;
use Filament\TeamChat\Actions\ParseMentions;
use Filament\TeamChat\Actions\ToggleReaction;
use Filament\TeamChat\Enums\Feature;
use Filament\TeamChat\Models\Channel;
use Filament\TeamChat\Models\Conversation;
use Filament\TeamChat\Models\Message;
use Filament\TeamChat\Support\ChatRateLimiter;
use Filament\TeamChat\Support\MessageNotifications;
use Filament\TeamChat\Support\ValidatesChatInput;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Isolate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

#[Isolate]
class MessageFeed extends Component
{
    use ValidatesChatInput;

    #[Locked]
    public ?string $messageableType = null;

    #[Locked]
    public ?int $messageableId = null;

    #[Locked]
    public int $lastMessageId = 0;

    #[Locked]
    public ?int $beforeId = null;

    public function loadOlder(): void
    {
        $messages = $this->getMessagesProperty();
        if ($messages->isNotEmpty() && $this->hasOlderMessages) {
            $this->beforeId = $messages->first()->id;
            unset($this->messages, $this->hasOlderMessages);
        }
    }

    public function jumpToLatest(): void
    {
        $this->beforeId = null;
        unset($this->messages, $this->hasOlderMessages);
    }

    public function getHasOlderMessagesProperty(): bool
    {
        $messages = $this->messages;

        return $messages->isNotEmpty() && Message::where('messageable_type', $this->messageableType)
            ->where('messageable_id', $this->messageableId)->whereNull('parent_id')
            ->where('id', '<', $messages->first()->id)->exists();
    }

    public function mount(?string $initialType = null, ?int $initialId = null): void
    {
        $this->beforeId = null;
        if ($initialType === 'channel' && $initialId) {
            $this->loadChannel($initialId);
        } elseif ($initialType === 'conversation' && $initialId) {
            $this->loadConversation($initialId);
        }
    }

    #[On('channel-selected')]
    public function loadChannel(int $channelId): void
    {
        $channel = Channel::find($channelId);

        if (! $channel || ! $channel->isAccessibleBy(auth()->user())) {
            return;
        }

        $this->messageableType = (new Channel)->getMorphClass();
        $this->messageableId = $channelId;
        $this->lastMessageId = 0;
        $this->beforeId = null;
        unset($this->messages, $this->hasOlderMessages);
    }

    #[On('conversation-selected')]
    public function loadConversation(int $conversationId): void
    {
        $conversation = Conversation::find($conversationId);

        if (! $conversation || ! $conversation->hasParticipant(auth()->user())) {
            return;
        }

        $this->messageableType = (new Conversation)->getMorphClass();
        $this->messageableId = $conversationId;
        $this->lastMessageId = 0;
        $this->beforeId = null;
        unset($this->messages, $this->hasOlderMessages);
    }

    #[On('message-sent')]
    public function refreshMessages(): void
    {
        // Triggers re-evaluation of the messages computed property
    }

    public function getMessagesProperty(): Collection
    {
        $messageable = $this->getAccessibleMessageable();

        if (! $messageable) {
            return collect();
        }

        $messages = Message::where('messageable_type', $messageable->getMorphClass())
            ->where('messageable_id', $this->messageableId)
            ->whereNull('parent_id')
            ->with(['user', 'reactions.user', 'attachments', 'mentions.user'])
            ->withCount('replies')
            ->latest('id')
            ->when($this->beforeId !== null, fn ($query) => $query->where('id', '<', $this->beforeId))
            ->limit(max(1, (int) config('team-chat.feed.page_size', 50)))
            ->get()->reverse()->values();

        if ($this->beforeId === null && $messages->isNotEmpty() && $this->lastMessageId !== $messages->last()->id) {
            $this->lastMessageId = $messages->last()->id;
            app(MarkAsRead::class)->execute($messageable, auth()->id());
        }

        return $messages;
    }

    protected function getAccessibleMessageable(): Channel|Conversation|null
    {
        if ($this->messageableType === (new Channel)->getMorphClass()) {
            $channel = Channel::find($this->messageableId);

            return $channel?->isAccessibleBy(auth()->user()) ? $channel : null;
        }

        if ($this->messageableType === (new Conversation)->getMorphClass()) {
            $conversation = Conversation::find($this->messageableId);

            return $conversation?->hasParticipant(auth()->user()) ? $conversation : null;
        }

        return null;
    }

    public ?int $editingMessageId = null;

    public string $editBody = '';

    public ?int $emojiPickerMessageId = null;

    public function toggleEmojiPicker(int $messageId): void
    {
        if (! Feature::Reactions->isEnabled()) {
            return;
        }

        $this->emojiPickerMessageId = $this->emojiPickerMessageId === $messageId ? null : $messageId;
    }

    public function addReaction(int $messageId, string $emoji): void
    {
        abort_unless(Feature::Reactions->isEnabled(), 403);

        abort_unless(in_array($emoji, config('team-chat.reactions.emojis', []), true), 422);
        $message = Message::find($messageId);
        abort_unless($message?->isWritableBy(auth()->user()), 403);

        if (! ChatRateLimiter::attempt($this, 'reactions', 'editBody')) {
            return;
        }

        app(ToggleReaction::class)->execute($messageId, auth()->id(), $emoji);
        $this->emojiPickerMessageId = null;
    }

    public function startEditing(int $messageId): void
    {
        $message = Message::find($messageId);

        if (! $message || $message->user_id !== auth()->id() || ! $message->isWritableBy(auth()->user())) {
            return;
        }

        $this->editingMessageId = $messageId;
        $this->editBody = $message->body;
    }

    public function cancelEditing(): void
    {
        $this->editingMessageId = null;
        $this->editBody = '';
    }

    public function saveEdit(): void
    {
        $message = Message::find($this->editingMessageId);

        if (! $message || $message->user_id !== auth()->id() || ! $message->isWritableBy(auth()->user()) || trim($this->editBody) === '') {
            return;
        }

        $this->validate(['editBody' => 'required|string|max:10000']);

        if (! ChatRateLimiter::attempt($this, 'messages', 'editBody')) {
            return;
        }

        DB::transaction(function () use ($message): void {
            $message->update([
                'body' => $this->editBody,
                'edited_at' => now(),
            ]);
            $html = app(ParseMentions::class)->execute($message, $message->body_html, isEditing: true);
            $message->updateQuietly(['body_html' => $html]);
        });

        foreach (MessageNotifications::forMessage($message->id) as $notification) {
            $data = json_decode($notification->data, true);
            $data['body_preview'] = str($message->body)->limit(100)->toString();
            DB::table('notifications')->where('id', $notification->id)->update(['data' => json_encode($data)]);
        }

        $this->cancelEditing();
    }

    public function deleteMessage(int $messageId): void
    {
        $message = Message::find($messageId);

        if (! $message || $message->user_id !== auth()->id() || ! $message->isWritableBy(auth()->user())) {
            return;
        }

        if (! ChatRateLimiter::attempt($this, 'messages', 'editBody')) {
            return;
        }

        foreach ($message->attachments as $attachment) {
            $attachment->deleteFiles();
            $attachment->delete();
        }

        foreach (MessageNotifications::forMessage($message->id) as $notification) {
            DB::table('notifications')->where('id', $notification->id)->delete();
        }

        $message->delete();
    }

    public function openThread(int $messageId): void
    {
        if (! Feature::Threads->isEnabled()) {
            return;
        }

        $message = Message::find($messageId);

        if (! $message?->isAccessibleBy(auth()->user()) || $message->parent_id !== null) {
            return;
        }

        $this->dispatch('open-thread', messageId: $messageId);
    }

    public function render()
    {
        return view('team-chat::livewire.message-feed');
    }
}
