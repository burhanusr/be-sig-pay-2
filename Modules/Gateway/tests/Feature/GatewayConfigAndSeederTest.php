<?php

namespace Modules\Gateway\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Gateway\Database\Seeders\GatewayDatabaseSeeder;
use Modules\Gateway\Enums\GatewayDriver;
use Modules\Gateway\Models\PaymentChannel;
use Modules\Gateway\Models\PaymentGateway;
use Modules\Gateway\Services\GatewayService;
use Tests\TestCase;

class GatewayConfigAndSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_creates_e2pay_gateway_and_20_channels_idempotently(): void
    {
        $this->seed(GatewayDatabaseSeeder::class);

        $gateway = PaymentGateway::where('code', 'e2pay_default')->firstOrFail();
        $this->assertSame(GatewayDriver::E2PAY, $gateway->driver);
        $this->assertSame('E2Pay Default', $gateway->name);
        $this->assertTrue($gateway->is_active);
        $this->assertSame(20, $gateway->channels()->count());

        $credit = PaymentChannel::where('payment_gateway_id', $gateway->id)
            ->where('code', 'credit')
            ->firstOrFail();
        $this->assertFalse($credit->is_active);
        $this->assertFalse($credit->supports_cancel);

        $bcaVa = PaymentChannel::where('payment_gateway_id', $gateway->id)
            ->where('code', 'E2PAY_BCA_VA')
            ->firstOrFail();
        $this->assertTrue($bcaVa->is_active);
        $this->assertTrue($bcaVa->supports_cancel);
        $this->assertSame(10000, $bcaVa->min_amount);

        // Toggle operational status and re-seed: admin toggles must be preserved.
        $gateway->update(['is_active' => false]);
        $bcaVa->update(['is_active' => false]);
        $credit->update(['is_active' => true]);

        $this->seed(GatewayDatabaseSeeder::class);

        $this->assertSame(1, PaymentGateway::count());
        $this->assertSame(20, PaymentChannel::where('payment_gateway_id', $gateway->id)->count());
        $this->assertFalse($gateway->refresh()->is_active);
        $this->assertFalse($bcaVa->refresh()->is_active);
        $this->assertTrue($credit->refresh()->is_active);
    }

    public function test_seeder_supports_multiple_merchant_accounts_in_config(): void
    {
        config()->set('gateway.gateways.e2pay_secondary', [
            'driver' => 'e2pay',
            'name' => 'E2Pay Secondary Account',
            'sandbox' => [
                'merchant_id' => 'SB_SECOND',
                'verify_key' => 'verify_second',
                'secret_key' => 'secret_second',
            ],
            'production' => [
                'merchant_id' => null,
                'verify_key' => null,
                'secret_key' => null,
            ],
        ]);

        $this->seed(GatewayDatabaseSeeder::class);

        $this->assertSame(2, PaymentGateway::count());

        $primary = PaymentGateway::where('code', 'e2pay_default')->firstOrFail();
        $secondary = PaymentGateway::where('code', 'e2pay_secondary')->firstOrFail();

        $this->assertSame(20, $primary->channels()->count());
        $this->assertSame(20, $secondary->channels()->count());

        $service = app(GatewayService::class);
        $this->assertSame(['sandbox'], $service->configuredEnvironments($secondary));
    }

    public function test_configured_environments_requires_all_mandatory_credentials(): void
    {
        config()->set('gateway.gateways.e2pay_default.sandbox', [
            'merchant_id' => 'SB_MERCHANT',
            'verify_key' => 'sb_verify',
            'secret_key' => 'sb_secret',
        ]);
        config()->set('gateway.gateways.e2pay_default.production', [
            'merchant_id' => 'PROD_MERCHANT',
            'verify_key' => 'prod_verify',
            'secret_key' => '',
        ]);

        $this->seed(GatewayDatabaseSeeder::class);

        $gateway = PaymentGateway::where('code', 'e2pay_default')->firstOrFail();
        $service = app(GatewayService::class);

        $this->assertSame(['sandbox'], $service->configuredEnvironments($gateway));

        config()->set('gateway.gateways.e2pay_default.production.secret_key', 'prod_secret');
        $this->assertSame(['sandbox', 'production'], $service->configuredEnvironments($gateway));
    }
}
