<?php

use Filament\TeamChat\FilamentTeamChatPlugin;
use Filament\TeamChat\Livewire\ChannelHeader;
use Filament\TeamChat\Livewire\MemberList;
use Filament\TeamChat\Livewire\MessageComposer;
use Filament\TeamChat\Livewire\MessageFeed;
use Filament\TeamChat\Livewire\Sidebar;
use Filament\TeamChat\Livewire\ThreadPanel;
use Filament\TeamChat\Livewire\UserProfileCard;
use Filament\TeamChat\Models\Attachment;
use Filament\TeamChat\Models\Channel;
use Filament\TeamChat\Models\Conversation;
use Filament\TeamChat\Models\Message;
use Filament\TeamChat\Models\Reaction;
use Filament\TeamChat\Tests\Fixtures\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Symfony\Component\HttpKernel\Exception\HttpException;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->peer = User::factory()->create();
    $this->attacker = User::factory()->create();
    $this->channel = Channel::factory()->create(['type' => 'private', 'created_by' => $this->owner->id]);
    $this->channel->members()->attach([
        $this->owner->id => ['role' => 'owner'],
        $this->peer->id => ['role' => 'member'],
    ]);
    $this->conversation = Conversation::create();
    $this->conversation->participants()->attach([$this->owner->id, $this->peer->id]);
    $this->message = Message::factory()->create([
        'messageable_type' => Channel::class,
        'messageable_id' => $this->channel->id,
        'user_id' => $this->owner->id,
        'body' => 'Private channel secret',
    ]);
    $this->reply = Message::factory()->create([
        'messageable_type' => Channel::class,
        'messageable_id' => $this->channel->id,
        'user_id' => $this->peer->id,
        'parent_id' => $this->message->id,
        'body' => 'Private thread secret',
    ]);
    $this->dm = Message::factory()->create([
        'messageable_type' => Conversation::class,
        'messageable_id' => $this->conversation->id,
        'user_id' => $this->owner->id,
        'body' => 'Private DM secret',
    ]);
    $this->actingAs($this->attacker);
});

it('ignores inaccessible feed listeners and initial IDs', function (string $type, string $method) {
    $id = $type === 'channel' ? $this->channel->id : $this->conversation->id;
    livewire(MessageFeed::class)->call($method, $id)
        ->assertSet('messageableId', null)->assertDontSee('Private channel secret')->assertDontSee('Private DM secret');
    $feed = livewire(MessageFeed::class, ['initialType' => $type, 'initialId' => $id])
        ->assertSet('messageableId', null);
    expect($feed->instance()->messages)->toBeEmpty();
})->with([['channel', 'loadChannel'], ['conversation', 'loadConversation']]);

it('blocks private threads and replies', function () {
    $panel = livewire(ThreadPanel::class)->call('loadThread', $this->message->id)
        ->assertSet('parentMessageId', null)->assertSet('parentMessage', null)->assertDontSee('Private thread secret');
    expect($panel->instance()->replies)->toBeEmpty();
    $panel->set('replyBody', 'Intrusion')->call('sendReply')->assertForbidden();
    expect(Message::count())->toBe(3);
});

it('ignores inaccessible composer selections and initial IDs', function (string $type, string $method) {
    $id = $type === 'channel' ? $this->channel->id : $this->conversation->id;
    livewire(MessageComposer::class)->call($method, $id)->assertSet('messageableId', null)
        ->set('body', 'Intrusion')->call('sendMessage')->assertForbidden();
    livewire(MessageComposer::class, ['initialType' => $type, 'initialId' => $id])->assertSet('messageableId', null);
    expect(Message::count())->toBe(3);
})->with([['channel', 'setChannel'], ['conversation', 'setConversation']]);

it('locks composer target properties', function (string $property, mixed $value) {
    try {
        livewire(MessageComposer::class)->set($property, $value);
        $this->fail('The target property was writable.');
    } catch (CannotUpdateLockedPropertyException) {
        expect(Message::count())->toBe(3);
    }
})->with([['messageableType', Channel::class], ['messageableId', 1], ['messageableType', User::class]]);

it('rejects unsupported composer types on the server', function () {
    $composer = new MessageComposer;
    $composer->messageableType = User::class;
    $composer->messageableId = $this->owner->id;
    $composer->body = 'Intrusion';
    try {
        $composer->sendMessage();
        $this->fail('Unsupported target accepted.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(403)->and(Message::count())->toBe(3);
    }
});

it('forbids private sidebar selections without joining', function () {
    livewire(Sidebar::class)->call('selectChannel', $this->channel->id)->assertForbidden();
    livewire(Sidebar::class)->call('selectConversation', $this->conversation->id)->assertForbidden();
    expect($this->channel->hasMember($this->attacker))->toBeFalse();
});

it('locks the displayed owner permission', function () {
    livewire(ChannelHeader::class)->set('isOwner', true);
})->throws(CannotUpdateLockedPropertyException::class);

it('forbids channel management by attackers and ordinary members', function (string $actor, string $action) {
    $this->actingAs($this->{$actor});
    livewire(ChannelHeader::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])
        ->set('editName', 'Stolen')->set('editType', 'public')->call($action)->assertForbidden();
    expect($this->channel->fresh()->name)->toBe($this->channel->name)
        ->and($this->channel->fresh()->type)->toBe('private')
        ->and($this->channel->fresh()->archived_at)->toBeNull();
})->with(['attacker', 'peer'])->with(['startEditing', 'saveChannel', 'archiveChannel']);

it('hides inaccessible member lists and invalid types', function (string $type) {
    $id = $type === 'conversation' ? $this->conversation->id : $this->channel->id;
    $list = livewire(MemberList::class)->call('open', $type, $id)->assertSet('isOpen', false);
    expect($list->instance()->members)->toBeEmpty();
})->with(['channel', 'conversation', User::class]);

it('forbids reactions and ignores thread opening on inaccessible messages', function () {
    livewire(MessageFeed::class)->call('addReaction', $this->message->id, '👍')->assertForbidden();
    livewire(MessageFeed::class)->call('openThread', $this->message->id)->assertNotDispatched('open-thread');
    expect(Reaction::count())->toBe(0);
});

it('hides profiles excluded by the available users query', function () {
    FilamentTeamChatPlugin::get()->modifyAvailableUsersQueryUsing(fn (Builder $query) => $query->whereKey($this->peer->id));
    livewire(UserProfileCard::class)->call('loadProfile', $this->owner->id)
        ->assertSet('userId', null)->assertSet('email', null)->assertSet('isOpen', false);
    livewire(UserProfileCard::class)->call('loadProfile', $this->attacker->id)->assertSet('userId', $this->attacker->id);
});

it('rejects unsafe uploads and oversized files', function (string $kind) {
    Storage::fake('public');
    config()->set('team-chat.uploads.max_size', 100);
    $this->actingAs($this->peer);
    $file = match ($kind) {
        'html' => UploadedFile::fake()->createWithContent('payload.html', '<script>alert(1)</script>'),
        'svg' => UploadedFile::fake()->createWithContent('payload.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'),
        'disguised' => UploadedFile::fake()->image('payload.html'),
        default => UploadedFile::fake()->image('large.png')->size(101),
    };
    livewire(MessageComposer::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])
        ->set('files', [$file])->call('sendMessage')->assertHasErrors('files.0');
    expect(Attachment::count())->toBe(0)->and(Message::count())->toBe(3);
})->with(['html', 'svg', 'disguised', 'oversized']);

it('allows private members to read and post with a PNG attachment', function () {
    Storage::fake('public');
    $this->actingAs($this->peer);
    livewire(MessageFeed::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])->assertSee('Private channel secret');
    livewire(MessageComposer::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])
        ->set('body', 'Allowed')->set('files', [UploadedFile::fake()->image('photo.png')])
        ->call('sendMessage')->assertHasNoErrors();
    expect(Message::where('body', 'Allowed')->exists())->toBeTrue()->and(Attachment::count())->toBe(1);
    Storage::disk('public')->assertExists(Attachment::first()->file_path);
});

it('allows anyone to read a public channel', function () {
    $this->channel->update(['type' => 'public']);
    livewire(MessageFeed::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])->assertSee('Private channel secret');
});

it('allows the owner to rename and archive', function () {
    $this->actingAs($this->owner);
    livewire(ChannelHeader::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])
        ->call('startEditing')->set('editName', 'Renamed')->call('saveChannel')->assertHasNoErrors()->call('archiveChannel');
    expect($this->channel->fresh()->name)->toBe('Renamed')->and($this->channel->fresh()->isArchived())->toBeTrue();
});

it('allows a peer to read the DM and read and reply to the thread', function () {
    $this->actingAs($this->peer);
    livewire(MessageFeed::class, ['initialType' => 'conversation', 'initialId' => $this->conversation->id])->assertSee('Private DM secret');
    livewire(ThreadPanel::class, ['parentMessageId' => $this->message->id])->assertSee('Private thread secret')
        ->set('replyBody', 'Allowed reply')->call('sendReply');
    expect(Message::where('body', 'Allowed reply')->where('parent_id', $this->message->id)->exists())->toBeTrue();
});

it('rechecks access after membership is revoked', function () {
    $this->actingAs($this->peer);
    $feed = livewire(MessageFeed::class, ['initialType' => 'channel', 'initialId' => $this->channel->id]);
    $composer = livewire(MessageComposer::class, ['initialType' => 'channel', 'initialId' => $this->channel->id]);
    $thread = livewire(ThreadPanel::class, ['parentMessageId' => $this->message->id]);
    $members = livewire(MemberList::class)->call('open', 'channel', $this->channel->id);
    $this->channel->members()->detach($this->peer->id);

    expect($feed->instance()->getMessagesProperty())->toBeEmpty()
        ->and($thread->instance()->getRepliesProperty())->toBeEmpty()
        ->and($members->instance()->getMembersProperty())->toBeEmpty();
    $composer->set('body', 'Revoked')->call('sendMessage')->assertForbidden();
    $thread->set('replyBody', 'Revoked')->call('sendReply')->assertForbidden();
    expect(Message::count())->toBe(3);
});

it('validates body length and attachment count', function () {
    Storage::fake('public');
    $this->actingAs($this->peer);
    livewire(MessageComposer::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])
        ->set('body', str_repeat('x', 10001))->call('sendMessage')->assertHasErrors('body');
    $files = [];
    for ($index = 0; $index < 11; $index++) {
        $files[] = UploadedFile::fake()->image('photo'.$index.'.png');
    }
    livewire(MessageComposer::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])
        ->set('files', $files)->call('sendMessage')->assertHasErrors('files');
    expect(Message::count())->toBe(3)->and(Attachment::count())->toBe(0);
});

it('checks message morph types before resolving them', function () {
    $message = new Message(['messageable_type' => User::class, 'messageable_id' => $this->owner->id]);
    expect($message->isAccessibleBy($this->attacker))->toBeFalse();

    Relation::morphMap(['chat-channel' => Channel::class, 'chat-dm' => Conversation::class]);
    try {
        $message->messageable_type = 'chat-channel';
        $message->messageable_id = $this->channel->id;
        expect($message->isAccessibleBy($this->peer))->toBeTrue()
            ->and($message->isAccessibleBy($this->attacker))->toBeFalse();
        $message->messageable_type = 'chat-dm';
        $message->messageable_id = $this->conversation->id;
        expect($message->isAccessibleBy($this->peer))->toBeTrue()
            ->and($message->isAccessibleBy($this->attacker))->toBeFalse();
    } finally {
        Relation::morphMap([], false);
    }
});
