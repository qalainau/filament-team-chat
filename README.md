# Filament Team Chat

**A complete Slack-like team chat for Filament v5.** Drop it into any panel — channels, DMs, threads, reactions, mentions, file sharing, search, and unread tracking work out of the box. Self-hosted, no external services needed.

![Filament v5](https://img.shields.io/badge/Filament-v5.x-amber?style=flat-square)
![Laravel v13](https://img.shields.io/badge/Laravel-v13.x-red?style=flat-square)
![PHP 8.3+](https://img.shields.io/badge/PHP-8.3+-blue?style=flat-square)
![Tests](https://img.shields.io/badge/Tests-102%20passing-brightgreen?style=flat-square)
![License MIT](https://img.shields.io/badge/License-MIT-green?style=flat-square)
[![Newsletter](https://img.shields.io/badge/newsletter-subscribe-0ea5a3.svg?style=flat-square)](https://webllsystem.com/filament/?ref=filament-team-chat)

---

![Chat Overview](screenshots/01-chat-overview.png)

## Why Filament Team Chat?

- **Zero external dependencies** — No Pusher, no Redis, no WebSocket server. Works with Livewire polling out of the box.
- **Filament-native** — Lives inside your Filament panel. Uses your existing auth, your existing users, your existing database.
- **Multi-tenant ready** — Optional `team_id` scoping with automatic Filament tenant detection.
- **Self-hosted** — Your data stays on your server. No third-party chat services.

## Screenshots

<table>
  <tr>
    <td><strong>Threaded Conversations</strong><br/>Click any message to reply in a side panel — just like Slack.<br/><br/><img src="screenshots/02-thread-panel.png" alt="Thread Panel" /></td>
    <td><strong>File Attachments</strong><br/>Share images (with inline preview) and documents.<br/><br/><img src="screenshots/04-attachments.png" alt="File Attachments" /></td>
  </tr>
  <tr>
    <td colspan="2"><strong>Dark Mode</strong><br/>Full dark mode support, following your Filament panel theme.<br/><br/><img src="screenshots/03-dark-mode.png" alt="Dark Mode" /></td>
  </tr>
</table>

## Features

### Messaging
- **Channels** — Public and private channels with member management
- **Direct Messages** — 1-on-1 and group DMs
- **Threads** — Reply to any message in a side panel, with reply count on the main feed
- **Markdown** — Messages support **bold**, *italic*, `code`, lists, and links
- **Edit & Delete** — Edit or soft-delete your own messages (hover action bar)

### Collaboration
- **Reactions** — 8 built-in emoji reactions (toggle on/off)
- **@Mentions** — `@user`, `@channel`, `@here` with live autocomplete
- **File Attachments** — Upload multiple files per message, image previews, download links
- **Search** — Full-text search across all channels and DMs you belong to

### Awareness
- **Unread Badges** — Per-channel/DM unread counts with automatic read tracking
- **Instant Refresh** — Your own messages appear immediately; others update via polling
- **Online Status** — Presence indicators and custom status text
- **Notifications** — Database notifications for @mentions and DMs

### Management
- **Inline Channel Settings** — Edit name, topic, and visibility directly in the chat header (owner only)
- **Archive Channels** — Soft-archive channels to hide them from the sidebar
- **Public Auto-Join** — Public channels appear for all users; clicking auto-joins
- **Member List** — View channel/DM members with online indicators and profile cards

### Technical
- **Multi-Tenancy** — Optional `team_id` scoping with Filament tenant auto-detection
- **Restrict Who Can Chat** — Limit the users each person can find and DM
- **Feature Toggles** — Turn off channels, threads, reactions, or search (e.g. 1-on-1 helpdesk mode)
- **Responsive** — On mobile, the sidebar and the chat are shown one at a time with a back button
- **RTL & i18n** — Right-to-left layout support; English, Japanese, and Persian translations
- **UUID / ULID Keys** — Works with UUID or ULID user and tenant primary keys
- **Dark Mode** — Follows your Filament panel theme
- **310 Tests** — Comprehensive test suite with Orchestra Testbench

## Installation

```bash
composer require qalainau/filament-team-chat
```

Publish and run the migrations:

```bash
php artisan vendor:publish --tag=team-chat-migrations
php artisan migrate
```

## Getting Started

### 1. Register the Plugin

```php
use Filament\TeamChat\FilamentTeamChatPlugin;

public function panel(Panel $panel): Panel
{
    return $panel
        // ...
        ->plugin(FilamentTeamChatPlugin::make());
}
```

### 2. Add the Trait to Your User Model

```php
use Filament\TeamChat\Concerns\HasTeamChat;

class User extends Authenticatable
{
    use HasTeamChat;
}
```

### 3. Notifications Table (if needed)

Required for @mention and DM notifications:

```bash
php artisan make:notifications-table
php artisan migrate
```

### 4. Tailwind CSS Setup

The plugin uses Tailwind CSS classes that must be included in your Filament theme.

**If you don't have a custom theme yet**, create one first:

```bash
php artisan filament:theme
```

Then add the package views as a source in your theme file:

```css
/* resources/css/filament/admin/theme.css */
@source '../../../../vendor/qalainau/filament-team-chat/resources/views/**/*';
```

Build the theme:

```bash
npm run build
```

**Done!** Visit `/admin/team-chat` to start chatting.

## Configuration

Publish the config file:

```bash
php artisan vendor:publish --tag=team-chat-config
```

```php
// config/team-chat.php
return [
    'table_prefix' => 'tc_',

    'user_model' => \App\Models\User::class,

    'user_key_type' => 'int', // 'int', 'uuid', or 'ulid'

    'features' => [
        'channels' => true,
        'threads' => true,
        'reactions' => true,
        'search' => true,
    ],

    'polling' => [
        'messages' => 3,  // seconds
        'sidebar' => 5,   // seconds
    ],

    'uploads' => [
        'disk' => 'local', // private by default; files are served through an authorized route
        'directory' => 'team-chat-attachments',
        'max_size' => 10240, // KB
        'allowed_extensions' => [
            'jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'txt', 'csv', 'zip',
            'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'mp3', 'mp4', 'mov',
        ],
    ],

    'reactions' => ['emojis' => ['👍', '👎', '😄', '🎉', '❤️', '🚀', '👀', '🤔']],

    'profile' => ['show_email' => false],

    'mentions' => ['max_per_message' => 20],

    // Per user, per minute (channels and direct_messages: per hour)
    'rate_limits' => ['search' => 60, 'messages' => 30, 'reactions' => 60, 'channels' => 5, 'direct_messages' => 20],

    'feed' => ['page_size' => 50],

    'presence' => ['online_window_minutes' => 5],

    'tenancy' => [
        'enabled' => false,
        'model' => null,    // e.g. \App\Models\Team::class
        'resolver' => null, // null = Filament::getTenant()
        'users_relationship' => 'members', // tenant relationship that returns its users
        'key_type' => 'int', // 'int', 'uuid', or 'ulid'
    ],
];
```

| Key | Description |
|---|---|
| `uploads.disk` | Disk for attachments. Keep it private (`local`, or a private S3 bucket). Files are streamed through the panel route `team-chat/attachments/{attachment}` only to users who can see the message. |
| `uploads.allowed_extensions` | Allowed upload types. Never add HTML, SVG, XML or script types: they would run on your panel's origin. |
| `reactions.emojis` | The only reactions users can add. |
| `profile.show_email` | Show email addresses on profile cards. Off by default. |
| `mentions.max_per_message` | Maximum number of users one message can mention. |
| `rate_limits` | Per-user limits. A user who goes over sees a "too many requests" error. |
| `feed.page_size` | Messages loaded at once; older messages load as you scroll up. |
| `presence.online_window_minutes` | A user is shown as online only if they were active within this window. |

### Securing Existing Attachments

Before 0.6.0, attachments were stored on the `public` disk. After upgrading, move them to the private disk and quarantine files that browsers could run (HTML, SVG, XML, JavaScript, Flash):

```bash
php artisan team-chat:secure-attachments          # dry run: shows what would change
php artisan team-chat:secure-attachments --force  # moves and quarantines the files
```

Quarantined files are moved to `team-chat-quarantine/` on the private disk, and their attachment rows are removed. If your published `config/team-chat.php` still has `'disk' => 'public'`, change it to a private disk first; the command warns you if it is still public.

### Multi-Tenancy

Set `tenancy.enabled` to `true` to scope channels and conversations per team. The resolver supports:

| Mode | Config | Behavior |
|---|---|---|
| Auto (default) | `null` | Uses `Filament::getTenant()` |
| Callable | `fn () => auth()->user()->team_id` | Custom closure |
| Class | `TenantResolver::class` | Must have `resolve()` method |

When no tenant can be resolved, no channels or conversations are returned (the scope fails closed).

Users can only find, DM and @mention users of the current tenant. The plugin reads them from the tenant relationship named in `tenancy.users_relationship` (default `members`). With a custom resolver, also set `tenancy.model` so the tenant can be loaded; otherwise the user list stays empty and a warning is logged.

### Restricting Who Can Chat

By default, users can start a DM with (and @mention) every other user. Use `modifyAvailableUsersQueryUsing()` to restrict this — for example by role or team. The restriction is applied to the DM user list, @mention suggestions, profile cards, and enforced on the server when a DM is started.

```php
use Illuminate\Database\Eloquent\Builder;

FilamentTeamChatPlugin::make()
    ->modifyAvailableUsersQueryUsing(function (Builder $query, User $user): Builder {
        if ($user->is_admin) {
            return $query; // Admins can chat with everyone
        }

        // Others can chat with admins and members of their own teams
        return $query->where(fn (Builder $query) => $query
            ->where('is_admin', true)
            ->orWhereHas('teams', fn (Builder $query) => $query->whereKey($user->teams->modelKeys())));
    })
```

The query passed in already excludes the current user.

### Helpdesk Mode (1-on-1 Only)

Disable features you don't need in `config/team-chat.php`. Turning everything off leaves a simple 1-on-1 messenger:

```php
'features' => [
    'channels' => false,
    'threads' => false,
    'reactions' => false,
    'search' => false,
],
```

Combine it with `modifyAvailableUsersQueryUsing()` so that, for example, customers can only message support staff.

### UUID / ULID Primary Keys

If your user (or tenant) model uses UUID or ULID primary keys, set `user_key_type` (or `tenancy.key_type`) to `'uuid'` or `'ulid'` **before running the migrations**. The foreign key columns are then created with the matching type.

## Programmatic API

All features are available as PHP classes — useful for seeders, commands, or integrations.

These classes trust their arguments: they do not check whether the user may post in the channel, see the message, or use the emoji. The chat UI checks this before calling them. If you pass user input to them yourself, check access first, for example with `$channel->isWritableBy($user)` or `$message->isAccessibleBy($user)`.

### Channels & DMs

```php
use Filament\TeamChat\Models\Channel;

// Create a channel
$channel = Channel::create([
    'name' => 'general',
    'slug' => 'general',
    'type' => 'public', // or 'private'
    'created_by' => $user->id,
]);
$channel->members()->attach($user->id, ['role' => 'owner']);

// DMs (idempotent — returns existing conversation if found)
$dm = $user->findOrCreateDirectMessage($otherUser->id);

// Group DM
$group = $user->createGroupConversation(
    userIds: [$user2->id, $user3->id],
    name: 'Project Team',
);
```

### Messages

```php
use Filament\TeamChat\Actions\SendMessage;

$message = app(SendMessage::class)->execute(
    messageable: $channel,    // Channel or Conversation
    userId: $user->id,
    body: 'Hello @Jordan! Check this **bold** text.',
    parentId: null,           // thread replies: a top-level message in the same channel or DM
    files: [],                // array of UploadedFile
);
```

### Reactions, Read Tracking, Search

```php
use Filament\TeamChat\Actions\{ToggleReaction, MarkAsRead, SearchMessages};

// Toggle reaction (returns true=added, false=removed)
app(ToggleReaction::class)->execute($message->id, $user->id, '👍');

// Unread count
$channel->unreadCountFor($user->id); // => 3

// Mark as read
app(MarkAsRead::class)->execute($channel, $user->id);

// Search (respects channel/DM membership)
$results = app(SearchMessages::class)->execute($user->id, 'deploy', limit: 20);
```

## Architecture

### Database

All tables use a configurable `tc_` prefix:

| Table | Purpose |
|---|---|
| `tc_channels` | Public/private channels (optional `team_id`) |
| `tc_channel_user` | Channel membership pivot with roles |
| `tc_conversations` | 1-on-1 and group DMs (optional `team_id`) |
| `tc_conversation_user` | DM participant pivot |
| `tc_messages` | Polymorphic messages (Channel or Conversation) |
| `tc_reactions` | Emoji reactions per message per user |
| `tc_attachments` | File metadata (name, path, MIME, size) |
| `tc_mentions` | @user / @channel / @here per message |
| `tc_read_receipts` | Per-user last-read tracking (polymorphic) |
| `tc_user_statuses` | Online status, display name, custom status |

### Livewire Components

| Component | Role | Updates |
|---|---|---|
| `Sidebar` | Channel/DM list, unread badges, create/join | 5s poll + event |
| `MessageFeed` | Messages, reactions, edit/delete, reply | 3s poll + event |
| `MessageComposer` | Input, file upload, @mention autocomplete | on submit |
| `ChannelHeader` | Name, topic, members, settings, archive | on event |
| `ThreadPanel` | Threaded replies with own composer | 3s poll |
| `SearchModal` | Full-text search across channels/DMs | on input |
| `MemberList` | Member list with online status | on open |
| `UserProfileCard` | Profile popup with DM shortcut | on open |

## Testing

```bash
# Run in the package directory
composer test

# Or in your Laravel app
php artisan test --filter=TeamChat
```

310 tests covering channels, DMs, threads, reactions, mentions, attachments, search, read receipts, notifications, user status, channel management, access control, tenancy, and input limits.

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## More Filament Plugins

Need Filament screens that stay fast with real amounts of data? Check out **[WarpUI](https://warpui.com/)** — premium Filament v5 plugins with canvas-based rendering for large datasets.

Using this plugin in a project? **[Write a short review](https://warpui.com/reviews/new?product=filament-team-chat)** — it helps other developers decide.

## Stay Updated

Get release notes, upgrade guides for new Filament versions, and early access to new plugins — a few emails a year, no spam.

**[Subscribe to the newsletter →](https://webllsystem.com/filament/?ref=filament-team-chat)**

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
