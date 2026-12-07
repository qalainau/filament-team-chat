<?php

namespace Filament\TeamChat\Concerns;

use Filament\TeamChat\Support\TenantResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait BelongsToTeam
{
    public static function bootBelongsToTeam(): void
    {
        if (! config('team-chat.tenancy.enabled')) {
            return;
        }

        static::addGlobalScope('team', function (Builder $query) {
            $teamId = static::resolveCurrentTeamId();

            if ($teamId !== null) {
                $query->where($query->getModel()->getTable().'.team_id', $teamId);
            } else {
                $query->whereRaw('1 = 0');
            }
        });

        static::creating(function ($model) {
            if ($model->team_id === null) {
                $model->team_id = static::resolveCurrentTeamId();
            }
        });
    }

    public function team(): BelongsTo
    {
        $model = config('team-chat.tenancy.model');

        return $this->belongsTo($model, 'team_id');
    }

    /**
     * Missing tenant context must never expose records from other teams.
     */
    protected static function resolveCurrentTeamId(): int|string|null
    {
        return TenantResolver::currentTeamId();
    }
}
