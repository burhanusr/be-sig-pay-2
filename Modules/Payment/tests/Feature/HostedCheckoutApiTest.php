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
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Events\PaymentStatusChanged;
use Modules\Payment\Models\Payment;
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
            'result_url' => 'https://connect.sig.co.id/payment/result',
            'cancel_url' => 'https://connect.sig.co.id/payment/cancel',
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
            'result_url' => 'https://connect.sig.co.id/payment/result',
            'cancel_url' => 'https://connect.sig.co.id/payment/cancel',
            'expires_at' => now()->addMinutes(60),
        ], $overrides));
    }

    public function test_get_checkout_returns_404_for_unknown_token(): void
    {
        $this->getJson('/api/v1/checkout/unknown_token')
            ->assertStatus(404);
    }

    public function test_get_checkout_returns_flat_payment_details_and_category_grouped_channels(): void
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
            ->assertJsonPath('data.resultUrl', 'https://connect.sig.co.id/payment/result')
            ->assertJsonPath('data.cancelUrl', 'https://connect.sig.co.id/payment/cancel')
            ->assertJsonPath('data.cancelledAt', null)
            ->assertJsonPath('data.isSandbox', true)
            ->assertJsonPath('data.channelCode', null)
            ->assertJsonPath('data.gatewayReferenceId', null)
            ->assertJsonPath('data.instruction', null)
            ->assertJsonMissingPath('data.activeAttempt');

        $groups = collect($response->json('data.availablePaymentChannels'));
        $ewalletGroup = $groups->firstWhere('category', 'EWALLET');
        $vaGroup = $groups->firstWhere('category', 'VA');

        $this->assertNotNull($ewalletGroup);
        $this->assertNotNull($vaGroup);
        $this->assertTrue($ewalletGroup['channels'][0]['isEligible']);
        $this->assertFalse($vaGroup['channels'][0]['isEligible']);
        $this->assertArrayHasKey('code', $ewalletGroup['channels'][0]);
        $this->assertArrayHasKey('name', $ewalletGroup['channels'][0]);
        $this->assertArrayHasKey('icon', $groups[0]['channels'][0]);
        $this->assertArrayHasKey('minAmount', $groups[0]['channels'][0]);
        $this->assertArrayHasKey('maxAmount', $groups[0]['channels'][0]);
        $this->assertArrayHasKey('defaultExpiryMinutes', $groups[0]['channels'][0]);
        $this->assertArrayHasKey('sortOrder', $groups[0]['channels'][0]);
    }

    public function test_get_checkout_lazily_expires_pending_payment_and_dispatches_event(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        $payment = $this->createPayment([
            'expires_at' => now()->subMinute(),
        ]);

        $this->getJson("/api/v1/checkout/{$payment->checkout_token}")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'EXPIRED');

        Event::assertDispatched(PaymentStatusChanged::class, function (PaymentStatusChanged $event) use ($payment): bool {
            return $event->payment->id === $payment->id
                && $event->previousStatus === PaymentStatus::PENDING
                && $event->newStatus === PaymentStatus::EXPIRED;
        });
    }

    public function test_select_channel_charges_e2pay_direct_server_va_and_is_idempotent_for_same_channel(): void
    {
        Http::fake([
            'https://sandbox-payment.fiuu.com/RMS/API/Direct/1.4.0/index.php' => Http::response([
                'MerchantID' => 'SB_test_merchant',
                'ReferenceNo' => 'PAY-01J000000000000000000001',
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

        $first = $this->postJson("/api/v1/checkout/{$payment->checkout_token}/channel", [
            'channelCode' => 'E2PAY_BCA_VA',
        ]);

        $first->assertStatus(200)
            ->assertJsonPath('data.channelCode', 'E2PAY_BCA_VA')
            ->assertJsonPath('data.status', 'PENDING')
            ->assertJsonPath('data.gatewayReferenceId', '123456789')
            ->assertJsonPath('data.instruction.type', 'VA_NUMBER')
            ->assertJsonPath('data.instruction.payload.vaNumber', '3901081299887766');

        Http::assertSent(function (HttpClientRequest $request) use ($payment): bool {
            return str_contains($request->url(), '/RMS/API/Direct/1.4.0/index.php')
                && $request['ReferenceNo'] === $payment->reference_id
                && str_ends_with((string) $request['ReturnURL'], '/api/v1/gateways/e2pay_default/redirect')
                && str_ends_with((string) $request['NotificationURL'], '/api/v1/gateways/e2pay_default/webhook')
                && str_ends_with((string) $request['CallbackURL'], '/api/v1/gateways/e2pay_default/webhook');
        });

        // Selecting the same channel again returns 200 idempotently without calling E2Pay again.
        $this->postJson("/api/v1/checkout/{$payment->checkout_token}/channel", [
            'channelCode' => 'E2PAY_BCA_VA',
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.channelCode', 'E2PAY_BCA_VA')
            ->assertJsonPath('data.gatewayReferenceId', '123456789');

        Http::assertSentCount(1);
    }

    public function test_select_different_channel_returns_409_conflict(): void
    {
        Http::fake([
            'https://sandbox-payment.fiuu.com/RMS/API/Direct/1.4.0/index.php' => Http::response([
                'MerchantID' => 'SB_test_merchant',
                'TxnID' => '111111111',
                'TxnData' => [
                    'RequestType' => 'RESPONSE',
                    'RequestData' => ['VirtualAccountAssigned' => '3901081299887766'],
                ],
            ], 200),
        ]);

        $payment = $this->createPayment();

        $this->postJson("/api/v1/checkout/{$payment->checkout_token}/channel", [
            'channelCode' => 'E2PAY_BCA_VA',
        ])->assertStatus(200);

        $this->postJson("/api/v1/checkout/{$payment->checkout_token}/channel", [
            'channelCode' => 'E2PAY_CIMB_QRIS',
        ])
            ->assertStatus(409);
    }

    public function test_select_channel_shrinks_payment_expires_at_to_vendor_expiry(): void
    {
        $vendorExpiry = now()->addMinutes(15)->startOfSecond();

        Http::fake([
            'https://sandbox-payment.fiuu.com/RMS/API/Direct/1.4.0/index.php' => Http::response([
                'MerchantID' => 'SB_test_merchant',
                'TxnID' => '123456789',
                'TxnData' => [
                    'RequestType' => 'RESPONSE',
                    'RequestData' => [
                        'QRCode' => '000201010212',
                        'ExpireDate' => $vendorExpiry->format('YmdHis'),
                    ],
                ],
            ], 200),
        ]);

        $payment = $this->createPayment(['expires_at' => now()->addMinutes(60)]);

        $this->postJson("/api/v1/checkout/{$payment->checkout_token}/channel", [
            'channelCode' => 'E2PAY_CIMB_QRIS',
        ])->assertStatus(200);

        $this->assertTrue($payment->fresh()->expires_at->lte($vendorExpiry));
    }

    public function test_select_channel_for_hosted_credit_card_returns_form_post_without_http_call(): void
    {
        Http::fake();

        PaymentChannel::query()
            ->where('payment_gateway_id', $this->gateway->id)
            ->where('code', 'credit')
            ->update(['is_active' => true]);

        $payment = $this->createPayment();

        $response = $this->postJson("/api/v1/checkout/{$payment->checkout_token}/channel", [
            'channelCode' => 'credit',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.channelCode', 'credit')
            ->assertJsonPath('data.gatewayReferenceId', null)
            ->assertJsonPath('data.instruction.type', 'FORM_POST')
            ->assertJsonPath('data.instruction.payload.method', 'POST')
            ->assertJsonPath('data.instruction.payload.actionUrl', 'https://sandbox-payment.fiuu.com/RMS/pay/SB_test_merchant/');

        Http::assertNothingSent();
    }

    public function test_cancel_before_channel_selection_transitions_to_cancelled_and_dispatches_event(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        $payment = $this->createPayment();

        $this->postJson("/api/v1/checkout/{$payment->checkout_token}/cancel")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'CANCELLED');

        $fresh = $payment->fresh();
        $this->assertSame(PaymentStatus::CANCELLED, $fresh->status);
        $this->assertNotNull($fresh->cancelled_at);

        Event::assertDispatched(PaymentStatusChanged::class, function (PaymentStatusChanged $event) use ($payment): bool {
            return $event->payment->id === $payment->id
                && $event->previousStatus === PaymentStatus::PENDING
                && $event->newStatus === PaymentStatus::CANCELLED;
        });
    }

    public function test_cancel_after_channel_selection_fails_closed_with_503_when_check_status_errors(): void
    {
        Http::fake([
            'https://sandbox-api.fiuu.com/*' => Http::response([], 500),
        ]);

        $qrisChannel = PaymentChannel::query()
            ->where('payment_gateway_id', $this->gateway->id)
            ->where('code', 'E2PAY_CIMB_QRIS')
            ->firstOrFail();

        $payment = $this->createPayment([
            'payment_channel_id' => $qrisChannel->id,
            'channel_code' => $qrisChannel->code,
            'gateway_reference_id' => '999999',
        ]);

        $this->postJson("/api/v1/checkout/{$payment->checkout_token}/cancel")
            ->assertStatus(503);

        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);
    }

    public function test_cancel_after_channel_selection_settles_to_paid_if_gateway_reports_paid(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        $tranId = '999999';
        $amount = '150000.00';
        $statCode = '00';
        $vrfKey = md5("{$amount}test_secret_keySB_test_merchant{$tranId}{$statCode}");

        Http::fake([
            'https://sandbox-api.fiuu.com/*' => Http::response([
                'StatCode' => $statCode,
                'StatName' => 'captured',
                'TranID' => $tranId,
                'OrderID' => 'PAY-01J000000000000000000001',
                'Amount' => $amount,
                'VrfKey' => $vrfKey,
            ], 200),
        ]);

        $qrisChannel = PaymentChannel::query()
            ->where('payment_gateway_id', $this->gateway->id)
            ->where('code', 'E2PAY_CIMB_QRIS')
            ->firstOrFail();

        $payment = $this->createPayment([
            'payment_channel_id' => $qrisChannel->id,
            'channel_code' => $qrisChannel->code,
            'gateway_reference_id' => '999999',
        ]);

        $this->postJson("/api/v1/checkout/{$payment->checkout_token}/cancel")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'PAID');

        $fresh = $payment->fresh();
        $this->assertSame(PaymentStatus::PAID, $fresh->status);
        $this->assertNotNull($fresh->paid_at);

        Event::assertDispatched(PaymentStatusChanged::class, function (PaymentStatusChanged $event) use ($payment): bool {
            return $event->payment->id === $payment->id
                && $event->previousStatus === PaymentStatus::PENDING
                && $event->newStatus === PaymentStatus::PAID;
        });
    }

    public function test_cancel_after_channel_selection_voids_unpaid_and_transitions_to_cancelled(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        $tranId = '999999';
        $amount = '150000.00';
        $statCode = '22';
        $vrfKey = md5("{$amount}test_secret_keySB_test_merchant{$tranId}{$statCode}");

        Http::fake([
            'https://sandbox-api.fiuu.com/RMS/API/VoidPendingNonCash/index.php' => Http::response([
                'StatCode' => '00',
                'StatName' => 'voided',
            ], 200),
            'https://sandbox-api.fiuu.com/*' => Http::response([
                'StatCode' => $statCode,
                'StatName' => 'pending',
                'TranID' => $tranId,
                'OrderID' => 'PAY-01J000000000000000000001',
                'Amount' => $amount,
                'VrfKey' => $vrfKey,
            ], 200),
        ]);

        $qrisChannel = PaymentChannel::query()
            ->where('payment_gateway_id', $this->gateway->id)
            ->where('code', 'E2PAY_CIMB_QRIS')
            ->firstOrFail();

        $payment = $this->createPayment([
            'payment_channel_id' => $qrisChannel->id,
            'channel_code' => $qrisChannel->code,
            'gateway_reference_id' => '999999',
        ]);

        $this->postJson("/api/v1/checkout/{$payment->checkout_token}/cancel")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'CANCELLED');

        $fresh = $payment->fresh();
        $this->assertSame(PaymentStatus::CANCELLED, $fresh->status);
        $this->assertNotNull($fresh->cancelled_at);

        Event::assertDispatched(PaymentStatusChanged::class, function (PaymentStatusChanged $event) use ($payment): bool {
            return $event->payment->id === $payment->id
                && $event->previousStatus === PaymentStatus::PENDING
                && $event->newStatus === PaymentStatus::CANCELLED;
        });
    }

    public function test_simulate_route_is_removed(): void
    {
        $payment = $this->createPayment();

        $this->postJson("/api/v1/checkout/{$payment->checkout_token}/simulate", [
            'status' => 'PAID',
        ])->assertStatus(404);
    }
}
