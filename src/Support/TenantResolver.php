<?php

namespace Filament\TeamChat\Support;

use Filament\Facades\Filament;

class TenantResolver
{
    public static function currentTeamId(): int|string|null
    {
        $resolver = config('team-chat.tenancy.resolver');

        if (is_callable($resolver)) {
            return $resolver();
        }

        if (is_string($resolver) && class_exists($resolver)) {
            return app($resolver)->resolve();
        }

        return Filament::getTenant()?->getKey();
    }
}
