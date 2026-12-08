<?php

return [
    'frontend_checkout_url' => env('SIGPAY_FRONTEND_CHECKOUT_URL', 'http://localhost:4200/checkout'),

    'payment' => [
        'default_expiry_minutes' => (int) env('SIGPAY_DEFAULT_EXPIRY_MINUTES', 1440),
    ],

    's2s' => [
        'timestamp_tolerance_seconds' => (int) env('SIGPAY_HMAC_TOLERANCE_SECONDS', 300),
    ],

    'webhook' => [
        'timeout_seconds' => (int) env('SIGPAY_WEBHOOK_TIMEOUT_SECONDS', 10),
        'max_attempts' => (int) env('SIGPAY_WEBHOOK_MAX_ATTEMPTS', 5),
        'backoff_seconds' => [60, 300, 1800, 7200, 21600],
        'block_private_ips' => (bool) env('SIGPAY_WEBHOOK_BLOCK_PRIVATE_IPS', false),
    ],

    'reconciliation' => [
        'interval_minutes' => (int) env('SIGPAY_RECONCILIATION_INTERVAL_MINUTES', 5),
        'min_age_minutes' => (int) env('SIGPAY_RECONCILIATION_MIN_AGE_MINUTES', 2),
        'post_expiry_grace_minutes' => (int) env('SIGPAY_RECONCILIATION_POST_EXPIRY_GRACE_MINUTES', 15),
    ],

    'auth' => [
        'token_ttl_minutes' => 480,
        'captcha_ttl_seconds' => 180,
        'max_login_attempts' => 5,
        'lockout_seconds' => 300,
        'sso' => [
            'active_provider' => env('SIGPAY_AUTH_PROVIDER', 'local_rbac'),
            'enabled' => (bool) env('SIGPAY_SSO_ENABLED', false),
            'login_url' => env('SIGPAY_SSO_LOGIN_URL'),
        ],
    ],
];
