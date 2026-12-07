<?php

use Filament\TeamChat\Actions\MarkAsRead;
use Filament\TeamChat\Actions\SearchMessages;
use Filament\TeamChat\Actions\SendMessage;
use Filament\TeamChat\Actions\ToggleReaction;
use Filament\TeamChat\FilamentTeamChatPlugin;
use Filament\TeamChat\Livewire\ChannelHeader;
use Filament\TeamChat\Livewire\MemberList;
use Filament\TeamChat\Livewire\MessageComposer;
use Filament\TeamChat\Livewire\MessageFeed;
use Filament\TeamChat\Livewire\SearchModal;
use Filament\TeamChat\Livewire\Sidebar;
use Filament\TeamChat\Livewire\ThreadPanel;
use Filament\TeamChat\Livewire\UserProfileCard;
use Filament\TeamChat\Models\Attachment;
use Filament\TeamChat\Models\Channel;
use Filament\TeamChat\Models\Conversation;
use Filament\TeamChat\Models\Message;
use Filament\TeamChat\Models\Reaction;
use Filament\TeamChat\Models\ReadReceipt;
use Filament\TeamChat\Models\UserStatus;
use Filament\TeamChat\Support\MessageRenderer;
use Filament\TeamChat\Tests\Fixtures\User;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Js;

use function Pest\Livewire\livewire;

class SecurityTenant extends Model
{
    public $timestamps = false;

    protected $table = 'security_tenants';

    protected $guarded = [];

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'security_tenant_user', 'tenant_id', 'user_id');
    }
}

beforeEach(function () {
    $this->user = User::factory()->create(['name' => 'Alice']);
    $this->peer = User::factory()->create(['name' => 'Bob']);
    $this->outsider = User::factory()->create(['name' => 'Carol']);
    $this->actingAs($this->user);
    $this->channel = Channel::create([
        'name' => 'general', 'slug' => 'general', 'type' => 'private', 'created_by' => $this->user->id,
    ]);
    $this->channel->members()->attach($this->user->id, ['role' => 'owner']);
    $this->channel->members()->attach($this->peer->id);
    Storage::fake('local');
    Storage::fake('public');
    foreach (['messages', 'reactions', 'channels', 'direct_messages'] as $action) {
        RateLimiter::clear('team-chat:'.$action.':'.$this->user->id);
    }
});

function hardenedMessage(object $test, string $body = 'Hello'): Message
{
    return app(SendMessage::class)->execute($test->channel, $test->user->id, $body);
}

it('encodes arbitrary persisted reaction strings and picker values as JavaScript', function () {
    $payload = "');alert(1);//\"<script>";
    $message = hardenedMessage($this);
    Reaction::create(['message_id' => $message->id, 'user_id' => $this->peer->id, 'emoji' => $payload]);
    config(['team-chat.reactions.emojis' => [$payload]]);
    $component = livewire(MessageFeed::class, ['initialType' => 'channel', 'initialId' => $this->channel->id]);
    $component->assertSeeHtml('addReaction('.$message->id.', '.Js::from($payload)->toHtml().')')
        ->assertDontSeeHtml("addReaction({$message->id}, '".$payload."')");
    $component->call('toggleEmojiPicker', $message->id)
        ->assertSeeHtml('addReaction('.$message->id.', '.Js::from($payload)->toHtml().')');
});

it('encodes names in mention suggestions and member identifiers', function () {
    $payload = "');alert(1);//";
    $this->peer->update(['name' => $payload]);
    livewire(MessageComposer::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])
        ->set('body', '@')
        ->assertSeeHtml('insertMention('.Js::from($payload)->toHtml().')')
        ->assertDontSeeHtml("insertMention('".$payload."')");
    livewire(MemberList::class)->call('open', 'channel', $this->channel->id)
        ->assertSeeHtml('showProfile('.Js::from($this->peer->id)->toHtml().')');
});

it('rejects reactions outside the configured allowlist', function () {
    $message = hardenedMessage($this);
    livewire(MessageFeed::class)->call('addReaction', $message->id, 'invalid')->assertStatus(422);
    expect(Reaction::count())->toBe(0);
});

it('resolves search navigation from an accessible message only', function () {
    $message = hardenedMessage($this);
    livewire(SearchModal::class)->call('goToMessage', $message->id)
        ->assertDispatched('channel-selected', channelId: $this->channel->id);
    $this->actingAs($this->outsider);
    livewire(SearchModal::class)->call('goToMessage', $message->id)
        ->assertNotDispatched('channel-selected')->assertNotDispatched('conversation-selected');
});

it('shows composer validation errors and clears them on reset or removal', function () {
    $component = livewire(MessageComposer::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])
        ->set('body', str_repeat('x', 10001))->call('sendMessage')->assertHasErrors(['body' => 'max'])
        ->assertSeeHtml('role="alert"')->assertSee('message');
    $component->call('removeFile', 0)->assertHasNoErrors();
    $component->call('sendMessage')->assertHasErrors('body')->call('setChannel', $this->channel->id)->assertHasNoErrors();
});

it('shows invalid attachment errors under the composer', function () {
    livewire(MessageComposer::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])
        ->set('files', [UploadedFile::fake()->create('bad.svg', 1, 'image/svg+xml')])
        ->call('sendMessage')->assertHasErrors('files.0')->assertSee('attachment')->assertSeeHtml('role="alert"');
});

it('fails closed with enabled tenancy and no tenant', function () {
    config(['team-chat.tenancy.enabled' => true, 'team-chat.tenancy.resolver' => fn () => null]);
    Channel::clearBootedModels();
    expect(Channel::count())->toBe(0)->and(Conversation::count())->toBe(0)
        ->and(FilamentTeamChatPlugin::get()->getAvailableUsersQuery($this->user)->count())->toBe(0);
    config(['team-chat.tenancy.enabled' => false]);
    Channel::clearBootedModels();
});

it('isolates callback or clauses from self exclusion and target filters', function () {
    FilamentTeamChatPlugin::get()->modifyAvailableUsersQueryUsing(
        fn (Builder $q) => $q->whereKey($this->peer->id)->orWhere('id', $this->user->id),
    );
    expect(FilamentTeamChatPlugin::get()->getAvailableUsersQuery($this->user)->pluck('id')->all())->toBe([$this->peer->id])
        ->and(FilamentTeamChatPlugin::get()->canMessageUser($this->user, $this->outsider->id))->toBeFalse();
});

it('restricts discovery to current tenant members and fails closed for missing relations', function () {
    Schema::create('security_tenants', fn (Blueprint $t) => $t->id());
    Schema::create('security_tenant_user', function (Blueprint $t) {
        $t->integer('tenant_id');
        $t->integer('user_id');
    });
    $tenant = SecurityTenant::create();
    $tenant->members()->attach([$this->user->id, $this->peer->id]);
    config([
        'team-chat.tenancy.enabled' => true,
        'team-chat.tenancy.model' => SecurityTenant::class,
        'team-chat.tenancy.resolver' => fn () => $tenant->id,
    ]);
    FilamentTeamChatPlugin::get()->modifyAvailableUsersQueryUsing(fn (Builder $q) => $q->orWhereRaw('1 = 1'));
    expect(FilamentTeamChatPlugin::get()->getAvailableUsersQuery($this->user)->pluck('id')->all())->toBe([$this->peer->id]);
    config(['team-chat.tenancy.users_relationship' => 'absent']);
    expect(FilamentTeamChatPlugin::get()->getAvailableUsersQuery($this->user)->count())->toBe(0);
    config(['team-chat.tenancy.users_relationship' => 'members', 'team-chat.tenancy.resolver' => fn () => 999]);
    expect(FilamentTeamChatPlugin::get()->getAvailableUsersQuery($this->user)->count())->toBe(0);
});

it('keeps email out of the public profile state unless explicitly enabled', function () {
    livewire(UserProfileCard::class)->call('loadProfile', $this->peer->id)
        ->assertSet('email', null)->assertDontSee($this->peer->email);
    config(['team-chat.profile.show_email' => true]);
    livewire(UserProfileCard::class)->call('loadProfile', $this->peer->id)->assertSet('email', $this->peer->email);
});

it('mentions only accessible available users up to the distinct recipient cap', function () {
    Notification::fake();
    $extra = User::factory()->create(['name' => 'Dave']);
    $hidden = User::factory()->create(['name' => 'Eve']);
    $this->channel->members()->attach([$extra->id, $hidden->id]);
    config(['team-chat.mentions.max_per_message' => 1]);
    FilamentTeamChatPlugin::get()->modifyAvailableUsersQueryUsing(fn (Builder $q) => $q->whereKeyNot($hidden->id));
    $message = hardenedMessage($this, '@Alice @Bob @Bob @Carol @Dave @Eve');
    expect($message->mentions()->pluck('user_id')->all())->toBe([$this->peer->id])
        ->and($message->fresh()->body_html)->toContain('>@Bob</span>')
        ->not->toContain('>@Alice</span>', '>@Carol</span>', '>@Dave</span>', '>@Eve</span>');
    Notification::assertNothingSentTo([$this->user, $this->outsider, $extra, $hidden]);
});

it('only mentions DM participants and never creates channel mention records for DMs', function () {
    $dm = $this->user->findOrCreateDirectMessage($this->peer->id);
    $message = app(SendMessage::class)->execute($dm, $this->user->id, '@Bob @Carol @channel @here');
    expect($message->mentions()->pluck('user_id')->all())->toBe([$this->peer->id]);
});

it('keeps archived channels readable only for members and blocks all writes', function () {
    $message = hardenedMessage($this);
    $this->channel->update(['type' => 'public', 'archived_at' => now()]);
    expect($this->channel->isAccessibleBy($this->user))->toBeTrue()
        ->and($this->channel->isAccessibleBy($this->outsider))->toBeFalse()
        ->and($this->channel->isWritableBy($this->user))->toBeFalse();
    livewire(MessageComposer::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])
        ->set('body', 'blocked')->call('sendMessage')->assertForbidden();
    livewire(ThreadPanel::class, ['parentMessageId' => $message->id])->set('replyBody', 'blocked')->call('sendReply')->assertForbidden();
    livewire(MessageFeed::class)->call('addReaction', $message->id, '👍')->assertForbidden();
    livewire(MessageFeed::class)->call('startEditing', $message->id)->assertSet('editingMessageId', null)
        ->call('deleteMessage', $message->id);
    expect($message->fresh())->not->toBeNull();
    $this->actingAs($this->outsider);
    livewire(Sidebar::class)->call('selectChannel', $this->channel->id)->assertForbidden();
    livewire(Sidebar::class)->call('joinChannel', $this->channel->id)->assertNotFound();
});

it('blocks model access when channels are disabled and to trashed messages', function () {
    $message = hardenedMessage($this);
    config(['team-chat.features.channels' => false]);
    expect($this->channel->isAccessibleBy($this->user))->toBeFalse()
        ->and($message->isAccessibleBy($this->user))->toBeFalse();
    config(['team-chat.features.channels' => true]);
    $message->delete();
    expect($message->isAccessibleBy($this->user))->toBeFalse();
});

it('rechecks the thread parent on every render after access loss or deletion', function (string $cause) {
    $message = hardenedMessage($this, 'secret parent body');
    $component = livewire(ThreadPanel::class, ['parentMessageId' => $message->id])->assertSee('secret parent body');
    if ($cause === 'access') {
        $this->channel->members()->detach($this->user->id);
    } else {
        $message->delete();
    }
    $component->call('$refresh')->assertDontSee('secret parent body')->assertDontSee(__('team-chat::messages.type_reply'));
    expect(property_exists($component->instance(), 'parentMessage'))->toBeFalse();
})->with(['access', 'deleted']);

it('does not load a thread while threads are disabled', function () {
    $message = hardenedMessage($this);
    config(['team-chat.features.threads' => false]);
    livewire(ThreadPanel::class)->call('loadThread', $message->id)->assertSet('parentMessageId', null);
});

it('preserves owner roles when joining and selecting an existing public channel', function () {
    $this->channel->update(['type' => 'public']);
    livewire(Sidebar::class)->call('joinChannel', $this->channel->id)->call('selectChannel', $this->channel->id);
    expect($this->channel->fresh()->isOwnedBy($this->user))->toBeTrue();
});

it('serves attachments through the authenticated panel route with security headers', function () {
    $message = hardenedMessage($this);
    Storage::disk('local')->put('photo.png', 'image bytes');
    $attachment = $message->attachments()->create(['file_name' => 'photo.png', 'file_path' => 'photo.png', 'mime_type' => 'image/png', 'file_size' => 11]);
    $response = $this->get($attachment->getUrl())->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('Content-Security-Policy', "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
    expect($response->headers->get('Content-Disposition'))->toStartWith('inline');
    $this->actingAs($this->outsider)->get($attachment->getUrl())->assertNotFound();
    $this->actingAs($this->user);
    $message->delete();
    $this->get($attachment->getUrl())->assertNotFound();
});

it('downloads dangerous and nonimage attachments and reads legacy public storage', function (string $mime, string $extension) {
    $message = hardenedMessage($this);
    Storage::disk('public')->put('legacy.'.$extension, 'legacy bytes');
    $attachment = $message->attachments()->create(['file_name' => 'legacy.'.$extension, 'file_path' => 'legacy.'.$extension, 'mime_type' => $mime, 'file_size' => 12]);
    $response = $this->get($attachment->getUrl())->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
    expect($response->headers->get('Content-Disposition'))->toStartWith('attachment');
    expect($response->streamedContent())->toBe('legacy bytes');
})->with([['image/svg+xml', 'svg'], ['text/html', 'html'], ['application/pdf', 'pdf']]);

it('secures legacy attachments with a nonmutating dry run', function () {
    $message = hardenedMessage($this);
    foreach (['safe.pdf', 'bad.svg', 'bad.html'] as $file) {
        Storage::disk('public')->put($file, 'content');
        $message->attachments()->create(['file_name' => $file, 'file_path' => $file, 'mime_type' => 'application/octet-stream', 'file_size' => 7]);
    }
    $this->artisan('team-chat:secure-attachments', ['--dry-run' => true])->expectsOutput('Dry run: Moved: 1; quarantined: 2')->assertSuccessful();
    expect(Attachment::count())->toBe(3);
    Storage::disk('public')->assertExists(['safe.pdf', 'bad.svg', 'bad.html']);
    $this->artisan('team-chat:secure-attachments', ['--force' => true])->expectsOutput('Moved: 1; quarantined: 2')->assertSuccessful();
    expect(Attachment::count())->toBe(1);
    Storage::disk('local')->assertExists('safe.pdf');
    Storage::disk('public')->assertMissing(['safe.pdf', 'bad.svg', 'bad.html']);
});

it('removes attachment files rows and package notifications when deleting messages', function () {
    $message = app(SendMessage::class)->execute($this->channel, $this->user->id, '@Bob', files: [UploadedFile::fake()->create('doc.pdf', 1)]);
    $path = $message->attachments->first()->file_path;
    expect(DB::table('notifications')->count())->toBe(1);
    livewire(MessageFeed::class)->call('deleteMessage', $message->id);
    expect(Attachment::count())->toBe(0)->and(DB::table('notifications')->count())->toBe(0);
    Storage::disk('local')->assertMissing($path);
});

it('rolls back messages and cleans already stored files if a later upload fails', function () {
    $good = UploadedFile::fake()->create('doc.pdf', 1);
    $bad = Mockery::mock(UploadedFile::class);
    $bad->shouldReceive('getClientOriginalName')->andReturn('bad.pdf');
    $bad->shouldReceive('getMimeType')->andReturn('application/pdf');
    $bad->shouldReceive('getSize')->andReturn(1);
    $bad->shouldReceive('store')->once()->andReturn(false);
    expect(fn () => app(SendMessage::class)->execute($this->channel, $this->user->id, 'files', files: [$good, $bad]))->toThrow(RuntimeException::class);
    expect(Message::count())->toBe(0)->and(Attachment::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('converts markdown images into safe links and limits nested parsing', function () {
    $renderer = app(MessageRenderer::class);
    $html = $renderer->toHtml('![pixel](https://evil.example/pixel.gif) ![](https://example.com/a.png) ![bad](javascript:alert(1))');
    expect($html)->not->toContain('<img', 'javascript:')
        ->toContain('<a href="https://evil.example/pixel.gif">pixel</a>', '>https://example.com/a.png</a>');
    $nested = $renderer->toHtml(str_repeat('> ', 30).'deep');
    expect(substr_count($nested, '<blockquote>'))->toBeLessThanOrEqual(10);
});

it('returns marked cached HTML and re-renders legacy HTML', function () {
    $message = hardenedMessage($this, '**original**');
    $cached = app(MessageRenderer::class)->sign('<p>cached</p>');
    $message->update(['body_html' => $cached]);
    expect($message->fresh()->renderBodyHtml())->toBe($cached)
        ->and($message->fresh()->renderBodyHtml('**edited**'))->toContain('<strong>edited</strong>');
    $message->update(['body_html' => '<script>bad()</script>']);
    expect($message->fresh()->renderBodyHtml())->toContain('<strong>original</strong>')->not->toContain('<script>');
});

it('stores safe plain text when rendered markdown exceeds the HTML limit', function () {
    $body = str_repeat('**x** ', 10000);
    $message = hardenedMessage($this, $body);
    expect($message->body_html)->toBe(app(MessageRenderer::class)->sign('<p>'.e($body).'</p>'));
});

it('validates reply and edit limits visibly', function () {
    $message = hardenedMessage($this);
    livewire(ThreadPanel::class, ['parentMessageId' => $message->id])
        ->set('replyBody', str_repeat('x', 10001))->call('sendReply')->assertHasErrors(['replyBody' => 'max'])->assertSeeHtml('role="alert"');
    livewire(MessageFeed::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])
        ->call('startEditing', $message->id)->set('editBody', str_repeat('x', 10001))
        ->call('saveEdit')->assertHasErrors(['editBody' => 'max'])->assertSeeHtml('role="alert"');
});

it('validates channel name and topic limits visibly', function () {
    livewire(ChannelHeader::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])
        ->call('startEditing')->set('editName', str_repeat('x', 81))->set('editTopic', str_repeat('x', 256))
        ->call('saveChannel')->assertHasErrors(['editName' => 'max', 'editTopic' => 'max'])->assertSeeHtml('role="alert"');
    livewire(Sidebar::class)->set('newChannelName', str_repeat('x', 81))->call('createChannel')->assertHasErrors(['newChannelName' => 'max']);
});

it('bounds search and mention query input on the server', function () {
    livewire(SearchModal::class)->set('query', ' '.str_repeat('x', 200).' ')->assertSet('query', str_repeat('x', 100));
    $component = livewire(MessageComposer::class)->set('showMentionSuggestions', true)
        ->set('mentionQuery', '%_\\'.str_repeat('B', 70));
    expect(mb_strlen($component->instance()->mentionQuery))->toBe(50);
});

it('escapes LIKE wildcards in searches', function () {
    hardenedMessage($this, 'ordinary text');
    $literal = hardenedMessage($this, 'literal %_\\ token');
    expect(app(SearchMessages::class)->execute($this->user->id, '%_\\')->pluck('id')->all())->toBe([$literal->id]);
});

it('shares the message rate limit across composer replies and edits', function () {
    config(['team-chat.rate_limits.messages' => 1]);
    $message = hardenedMessage($this);
    livewire(MessageComposer::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])->set('body', 'first')->call('sendMessage')->assertHasNoErrors();
    livewire(ThreadPanel::class, ['parentMessageId' => $message->id])->set('replyBody', 'second')->call('sendReply')
        ->assertHasErrors('replyBody')->assertSee('Too many requests');
    livewire(MessageFeed::class)->call('startEditing', $message->id)->set('editBody', 'third')->call('saveEdit')->assertHasErrors('editBody');
});

it('limits reactions channel creation and both DM entry points with validation errors', function () {
    config(['team-chat.rate_limits.reactions' => 1, 'team-chat.rate_limits.channels' => 1, 'team-chat.rate_limits.direct_messages' => 1]);
    $message = hardenedMessage($this);
    livewire(MessageFeed::class)->call('addReaction', $message->id, '👍')->call('addReaction', $message->id, '👎')->assertHasErrors('editBody');
    livewire(Sidebar::class)->set('newChannelName', 'one')->call('createChannel')->set('newChannelName', 'two')->call('createChannel')->assertHasErrors('newChannelName');
    livewire(Sidebar::class)->set('dmUserId', $this->peer->id)->call('startDirectMessage')->assertHasNoErrors();
    livewire(UserProfileCard::class)->call('loadProfile', $this->outsider->id)->call('startDm')->assertHasErrors('userId');
});

it('loads recent feed windows chronologically using a cursor', function () {
    config(['team-chat.feed.page_size' => 2]);
    $messages = collect(range(1, 5))->map(fn ($i) => hardenedMessage($this, 'message '.$i));
    $component = livewire(MessageFeed::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])
        ->assertSee('message 5')->assertDontSee('message 1')->assertSee(__('team-chat::messages.load_older'));
    expect($component->instance()->messages->pluck('id')->all())->toBe($messages->slice(-2)->pluck('id')->all());
    $component->call('loadOlder')->assertSet('beforeId', $messages[3]->id);
    expect($component->instance()->messages->modelKeys())->toBe($messages->slice(1, 2)->pluck('id')->all());
    $component->call('loadOlder');
    expect($component->instance()->messages)->toHaveCount(1);
});

it('marks a feed read only when its latest visible message changes', function () {
    hardenedMessage($this);
    $this->mock(MarkAsRead::class)->shouldReceive('execute')->once();
    livewire(MessageFeed::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])->call('$refresh')->call('$refresh');
});

it('groups sidebar unread counts correctly for channels and conversations', function () {
    $first = hardenedMessage($this);
    app(MarkAsRead::class)->execute($this->channel, $this->user->id);
    hardenedMessage($this, 'unread');
    $dm = $this->user->findOrCreateDirectMessage($this->peer->id);
    app(SendMessage::class)->execute($dm, $this->peer->id, 'DM');
    DB::enableQueryLog();
    $counts = livewire(Sidebar::class)->instance()->unreadCounts;
    expect((int) $counts[$this->channel->getMorphClass()][$this->channel->id])->toBe(1)
        ->and((int) $counts[$dm->getMorphClass()][$dm->id])->toBe(1);
    $grouped = collect(DB::getQueryLog())->filter(fn ($q) => str_contains(strtolower($q['query']), 'group by'));
    expect($grouped->count())->toBeLessThanOrEqual(4);
    DB::disableQueryLog();
});

it('generates unique slugs for collisions empty slugs and renamed channels', function () {
    $this->channel->update(['type' => 'public']);
    livewire(Sidebar::class)->set('newChannelName', 'general')->call('createChannel')->assertHasNoErrors();
    expect(Channel::where('slug', 'general-2')->exists())->toBeTrue();
    $this->channel->delete();
    expect(Channel::uniqueSlug('general'))->toBe('general-3');
    livewire(Sidebar::class)->set('newChannelName', '日本語')->call('createChannel')->set('newChannelName', '日本語')->call('createChannel')->assertHasNoErrors();
    expect(Channel::whereIn('slug', ['channel', 'channel-2'])->count())->toBe(2);
    $channel = Channel::where('slug', 'general-2')->first();
    livewire(ChannelHeader::class, ['initialType' => 'channel', 'initialId' => $channel->id])
        ->call('startEditing')->set('editName', '日本語')->call('saveChannel')->assertHasNoErrors();
    expect($channel->fresh()->slug)->toBe('channel-3');
});

it('expires presence when the heartbeat is stale', function () {
    $status = UserStatus::create(['user_id' => $this->peer->id, 'is_online' => true, 'last_seen_at' => now()->subMinutes(6)]);
    expect($status->isOnline())->toBeFalse();
    livewire(UserProfileCard::class)->call('loadProfile', $this->peer->id)->assertSet('isOnline', false);
    $status->update(['last_seen_at' => now()]);
    expect($status->fresh()->isOnline())->toBeTrue();
    $status->update(['is_online' => false]);
    expect($status->fresh()->isOnline())->toBeFalse();
});

it('supports morph aliases in sending searching and navigation', function () {
    Relation::morphMap(['chat-channel' => Channel::class, 'chat-dm' => Conversation::class]);
    try {
        $message = hardenedMessage($this, 'alias @Bob');
        livewire(MessageComposer::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])
            ->set('body', 'alias composer')->call('sendMessage')->assertHasNoErrors();
        expect(app(SearchMessages::class)->execute($this->user->id, 'alias'))->toHaveCount(2);
        livewire(SearchModal::class)->call('goToMessage', $message->id)->assertDispatched('channel-selected');
    } finally {
        Relation::morphMap([], false);
    }
});

it('caps the actual feed query at the configured window size', function () {
    $now = now();
    $rows = [];
    foreach (range(1, 505) as $index) {
        $rows[] = [
            'messageable_type' => $this->channel->getMorphClass(), 'messageable_id' => $this->channel->id,
            'user_id' => $this->user->id, 'body' => 'bulk '.$index,
            'body_html' => app(MessageRenderer::class)->sign('<p>bulk '.$index.'</p>'),
            'created_at' => $now, 'updated_at' => $now,
        ];
    }
    Message::insert($rows);
    $component = livewire(MessageFeed::class, ['initialType' => 'channel', 'initialId' => $this->channel->id]);
    expect($component->instance()->messages)->toHaveCount(50);
});

it('limits available DM users to the first 200 ordered names', function () {
    User::factory()->count(205)->create();
    $users = livewire(Sidebar::class)->instance()->availableUsers;
    expect($users)->toHaveCount(200)
        ->and($users->pluck('name')->all())->toBe($users->pluck('name')->sort()->values()->all());
});

it('escapes underscores rather than treating them as suggestion wildcards', function () {
    $this->peer->update(['name' => 'Bob_One']);
    $this->outsider->update(['name' => 'BobXTwo']);
    $component = livewire(MessageComposer::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])
        ->set('showMentionSuggestions', true)->set('mentionQuery', 'Bob_');
    expect($component->instance()->mentionSuggestions->pluck('id')->all())->toBe([$this->peer->id]);
});

it('preserves current mention rendering when editing', function () {
    $message = hardenedMessage($this, '@Bob original');
    livewire(MessageFeed::class)->call('startEditing', $message->id)->set('editBody', '**edited** @Bob')->call('saveEdit');
    expect($message->fresh()->body_html)->toStartWith(MessageRenderer::VERSION_MARKER)
        ->toContain('<strong>edited</strong>', '>@Bob</span>');
});

it('does not edit or delete an own message after membership is lost', function () {
    $message = hardenedMessage($this);
    $feed = livewire(MessageFeed::class)->call('startEditing', $message->id);
    $this->channel->members()->detach($this->user->id);
    $feed->set('editBody', 'not allowed')->call('saveEdit')->call('deleteMessage', $message->id);
    expect($message->fresh()->body)->toBe('Hello');
});

it('retries channel slug allocation after a unique constraint race on create and rename', function () {
    $connection = Channel::getConnectionResolver()->connection();
    $armed = true;
    Channel::creating(function (Channel $channel) use (&$armed, $connection): void {
        if (! $armed || $channel->name !== 'race') {
            return;
        }
        $armed = false;
        $connection->table('tc_channels')->insert([
            'name' => 'concurrent', 'slug' => $channel->slug, 'type' => 'public', 'created_by' => $channel->created_by,
        ]);
    });
    try {
        $channel = Channel::createWithUniqueSlug(['name' => 'race', 'type' => 'public', 'created_by' => $this->user->id]);
        expect($channel->slug)->toBe('race-2');
        $armed = true;
        Channel::updating(function (Channel $channel) use (&$armed, $connection): void {
            if (! $armed || $channel->name !== 'rename race') {
                return;
            }
            $armed = false;
            $connection->table('tc_channels')->insert([
                'name' => 'concurrent rename', 'slug' => $channel->slug, 'type' => 'public', 'created_by' => $channel->created_by,
            ]);
        });
        $channel->updateWithUniqueSlug(['name' => 'rename race']);
        expect($channel->fresh()->slug)->toBe('rename-race-2');
    } finally {
        Channel::flushEventListeners();
        Channel::clearBootedModels();
    }
});

it('recovers first-create races for reactions receipts and presence', function () {
    $message = hardenedMessage($this);
    $connection = DB::connection();
    foreach ([
        [Reaction::class, 'tc_reactions', ['message_id' => $message->id, 'user_id' => $this->user->id, 'emoji' => '👍']],
        [ReadReceipt::class, 'tc_read_receipts', [
            'readable_type' => $this->channel->getMorphClass(), 'readable_id' => $this->channel->id,
            'user_id' => $this->user->id, 'last_read_message_id' => $message->id, 'read_at' => now(),
        ]],
        [UserStatus::class, 'tc_user_statuses', ['user_id' => $this->user->id]],
    ] as [$model, $table, $attributes]) {
        $armed = true;
        $model::creating(function () use (&$armed, $connection, $table, $attributes): void {
            if ($armed) {
                $armed = false;
                $connection->table($table)->insert($attributes);
            }
        });
        try {
            if ($model === Reaction::class) {
                app(ToggleReaction::class)->execute($message->id, $this->user->id, '👍');
            } elseif ($model === UserStatus::class) {
                $this->user->getOrCreateStatus();
            } else {
                app(MarkAsRead::class)->execute($this->channel, $this->user->id);
            }
            expect($connection->table($table)->count())->toBe(1);
        } finally {
            $model::flushEventListeners();
        }
    }
});

it('serializes direct message find-or-create with the same sorted pair lock', function () {
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->twice()->with(5, Mockery::type(Closure::class))
        ->andReturnUsing(fn ($seconds, $callback) => $callback());
    Cache::shouldReceive('lock')->twice()
        ->with('team-chat:dm:'.$this->user->id.':'.$this->peer->id, 10)->andReturn($lock);
    $first = $this->user->findOrCreateDirectMessage($this->peer->id);
    $second = $this->peer->findOrCreateDirectMessage($this->user->id);
    expect($second->id)->toBe($first->id)->and(Conversation::count())->toBe(1);
});

class SecurityUuidMemberList extends MemberList
{
    public function getMembersProperty(): Collection
    {
        $member = new User(['name' => 'Uuid member']);
        $member->setKeyType('string');
        $member->setAttribute('id', '018f0000-1234-7000-a000-123456789012');
        $member->setRelation('userStatus', null);

        return collect([$member]);
    }
}

it('encodes UUID member keys as string JavaScript arguments', function () {
    livewire(SecurityUuidMemberList::class)->set('isOpen', true)
        ->assertSeeHtml('showProfile('.Js::from('018f0000-1234-7000-a000-123456789012')->toHtml().')')
        ->assertDontSeeHtml('showProfile(018f0000-1234-7000-a000-123456789012)');
});

it('recovers a membership attach race without overwriting the concurrent owner role', function () {
    $this->channel->update(['type' => 'public']);
    $this->channel->members()->detach($this->user->id);
    $armed = true;
    DB::connection()->beforeExecuting(function (string $query) use (&$armed): void {
        if (! $armed || ! str_starts_with(strtolower($query), 'insert into "tc_channel_user"')) {
            return;
        }
        $armed = false;
        DB::table('tc_channel_user')->insert([
            'channel_id' => $this->channel->id, 'user_id' => $this->user->id, 'role' => 'owner',
        ]);
    });
    livewire(Sidebar::class)->call('joinChannel', $this->channel->id)->assertHasNoErrors();
    expect($armed)->toBeFalse()->and($this->channel->isOwnedBy($this->user))->toBeTrue();
});

it('truncates original attachment names and prefers the configured disk over public', function () {
    $message = app(SendMessage::class)->execute($this->channel, $this->user->id, 'file', files: [
        UploadedFile::fake()->create(str_repeat('a', 260).'.pdf', 1),
    ]);
    $attachment = $message->attachments->first();
    expect(mb_strlen($attachment->file_name))->toBe(255);
    Storage::disk('local')->put($attachment->file_path, 'private bytes');
    Storage::disk('public')->put($attachment->file_path, 'public bytes');
    expect($this->get($attachment->getUrl())->assertOk()->streamedContent())->toBe('private bytes');
});

it('accepts a nullable channel topic', function () {
    livewire(ChannelHeader::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])
        ->call('startEditing')->set('editTopic', null)->call('saveChannel')->assertHasNoErrors();
    expect($this->channel->fresh()->topic)->toBeNull();
});

it('requires authentication before serving an attachment', function () {
    $message = hardenedMessage($this);
    $attachment = $message->attachments()->create(['file_name' => 'file.pdf', 'file_path' => 'file.pdf', 'mime_type' => 'application/pdf', 'file_size' => 1]);
    $url = $attachment->getUrl();
    auth()->logout();
    $this->get($url)->assertRedirect(Filament\Facades\Filament::getCurrentOrDefaultPanel()->getLoginUrl());
});

it('never trusts a forged or legacy render marker', function () {
    $message = hardenedMessage($this, 'plain body');
    $forged = [
        '<!--tc-render:1--><img src=x onerror="forged()">',
        MessageRenderer::VERSION_MARKER.str_repeat('0', 64).'--><img src=x onerror="forged()">',
        app(MessageRenderer::class)->sign('<p>ok</p>').'<img src=x onerror="forged()">',
    ];

    foreach ($forged as $html) {
        $message->update(['body_html' => $html]);

        expect($message->fresh()->renderBodyHtml())->not->toContain('forged()')
            ->toContain('plain body');
    }
});

it('does not trust markers when no application key is set', function () {
    config(['app.key' => '']);
    $renderer = app(MessageRenderer::class);

    expect($renderer->toHtml('hi'))->not->toStartWith(MessageRenderer::VERSION_MARKER)
        ->and($renderer->verified(MessageRenderer::VERSION_MARKER.hash_hmac('sha256', '<p>x</p>', 'team-chat-render|').'--><p>x</p>'))->toBeNull();
});
