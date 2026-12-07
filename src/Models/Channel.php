<?php

namespace Filament\TeamChat\Models;

use Filament\TeamChat\Concerns\BelongsToTeam;
use Filament\TeamChat\Concerns\HasReadReceipts;
use Filament\TeamChat\Database\Factories\ChannelFactory;
use Filament\TeamChat\Enums\Feature;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

class Channel extends Model
{
    /** @use HasFactory<ChannelFactory> */
    use BelongsToTeam, HasFactory, HasReadReceipts, SoftDeletes;

    protected static string $factory = ChannelFactory::class;

    protected $table = 'tc_channels';

    protected $fillable = [
        'name',
        'slug',
        'description',
        'topic',
        'type',
        'created_by',
        'archived_at',
        'team_id',
    ];

    protected function casts(): array
    {
        return [
            'archived_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(config('team-chat.user_model'), 'created_by');
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(config('team-chat.user_model'), 'tc_channel_user')
            ->withPivot(['role', 'is_muted', 'joined_at'])
            ->withTimestamps();
    }

    public function messages(): MorphMany
    {
        return $this->morphMany(Message::class, 'messageable');
    }

    public function hasMember(Authenticatable $user): bool
    {
        return $this->members()->whereKey($user->getAuthIdentifier())->exists();
    }

    public function isOwnedBy(Authenticatable $user): bool
    {
        return $this->members()->whereKey($user->getAuthIdentifier())->wherePivot('role', 'owner')->exists();
    }

    public function isAccessibleBy(Authenticatable $user): bool
    {
        return Feature::Channels->isEnabled()
            && (($this->isPublic() && ! $this->isArchived()) || $this->hasMember($user));
    }

    public function isWritableBy(Authenticatable $user): bool
    {
        return ! $this->isArchived() && $this->isAccessibleBy($user);
    }

    /**
     * Retry slug allocation if another request claims it between lookup and insert.
     */
    public static function createWithUniqueSlug(array $attributes): static
    {
        while (true) {
            $slug = static::uniqueSlug($attributes['name']);

            try {
                return static::create([...$attributes, 'slug' => $slug]);
            } catch (UniqueConstraintViolationException $exception) {
                if (! static::withoutGlobalScopes()->withTrashed()->where('slug', $slug)->exists()) {
                    throw $exception;
                }
            }
        }
    }

    public function updateWithUniqueSlug(array $attributes): void
    {
        while (true) {
            $slug = static::uniqueSlug($attributes['name'], $this->getKey());

            try {
                $this->update([...$attributes, 'slug' => $slug]);

                return;
            } catch (UniqueConstraintViolationException $exception) {
                if (! static::withoutGlobalScopes()->withTrashed()->where('slug', $slug)->whereKeyNot($this->getKey())->exists()) {
                    throw $exception;
                }
            }
        }
    }

    public static function uniqueSlug(string $name, int|string|null $except = null): string
    {
        $base = Str::slug($name) ?: 'channel';
        $slug = $base;
        $suffix = 2;

        while (static::withoutGlobalScopes()->withTrashed()->where('slug', $slug)
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }

    public function isPublic(): bool
    {
        return $this->type === 'public';
    }

    public function isPrivate(): bool
    {
        return $this->type === 'private';
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }
}
