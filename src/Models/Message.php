<?php

namespace Filament\TeamChat\Models;

use Filament\TeamChat\Database\Factories\MessageFactory;
use Filament\TeamChat\Support\MessageRenderer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Message extends Model
{
    /** @use HasFactory<MessageFactory> */
    use HasFactory, SoftDeletes;

    protected static string $factory = MessageFactory::class;

    protected $table = 'tc_messages';

    protected $fillable = [
        'messageable_type',
        'messageable_id',
        'user_id',
        'parent_id',
        'body',
        'body_html',
        'edited_at',
    ];

    protected function casts(): array
    {
        return [
            'edited_at' => 'datetime',
        ];
    }

    public function messageable(): MorphTo
    {
        return $this->morphTo();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(config('team-chat.user_model'));
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function replies(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function reactions(): HasMany
    {
        return $this->hasMany(Reaction::class);
    }

    public function mentions(): HasMany
    {
        return $this->hasMany(Mention::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }

    /**
     * Render the message body to safe HTML from its Markdown source.
     *
     * Only HTML marked by the safe renderer is reused; legacy rows are rendered from Markdown.
     */
    public function renderBodyHtml(?string $body = null): string
    {
        if ($body === null && ($verifiedHtml = app(MessageRenderer::class)->verified($this->body_html)) !== null) {
            return $verifiedHtml;
        }

        $mentionedUsers = $this->mentions
            ->where('type', 'user')
            ->filter(fn (Mention $mention): bool => $mention->user !== null)
            ->mapWithKeys(fn (Mention $mention): array => [$mention->user->getKey() => $mention->user->name]);

        $html = app(MessageRenderer::class)->render($body ?? $this->body, $mentionedUsers);

        if ($body === null && config('app.key')) {
            static::withoutTimestamps(fn () => static::query()
                ->whereKey($this->getKey())
                ->where('body', $this->body)
                ->where('body_html', $this->getRawOriginal('body_html'))
                ->update(['body_html' => $html]));
        }

        return $html;
    }

    public function isAccessibleBy(Authenticatable $user): bool
    {
        if ($this->trashed()) {
            return false;
        }

        if ($this->messageable_type === (new Channel)->getMorphClass()) {
            return Channel::find($this->messageable_id)?->isAccessibleBy($user) ?? false;
        }

        if ($this->messageable_type === (new Conversation)->getMorphClass()) {
            return Conversation::find($this->messageable_id)?->hasParticipant($user) ?? false;
        }

        return false;
    }

    public function isWritableBy(Authenticatable $user): bool
    {
        if (! $this->isAccessibleBy($user)) {
            return false;
        }

        return $this->messageable instanceof Channel
            ? $this->messageable->isWritableBy($user)
            : $this->messageable instanceof Conversation && $this->messageable->hasParticipant($user);
    }

    public function isEdited(): bool
    {
        return $this->edited_at !== null;
    }

    public function isThreadParent(): bool
    {
        return $this->replies()->exists();
    }
}
