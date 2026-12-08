<?php

namespace Modules\Vendor\Tests\Feature;

use Tests\TestCase;

class VendorConfigTest extends TestCase
{
    public function test_e2pay_fiuu_config_defines_dual_host_urls_and_fiuu_paths(): void
    {
        $this->assertNull(config('vendor.e2pay_fiuu'));

        $sandbox = config('vendor.accounts.e2pay_sandbox');
        $production = config('vendor.accounts.e2pay_production');

        $this->assertSame('https://sandbox-payment.fiuu.com', $sandbox['payment_base_url'] ?? null);
        $this->assertSame('https://sandbox-api.fiuu.com', $sandbox['api_base_url'] ?? null);

        $this->assertSame('https://pay.fiuu.com', $production['payment_base_url'] ?? null);
        $this->assertSame('https://api.fiuu.com', $production['api_base_url'] ?? null);

        foreach ([$sandbox, $production] as $accountConfig) {
            $this->assertSame('/RMS/API/Direct/1.4.0/index.php', $accountConfig['paths']['direct_server'] ?? null);
            $this->assertSame('/RMS/pay', $accountConfig['paths']['hosted_pay'] ?? null);
            $this->assertSame('/RMS/q_by_tid.php', $accountConfig['paths']['q_by_tid'] ?? null);
            $this->assertSame('/RMS/query/q_by_oid.php', $accountConfig['paths']['q_by_oid'] ?? null);
            $this->assertSame('/RMS/API/VoidPendingCash/index.php', $accountConfig['paths']['void_pending_cash'] ?? null);
            $this->assertSame('/RMS/API/VoidPendingNonCash/index.php', $accountConfig['paths']['void_pending_non_cash'] ?? null);
            $this->assertSame('/RMS/API/chkstat/returnipn.php', $accountConfig['paths']['return_ipn'] ?? null);
        }
    }
}
