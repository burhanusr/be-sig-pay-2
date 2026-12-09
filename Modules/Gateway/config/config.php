<?php

return [
    'name' => 'Gateway',

    'drivers' => [
        'e2pay' => [
            'required_credentials' => ['merchant_id', 'verify_key', 'secret_key'],
            'hosts' => [
                'sandbox' => [
                    'payment_base_url' => 'https://sandbox-payment.fiuu.com',
                    'api_base_url' => 'https://sandbox-api.fiuu.com',
                ],
                'production' => [
                    'payment_base_url' => 'https://pay.fiuu.com',
                    'api_base_url' => 'https://api.fiuu.com',
                ],
            ],
            'paths' => [
                'direct_server' => '/RMS/API/Direct/1.4.0/index.php',
                'hosted_pay' => '/RMS/pay',
                'ipn_ack' => '/RMS/API/chkstat/returnipn.php',
                'channel_status' => '/RMS/API/chkstat/channel_status.php',
                'requery_tid' => '/RMS/q_by_tid.php',
                'requery_oid' => '/RMS/query/q_by_oid.php',
                'void_pending_cash' => '/RMS/API/VoidPendingCash/index.php',
                'void_pending_non_cash' => '/RMS/API/VoidPendingNonCash/index.php',
            ],
        ],
    ],

    'gateways' => [
        'e2pay' => [
            'driver' => 'e2pay',
            'name' => 'E2Pay',
            'sandbox' => [
                'merchant_id' => env('E2PAY_SANDBOX_MERCHANT_ID'),
                'verify_key' => env('E2PAY_SANDBOX_VERIFY_KEY'),
                'secret_key' => env('E2PAY_SANDBOX_SECRET_KEY'),
                'extended_vcode' => (bool) env('E2PAY_SANDBOX_EXTENDED_VCODE', false),
                'payment_base_url' => env('E2PAY_SANDBOX_PAYMENT_BASE_URL'),
                'api_base_url' => env('E2PAY_SANDBOX_API_BASE_URL'),
            ],
            'production' => [
                'merchant_id' => env('E2PAY_PRODUCTION_MERCHANT_ID'),
                'verify_key' => env('E2PAY_PRODUCTION_VERIFY_KEY'),
                'secret_key' => env('E2PAY_PRODUCTION_SECRET_KEY'),
                'extended_vcode' => (bool) env('E2PAY_PRODUCTION_EXTENDED_VCODE', false),
                'payment_base_url' => env('E2PAY_PRODUCTION_PAYMENT_BASE_URL'),
                'api_base_url' => env('E2PAY_PRODUCTION_API_BASE_URL'),
            ],
        ],
    ],
];
