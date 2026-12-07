<?php

use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Filament\PanelRegistry;
use Filament\TeamChat\Actions\SendMessage;
use Filament\TeamChat\FilamentTeamChatPlugin;
use Filament\TeamChat\Livewire\ChannelHeader;
use Filament\TeamChat\Livewire\MessageComposer;
use Filament\TeamChat\Livewire\MessageFeed;
use Filament\TeamChat\Livewire\SearchModal;
use Filament\TeamChat\Livewire\Sidebar;
use Filament\TeamChat\Livewire\ThreadPanel;
use Filament\TeamChat\Models\Attachment;
use Filament\TeamChat\Models\Channel;
use Filament\TeamChat\Models\Message;
use Filament\TeamChat\Models\ReadReceipt;
use Filament\TeamChat\Notifications\NewMentionNotification;
use Filament\TeamChat\Support\MessageRenderer;
use Filament\TeamChat\Support\UploadRules;
use Filament\TeamChat\Tests\Fixtures\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\Middleware\ShareErrorsFromSession;

use function Pest\Livewire\livewire;

class RoundTwoTenant extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    public function members()
    {
        return $this->belongsToMany(User::class, 'round_two_tenant_user', 'tenant_id', 'user_id');
    }
}

class RoundTwoTenantUser extends User implements HasTenants
{
    public function getTenants(Panel $panel): Collection
    {
        return RoundTwoTenant::whereHas('members', fn ($query) => $query->whereKey($this->id))->get();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return $tenant->members()->whereKey($this->id)->exists();
    }
}

beforeEach(function () {
    $this->user = User::factory()->create(['name' => 'Alice']);
    $this->peer = User::factory()->create(['name' => 'Bob']);
    $this->actingAs($this->user);
    Storage::fake('local');
    Storage::fake('public');
    $this->channel = Channel::create(['name' => 'general', 'slug' => 'general', 'type' => 'private', 'created_by' => $this->user->id]);
    $this->channel->members()->attach($this->user->id, ['role' => 'owner']);
    $this->channel->members()->attach($this->peer->id);
});

afterEach(function () {
    DB::disableQueryLog();
    Filament::setTenant(null, true);
    Channel::clearBootedModels();
});

function roundTwoTenant(): RoundTwoTenant
{
    Schema::create('round_two_tenants', fn (Blueprint $table) => $table->id());
    Schema::create('round_two_tenant_user', function (Blueprint $table) {
        $table->integer('tenant_id');
        $table->integer('user_id');
    });

    return RoundTwoTenant::create();
}

function roundTwoAttachment($test, string $name): Attachment
{
    $message = app(SendMessage::class)->execute($test->channel, $test->user->id, 'attachment');
    Storage::disk('public')->put($name, 'original bytes');

    return $message->attachments()->create(['file_name' => $name, 'file_path' => $name, 'mime_type' => 'application/octet-stream', 'file_size' => 14]);
}

it('downloads tenant attachments through the authenticated tenant route without a query tenant', function () {
    $tenant = roundTwoTenant();
    $tenant->members()->attach([$this->user->id, $this->peer->id]);
    $panel = Panel::make()
        ->id('tenant-admin')
        ->path('tenant-admin')
        ->login()
        ->middleware([
            SubstituteBindings::class,
            StartSession::class,
            ShareErrorsFromSession::class,
            DispatchServingFilamentEvent::class,
        ])
        ->authMiddleware([Authenticate::class])
        ->tenant(RoundTwoTenant::class)
        ->plugin(FilamentTeamChatPlugin::make());
    app(PanelRegistry::class)->register($panel);
    Filament::setCurrentPanel($panel);
    require __DIR__.'/../../vendor/filament/filament/routes/web.php';
    app('router')->getRoutes()->refreshNameLookups();
    app('url')->setRoutes(app('router')->getRoutes());
    config(['team-chat.tenancy.enabled' => true, 'team-chat.tenancy.model' => RoundTwoTenant::class]);
    Channel::clearBootedModels();
    Filament::setTenant($tenant, true);
    $this->channel = Channel::create(['name' => 'tenant', 'slug' => 'tenant', 'type' => 'private', 'created_by' => $this->user->id]);
    $this->channel->members()->attach($this->user->id);
    $attachment = roundTwoAttachment($this, 'tenant.pdf');
    $url = $attachment->getUrl();
    expect(parse_url($url, PHP_URL_PATH))->toContain('/'.$tenant->id.'/team-chat/attachments/');
    expect(parse_url($url, PHP_URL_QUERY))->toBeNull();
    Filament::setTenant(null, true);
    $this->actingAs(RoundTwoTenantUser::find($this->user->id))->get($url)->assertOk();
    Filament::setTenant(null, true);
    $this->actingAs(RoundTwoTenantUser::find($this->peer->id))->get($url)->assertNotFound();
});

it('preserves old allowed extensions and harmless legacy attachments when forced', function () {
    config(['team-chat.uploads' => ['disk' => 'public', 'max_size' => 10240]]);
    expect(UploadRules::allowedExtensions())->toContain('pdf', 'png');
    foreach (['a.png', 'b.pdf', 'README', 'archive.rar', 'data.json'] as $name) {
        roundTwoAttachment($this, $name);
    }
    $this->artisan('team-chat:secure-attachments', ['--force' => true])
        ->expectsOutput('WARNING: Attachments remain publicly reachable on the public disk. Configure a private disk.')
        ->assertSuccessful();
    expect(Attachment::count())->toBe(5);
    Storage::disk('public')->assertExists(['a.png', 'b.pdf', 'README', 'archive.rar', 'data.json']);
});

it('defaults to dry run and quarantines dangerous bytes only when forced', function (string $disk) {
    config(['team-chat.uploads.disk' => $disk]);
    foreach (['safe.pdf', 'bad.html', 'bad.SVG'] as $name) {
        roundTwoAttachment($this, $name);
    }
    $this->artisan('team-chat:secure-attachments')->assertSuccessful();
    expect(Attachment::count())->toBe(3);
    Storage::disk('public')->assertExists(['safe.pdf', 'bad.html', 'bad.SVG']);
    Storage::disk('local')->assertMissing(['safe.pdf', 'team-chat-quarantine/bad.html']);
    $this->artisan('team-chat:secure-attachments', ['--force' => true])->assertSuccessful();
    expect(Attachment::count())->toBe(1);
    Storage::disk('local')->assertExists(['team-chat-quarantine/bad.html', 'team-chat-quarantine/bad.SVG']);
    expect(Storage::disk('local')->get('team-chat-quarantine/bad.html'))->toBe('original bytes');
    Storage::disk('public')->assertMissing(['bad.html', 'bad.SVG']);
    Storage::disk($disk)->assertExists('safe.pdf');
})->with(['local', 'public']);

it('discovers Filament tenant members when tenancy model is null', function () {
    $tenant = roundTwoTenant();
    $tenant->members()->attach([$this->user->id, $this->peer->id]);
    User::factory()->create();
    config(['team-chat.tenancy.enabled' => true, 'team-chat.tenancy.model' => null]);
    Filament::setTenant($tenant, true);
    expect(FilamentTeamChatPlugin::get()->getAvailableUsersQuery($this->user)->pluck('id')->all())->toBe([$this->peer->id]);
});

it('fails closed and logs once for missing tenant configuration', function () {
    config(['team-chat.tenancy.enabled' => true, 'team-chat.tenancy.model' => null]);
    Log::shouldReceive('warning')->once()->withArgs(fn ($message, $context) => str_contains($message, 'tenancy.model'));
    expect(FilamentTeamChatPlugin::get()->getAvailableUsersQuery($this->user)->count())->toBe(0);
    expect(FilamentTeamChatPlugin::get()->getAvailableUsersQuery($this->user)->count())->toBe(0);
});

it('bounds SQL work and recipients for sixty explicit mentions', function () {
    $users = User::factory()->count(60)->sequence(fn ($sequence) => ['name' => 'U'.$sequence->index])->create();
    $this->channel->members()->attach($users->modelKeys());
    DB::enableQueryLog();
    DB::flushQueryLog();
    $message = app(SendMessage::class)->execute($this->channel, $this->user->id, $users->map(fn ($user) => '@'.$user->name)->implode(' '));
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($queries)->toBeLessThan(30);
    expect($message->mentions()->count())->toBe(20);
});

it('fetches channel recipients in bounded queries and sends one collection after commit', function () {
    $users = User::factory()->count(100)->create();
    $this->channel->members()->attach($users->modelKeys());
    Notification::fake();
    DB::beginTransaction();
    DB::enableQueryLog();
    DB::flushQueryLog();
    app(SendMessage::class)->execute($this->channel, $this->user->id, '@channel @here');
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();
    Notification::assertNothingSent();
    DB::commit();
    expect($queries)->toBeLessThan(20);
    Notification::assertSentToTimes($this->peer, NewMentionNotification::class, 1);
    foreach ($users as $user) {
        Notification::assertSentToTimes($user, NewMentionNotification::class, 1);
    }
    Notification::assertNotSentTo($this->user, NewMentionNotification::class);
});

it('does not notify mentions in archived channels or for an unwritable sender', function () {
    Notification::fake();
    $this->channel->update(['archived_at' => now()]);
    app(SendMessage::class)->execute($this->channel, $this->user->id, '@channel @Bob');
    $this->channel->update(['archived_at' => null]);
    $this->channel->members()->detach($this->user->id);
    app(SendMessage::class)->execute($this->channel, $this->user->id, '@channel @Bob');
    Notification::assertNothingSent();
});

it('recognizes and highlights Japanese mentions and composer suggestions', function () {
    $user = User::factory()->create(['name' => '山田']);
    $this->channel->members()->attach($user->id);
    $message = app(SendMessage::class)->execute($this->channel, $this->user->id, '@山田');
    expect($message->mentions()->first()->user_id)->toBe($user->id);
    expect($message->renderBodyHtml())->toContain('tc-mention--user', '@山田</span>');
    livewire(MessageComposer::class)->set('body', '@山田')->assertSet('mentionQuery', '山田')->assertSet('showMentionSuggestions', true);
});

it('can page all 520 messages and jump to latest without marking newer history read', function () {
    $html = app(MessageRenderer::class)->toHtml('history');
    $rows = collect(range(1, 520))->map(fn ($i) => [
        'messageable_type' => $this->channel->getMorphClass(), 'messageable_id' => $this->channel->id,
        'user_id' => $this->user->id, 'body' => 'history '.$i, 'body_html' => $html,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    Message::insert($rows->all());
    $component = livewire(MessageFeed::class, ['initialType' => 'channel', 'initialId' => $this->channel->id]);
    $seen = $component->instance()->messages->modelKeys();
    for ($page = 0; $page < 10; $page++) {
        $component->call('loadOlder');
        expect($component->instance()->messages->count())->toBeLessThanOrEqual(50);
        $seen = array_merge($seen, $component->instance()->messages->modelKeys());
    }
    expect(array_unique($seen))->toHaveCount(520);
    expect($component->instance()->messages->first()->id)->toBe(Message::min('id'));
    $receipt = ReadReceipt::first()->last_read_message_id;
    app(SendMessage::class)->execute($this->channel, $this->user->id, 'new latest');
    $component->call('refreshMessages');
    expect(ReadReceipt::first()->last_read_message_id)->toBe($receipt);
    $component->call('jumpToLatest')->assertSet('beforeId', null)->assertSee('new latest');
});

it('retains UTF8 filenames in filename star', function () {
    $attachment = roundTwoAttachment($this, '報告書_2026.pdf');
    $response = $this->get($attachment->getUrl())->assertOk();
    expect($response->headers->get('Content-Disposition'))->toContain("filename*=utf-8''".rawurlencode('報告書_2026.pdf'));
});

it('persists a signed legacy render and reuses it on the second render', function () {
    $message = app(SendMessage::class)->execute($this->channel, $this->user->id, '**legacy**');
    $message->updateQuietly(['body_html' => '<script>unsafe</script>']);
    $html = $message->fresh()->renderBodyHtml();
    expect($html)->not->toContain('<script>');
    expect($message->fresh()->body_html)->toBe($html);
    $this->mock(MessageRenderer::class)->shouldReceive('verified')->once()->with($html)->andReturn($html);
    expect($message->fresh()->renderBodyHtml())->toBe($html);
});

it('removes unapproved link schemes and preserves approved and relative links', function (string $url, bool $allowed) {
    $html = app(MessageRenderer::class)->render('[label]('.$url.')');
    expect($html)->toContain('label');
    if ($allowed) {
        expect($html)->toContain('<a ');
    } else {
        expect($html)->not->toContain('<a ');
    }
})->with([
    ['ms-msdt:/id', false], ['intent://example', false], ['file:/tmp/a', false], ['ftp://example.com', false],
    ['javascript:alert(1)', false], ['HTTPS://example.com', true], ['http://example.com', true], ['mailto:a@example.com', true], ['/relative', true],
]);

it('updates only matching package notification previews and deletes only those notifications', function () {
    $message = app(SendMessage::class)->execute($this->channel, $this->user->id, '@Bob old');
    $other = app(SendMessage::class)->execute($this->channel, $this->user->id, '@Bob other');
    DB::table('notifications')->insert([
        'id' => (string) Str::uuid(), 'type' => 'OtherPackage', 'notifiable_type' => User::class,
        'notifiable_id' => $this->peer->id, 'data' => json_encode(['message_id' => $message->id, 'body_preview' => 'untouched']),
    ]);
    livewire(MessageFeed::class)->call('startEditing', $message->id)->set('editBody', 'updated preview')->call('saveEdit');
    $data = DB::table('notifications')->where('type', NewMentionNotification::class)->get()->map(fn ($row) => json_decode($row->data, true));
    expect($data->firstWhere('message_id', $message->id)['body_preview'])->toBe('updated preview');
    expect($data->firstWhere('message_id', $other->id)['body_preview'])->toBe('@Bob other');
    DB::enableQueryLog();
    livewire(MessageFeed::class)->call('deleteMessage', $message->id);
    $lookup = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'select') && str_contains($query['query'], '"notifications"'));
    expect($lookup)->not->toBeEmpty();
    expect($lookup->every(fn ($query) => str_contains($query['query'], 'like')))->toBeTrue();
    DB::disableQueryLog();
    expect(DB::table('notifications')->count())->toBe(2);
});

it('rate limits search and message deletion', function () {
    config(['team-chat.rate_limits.search' => 1, 'team-chat.rate_limits.messages' => 1]);
    $message = app(SendMessage::class)->execute($this->channel, $this->user->id, 'find me');
    RateLimiter::clear('team-chat:search:'.$this->user->id);
    $component = livewire(SearchModal::class)->call('open')->set('query', 'find');
    $component->call('$refresh')->assertHasErrors('query');
    expect($component->instance()->results)->toBeEmpty();
    RateLimiter::clear('team-chat:messages:'.$this->user->id);
    $other = app(SendMessage::class)->execute($this->channel, $this->user->id, 'keep');
    livewire(MessageFeed::class)->call('deleteMessage', $message->id)->call('deleteMessage', $other->id)->assertHasErrors('editBody');
    expect($message->fresh()->trashed())->toBeTrue();
    expect($other->fresh()->trashed())->toBeFalse();
});

it('bounds replies at latest 200 while retaining the parent', function () {
    $parent = app(SendMessage::class)->execute($this->channel, $this->user->id, 'parent');
    $html = app(MessageRenderer::class)->toHtml('reply');
    Message::insert(collect(range(1, 205))->map(fn ($i) => [
        'messageable_type' => $this->channel->getMorphClass(), 'messageable_id' => $this->channel->id,
        'user_id' => $this->user->id, 'parent_id' => $parent->id, 'body' => 'reply '.$i, 'body_html' => $html,
        'created_at' => now(), 'updated_at' => now(),
    ])->all());
    $component = livewire(ThreadPanel::class, ['parentMessageId' => $parent->id])->assertSee('parent');
    expect($component->instance()->replies)->toHaveCount(200);
    expect($component->instance()->replies->first()->body)->toBe('reply 6');
});

it('uses the same forbidden response for missing and inaccessible channel selections', function () {
    $this->channel->members()->detach($this->user->id);
    livewire(Sidebar::class)->call('selectChannel', $this->channel->id)->assertForbidden();
    livewire(Sidebar::class)->call('selectChannel', 999999)->assertForbidden();
});

it('requires channels feature for owner header mutations', function (string $action) {
    $component = livewire(ChannelHeader::class, ['initialType' => 'channel', 'initialId' => $this->channel->id]);
    config(['team-chat.features.channels' => false]);
    $component->call($action)->assertForbidden();
})->with(['startEditing', 'saveChannel', 'archiveChannel']);

it('shows translated read only composer and forbids sending in archived channels', function (string $locale) {
    app()->setLocale($locale);
    $this->channel->update(['archived_at' => now()]);
    livewire(MessageComposer::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])
        ->assertSee(__('team-chat::messages.channel_read_only'))->assertDontSeeHtml('wire:submit="sendMessage"')
        ->set('body', 'blocked')->call('sendMessage')->assertForbidden();
})->with(['en', 'ja', 'fa']);

it('keeps the message and its stored files when sending a notification fails after commit', function () {
    $conversation = $this->user->findOrCreateDirectMessage($this->peer->id);
    Notification::shouldReceive('send')->andThrow(new RuntimeException('mail down'));
    $message = app(SendMessage::class)->execute(
        $conversation,
        $this->user->id,
        'with file',
        files: [UploadedFile::fake()->create('report.pdf', 10, 'application/pdf')],
    );

    $attachment = $message->attachments()->first();

    expect(Message::find($message->id))->not->toBeNull()
        ->and($attachment)->not->toBeNull();
    Storage::disk(config('team-chat.uploads.disk', 'local'))->assertExists($attachment->file_path);
});

it('reads attachment metadata before the upload is moved into storage', function () {
    $moved = false;
    $file = Mockery::mock(UploadedFile::class);
    $file->shouldReceive('getClientOriginalName')->andReturnUsing(function () use (&$moved): string|int {
        if ($moved) {
            throw new RuntimeException('moved');
        }

        return '報告書_2026.pdf';
    });
    $file->shouldReceive('getMimeType')->andReturnUsing(function () use (&$moved): string|int {
        if ($moved) {
            throw new RuntimeException('moved');
        }

        return 'application/pdf';
    });
    $file->shouldReceive('getSize')->andReturnUsing(function () use (&$moved): string|int {
        if ($moved) {
            throw new RuntimeException('moved');
        }

        return 12;
    });
    $file->shouldReceive('store')->once()->andReturnUsing(function () use (&$moved): string {
        $moved = true;
        Storage::disk('local')->put('team-chat-attachments/moved.pdf', 'pdf');

        return 'team-chat-attachments/moved.pdf';
    });

    $message = app(SendMessage::class)->execute($this->channel, $this->user->id, 'report', files: [$file]);
    $attachment = $message->attachments()->first();

    expect($attachment->file_name)->toBe('報告書_2026.pdf')
        ->and($attachment->mime_type)->toBe('application/pdf')
        ->and($attachment->file_size)->toBe(12);
});
