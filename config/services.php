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

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Central auth service (pizzasys)
    |--------------------------------------------------------------------------
    | This service has no local login. AuthTokenStoreScopeMiddleware posts the
    | caller's bearer token here for verification, using call_token as its own
    | service credential. service_name must match the `service` string the
    | dashboard passes to canAccessRoute({ service: ... }) and the auth-rule
    | rows configured on the pizzasys side.
    */
    'auth_server' => [
        'base_url' => env('AUTH_SERVER_BASE_URL', 'http://auth-service.local'),
        'verify_path' => env('AUTH_SERVER_VERIFY_PATH', '/api/v1/auth/token-verify'),
        'service_name' => env('AUTH_SERVER_SERVICE_NAME', 'Toolbox'),
        'call_token' => env('AUTH_SERVER_CALL_TOKEN', ''),

        'timeout' => (int) env('AUTH_SERVER_TIMEOUT', 3),
        'retries' => (int) env('AUTH_SERVER_RETRIES', 1),
        'retry_ms' => (int) env('AUTH_SERVER_RETRY_MS', 100),

        // After pizzasys fails to answer, skip calling it for this long and
        // answer "unavailable" straight away (AuthServerClient).
        'cooldown_seconds' => (int) env('AUTH_SERVER_COOLDOWN_SECONDS', 5),

        // Seconds a definite verify answer is reused (AuthTokenStoreScopeMiddleware),
        // as in ScreensPizza. 0 = ask pizzasys on every request.
        'cache_ttl' => (int) env('AUTH_SERVER_CACHE_TTL', 30),
    ],
];
