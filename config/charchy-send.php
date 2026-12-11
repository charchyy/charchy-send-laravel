<?php

return [

    /*
    |--------------------------------------------------------------------------
    | API key
    |--------------------------------------------------------------------------
    |
    | From API keys in the Charchy dashboard. A test key (chy_test_…) goes
    | through every check but never sends; a live key (chy_live_…) sends real
    | mail. Checked when a request is made, not at boot.
    |
    */

    'key' => env('CHARCHY_SEND_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Default sender
    |--------------------------------------------------------------------------
    |
    | `from` for CharchySend::emails()->send() when you leave it out:
    | "My App <no-reply@myapp.com>". Unset, MAIL_FROM_ADDRESS and
    | MAIL_FROM_NAME are used. Mailables use the mail config as always.
    |
    */

    'from' => env('CHARCHY_SEND_FROM'),

    /*
    |--------------------------------------------------------------------------
    | Requests
    |--------------------------------------------------------------------------
    |
    | timeout: seconds per attempt (1–600). retries: extra attempts after the
    | first, for answers that are safe to retry (0–10; 0 turns them off).
    | base_url: only to point at a local or staging API; https only (http
    | only for localhost).
    |
    */

    'timeout' => (int) env('CHARCHY_SEND_TIMEOUT', 30),

    'retries' => (int) env('CHARCHY_SEND_RETRIES', 2),

    'base_url' => env('CHARCHY_SEND_BASE_URL', 'https://api.charchy.krd'),

    /*
    |--------------------------------------------------------------------------
    | The charchy mailer
    |--------------------------------------------------------------------------
    |
    | MAIL_MAILER=charchy sends every Mailable and notification through the
    | API. Without an X-Charchy-Idempotency-Key header, the key is a hash of
    | the email, so a retried queued job never sends twice — and the very
    | same email to the same people within 24 hours is sent once. Set
    | content_idempotency to false for a random key per send instead.
    |
    */

    'mail' => [
        'content_idempotency' => (bool) env('CHARCHY_SEND_CONTENT_IDEMPOTENCY', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Webhooks
    |--------------------------------------------------------------------------
    |
    | secret: the signing secret (whsec_…) from Webhooks in the dashboard.
    |
    | enabled: whether the package registers POST /{path}. Null (the default)
    | registers it once a secret is set; true or false decides yourself.
    |
    | middleware: added to the route. It is outside the `web` group, so it
    | has no session and no CSRF check; if you add `web`, exempt the path
    | from CSRF (see the README).
    |
    | tolerance: seconds a webhook-timestamp may be off before the request is
    | refused as a possible replay.
    |
    */

    'webhooks' => [
        'secret' => env('CHARCHY_WEBHOOK_SECRET'),
        'enabled' => env('CHARCHY_WEBHOOK_ENABLED'),
        'path' => env('CHARCHY_WEBHOOK_PATH', 'charchy/webhook'),
        'middleware' => [],
        'tolerance' => 300,
    ],

];
