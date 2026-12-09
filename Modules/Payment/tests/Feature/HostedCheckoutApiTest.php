<?php

namespace Modules\Payment\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Modules\Gateway\Database\Seeders\GatewayDatabaseSeeder;
use Modules\Gateway\Enums\Environment;
use Modules\Gateway\Models\PaymentChannel;
use Modules\Gateway\Models\PaymentGateway;
use Modules\Payment\Enums\PaymentAttemptStatus;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Events\PaymentStatusChanged;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentAttempt;
use Modules\Tenant\Models\Tenant;
use Tests\TestCase;

class HostedCheckoutApiTest extends TestCase
{
    use RefreshDatabase;

    private PaymentGateway $gateway;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'gateway.gateways.e2pay_default.sandbox' => [
                'merchant_id' => 'SB_test_merchant',
                'verify_key' => 'test_verify_key',
                'secret_key' => 'test_secret_key',
                'extended_vcode' => false,
                'payment_base_url' => 'https://sandbox-payment.fiuu.com',
                'api_base_url' => 'https://sandbox-api.fiuu.com',
            ],
        ]);

        $this->seed(GatewayDatabaseSeeder::class);

        $this->gateway = PaymentGateway::query()->where('code', 'e2pay_default')->firstOrFail();

        $this->tenant = Tenant::create([
            'name' => 'SIG Connect',
            'app_id' => 'sig-connect',
            'environment' => Environment::SANDBOX,
            'payment_gateway_id' => $this->gateway->id,
            'api_key' => 'sig_checkouttest1234567890123456789',
            'secret_key' => 'sk_checkoutsecret123456789012345678901234567890',
            'redirect_url' => 'https://connect.sig.co.id/payment/result',
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createPayment(array $overrides = []): Payment
    {
        return Payment::create(array_merge([
            'tenant_id' => $this->tenant->id,
            'payment_gateway_id' => $this->gateway->id,
            'environment' => Environment::SANDBOX,
            'reference_id' => 'PAY-01J000000000000000000001',
            'external_order_id' => 'ORD-1001',
            'idempotency_key' => 'idem-checkout-1',
            'idempotency_hash' => hash('sha256', 'idem-checkout-1'),
            'checkout_token' => bin2hex(random_bytes(32)),
            'amount' => 150000,
            'currency' => 'IDR',
            'description' => 'Lab Test',
            'status' => PaymentStatus::PENDING,
            'customer_name' => 'Budi Santoso',
            'customer_email' => 'budi@example.com',
            'customer_phone' => '081299887766',
            'redirect_url' => 'https://connect.sig.co.id/payment/result',
            'expires_at' => now()->addMinutes(60),
        ], $overrides));
    }

    public function test_get_checkout_returns_404_for_unknown_token(): void
    {
        $this->getJson('/api/v1/checkout/unknown_token')
            ->assertStatus(404);
    }

    public function test_get_checkout_returns_payment_details_and_category_grouped_channels_filtered_by_amount(): void
    {
        // Amount 5000 is below VA/QRIS min_amount (10000), but within OVO/DANA min_amount (1000).
        $payment = $this->createPayment(['amount' => 5000]);

        $response = $this->getJson("/api/v1/checkout/{$payment->checkout_token}")
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.tenantName', 'SIG Connect')
            ->assertJsonPath('data.referenceId', $payment->reference_id)
            ->assertJsonPath('data.externalOrderId', 'ORD-1001')
            ->assertJsonPath('data.amount', 5000)
            ->assertJsonPath('data.currency', 'IDR')
            ->assertJsonPath('data.status', 'PENDING')
            ->assertJsonPath('data.redirectUrl', 'https://connect.sig.co.id/payment/result')
            ->assertJsonPath('data.isSandbox', true)
            ->assertJsonPath('data.activeAttempt', null);

        $groups = $response->json('data.availablePaymentChannels');
        $this->assertCount(1, $groups);
        $this->assertSame('EWALLET', $groups[0]['category']);
        $this->assertArrayHasKey('code', $groups[0]['channels'][0]);
        $this->assertArrayHasKey('name', $groups[0]['channels'][0]);
        $this->assertArrayHasKey('icon', $groups[0]['channels'][0]);
        $this->assertArrayHasKey('minAmount', $groups[0]['channels'][0]);
        $this->assertArrayHasKey('maxAmount', $groups[0]['channels'][0]);
        $this->assertArrayHasKey('defaultExpiryMinutes', $groups[0]['channels'][0]);
        $this->assertArrayHasKey('sortOrder', $groups[0]['channels'][0]);
    }

    public function test_get_checkout_lazily_expires_pending_payment_and_attempts_and_dispatches_event(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        $payment = $this->createPayment([
            'expires_at' => now()->subMinute(),
        ]);

        $qrisChannel = PaymentChannel::query()
            ->where('payment_gateway_id', $this->gateway->id)
            ->where('code', 'E2PAY_CIMB_QRIS')
            ->firstOrFail();

        $attempt = PaymentAttempt::create([
            'payment_id' => $payment->id,
            'payment_gateway_id' => $this->gateway->id,
            'payment_channel_id' => $qrisChannel->id,
            'gateway_order_id' => 'ATT-01J000000000000000000002',
            'channel_code' => $qrisChannel->code,
            'amount' => $payment->amount,
            'currency' => 'IDR',
            'status' => PaymentAttemptStatus::PENDING,
            'instruction_type' => 'QR_STRING',
            'instruction_payload' => ['qrString' => '000201010212'],
            'expires_at' => now()->subMinute(),
        ]);

        $this->getJson("/api/v1/checkout/{$payment->checkout_token}")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'EXPIRED');

        $this->assertSame(PaymentAttemptStatus::EXPIRED, $attempt->fresh()->status);

        Event::assertDispatched(PaymentStatusChanged::class, function (PaymentStatusChanged $event) use ($payment): bool {
            return $event->payment->id === $payment->id
                && $event->previousStatus === PaymentStatus::PENDING
                && $event->newStatus === PaymentStatus::EXPIRED;
        });
    }

    public function test_select_channel_charges_e2pay_direct_server_va_and_reuses_active_attempt(): void
    {
        Http::fake([
            'https://sandbox-payment.fiuu.com/RMS/API/Direct/1.4.0/index.php' => Http::response([
                'MerchantID' => 'SB_test_merchant',
                'ReferenceNo' => 'ATT-TEST',
                'TxnType' => 'SALS',
                'TxnID' => '123456789',
                'TxnChannel' => 'E2PAY_BCA_VA',
                'TxnCurrency' => 'IDR',
                'TxnAmount' => '150000.00',
                'TxnData' => [
                    'RequestType' => 'RESPONSE',
                    'RequestMethod' => 'GET',
                    'RequestURL' => '',
                    'RequestData' => [
                        'VirtualAccountAssigned' => '3901081299887766',
                        'ExpireDate' => now()->addHours(2)->format('YmdHis'),
                    ],
                ],
            ], 200),
        ]);

        $payment = $this->createPayment();

        $first = $this->postJson("/api/v1/checkout/{$payment->checkout_token}/attempts", [
            'channelCode' => 'E2PAY_BCA_VA',
        ]);

        $first->assertStatus(200)
            ->assertJsonPath('data.activeAttempt.channelCode', 'E2PAY_BCA_VA')
            ->assertJsonPath('data.activeAttempt.status', 'PENDING')
            ->assertJsonPath('data.activeAttempt.gatewayReferenceId', '123456789')
            ->assertJsonPath('data.activeAttempt.instruction.type', 'VA_NUMBER')
            ->assertJsonPath('data.activeAttempt.instruction.payload.vaNumber', '3901081299887766');

        $gatewayOrderId = $first->json('data.activeAttempt.gatewayOrderId');
        $this->assertStringStartsWith('ATT-', $gatewayOrderId);
        $this->assertLessThanOrEqual(32, strlen($gatewayOrderId));

        Http::assertSent(function (HttpClientRequest $request): bool {
            return str_contains($request->url(), '/RMS/API/Direct/1.4.0/index.php')
                && str_ends_with((string) $request['ReturnURL'], '/api/v1/gateways/e2pay_default/redirect')
                && str_ends_with((string) $request['NotificationURL'], '/api/v1/gateways/e2pay_default/webhook')
                && str_ends_with((string) $request['CallbackURL'], '/api/v1/gateways/e2pay_default/webhook');
        });

        // Selecting the same active channel again reuses the pending attempt without calling E2Pay again.
        $second = $this->postJson("/api/v1/checkout/{$payment->checkout_token}/attempts", [
            'channelCode' => 'E2PAY_BCA_VA',
        ])->assertStatus(200);

        $this->assertSame($gatewayOrderId, $second->json('data.activeAttempt.gatewayOrderId'));
        Http::assertSentCount(1);
    }

    public function test_select_channel_for_hosted_credit_card_returns_form_post_without_http_call(): void
    {
        Http::fake();

        PaymentChannel::query()
            ->where('payment_gateway_id', $this->gateway->id)
            ->where('code', 'credit')
            ->update(['is_active' => true]);

        $payment = $this->createPayment();

        $response = $this->postJson("/api/v1/checkout/{$payment->checkout_token}/attempts", [
            'channelCode' => 'credit',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.activeAttempt.channelCode', 'credit')
            ->assertJsonPath('data.activeAttempt.gatewayReferenceId', null)
            ->assertJsonPath('data.activeAttempt.instruction.type', 'FORM_POST')
            ->assertJsonPath('data.activeAttempt.instruction.payload.method', 'POST')
            ->assertJsonPath('data.activeAttempt.instruction.payload.actionUrl', 'https://sandbox-payment.fiuu.com/RMS/pay/SB_test_merchant/');

        Http::assertNothingSent();
    }

    public function test_channel_switching_best_effort_cancels_prior_attempt_and_creates_new_qris_attempt(): void
    {
        Http::fake([
            'https://sandbox-payment.fiuu.com/RMS/API/Direct/1.4.0/index.php' => Http::sequence()
                ->push([
                    'MerchantID' => 'SB_test_merchant',
                    'TxnID' => '111111111',
                    'TxnData' => [
                        'RequestType' => 'RESPONSE',
                        'RequestData' => ['VirtualAccountAssigned' => '3901081299887766'],
                    ],
                ], 200)
                ->push([
                    'MerchantID' => 'SB_test_merchant',
                    'TxnID' => '222222222',
                    'TxnData' => [
                        'RequestType' => 'RESPONSE',
                        'RequestData' => ['QRCode' => '00020101021226610014ID.CO.QRIS.WWW'],
                    ],
                ], 200),
            'https://sandbox-api.fiuu.com/RMS/API/VoidPendingNonCash/index.php' => Http::response([
                'StatCode' => '00',
                'StatName' => 'voided',
            ], 200),
        ]);

        $payment = $this->createPayment();

        $vaResponse = $this->postJson("/api/v1/checkout/{$payment->checkout_token}/attempts", [
            'channelCode' => 'E2PAY_BCA_VA',
        ])->assertStatus(200);

        $firstOrderId = $vaResponse->json('data.activeAttempt.gatewayOrderId');

        $qrisResponse = $this->postJson("/api/v1/checkout/{$payment->checkout_token}/attempts", [
            'channelCode' => 'E2PAY_CIMB_QRIS',
        ]);

        $qrisResponse->assertStatus(200)
            ->assertJsonPath('data.referenceId', $payment->reference_id)
            ->assertJsonPath('data.activeAttempt.channelCode', 'E2PAY_CIMB_QRIS')
            ->assertJsonPath('data.activeAttempt.status', 'PENDING')
            ->assertJsonPath('data.activeAttempt.instruction.type', 'QR_STRING')
            ->assertJsonPath('data.activeAttempt.instruction.payload.qrString', '00020101021226610014ID.CO.QRIS.WWW');

        $firstAttempt = PaymentAttempt::query()->where('gateway_order_id', $firstOrderId)->firstOrFail();
        $this->assertSame(PaymentAttemptStatus::CANCELLED, $firstAttempt->status);
        $this->assertNotNull($firstAttempt->cancelled_at);
    }

    public function test_simulate_route_is_removed(): void
    {
        $payment = $this->createPayment();

        $this->postJson("/api/v1/checkout/{$payment->checkout_token}/simulate", [
            'status' => 'PAID',
        ])->assertStatus(404);
    }
}
