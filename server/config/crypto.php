<?php

return [
    'enabled' => env('CRYPTO_ENABLED', false),
    'signing_enabled' => env('CRYPTO_SIGNING_ENABLED', true),
    'verification_enabled' => env('CRYPTO_VERIFICATION_ENABLED', true),
    'free_signing_limit' => env('CRYPTO_FREE_SIGNING_LIMIT', 20),
    'policy_version' => env('CRYPTO_POLICY_VERSION', 'v1'),
    'period' => env('CRYPTO_PERIOD', 'calendar_month'),
    'timezone' => env('CRYPTO_PERIOD_TIMEZONE', 'Europe/Moscow'),
    'period_days' => env('CRYPTO_PERIOD_DAYS', 90),
    'period_anchor' => env('CRYPTO_PERIOD_ANCHOR'),
    'free_batch_limit' => env('CRYPTO_FREE_BATCH_LIMIT', 50),
    'reservation_minutes' => 15,
    'unknown_hold_minutes' => 1440,
];
