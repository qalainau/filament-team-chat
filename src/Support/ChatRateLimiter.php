<?php

namespace Filament\TeamChat\Support;

use Illuminate\Support\Facades\RateLimiter;
use Livewire\Component;

class ChatRateLimiter
{
    public static function attempt(Component $component, string $action, string $field): bool
    {
        $defaults = ['search' => 60, 'messages' => 30, 'reactions' => 60, 'channels' => 5, 'direct_messages' => 20];
        $key = 'team-chat:'.$action.':'.auth()->id();
        $maximum = (int) config('team-chat.rate_limits.'.$action, $defaults[$action]);
        $decay = in_array($action, ['channels', 'direct_messages'], true) ? 3600 : 60;

        if (RateLimiter::hit($key, $decay) > $maximum) {
            $component->addError($field, __('team-chat::messages.too_many_requests', ['seconds' => RateLimiter::availableIn($key)]));

            return false;
        }

        return true;
    }
}
