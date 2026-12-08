<?php

namespace Modules\Vendor\Tests\Feature;

use Tests\TestCase;

class VendorConfigTest extends TestCase
{
    public function test_e2pay_fiuu_config_defines_dual_host_urls_and_fiuu_paths(): void
    {
        $config = config('vendor.e2pay_fiuu');

        $this->assertSame('https://sandbox-payment.fiuu.com', $config['sandbox']['payment_base_url'] ?? null);
        $this->assertSame('https://sandbox-api.fiuu.com', $config['sandbox']['api_base_url'] ?? null);

        $this->assertSame('https://pay.fiuu.com', $config['production']['payment_base_url'] ?? null);
        $this->assertSame('https://api.fiuu.com', $config['production']['api_base_url'] ?? null);

        $this->assertSame('/RMS/API/Direct/1.4.0/index.php', $config['paths']['direct_server'] ?? null);
        $this->assertSame('/RMS/pay', $config['paths']['hosted_pay'] ?? null);
        $this->assertSame('/RMS/q_by_tid.php', $config['paths']['q_by_tid'] ?? null);
        $this->assertSame('/RMS/query/q_by_oid.php', $config['paths']['q_by_oid'] ?? null);
        $this->assertSame('/RMS/API/VoidPendingCash/index.php', $config['paths']['void_pending_cash'] ?? null);
        $this->assertSame('/RMS/API/VoidPendingNonCash/index.php', $config['paths']['void_pending_non_cash'] ?? null);
        $this->assertSame('/RMS/API/chkstat/returnipn.php', $config['paths']['return_ipn'] ?? null);
    }
}
