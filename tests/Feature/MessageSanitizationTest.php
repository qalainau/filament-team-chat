<?php

use Filament\TeamChat\Actions\SendMessage;
use Filament\TeamChat\Livewire\MessageFeed;
use Filament\TeamChat\Livewire\ThreadPanel;
use Filament\TeamChat\Models\Channel;
use Filament\TeamChat\Models\Message;
use Filament\TeamChat\Tests\Fixtures\User;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->user = User::factory()->create(['name' => 'Alice']);
    $this->bob = User::factory()->create(['name' => 'Bob']);
    $this->actingAs($this->user);

    $this->channel = Channel::create([
        'name' => 'general',
        'slug' => 'general',
        'type' => 'public',
        'created_by' => $this->user->id,
    ]);

    $this->channel->members()->attach([$this->user->id, $this->bob->id]);
});

function sendTeamChatMessage(Channel $channel, int $userId, string $body, ?int $parentId = null): Message
{
    return app(SendMessage::class)->execute(
        messageable: $channel,
        userId: $userId,
        body: $body,
        parentId: $parentId,
    );
}

it('escapes raw HTML in a sent message', function (string $body, string $forbidden) {
    $message = sendTeamChatMessage($this->channel, $this->user->id, $body);

    expect($message->fresh()->body_html)->not->toContain($forbidden)
        ->and($message->fresh()->renderBodyHtml())->not->toContain($forbidden);
})->with([
    'script tag' => ['<script>alert(1)</script>', '<script'],
    'img onerror' => ['<img src=x onerror="alert(1)">', '<img'],
    'iframe' => ['<iframe src="https://evil.example"></iframe>', '<iframe'],
]);

it('keeps escaped HTML visible as text', function () {
    $message = sendTeamChatMessage($this->channel, $this->user->id, 'Use <b>bold</b> here');

    expect($message->fresh()->body_html)->toContain('&lt;b&gt;bold&lt;/b&gt;');
});

it('removes unsafe link schemes', function (string $body) {
    $message = sendTeamChatMessage($this->channel, $this->user->id, $body);

    expect(strtolower($message->fresh()->renderBodyHtml()))->not->toContain('javascript:')
        ->and(strtolower($message->fresh()->renderBodyHtml()))->not->toContain('vbscript:');
})->with([
    'javascript' => ['[click](javascript:alert(document.domain))'],
    'vbscript' => ['[click](vbscript:msgbox(1))'],
]);

it('keeps safe Markdown formatting and links', function () {
    $message = sendTeamChatMessage($this->channel, $this->user->id, '**bold** and [docs](https://example.com)');

    expect($message->fresh()->body_html)->toContain('<strong>bold</strong>')
        ->and($message->fresh()->body_html)->toContain('<a href="https://example.com">docs</a>');
});

it('escapes raw HTML when a message is edited', function () {
    $message = sendTeamChatMessage($this->channel, $this->user->id, 'Original');

    livewire(MessageFeed::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])
        ->call('startEditing', $message->id)
        ->set('editBody', '<img src=x onerror="alert(1)"> [x](javascript:alert(1))')
        ->call('saveEdit');

    $html = $message->fresh()->body_html;

    expect($html)->not->toContain('<img')
        ->and($html)->not->toContain('javascript:');
});

it('does not output unsafe HTML stored by earlier versions in the message feed', function () {
    Message::factory()->create([
        'messageable_type' => Channel::class,
        'messageable_id' => $this->channel->id,
        'user_id' => $this->bob->id,
        'body' => '<img src=x onerror="stolen()">',
        'body_html' => '<img src=x onerror="stolen()">',
    ]);

    livewire(MessageFeed::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])
        ->assertDontSeeHtml('<img src=x onerror="stolen()">')
        ->assertSeeHtml('&lt;img src=x onerror="stolen()"&gt;');
});

it('does not output unsafe HTML stored by earlier versions in a thread', function () {
    $parent = Message::factory()->create([
        'messageable_type' => Channel::class,
        'messageable_id' => $this->channel->id,
        'user_id' => $this->bob->id,
        'body' => '<script>parentPayload()</script>',
        'body_html' => '<script>parentPayload()</script>',
    ]);

    Message::factory()->create([
        'messageable_type' => Channel::class,
        'messageable_id' => $this->channel->id,
        'user_id' => $this->bob->id,
        'parent_id' => $parent->id,
        'body' => '<script>replyPayload()</script>',
        'body_html' => '<script>replyPayload()</script>',
    ]);

    livewire(ThreadPanel::class, ['parentMessageId' => $parent->id])
        ->assertDontSeeHtml('<script>parentPayload()</script>')
        ->assertDontSeeHtml('<script>replyPayload()</script>')
        ->assertSeeHtml('&lt;script&gt;replyPayload()&lt;/script&gt;');
});

it('renders mentions when displaying a message', function () {
    sendTeamChatMessage($this->channel, $this->user->id, 'Hey @Bob and @channel');

    livewire(MessageFeed::class, ['initialType' => 'channel', 'initialId' => $this->channel->id])
        ->assertSeeHtml('<span class="tc-mention tc-mention--user" data-user-id="'.$this->bob->id.'">@Bob</span>')
        ->assertSeeHtml('<span class="tc-mention tc-mention--channel">@channel</span>');
});

it('does not insert mention markup into link attributes', function () {
    $message = sendTeamChatMessage($this->channel, $this->user->id, '[profile](https://example.com/@Bob) @Bob');

    $html = $message->fresh()->renderBodyHtml();

    expect($html)->toContain('<a href="https://example.com/@Bob">profile</a>')
        ->and($html)->toContain('data-user-id="'.$this->bob->id.'">@Bob</span>')
        ->and($message->fresh()->body_html)->toBe($html);
});
