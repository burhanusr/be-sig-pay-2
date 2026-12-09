<?php

return [
    'name' => 'Gateway',

    'gateways' => [
        'e2pay_default' => [
            'driver' => 'e2pay',
            'name' => 'E2Pay Default',
            'sandbox' => [
                'merchant_id' => env('E2PAY_DEFAULT_SANDBOX_MERCHANT_ID'),
                'verify_key' => env('E2PAY_DEFAULT_SANDBOX_VERIFY_KEY'),
                'secret_key' => env('E2PAY_DEFAULT_SANDBOX_SECRET_KEY'),
            ],
            'production' => [
                'merchant_id' => env('E2PAY_DEFAULT_PRODUCTION_MERCHANT_ID'),
                'verify_key' => env('E2PAY_DEFAULT_PRODUCTION_VERIFY_KEY'),
                'secret_key' => env('E2PAY_DEFAULT_PRODUCTION_SECRET_KEY'),
            ],
        ],
    ],
];
