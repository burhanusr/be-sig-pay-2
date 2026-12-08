<?php

return [
    'name' => 'Vendor',

    'accounts' => [
        'simulator_sandbox' => [
            'webhook_secret' => (string) env('SIMULATOR_SANDBOX_WEBHOOK_SECRET', ''),
        ],
        'e2pay_sandbox' => [
            'merchant_id' => (string) env('E2PAY_SANDBOX_MERCHANT_ID', ''),
            'verify_key' => (string) env('E2PAY_SANDBOX_VERIFY_KEY', ''),
            'secret_key' => (string) env('E2PAY_SANDBOX_SECRET_KEY', ''),
            'extended_vcode' => (string) env('E2PAY_SANDBOX_EXTENDED_VCODE', ''),
            'payment_base_url' => (string) env('E2PAY_FIUU_SANDBOX_PAYMENT_BASE_URL', 'https://sandbox-payment.fiuu.com'),
            'api_base_url' => (string) env('E2PAY_FIUU_SANDBOX_API_BASE_URL', 'https://sandbox-api.fiuu.com'),
            'paths' => [
                'direct_server' => '/RMS/API/Direct/1.4.0/index.php',
                'hosted_pay' => '/RMS/pay',
                'q_by_tid' => '/RMS/q_by_tid.php',
                'q_by_oid' => '/RMS/query/q_by_oid.php',
                'void_pending_cash' => '/RMS/API/VoidPendingCash/index.php',
                'void_pending_non_cash' => '/RMS/API/VoidPendingNonCash/index.php',
                'return_ipn' => '/RMS/API/chkstat/returnipn.php',
            ],
        ],
        'e2pay_production' => [
            'merchant_id' => (string) env('E2PAY_PRODUCTION_MERCHANT_ID', ''),
            'verify_key' => (string) env('E2PAY_PRODUCTION_VERIFY_KEY', ''),
            'secret_key' => (string) env('E2PAY_PRODUCTION_SECRET_KEY', ''),
            'extended_vcode' => (string) env('E2PAY_PRODUCTION_EXTENDED_VCODE', ''),
            'payment_base_url' => (string) env('E2PAY_FIUU_PRODUCTION_PAYMENT_BASE_URL', 'https://pay.fiuu.com'),
            'api_base_url' => (string) env('E2PAY_FIUU_PRODUCTION_API_BASE_URL', 'https://api.fiuu.com'),
            'paths' => [
                'direct_server' => '/RMS/API/Direct/1.4.0/index.php',
                'hosted_pay' => '/RMS/pay',
                'q_by_tid' => '/RMS/q_by_tid.php',
                'q_by_oid' => '/RMS/query/q_by_oid.php',
                'void_pending_cash' => '/RMS/API/VoidPendingCash/index.php',
                'void_pending_non_cash' => '/RMS/API/VoidPendingNonCash/index.php',
                'return_ipn' => '/RMS/API/chkstat/returnipn.php',
            ],
        ],
    ],
];
