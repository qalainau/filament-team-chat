<?php

namespace Filament\TeamChat;

use Closure;
use Filament\Contracts\Plugin;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\TeamChat\Http\Controllers\AttachmentController;
use Filament\TeamChat\Pages\TeamChat;
use Filament\TeamChat\Support\TenantResolver;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

class FilamentTeamChatPlugin implements Plugin
{
    protected ?Closure $modifyAvailableUsersQueryUsing = null;

    public static function make(): static
    {
        return app(static::class);
    }

    public static function get(): static
    {
        $panel = Filament::getCurrentOrDefaultPanel();

        if ($panel?->hasPlugin('team-chat')) {
            return $panel->getPlugin('team-chat');
        }

        return static::make();
    }

    public function getId(): string
    {
        return 'team-chat';
    }

    public function register(Panel $panel): void
    {
        $panel->authenticatedTenantRoutes(fn () => Route::get('/team-chat/attachments/{attachment}', AttachmentController::class)->name('team-chat.attachments.show'));

        $panel->pages([
            TeamChat::class,
        ]);
    }

    public function boot(Panel $panel): void
    {
        //
    }

    /**
     * Restrict which users can be found and messaged directly.
     *
     * The callback receives the users query (already excluding the current user)
     * and the current user, and may modify the query or return a new one.
     * The callback must not apply limit or offset.
     *
     * @param  Closure(Builder, Authenticatable): (Builder|null)  $callback
     */
    public function modifyAvailableUsersQueryUsing(?Closure $callback): static
    {
        $this->modifyAvailableUsersQueryUsing = $callback;

        return $this;
    }

    public function getAvailableUsersQuery(Authenticatable $user): Builder
    {
        $userModel = config('team-chat.user_model');

        $query = $userModel::query()->whereKeyNot($user->getAuthIdentifier());

        if ($this->modifyAvailableUsersQueryUsing) {
            $callbackQuery = $userModel::query()->whereKeyNot($user->getAuthIdentifier());
            $callbackQuery = ($this->modifyAvailableUsersQueryUsing)($callbackQuery, $user) ?? $callbackQuery;
            $key = $query->getModel()->getQualifiedKeyName();
            $query->whereIn($key, $callbackQuery->select($key));
        }

        if (config('team-chat.tenancy.enabled')) {
            $teamId = TenantResolver::currentTeamId();
            $tenantModel = config('team-chat.tenancy.model');
            $tenant = $teamId !== null && $tenantModel ? $tenantModel::find($teamId) : null;
            if (! $tenantModel && ($filamentTenant = Filament::getTenant()) && (string) $filamentTenant->getKey() === (string) $teamId) {
                $tenant = $filamentTenant;
            }
            $relationship = config('team-chat.tenancy.users_relationship', 'members');

            if (! $tenant || ! method_exists($tenant, $relationship)) {
                if (! request()->attributes->get('team-chat.tenancy-warning')) {
                    Log::warning('Team chat user discovery requires a tenancy.model or matching Filament tenant and the configured tenancy.users_relationship.', [
                        'model' => $tenantModel,
                        'relationship' => $relationship,
                    ]);
                    request()->attributes->set('team-chat.tenancy-warning', true);
                }

                return $query->whereRaw('1 = 0');
            }

            $relation = $tenant->{$relationship}();
            $query->whereIn($query->getModel()->getQualifiedKeyName(), $relation->select($relation->getRelated()->getQualifiedKeyName()));
        }

        return $query;
    }

    public function canMessageUser(Authenticatable $user, int|string $otherUserId): bool
    {
        return $this->getAvailableUsersQuery($user)->whereKey($otherUserId)->exists();
    }
}
