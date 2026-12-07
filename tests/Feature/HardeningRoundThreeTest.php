<?php

use Filament\TeamChat\Actions\SendMessage;
use Filament\TeamChat\Livewire\ChannelHeader;
use Filament\TeamChat\Livewire\MemberList;
use Filament\TeamChat\Livewire\MessageComposer;
use Filament\TeamChat\Livewire\MessageFeed;
use Filament\TeamChat\Livewire\Sidebar;
use Filament\TeamChat\Livewire\ThreadPanel;
use Filament\TeamChat\Models\Attachment;
use Filament\TeamChat\Models\Channel;
use Filament\TeamChat\Models\Conversation;
use Filament\TeamChat\Models\Message;
use Filament\TeamChat\Notifications\NewDirectMessageNotification;
use Filament\TeamChat\Notifications\NewMentionNotification;
use Filament\TeamChat\Pages\TeamChat;
use Filament\TeamChat\Support\ChatRateLimiter;
use Filament\TeamChat\Support\MessageNotifications;
use Filament\TeamChat\Support\MessageRenderer;
use Filament\TeamChat\Tests\Fixtures\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

use function Pest\Livewire\livewire;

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
});

function roundThreeAttachment($test, string $name = 'report.pdf', string $path = 'report.pdf', string $mime = 'application/pdf'): Attachment
{
    $message = app(SendMessage::class)->execute($test->channel, $test->user->id, 'attachment');
    Storage::disk('public')->put($path, 'original bytes');

    return $message->attachments()->create(['file_name' => $name, 'file_path' => $path, 'mime_type' => $mime, 'file_size' => 14]);
}

it('removes identical public copies only when forced', function (array $options, bool $removed) {
    $attachment = roundThreeAttachment($this);
    Storage::disk('local')->put($attachment->file_path, 'original bytes');
    $this->artisan('team-chat:secure-attachments', $options)->assertSuccessful();
    expect(Storage::disk('public')->exists($attachment->file_path))->toBe(! $removed);
    expect(Storage::disk('local')->get($attachment->file_path))->toBe('original bytes');
    expect($attachment->fresh())->not->toBeNull();
})->with([[[], false], [['--force' => true], true], [['--force' => true, '--dry-run' => true], false]]);

it('reports conflicting copies and keeps both even when the attachment is dangerous', function (string $path, bool $force) {
    $attachment = roundThreeAttachment($this, path: $path);
    Storage::disk('local')->put($path, 'different bytes');
    $this->artisan('team-chat:secure-attachments', $force ? ['--force' => true] : [])
        ->expectsOutput('Conflicting copies for attachment '.$attachment->id.': '.$path.' (the public copy is still public; compare the two files and remove the wrong one)')
        ->assertExitCode(1);
    expect(Storage::disk('public')->get($path))->toBe('original bytes');
    expect(Storage::disk('local')->get($path))->toBe('different bytes');
    expect($attachment->fresh())->not->toBeNull();
})->with(['report.pdf', 'x.html'])->with([false, true]);

it('quarantines attachments based on either extension or MIME type', function (string $name, string $path, string $mime) {
    $attachment = roundThreeAttachment($this, $name, $path, $mime);
    $this->artisan('team-chat:secure-attachments', ['--force' => true])->assertSuccessful();
    Storage::disk('public')->assertMissing($path);
    expect(Storage::disk('local')->get('team-chat-quarantine/'.$path))->toBe('original bytes');
    expect($attachment->fresh())->toBeNull();
})->with([
    ['report.pdf', 'x.html', 'application/pdf'],
    ['x.svg', 'report.pdf', 'application/pdf'],
    ['report.pdf', 'report.pdf', 'text/html'],
    ['report.pdf', 'report.pdf', 'application/xhtml+xml'],
    ['report.pdf', 'report.pdf', 'image/svg+xml'],
    ['report.pdf', 'report.pdf', 'text/xml'],
    ['report.pdf', 'report.pdf', 'application/xml'],
    ['report.pdf', 'report.pdf', 'application/x-javascript'],
    ['report.pdf', 'report.pdf', 'application/x-shockwave-flash'],
]);

it('does not overwrite a concurrent edit while rendering a stale legacy message', function () {
    $message = app(SendMessage::class)->execute($this->channel, $this->user->id, 'legacy');
    $message->updateQuietly(['body_html' => '<p>unsigned</p>']);
    $stale = $message->fresh();
    $editedHtml = app(MessageRenderer::class)->render('edited');
    $message->fresh()->update(['body' => 'edited', 'body_html' => $editedHtml]);
    expect($stale->renderBodyHtml())->toContain('legacy');
    expect($message->fresh()->body)->toBe('edited')->and($message->fresh()->body_html)->toBe($editedHtml);
});

it('persists a legacy render without changing timestamps or firing update events', function () {
    $message = app(SendMessage::class)->execute($this->channel, $this->user->id, 'legacy');
    $message->forceFill(['body_html' => '<p>unsigned</p>', 'updated_at' => now()->subDay()])->saveQuietly();
    $timestamp = $message->fresh()->updated_at;
    $updates = 0;
    Message::updated(function () use (&$updates) {
        $updates++;
    });
    try {
        $html = $message->fresh()->renderBodyHtml();
        expect($message->fresh()->body_html)->toBe($html);
        expect($message->fresh()->updated_at->equalTo($timestamp))->toBeTrue();
        expect($updates)->toBe(0);
    } finally {
        Message::flushEventListeners();
    }
});

it('treats a reply as an invalid thread parent at all opening entry points', function () {
    $parent = app(SendMessage::class)->execute($this->channel, $this->user->id, 'parent');
    $reply = app(SendMessage::class)->execute($this->channel, $this->peer->id, 'reply', $parent->id);
    livewire(ThreadPanel::class, ['parentMessageId' => $reply->id])->assertSet('parentMessageId', null);
    livewire(ThreadPanel::class)->call('loadThread', $reply->id)->assertSet('parentMessageId', null);
    livewire(MessageFeed::class)->call('openThread', $reply->id)->assertNotDispatched('open-thread');
    livewire(TeamChat::class)->call('openThread', $reply->id)->assertSet('threadParentId', null)->assertSet('showThreadPanel', false);
});

it('rechecks that a thread parent is top level when sending and reading replies', function () {
    $parent = app(SendMessage::class)->execute($this->channel, $this->user->id, 'parent');
    $other = app(SendMessage::class)->execute($this->channel, $this->user->id, 'other');
    $component = livewire(ThreadPanel::class, ['parentMessageId' => $parent->id]);
    $parent->update(['parent_id' => $other->id]);
    expect($component->instance()->replies)->toBeEmpty();
    $component->set('replyBody', 'nested')->call('sendReply')->assertForbidden();
    expect(Message::where('body', 'nested')->exists())->toBeFalse();
});

it('rejects missing nested and mismatched messageable parents in SendMessage', function (string $kind) {
    $parent = app(SendMessage::class)->execute($this->channel, $this->user->id, 'parent');
    $target = $this->channel;
    $parentId = $parent->id;
    if ($kind === 'missing') {
        $parentId = 999999;
    } elseif ($kind === 'nested') {
        $parentId = app(SendMessage::class)->execute($this->channel, $this->user->id, 'reply', $parent->id)->id;
    } elseif ($kind === 'channel') {
        $target = Channel::create(['name' => 'other', 'slug' => 'other', 'type' => 'public', 'created_by' => $this->user->id]);
    } else {
        $target = $this->user->findOrCreateDirectMessage($this->peer->id);
        expect($target->id)->toBe($parent->messageable_id);
    }
    expect(fn () => app(SendMessage::class)->execute($target, $this->user->id, 'blocked', $parentId))->toThrow(AuthorizationException::class);
    expect(Message::where('body', 'blocked')->exists())->toBeFalse();
})->with(['missing', 'nested', 'channel', 'type']);

it('rejects exactly the max plus one rate limit attempt and counts rejected attempts', function () {
    config(['team-chat.rate_limits.messages' => 2]);
    $key = 'team-chat:messages:'.$this->user->id;
    RateLimiter::clear($key);
    $component = new MessageComposer;
    expect(ChatRateLimiter::attempt($component, 'messages', 'body'))->toBeTrue();
    expect(ChatRateLimiter::attempt($component, 'messages', 'body'))->toBeTrue();
    expect(ChatRateLimiter::attempt($component, 'messages', 'body'))->toBeFalse();
    expect(RateLimiter::attempts($key))->toBe(3);
    expect($component->getErrorBag()->has('body'))->toBeTrue();
});

it('limits unjoined public channels in name order and counts unread only for displayed channels', function () {
    $channels = collect(range(204, 0))->map(fn ($i) => Channel::create([
        'name' => sprintf('channel-%03d', $i), 'slug' => 'channel-'.$i, 'type' => 'public', 'created_by' => $this->user->id,
    ]));
    $shown = $channels->firstWhere('name', 'channel-000');
    $hidden = $channels->firstWhere('name', 'channel-204');
    app(SendMessage::class)->execute($shown, $this->peer->id, 'shown');
    app(SendMessage::class)->execute($hidden, $this->peer->id, 'hidden');
    $component = livewire(Sidebar::class);
    expect($component->instance()->channels)->toHaveCount(201);
    expect($component->instance()->browsableChannels)->toHaveCount(200);
    expect($component->instance()->browsableChannels->first()->name)->toBe('channel-000');
    expect($component->instance()->browsableChannels->last()->name)->toBe('channel-199');
    expect($component->instance()->unreadCounts[(new Channel)->getMorphClass()])->toHaveKey($shown->id)->not->toHaveKey($hidden->id);
});

it('counts channel members without selecting every member for the header', function () {
    DB::enableQueryLog();
    DB::flushQueryLog();
    livewire(ChannelHeader::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])
        ->assertSet('memberCount', 2)->assertSet('isOwner', true);
    $queries = collect(DB::getQueryLog())->pluck('query');
    expect($queries->contains(fn ($sql) => str_contains($sql, '"users".*')))->toBeFalse();
    expect($queries->contains(fn ($sql) => str_contains($sql, 'members_count')))->toBeTrue();
});

it('limits member lists to 200 sorted users and exposes the total in all locales', function (string $type, string $locale) {
    app()->setLocale($locale);
    $users = User::factory()->count(203)->sequence(fn ($sequence) => ['name' => sprintf('U%03d', 202 - $sequence->index)])->create();
    if ($type === 'channel') {
        $target = $this->channel;
        $target->members()->attach($users->modelKeys());
    } else {
        $target = Conversation::create(['is_group' => true]);
        $target->participants()->attach([$this->user->id, $this->peer->id, ...$users->modelKeys()]);
    }
    $component = livewire(MemberList::class)->call('open', $type, $target->id);
    expect($component->instance()->members)->toHaveCount(200);
    $component->assertSet('totalCount', 205)->assertSee(__('team-chat::messages.members_more', ['count' => 5]));
    expect($component->instance()->members->first()->name)->toBe('Alice');
    expect($component->instance()->members->last()->name)->toBe('U197');
})->with(['channel', 'conversation'])->with(['en', 'ja', 'fa']);

it('sends broadcast mentions in batches of at most 500 after commit', function () {
    $users = User::factory()->count(501)->create();
    $this->channel->members()->attach($users->modelKeys());
    $sizes = [];
    Notification::shouldReceive('send')->twice()->andReturnUsing(function ($recipients) use (&$sizes): void {
        $sizes[] = $recipients->count();
        expect($recipients->contains('id', $this->user->id))->toBeFalse();
    });
    DB::beginTransaction();
    app(SendMessage::class)->execute($this->channel, $this->user->id, '@channel @here');
    expect($sizes)->toBe([]);
    DB::commit();
    expect($sizes)->toBe([500, 2]);
});

it('rejects more than ten composer attachments', function () {
    $files = collect(range(1, 11))->map(fn ($i) => UploadedFile::fake()->create('report'.$i.'.pdf', 1, 'application/pdf'))->all();
    livewire(MessageComposer::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])
        ->set('body', 'files')->set('files', $files)->call('sendMessage')->assertHasErrors(['files' => 'max']);
    expect(Message::count())->toBe(0);
});

it('narrows notification lookups by package and notifiable type while checking exact message ids', function () {
    $message = app(SendMessage::class)->execute($this->channel, $this->user->id, 'message');
    foreach ([
        [NewMentionNotification::class, User::class, $message->id],
        [NewDirectMessageNotification::class, User::class, $message->id],
        ['OtherPackage', User::class, $message->id],
        [NewMentionNotification::class, 'OtherModel', $message->id],
        [NewMentionNotification::class, User::class, $message->id * 10],
    ] as [$type, $notifiableType, $id]) {
        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(), 'type' => $type, 'notifiable_type' => $notifiableType,
            'notifiable_id' => $this->peer->id, 'data' => json_encode(['message_id' => $id]),
        ]);
    }
    DB::enableQueryLog();
    DB::flushQueryLog();
    expect(MessageNotifications::forMessage($message->id))->toHaveCount(2);
    $lookup = collect(DB::getQueryLog())->first();
    expect($lookup['query'])->toContain('"type" in', '"notifiable_type" =', 'like');
});

it('does not parse or highlight mentions embedded in email addresses or package paths', function (string $prefix) {
    Notification::fake();
    $message = app(SendMessage::class)->execute($this->channel, $this->user->id, $prefix.'@Bob '.$prefix.'@channel');
    expect($message->mentions()->count())->toBe(0);
    expect($message->body_html)->not->toContain('tc-mention');
    Notification::assertNothingSent();
})->with(['foo', '123', '_', '.', '-', '/', 'npm/', '@']);

it('parses and highlights valid mentions following whitespace or punctuation', function () {
    $message = app(SendMessage::class)->execute($this->channel, $this->user->id, 'Hi (@Bob), @here');
    expect($message->mentions()->count())->toBe(2);
    expect($message->body_html)->toContain('tc-mention--user', 'tc-mention--here');
});

it('adds only new mentions on edit removes stale rows and highlights the current mentions', function () {
    Notification::fake();
    $carol = User::factory()->create(['name' => 'Carol']);
    $this->channel->members()->attach($carol->id);
    $message = app(SendMessage::class)->execute($this->channel, $this->user->id, '@Bob old');
    $component = livewire(MessageFeed::class);
    $component->call('startEditing', $message->id)->set('editBody', '@Bob @Carol edited')->call('saveEdit');
    Notification::assertSentToTimes($this->peer, NewMentionNotification::class, 1);
    Notification::assertSentToTimes($carol, NewMentionNotification::class, 1);
    expect($message->mentions()->count())->toBe(2);
    expect($message->fresh()->body_html)->toContain('@Bob</span>', '@Carol</span>');
    $component->call('startEditing', $message->id)->set('editBody', '@Carol only')->call('saveEdit');
    expect($message->mentions()->pluck('user_id')->all())->toBe([$carol->id]);
    expect($message->fresh()->body_html)->toContain('@Carol</span>')->not->toContain('@Bob');
    Notification::assertSentToTimes($carol, NewMentionNotification::class, 1);
    $component->call('startEditing', $message->id)->set('editBody', 'none')->call('saveEdit');
    expect($message->mentions()->count())->toBe(0);
    expect($message->fresh()->body_html)->not->toContain('tc-mention');
});

it('does not repeat existing broadcast notifications on edit and removes deleted broadcast rows', function () {
    Notification::fake();
    $message = app(SendMessage::class)->execute($this->channel, $this->user->id, '@channel original');
    $component = livewire(MessageFeed::class);
    $component->call('startEditing', $message->id)->set('editBody', '@channel edited')->call('saveEdit');
    Notification::assertSentToTimes($this->peer, NewMentionNotification::class, 1);
    expect($message->mentions()->count())->toBe(1);
    $component->call('startEditing', $message->id)->set('editBody', 'no broadcast')->call('saveEdit');
    expect($message->mentions()->count())->toBe(0);
});

it('mentions users right after Japanese text', function () {
    $tanaka = User::factory()->create(['name' => '田中']);
    $this->channel->members()->attach($tanaka->id);
    $message = app(SendMessage::class)->execute($this->channel, $this->user->id, 'お願い@Bob 確認@田中');

    expect($message->mentions()->where('type', 'user')->pluck('user_id')->sort()->values()->all())->toBe([$this->peer->id, $tanaka->id])
        ->and($message->body_html)->toContain('@Bob</span>', '@田中</span>');
});

it('never notifies the same user twice for one message when mentions are toggled by editing', function () {
    $message = app(SendMessage::class)->execute($this->channel, $this->user->id, '@channel @Bob first');
    $notificationsForBob = fn (): int => DB::table('notifications')->where('notifiable_id', $this->peer->id)->count();
    expect($notificationsForBob())->toBe(2);

    $component = livewire(MessageFeed::class, ['initialType' => 'channel', 'initialId' => $this->channel->id]);
    foreach (range(1, 3) as $round) {
        $component->call('startEditing', $message->id)->set('editBody', 'nothing')->call('saveEdit');
        $component->call('startEditing', $message->id)->set('editBody', '@channel @here @Bob back')->call('saveEdit');
    }

    expect($notificationsForBob())->toBe(2)
        ->and($message->mentions()->pluck('type')->sort()->values()->all())->toBe(['channel', 'here', 'user']);
});

it('does not send broadcast notifications when @channel is added by an edit', function () {
    $message = app(SendMessage::class)->execute($this->channel, $this->user->id, 'plain');
    livewire(MessageFeed::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])
        ->call('startEditing', $message->id)->set('editBody', '@channel now')->call('saveEdit');

    expect(DB::table('notifications')->count())->toBe(0)
        ->and($message->mentions()->where('type', 'channel')->count())->toBe(1);
});

it('updates and deletes every notification of a message in batches', function () {
    $carol = User::factory()->create(['name' => 'Carol']);
    $this->channel->members()->attach($carol->id);
    $message = app(SendMessage::class)->execute($this->channel, $this->user->id, '@channel hello');
    $other = app(SendMessage::class)->execute($this->channel, $this->user->id, '@channel other');

    MessageNotifications::updatePreview($message->id, 'edited text');
    $previews = DB::table('notifications')->pluck('data')->map(fn ($data) => json_decode($data, true))
        ->mapWithKeys(fn ($data, $index) => [$index => [$data['message_id'], $data['body_preview']]]);
    expect($previews->where(0, $message->id)->pluck(1)->unique()->all())->toBe(['edited text'])
        ->and($previews->where(0, $other->id)->pluck(1)->unique()->all())->toBe(['@channel other']);

    MessageNotifications::deleteFor($message->id);
    expect(MessageNotifications::forMessage($message->id))->toHaveCount(0)
        ->and(MessageNotifications::forMessage($other->id))->toHaveCount(2);
});

it('finishes quarantine on a re-run after the original could not be removed', function () {
    config(['team-chat.uploads.disk' => 'local']);
    $attachment = roundThreeAttachment($this, 'x.svg', 'x.svg', 'image/svg+xml');
    Storage::disk('public')->delete('x.svg');
    Storage::disk('local')->put('x.svg', '<svg/>');
    Storage::disk('local')->put('team-chat-quarantine/x.svg', '<svg/>');

    $this->artisan('team-chat:secure-attachments', ['--force' => true])->assertSuccessful();

    expect(Storage::disk('local')->exists('x.svg'))->toBeFalse()
        ->and(Storage::disk('local')->get('team-chat-quarantine/x.svg'))->toBe('<svg/>')
        ->and($attachment->fresh())->toBeNull();
});

it('keeps both files when a different file already has the quarantine name', function () {
    config(['team-chat.uploads.disk' => 'local']);
    roundThreeAttachment($this, 'x.svg', 'x.svg', 'image/svg+xml');
    Storage::disk('public')->delete('x.svg');
    Storage::disk('local')->put('x.svg', '<svg>new</svg>');
    Storage::disk('local')->put('team-chat-quarantine/x.svg', '<svg>old</svg>');

    $this->artisan('team-chat:secure-attachments', ['--force' => true])->assertSuccessful();

    expect(Storage::disk('local')->get('team-chat-quarantine/x.svg'))->toBe('<svg>old</svg>')
        ->and(Storage::disk('local')->get('team-chat-quarantine/x.svg.1'))->toBe('<svg>new</svg>');
});

it('records quarantined attachments in a manifest', function () {
    config(['team-chat.uploads.disk' => 'local']);
    $attachment = roundThreeAttachment($this, '報告.html', 'abc.html', 'text/html');

    $this->artisan('team-chat:secure-attachments', ['--force' => true])->assertSuccessful();

    $record = json_decode(trim(Storage::disk('local')->get('team-chat-quarantine/manifest.jsonl')), true);
    expect($record)->toMatchArray([
        'attachment_id' => $attachment->id,
        'message_id' => $attachment->message_id,
        'file_name' => '報告.html',
        'file_path' => 'abc.html',
        'mime_type' => 'text/html',
    ]);
});
