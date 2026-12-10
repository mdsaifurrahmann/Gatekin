<?php

return [
    'signing_key' => env('GATEKIN_SIGNING_KEY'),
    // Public half of the agent release key; the private half stays where releases are built.
    'release_public_key' => env('GATEKIN_RELEASE_PUBLIC_KEY'),
    'release_signing_key' => env('GATEKIN_RELEASE_SIGNING_KEY'),
    // Every cockpit user must use TOTP or a passkey before reaching anything but Security.
    'require_two_factor' => (bool) env('GATEKIN_REQUIRE_2FA', true),
    'poll_interval' => (int) env('GATEKIN_POLL_INTERVAL', 60),
    'fast_poll_interval' => (int) env('GATEKIN_FAST_POLL_INTERVAL', 5),
    'fast_poll_minutes' => (int) env('GATEKIN_FAST_POLL_MINUTES', 10),
    'clock_skew' => (int) env('GATEKIN_CLOCK_SKEW', 300),
    'learning_days' => (int) env('GATEKIN_LEARNING_DAYS', 7),
    'agent_download_url' => env('GATEKIN_AGENT_DOWNLOAD_URL', 'https://github.com/codebumble/gatekin/releases/latest/download'),
    'vapid' => [
        'public_key' => env('GATEKIN_VAPID_PUBLIC_KEY'),
        'private_key' => env('GATEKIN_VAPID_PRIVATE_KEY'),
        'subject' => env('GATEKIN_VAPID_SUBJECT') ?: (str_starts_with((string) env('APP_URL'), 'https://')
            ? env('APP_URL')
            : 'mailto:'.env('MAIL_FROM_ADDRESS', 'admin@example.com')),
    ],
    'webhooks' => [
        'slack_url' => env('GATEKIN_SLACK_WEBHOOK_URL'),
        'telegram_bot_token' => env('GATEKIN_TELEGRAM_BOT_TOKEN'),
        'telegram_chat_id' => env('GATEKIN_TELEGRAM_CHAT_ID'),
        'url' => env('GATEKIN_WEBHOOK_URL'),
    ],
    'event_retention_days' => (int) env('GATEKIN_EVENT_RETENTION_DAYS', 180),

    'alerts' => [
        'offline_after_hours' => (int) env('GATEKIN_ALERT_OFFLINE_HOURS', 24),
        'spike_per_hour' => (int) env('GATEKIN_ALERT_SPIKE_PER_HOUR', 20),
        'notify' => [
            'tamper' => true,
            'policy_mismatch' => true,
            'preset' => true,
            'offline' => (bool) env('GATEKIN_ALERT_NOTIFY_OFFLINE', true),
            'block_spike' => true,
        ],
    ],

    'virustotal_key' => env('GATEKIN_VIRUSTOTAL_KEY'),
];
