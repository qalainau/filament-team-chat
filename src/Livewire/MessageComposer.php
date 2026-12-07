<?php

namespace Filament\TeamChat\Livewire;

use Filament\TeamChat\Actions\SendMessage;
use Filament\TeamChat\FilamentTeamChatPlugin;
use Filament\TeamChat\Models\Channel;
use Filament\TeamChat\Models\Conversation;
use Filament\TeamChat\Support\ChatRateLimiter;
use Filament\TeamChat\Support\UploadRules;
use Filament\TeamChat\Support\ValidatesChatInput;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

class MessageComposer extends Component
{
    use ValidatesChatInput;
    use WithFileUploads;

    #[Locked]
    public ?string $messageableType = null;

    #[Locked]
    public ?int $messageableId = null;

    public string $body = '';

    /** @var array<TemporaryUploadedFile> */
    public array $files = [];

    public bool $showMentionSuggestions = false;

    public string $mentionQuery = '';

    public function mount(?string $initialType = null, ?int $initialId = null): void
    {
        if ($initialType === 'channel' && $initialId) {
            $this->setChannel($initialId);
        } elseif ($initialType === 'conversation' && $initialId) {
            $this->setConversation($initialId);
        }
    }

    #[On('channel-selected')]
    public function setChannel(int $channelId): void
    {
        $channel = Channel::find($channelId);

        if (! $channel || ! $channel->isAccessibleBy(auth()->user())) {
            return;
        }

        $this->messageableType = (new Channel)->getMorphClass();
        $this->messageableId = $channelId;
        $this->resetComposer();
    }

    #[On('conversation-selected')]
    public function setConversation(int $conversationId): void
    {
        $conversation = Conversation::find($conversationId);

        if (! $conversation || ! $conversation->hasParticipant(auth()->user())) {
            return;
        }

        $this->messageableType = (new Conversation)->getMorphClass();
        $this->messageableId = $conversationId;
        $this->resetComposer();
    }

    public function updatedBody(): void
    {
        if (preg_match('/@([\p{L}\p{N}_]*)$/u', $this->body, $matches)) {
            $this->mentionQuery = mb_substr($matches[1], 0, 50);
            $this->showMentionSuggestions = true;
        } else {
            $this->showMentionSuggestions = false;
        }
    }

    public function updatedMentionQuery(): void
    {
        $this->mentionQuery = mb_substr(preg_replace('/[^\p{L}\p{N}_]/u', '', $this->mentionQuery), 0, 50);
    }

    public function insertMention(string $name): void
    {
        $this->body = preg_replace('/@[\p{L}\p{N}_]*$/u', '@'.$name.' ', $this->body);
        $this->showMentionSuggestions = false;
    }

    public function removeFile(int $index): void
    {
        array_splice($this->files, $index, 1);
        $this->resetErrorBag();
    }

    public function getMentionSuggestionsProperty(): Collection
    {
        if (! $this->showMentionSuggestions) {
            return collect();
        }

        $query = FilamentTeamChatPlugin::get()->getAvailableUsersQuery(auth()->user());

        $this->mentionQuery = mb_substr(preg_replace('/[^\p{L}\p{N}_]/u', '', $this->mentionQuery), 0, 50);

        if ($this->mentionQuery !== '') {
            $query->whereRaw("name LIKE ? ESCAPE '!'", [strtr($this->mentionQuery, ['!' => '!!', '%' => '!%', '_' => '!_', '\\' => '!\\']).'%']);
        }

        return $query->orderBy('name')->limit(5)->get(['id', 'name']);
    }

    public function sendMessage(): void
    {
        $messageable = match ($this->messageableType) {
            (new Channel)->getMorphClass() => Channel::find($this->messageableId),
            (new Conversation)->getMorphClass() => Conversation::find($this->messageableId),
            default => null,
        };
        abort_unless($messageable instanceof Channel
            ? $messageable->isWritableBy(auth()->user())
            : $messageable instanceof Conversation && $messageable->hasParticipant(auth()->user()), 403);

        $extensions = implode(',', UploadRules::allowedExtensions());

        $this->validate([
            'body' => 'nullable|string|max:10000',
            'files' => ['bail', 'array', 'max:10'],
            'files.*' => ['file', 'max:'.config('team-chat.uploads.max_size', 10240), 'mimes:'.$extensions, 'extensions:'.$extensions],
        ]);

        if (trim($this->body) === '' && empty($this->files)) {
            return;
        }

        if (! ChatRateLimiter::attempt($this, 'messages', 'body')) {
            return;
        }

        $body = trim($this->body) !== '' ? $this->body : '📎 '.__('team-chat::messages.attached_file');

        app(SendMessage::class)->execute(
            messageable: $messageable,
            userId: auth()->id(),
            body: $body,
            files: $this->files,
        );

        $this->resetComposer();
        $this->dispatch('message-sent');
    }

    protected function resetComposer(): void
    {
        $this->resetErrorBag();
        $this->body = '';
        $this->files = [];
        $this->showMentionSuggestions = false;
    }

    public function getIsReadOnlyProperty(): bool
    {
        return $this->messageableType === (new Channel)->getMorphClass()
            && (Channel::find($this->messageableId)?->isArchived() ?? false);
    }

    public function render()
    {
        return view('team-chat::livewire.message-composer');
    }
}
