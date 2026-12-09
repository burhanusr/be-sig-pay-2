<?php

namespace Modules\Gateway\Tests\Feature;

use App\Exceptions\BusinessException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Gateway\Database\Seeders\GatewayDatabaseSeeder;
use Modules\Gateway\Enums\Environment;
use Modules\Gateway\Models\PaymentChannel;
use Modules\Gateway\Models\PaymentGateway;
use Modules\Gateway\Services\GatewayService;
use Tests\TestCase;

class GatewayServiceTest extends TestCase
{
    use RefreshDatabase;

    private GatewayService $gatewayService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(GatewayDatabaseSeeder::class);
        $this->gatewayService = app(GatewayService::class);
    }

    public function test_assert_gateway_ready_for_environment_validates_active_and_credentials(): void
    {
        $gateway = PaymentGateway::where('code', 'e2pay_default')->firstOrFail();

        config()->set('gateway.gateways.e2pay_default.sandbox', [
            'merchant_id' => 'SB_MERCHANT',
            'verify_key' => 'sb_verify',
            'secret_key' => 'sb_secret',
        ]);
        config()->set('gateway.gateways.e2pay_default.production', [
            'merchant_id' => null,
            'verify_key' => null,
            'secret_key' => null,
        ]);

        // Passes for active + configured sandbox
        $this->gatewayService->assertGatewayReadyForEnvironment($gateway, Environment::SANDBOX);
        $this->assertTrue(true);

        // Fails for unconfigured production
        try {
            $this->gatewayService->assertGatewayReadyForEnvironment($gateway, Environment::PRODUCTION);
            $this->fail('Expected GATEWAY_ENVIRONMENT_NOT_CONFIGURED exception.');
        } catch (BusinessException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('GATEWAY_ENVIRONMENT_NOT_CONFIGURED', $e->errorCode);
        }

        // Fails for inactive gateway
        $gateway->update(['is_active' => false]);

        try {
            $this->gatewayService->assertGatewayReadyForEnvironment($gateway, Environment::SANDBOX);
            $this->fail('Expected GATEWAY_INACTIVE exception.');
        } catch (BusinessException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('GATEWAY_INACTIVE', $e->errorCode);
        }
    }

    public function test_get_available_channels_filters_by_active_and_amount_bounds(): void
    {
        $gateway = PaymentGateway::where('code', 'e2pay_default')->firstOrFail();

        // At amount 5000, only channels with min_amount <= 5000 (OVO, DANA, ShopeePay, LinkAja = 4) are eligible.
        $lowAmountChannels = $this->gatewayService->getAvailableChannels($gateway, 5000);
        $this->assertCount(4, $lowAmountChannels);

        // Set a max_amount on OVO and verify it is excluded when amount exceeds max_amount.
        PaymentChannel::where('payment_gateway_id', $gateway->id)
            ->where('code', 'E2PAY_OVO')
            ->update(['max_amount' => 100000]);

        $highAmountChannels = $this->gatewayService->getAvailableChannels($gateway, 200000);
        $this->assertFalse($highAmountChannels->contains('code', 'E2PAY_OVO'));
        $this->assertFalse($highAmountChannels->contains('code', 'credit')); // inactive by default
        $this->assertTrue($highAmountChannels->contains('code', 'E2PAY_BCA_VA'));
    }

    public function test_resolve_active_channel_enforces_existence_active_and_amount_range(): void
    {
        $gateway = PaymentGateway::where('code', 'e2pay_default')->firstOrFail();

        $channel = $this->gatewayService->resolveActiveChannel($gateway, 'E2PAY_BCA_VA', 50000);
        $this->assertSame('E2PAY_BCA_VA', $channel->code);

        // Unknown channel
        try {
            $this->gatewayService->resolveActiveChannel($gateway, 'UNKNOWN_CHANNEL', 50000);
            $this->fail('Expected PAYMENT_CHANNEL_NOT_FOUND.');
        } catch (BusinessException $e) {
            $this->assertSame(404, $e->status);
            $this->assertSame('PAYMENT_CHANNEL_NOT_FOUND', $e->errorCode);
        }

        // Inactive channel (credit is inactive by default)
        try {
            $this->gatewayService->resolveActiveChannel($gateway, 'credit', 50000);
            $this->fail('Expected PAYMENT_CHANNEL_INACTIVE.');
        } catch (BusinessException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('PAYMENT_CHANNEL_INACTIVE', $e->errorCode);
        }

        // Below min_amount
        try {
            $this->gatewayService->resolveActiveChannel($gateway, 'E2PAY_BCA_VA', 5000);
            $this->fail('Expected AMOUNT_OUT_OF_RANGE.');
        } catch (BusinessException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('AMOUNT_OUT_OF_RANGE', $e->errorCode);
        }
    }
}
