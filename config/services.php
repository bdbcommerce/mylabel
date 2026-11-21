<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /*
    | One bot by default: the CRM login bot is also the assistant bot (Business connection to the main account,
    | client onboarding, Mini App). Setting TELEGRAM_ASSISTANT_BOT_TOKEN moves the assistant part to a second,
    | client-facing bot with its own webhook (POST /telegram/assistant/webhook, own secret); the login bot then only
    | links staff accounts. See App\Services\Telegram\TelegramBots.
    */
    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'bot_username' => env('TELEGRAM_BOT_USERNAME'),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),

        'assistant' => [
            'bot_token' => env('TELEGRAM_ASSISTANT_BOT_TOKEN'),
            'bot_username' => env('TELEGRAM_ASSISTANT_BOT_USERNAME'),
            'webhook_secret' => env('TELEGRAM_ASSISTANT_WEBHOOK_SECRET'),
        ],

        // Telegram user ids of the company's main account(s) allowed to connect the bot through Telegram Business
        // (comma-separated). Empty = no connection is trusted and every business message is ignored (fail closed).
        'business_account_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('TELEGRAM_BUSINESS_ACCOUNT_IDS', ''))))),

        // The Mini App's HTTPS address (the Web App button). Defaults to APP_URL/mini-app.
        'mini_app_url' => env('TELEGRAM_MINI_APP_URL'),

        // Mini App initData older than this many seconds (auth_date) is refused.
        'init_data_ttl' => (int) env('TELEGRAM_INIT_DATA_TTL', 86400),

        // S13: the one Telegram group (chat id, e.g. -1001234567890) whose photos / PDFs the login bot takes as supplier
        // invoices. The group message is the archive (only ids are stored). Empty = intake off (admins told once).
        'invoice_group_id' => env('TELEGRAM_INVOICE_GROUP_ID'),
    ],

    /*
    | Claude (Anthropic Messages API) reads supplier invoice photos / PDFs (S13, App\Services\SupplierInvoices\InvoiceParser).
    | The key lives only here (.env): never stored, shown or logged.
    */
    'anthropic' => [
        'api_key' => env('ANTHROPIC_API_KEY'),
        'invoice_model' => env('ANTHROPIC_INVOICE_MODEL', 'claude-sonnet-5-5'),
        'timeout' => (int) env('ANTHROPIC_TIMEOUT', 180),
    ],

    /*
    | STIR (company tax id) lookup for the Mini App registration form. The external API is still to be provided by the
    | user: until STIR_LOOKUP_DRIVER is set, App\Services\Stir\NotConfiguredStirLookup answers "not configured".
    */
    'stir' => [
        'driver' => env('STIR_LOOKUP_DRIVER'),
        'url' => env('STIR_LOOKUP_URL'),
        'token' => env('STIR_LOOKUP_TOKEN'),
        'timeout' => (int) env('STIR_LOOKUP_TIMEOUT', 10),
    ],

    /*
    | resvg CLI (https://github.com/linebender/resvg, v0.49.0, Apache-2.0 OR MIT) rasterises the auto-drawn product
    | images (S11b, user 2026-11-14) from SVG to PNG. `binary` is a command on PATH or an absolute path. When it is
    | missing or fails, the drawing job marks the product "failed" and keeps the old images.
    */
    'resvg' => [
        'binary' => env('RESVG_BINARY') ?: 'resvg',
        'timeout' => (int) (env('RESVG_TIMEOUT') ?: 20),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
