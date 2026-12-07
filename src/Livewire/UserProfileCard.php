<?php

namespace Filament\TeamChat\Livewire;

use Filament\TeamChat\FilamentTeamChatPlugin;
use Filament\TeamChat\Support\ChatRateLimiter;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class UserProfileCard extends Component
{
    public bool $isOpen = false;

    #[Locked]
    public int|string|null $userId = null;

    public ?string $displayName = null;

    public ?string $userName = null;

    public ?string $email = null;

    public ?string $statusDisplay = null;

    public bool $isOnline = false;

    public bool $canSendMessage = false;

    #[On('show-profile')]
    public function loadProfile(int|string $userId): void
    {
        if ((string) $userId !== (string) auth()->id()
            && ! FilamentTeamChatPlugin::get()->getAvailableUsersQuery(auth()->user())->whereKey($userId)->exists()) {
            return;
        }

        $userModel = config('team-chat.user_model');
        $user = $userModel::with('userStatus')->find($userId);

        if (! $user) {
            return;
        }

        $status = $user->userStatus;

        $this->userId = $user->id;
        $this->userName = $user->name;
        $this->email = config('team-chat.profile.show_email', false) ? $user->email : null;
        $this->displayName = $status?->getDisplayName() ?? $user->name;
        $this->statusDisplay = $status?->getStatusDisplay();
        $this->isOnline = $status?->isOnline() ?? false;
        $this->canSendMessage = FilamentTeamChatPlugin::get()->canMessageUser(auth()->user(), $user->getKey());
        $this->isOpen = true;
    }

    public function close(): void
    {
        $this->isOpen = false;
    }

    public function startDm(): void
    {
        if (! $this->userId || ! FilamentTeamChatPlugin::get()->canMessageUser(auth()->user(), $this->userId)) {
            return;
        }

        if (! ChatRateLimiter::attempt($this, 'direct_messages', 'userId')) {
            return;
        }

        $conversation = auth()->user()->findOrCreateDirectMessage($this->userId);
        $this->dispatch('conversation-selected', conversationId: $conversation->id);
        $this->close();
    }

    public function render()
    {
        return view('team-chat::livewire.user-profile-card');
    }
}
