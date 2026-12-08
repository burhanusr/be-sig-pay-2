<?php

namespace Modules\Vendor\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Vendor\Database\Seeders\VendorDatabaseSeeder;
use Modules\Vendor\Enums\VendorCode;
use Modules\Vendor\Enums\VendorEnvironment;
use Modules\Vendor\Models\PaymentChannel;
use Modules\Vendor\Models\PaymentMethod;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorAccount;
use Modules\Vendor\Models\VendorChannel;
use Tests\TestCase;

class VendorSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_vendor_seeder_is_idempotent_and_seeds_canonical_active_vendors(): void
    {
        $this->seed(VendorDatabaseSeeder::class);
        $this->seed(VendorDatabaseSeeder::class);

        $this->assertSame(2, Vendor::count());

        $simulator = Vendor::where('code', VendorCode::SIMULATOR->value)->first();
        $e2payFiuu = Vendor::where('code', VendorCode::E2PAY_FIUU->value)->first();

        $this->assertNotNull($simulator);
        $this->assertTrue(Str::isUuid($simulator->id));
        $this->assertSame(VendorCode::SIMULATOR, $simulator->code);
        $this->assertSame('SIG Pay Simulator', $simulator->name);
        $this->assertTrue($simulator->is_active);

        $this->assertNotNull($e2payFiuu);
        $this->assertTrue(Str::isUuid($e2payFiuu->id));
        $this->assertSame(VendorCode::E2PAY_FIUU, $e2payFiuu->code);
        $this->assertSame('E2Pay / Fiuu', $e2payFiuu->name);
        $this->assertTrue($e2payFiuu->is_active);
    }

    public function test_vendor_environment_enum_defines_sandbox_and_production(): void
    {
        $this->assertSame('sandbox', VendorEnvironment::SANDBOX->value);
        $this->assertSame('production', VendorEnvironment::PRODUCTION->value);
    }

    public function test_vendor_seeder_idempotently_seeds_default_simulator_account_without_e2pay_credentials(): void
    {
        $this->seed(VendorDatabaseSeeder::class);
        $this->seed(VendorDatabaseSeeder::class);

        $this->assertSame(3, VendorAccount::count());

        $defaultAccount = VendorAccount::with('vendor')->where('code', 'simulator_sandbox')->first();

        $this->assertNotNull($defaultAccount);
        $this->assertTrue(Str::isUuid($defaultAccount->id));
        $this->assertSame('SIG Pay Simulator Default', $defaultAccount->name);
        $this->assertSame(VendorCode::SIMULATOR, $defaultAccount->vendor->code);
        $this->assertSame(VendorEnvironment::SANDBOX, $defaultAccount->environment);

        $e2paySandbox = VendorAccount::with('vendor')->where('code', 'e2pay_sandbox')->first();
        $this->assertNotNull($e2paySandbox);
        $this->assertSame('E2Pay / Fiuu Sandbox', $e2paySandbox->name);
        $this->assertSame(VendorCode::E2PAY_FIUU, $e2paySandbox->vendor->code);
        $this->assertSame(VendorEnvironment::SANDBOX, $e2paySandbox->environment);

        $e2payProduction = VendorAccount::with('vendor')->where('code', 'e2pay_production')->first();
        $this->assertNotNull($e2payProduction);
        $this->assertSame('E2Pay / Fiuu Production', $e2payProduction->name);
        $this->assertSame(VendorCode::E2PAY_FIUU, $e2payProduction->vendor->code);
        $this->assertSame(VendorEnvironment::PRODUCTION, $e2payProduction->environment);
    }

    public function test_vendor_seeder_idempotently_seeds_all_canonical_payment_methods_and_channels(): void
    {
        $this->seed(VendorDatabaseSeeder::class);
        $this->seed(VendorDatabaseSeeder::class);

        $expectedMethods = ['VA', 'QRIS', 'EWALLET', 'OTC', 'CARD', 'IB', 'BNPL'];
        $expectedChannels = [
            'VA_BCA' => 'VA',
            'VA_MANDIRI' => 'VA',
            'VA_BRI' => 'VA',
            'VA_BNI' => 'VA',
            'VA_PERMATA' => 'VA',
            'VA_CIMB' => 'VA',
            'VA_BSI' => 'VA',
            'QRIS' => 'QRIS',
            'EWALLET_OVO' => 'EWALLET',
            'EWALLET_GOPAY' => 'EWALLET',
            'EWALLET_DANA' => 'EWALLET',
            'EWALLET_SHOPEEPAY' => 'EWALLET',
            'EWALLET_LINKAJA' => 'EWALLET',
            'OTC_ALFAMART' => 'OTC',
            'OTC_INDOMARET' => 'OTC',
            'CREDIT_CARD' => 'CARD',
            'IB_CIMB_OCTO' => 'IB',
            'IB_DANAMON' => 'IB',
            'BNPL_KREDIVO' => 'BNPL',
            'BNPL_INDODANA' => 'BNPL',
        ];

        $this->assertSame(7, PaymentMethod::count());
        $this->assertSame(20, PaymentChannel::count());

        $seededMethodCodes = PaymentMethod::query()
            ->orderBy('sort_order')
            ->pluck('code')
            ->all();

        $this->assertSame($expectedMethods, $seededMethodCodes);

        foreach (PaymentMethod::all() as $paymentMethod) {
            $this->assertTrue(Str::isUuid($paymentMethod->id));
            $this->assertTrue($paymentMethod->is_active);
            $this->assertGreaterThan(0, $paymentMethod->sort_order);
        }

        $seededChannels = PaymentChannel::with('paymentMethod')->get()->keyBy('code');

        foreach ($expectedChannels as $channelCode => $methodCode) {
            $channel = $seededChannels->get($channelCode);

            $this->assertNotNull($channel, "Missing seeded payment channel: {$channelCode}");
            $this->assertTrue(Str::isUuid($channel->id));
            $this->assertSame($methodCode, $channel->paymentMethod->code);
            $this->assertTrue($channel->is_active);
            $this->assertGreaterThan(0, $channel->sort_order);
        }
    }

    public function test_vendor_seeder_idempotently_seeds_all_40_vendor_channel_mappings(): void
    {
        $this->seed(VendorDatabaseSeeder::class);
        $this->seed(VendorDatabaseSeeder::class);

        $this->assertSame(40, VendorChannel::count());

        $simulator = Vendor::where('code', VendorCode::SIMULATOR->value)->firstOrFail();
        $e2pay = Vendor::where('code', VendorCode::E2PAY_FIUU->value)->firstOrFail();

        $simulatorChannels = VendorChannel::with('paymentChannel')
            ->where('vendor_id', $simulator->id)
            ->get();

        $this->assertSame(20, $simulatorChannels->count());

        foreach ($simulatorChannels as $mapping) {
            $this->assertTrue(Str::isUuid($mapping->id));
            $this->assertTrue($mapping->is_active);
            $this->assertTrue($mapping->supports_cancel);
            $this->assertSame($mapping->paymentChannel->code, $mapping->vendor_channel_code);
            $this->assertGreaterThan(0, $mapping->default_expiry_minutes);
        }

        $e2payChannels = VendorChannel::with('paymentChannel')
            ->where('vendor_id', $e2pay->id)
            ->get()
            ->keyBy(fn (VendorChannel $mapping): string => $mapping->paymentChannel->code);

        $this->assertSame(20, $e2payChannels->count());

        $expectedE2PayCodes = [
            'VA_BCA' => 'E2PAY_BCA_VA',
            'VA_MANDIRI' => 'E2PAY_MANDIRI_VA',
            'VA_BRI' => 'E2PAY_BRI_VA',
            'VA_BNI' => 'E2PAY_BNI_VA',
            'VA_PERMATA' => 'E2PAY_PERMATA_VA',
            'VA_CIMB' => 'E2PAY_CIMB_VA',
            'VA_BSI' => 'E2PAY_BSI_VA',
            'QRIS' => 'E2PAY_CIMB_QRIS',
            'EWALLET_OVO' => 'E2PAY_OVO',
            'EWALLET_GOPAY' => 'E2PAY_GOPAY',
            'EWALLET_DANA' => 'E2PAY_DANA',
            'EWALLET_SHOPEEPAY' => 'E2PAY_SHOPEEPAY_JUMPAPP',
            'EWALLET_LINKAJA' => 'E2PAY_LINKAJA_WCO',
            'OTC_ALFAMART' => 'E2PAY_ALFAMART',
            'OTC_INDOMARET' => 'E2PAY_INDOMARET',
            'CREDIT_CARD' => 'credit',
            'IB_CIMB_OCTO' => 'E2PAY_CIMBOCTOCLICKS_IB',
            'IB_DANAMON' => 'E2PAY_DBANKPRO_IB',
            'BNPL_KREDIVO' => 'E2PAY_KREDIVO_FN',
            'BNPL_INDODANA' => 'E2PAY_INDODANA_FN',
        ];

        foreach ($expectedE2PayCodes as $channelCode => $expectedVendorCode) {
            $this->assertSame($expectedVendorCode, $e2payChannels->get($channelCode)?->vendor_channel_code);
        }

        $this->assertSame(10000, $e2payChannels->get('QRIS')?->min_amount);
        $this->assertSame(10000, $e2payChannels->get('EWALLET_GOPAY')?->min_amount);
        $this->assertSame(10000, $e2payChannels->get('CREDIT_CARD')?->min_amount);
        $this->assertFalse($e2payChannels->get('CREDIT_CARD')?->is_active);

        foreach ($e2payChannels as $code => $mapping) {
            $this->assertTrue(Str::isUuid($mapping->id));
            $this->assertGreaterThan(0, $mapping->default_expiry_minutes);

            if ($code === 'CREDIT_CARD') {
                $this->assertFalse($mapping->supports_cancel, "{$code} should not support cancel on e2pay_fiuu");
            } else {
                $this->assertTrue($mapping->supports_cancel, "{$code} should support cancel on e2pay_fiuu");
                $this->assertTrue($mapping->is_active, "{$code} should be active by default on e2pay_fiuu");
            }
        }
    }
}
