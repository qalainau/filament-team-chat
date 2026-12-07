<?php

namespace Filament\TeamChat\Livewire;

use Filament\TeamChat\Actions\SendMessage;
use Filament\TeamChat\FilamentTeamChatPlugin;
use Filament\TeamChat\Models\Channel;
use Filament\TeamChat\Models\Conversation;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

class MessageComposer extends Component
{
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

        $this->messageableType = Channel::class;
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

        $this->messageableType = Conversation::class;
        $this->messageableId = $conversationId;
        $this->resetComposer();
    }

    public function updatedBody(): void
    {
        if (preg_match('/@(\w*)$/', $this->body, $matches)) {
            $this->mentionQuery = $matches[1];
            $this->showMentionSuggestions = true;
        } else {
            $this->showMentionSuggestions = false;
        }
    }

    public function insertMention(string $name): void
    {
        $this->body = preg_replace('/@\w*$/', '@'.$name.' ', $this->body);
        $this->showMentionSuggestions = false;
    }

    public function removeFile(int $index): void
    {
        array_splice($this->files, $index, 1);
    }

    public function getMentionSuggestionsProperty(): Collection
    {
        if (! $this->showMentionSuggestions) {
            return collect();
        }

        $query = FilamentTeamChatPlugin::get()->getAvailableUsersQuery(auth()->user());

        if ($this->mentionQuery !== '') {
            $query->where('name', 'like', $this->mentionQuery.'%');
        }

        return $query->orderBy('name')->limit(5)->get(['id', 'name']);
    }

    public function sendMessage(): void
    {
        abort_unless(in_array($this->messageableType, [Channel::class, Conversation::class], true), 403);

        $messageable = $this->messageableType::find($this->messageableId);
        abort_unless($messageable instanceof Channel
            ? $messageable->isAccessibleBy(auth()->user())
            : $messageable instanceof Conversation && $messageable->hasParticipant(auth()->user()), 403);

        $extensions = implode(',', config('team-chat.uploads.allowed_extensions', [
            'jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'txt', 'csv', 'zip',
            'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'mp3', 'mp4', 'mov',
        ]));

        $this->validate([
            'body' => 'nullable|string|max:10000',
            'files' => 'array|max:10',
            'files.*' => ['file', 'max:'.config('team-chat.uploads.max_size', 10240), 'mimes:'.$extensions, 'extensions:'.$extensions],
        ]);

        if (trim($this->body) === '' && empty($this->files)) {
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
        $this->body = '';
        $this->files = [];
        $this->showMentionSuggestions = false;
    }

    public function render()
    {
        return view('team-chat::livewire.message-composer');
    }
}
