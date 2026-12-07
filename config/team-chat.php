<?php

use App\Models\User;

return [
    /*
    |--------------------------------------------------------------------------
    | Table Prefix
    |--------------------------------------------------------------------------
    |
    | All database tables created by this plugin will use this prefix
    | to avoid collisions with the host application's tables.
    |
    */
    'table_prefix' => 'tc_',

    /*
    |--------------------------------------------------------------------------
    | User Model
    |--------------------------------------------------------------------------
    |
    | The fully qualified class name of the user model.
    |
    */
    'user_model' => User::class,

    /*
    |--------------------------------------------------------------------------
    | User Key Type
    |--------------------------------------------------------------------------
    |
    | The primary key type of the user model: 'int', 'uuid', or 'ulid'.
    | Used by the migrations to create matching foreign key columns, so set
    | it before running them.
    |
    */
    'user_key_type' => 'int',

    /*
    |--------------------------------------------------------------------------
    | Features
    |--------------------------------------------------------------------------
    |
    | Toggle individual features. Disabling channels, threads, reactions
    | and search turns the chat into a simple 1-on-1 messenger, e.g. for
    | a helpdesk setup.
    |
    */
    'features' => [
        'channels' => true,
        'threads' => true,
        'reactions' => true,
        'search' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Polling Intervals (in seconds)
    |--------------------------------------------------------------------------
    */
    'polling' => [
        'messages' => 3,
        'sidebar' => 5,
    ],

    /*
    |--------------------------------------------------------------------------
    | Upload Settings
    |--------------------------------------------------------------------------
    */
    'uploads' => [
        'disk' => 'local',
        'directory' => 'team-chat-attachments',
        'max_size' => 10240, // KB
        /**
         * HTML, SVG, XML and script types must never be added because files are served from the panel's origin.
         */
        'allowed_extensions' => [
            'jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'txt', 'csv', 'zip',
            'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'mp3', 'mp4', 'mov',
        ],
    ],

    /** Allowed reaction values, including those displayed in the picker. */
    'reactions' => ['emojis' => ['👍', '👎', '😄', '🎉', '❤️', '🚀', '👀', '🤔']],

    /** Profile email is opt-in. */
    'profile' => ['show_email' => false],

    /** Maximum distinct recipients for explicit user mentions. */
    'mentions' => ['max_per_message' => 20],

    /** Per-user limits per minute, except channel and DM creation (per hour). */
    'rate_limits' => ['search' => 60, 'messages' => 30, 'reactions' => 60, 'channels' => 5, 'direct_messages' => 20],

    /** Message window size for cursor pagination. */
    'feed' => ['page_size' => 50],

    /** Presence expires without a recent heartbeat. */
    'presence' => ['online_window_minutes' => 5],

    /*
    |--------------------------------------------------------------------------
    | Multi-Tenancy
    |--------------------------------------------------------------------------
    |
    | Enable multi-tenancy to scope channels and conversations per team.
    | When enabled, set the tenant model and the method to resolve the
    | current tenant ID (e.g. from Filament's tenant or auth).
    |
    */
    'tenancy' => [
        'enabled' => false,
        'model' => null, // e.g. \App\Models\Team::class
        'resolver' => null, // null = Filament::getTenant(), or a callable / class that returns the current tenant ID
        /** Relationship on the tenant model that returns its users; only these users can be found, DMed or mentioned. */
        'users_relationship' => 'members',
        'key_type' => 'int', // 'int', 'uuid', or 'ulid' — the tenant primary key type
    ],
];
