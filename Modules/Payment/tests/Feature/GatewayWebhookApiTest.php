<?php

namespace Modules\Payment\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Modules\Gateway\Database\Seeders\GatewayDatabaseSeeder;
use Modules\Gateway\Enums\Environment;
use Modules\Gateway\Enums\GatewayDriver;
use Modules\Gateway\Models\PaymentChannel;
use Modules\Gateway\Models\PaymentGateway;
use Modules\Payment\Enums\GatewayWebhookProcessingStatus;
use Modules\Payment\Enums\PaymentAnomalyFlag;
use Modules\Payment\Enums\PaymentAttemptStatus;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Events\PaymentStatusChanged;
use Modules\Payment\Models\GatewayWebhook;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentAttempt;
use Modules\Tenant\Models\Tenant;
use Tests\TestCase;

class GatewayWebhookApiTest extends TestCase
{
    use RefreshDatabase;

    private PaymentGateway $gateway;

    private PaymentChannel $vaChannel;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'sigpay.frontend_checkout_url' => 'https://pay.sig.co.id/checkout',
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
        $this->vaChannel = PaymentChannel::query()
            ->where('payment_gateway_id', $this->gateway->id)
            ->where('code', 'E2PAY_BCA_VA')
            ->firstOrFail();

        $this->tenant = Tenant::create([
            'name' => 'SIG Connect',
            'app_id' => 'sig-connect',
            'environment' => Environment::SANDBOX,
            'payment_gateway_id' => $this->gateway->id,
            'api_key' => 'sig_webhooktest12345678901234567890',
            'secret_key' => 'sk_webhooksecret123456789012345678901234567890',
            'redirect_url' => 'https://connect.sig.co.id/payment/result?source=sig',
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $paymentOverrides
     * @param  array<string, mixed>  $attemptOverrides
     * @return array{payment: Payment, attempt: PaymentAttempt}
     */
    private function createPaymentWithAttempt(array $paymentOverrides = [], array $attemptOverrides = []): array
    {
        $payment = Payment::create(array_merge([
            'tenant_id' => $this->tenant->id,
            'payment_gateway_id' => $this->gateway->id,
            'environment' => Environment::SANDBOX,
            'reference_id' => 'PAY-01J000000000000000000001',
            'external_order_id' => 'ORD-WH-1001',
            'idempotency_key' => 'idem-wh-'.uniqid(),
            'idempotency_hash' => hash('sha256', 'idem-wh-'.uniqid()),
            'checkout_token' => bin2hex(random_bytes(32)),
            'amount' => 150000,
            'currency' => 'IDR',
            'description' => 'Lab Test',
            'status' => PaymentStatus::PENDING,
            'customer_name' => 'Budi Santoso',
            'customer_email' => 'budi@example.com',
            'customer_phone' => '081299887766',
            'redirect_url' => 'https://connect.sig.co.id/payment/result?source=sig',
            'expires_at' => now()->addHour(),
        ], $paymentOverrides));

        $attempt = PaymentAttempt::create(array_merge([
            'payment_id' => $payment->id,
            'payment_gateway_id' => $this->gateway->id,
            'payment_channel_id' => $this->vaChannel->id,
            'gateway_order_id' => 'ATT-01J000000000000000000001',
            'gateway_reference_id' => '900001',
            'channel_code' => $this->vaChannel->code,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'status' => PaymentAttemptStatus::PENDING,
            'instruction_type' => 'VA_NUMBER',
            'instruction_payload' => ['vaNumber' => '1234567890'],
            'expires_at' => now()->addHour(),
        ], $attemptOverrides));

        return ['payment' => $payment, 'attempt' => $attempt];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildE2PayPayload(PaymentAttempt $attempt, array $overrides = []): array
    {
        $base = array_merge([
            'tranID' => '900001',
            'orderid' => $attempt->gateway_order_id,
            'status' => '00',
            'domain' => 'SB_test_merchant',
            'amount' => number_format($attempt->amount, 2, '.', ''),
            'currency' => $attempt->currency,
            'paydate' => '2026-04-01 12:00:00',
            'appcode' => 'AP1234',
            'nbcb' => '1',
        ], $overrides);

        if (!array_key_exists('skey', $overrides)) {
            $key0 = md5(
                $base['tranID']
                .$base['orderid']
                .$base['status']
                .$base['domain']
                .$base['amount']
                .$base['currency']
            );
            $base['skey'] = md5(
                $base['paydate']
                .$base['domain']
                .$key0
                .$base['appcode']
                .'test_secret_key'
            );
        }

        return $base;
    }

    public function test_valid_e2pay_callback_transitions_payment_to_paid_and_returns_cbtoken_ack(): void
    {
        Event::fake([PaymentStatusChanged::class]);
        Http::fake();

        ['payment' => $payment, 'attempt' => $attempt] = $this->createPaymentWithAttempt();

        $payload = $this->buildE2PayPayload($attempt, ['nbcb' => '1']);

        $response = $this->post('/api/v1/gateways/e2pay_default/webhook', $payload);

        $response->assertOk();
        $this->assertSame('CBTOKEN:MPSTATOK', $response->getContent());

        $payment->refresh();
        $attempt->refresh();

        $this->assertSame(PaymentStatus::PAID, $payment->status);
        $this->assertNotNull($payment->paid_at);
        $this->assertSame(PaymentAttemptStatus::PAID, $attempt->status);
        $this->assertNotNull($attempt->paid_at);

        Event::assertDispatched(PaymentStatusChanged::class, function (PaymentStatusChanged $event) use ($payment): bool {
            return $event->payment->id === $payment->id
                && $event->previousStatus === PaymentStatus::PENDING
                && $event->newStatus === PaymentStatus::PAID;
        });

        $webhook = GatewayWebhook::query()->first();
        $this->assertNotNull($webhook);
        $this->assertTrue($webhook->signature_valid);
        $this->assertSame(GatewayWebhookProcessingStatus::PROCESSED, $webhook->processing_status);
        $this->assertSame($attempt->id, $webhook->payment_attempt_id);
    }

    public function test_valid_e2pay_ipn_notification_sends_treq_ack(): void
    {
        Event::fake([PaymentStatusChanged::class]);
        Http::fake([
            'https://sandbox-payment.fiuu.com/RMS/API/chkstat/returnipn.php' => Http::response('OK', 200),
        ]);

        ['attempt' => $attempt] = $this->createPaymentWithAttempt();
        $payload = $this->buildE2PayPayload($attempt, ['nbcb' => '2']);

        $response = $this->post('/api/v1/gateways/e2pay_default/webhook', $payload);

        $response->assertOk();
        $this->assertSame('OK', $response->getContent());

        Http::assertSent(function (HttpClientRequest $request) use ($attempt): bool {
            return str_contains($request->url(), '/RMS/API/chkstat/returnipn.php')
                && (string) ($request['treq'] ?? '') === '1'
                && ($request['orderid'] ?? null) === $attempt->gateway_order_id;
        });
    }

    public function test_invalid_signature_is_rejected_and_logged_as_failed(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        ['payment' => $payment, 'attempt' => $attempt] = $this->createPaymentWithAttempt();
        $payload = $this->buildE2PayPayload($attempt, ['skey' => 'invalid-signature']);

        $response = $this->post('/api/v1/gateways/e2pay_default/webhook', $payload);

        $response->assertStatus(400);
        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);

        $webhook = GatewayWebhook::query()->first();
        $this->assertNotNull($webhook);
        $this->assertFalse($webhook->signature_valid);
        $this->assertSame(GatewayWebhookProcessingStatus::FAILED, $webhook->processing_status);
        Event::assertNotDispatched(PaymentStatusChanged::class);
    }

    public function test_cross_gateway_and_amount_and_currency_mismatches_are_rejected(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        $otherGateway = PaymentGateway::create([
            'code' => 'e2pay_alt',
            'name' => 'E2Pay Alt',
            'driver' => GatewayDriver::E2PAY,
            'is_active' => true,
        ]);

        ['payment' => $payment, 'attempt' => $attempt] = $this->createPaymentWithAttempt();

        $crossResponse = $this->post("/api/v1/gateways/{$otherGateway->code}/webhook", $this->buildE2PayPayload($attempt));
        $crossResponse->assertStatus(400);

        $amountResponse = $this->post('/api/v1/gateways/e2pay_default/webhook', $this->buildE2PayPayload($attempt, ['amount' => '200000.00']));
        $amountResponse->assertStatus(400);

        $currencyResponse = $this->post('/api/v1/gateways/e2pay_default/webhook', $this->buildE2PayPayload($attempt, ['currency' => 'USD']));
        $currencyResponse->assertStatus(400);

        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);
        Event::assertNotDispatched(PaymentStatusChanged::class);
    }

    public function test_duplicate_paid_webhook_for_same_attempt_is_idempotent(): void
    {
        Event::fake([PaymentStatusChanged::class]);
        Http::fake();

        ['payment' => $payment, 'attempt' => $attempt] = $this->createPaymentWithAttempt();
        $payload = $this->buildE2PayPayload($attempt);

        $this->post('/api/v1/gateways/e2pay_default/webhook', $payload)->assertOk();
        $this->post('/api/v1/gateways/e2pay_default/webhook', $payload)->assertOk();

        Event::assertDispatchedTimes(PaymentStatusChanged::class, 1);

        $statuses = GatewayWebhook::query()->orderBy('created_at')->pluck('processing_status')->all();
        $this->assertSame([
            GatewayWebhookProcessingStatus::PROCESSED,
            GatewayWebhookProcessingStatus::DUPLICATE,
        ], $statuses);
        $this->assertNull($payment->fresh()->anomaly_flag);
    }

    public function test_paid_webhook_for_different_attempt_when_already_paid_sets_duplicate_payment_anomaly(): void
    {
        Event::fake([PaymentStatusChanged::class]);
        Http::fake();

        ['payment' => $payment, 'attempt' => $firstAttempt] = $this->createPaymentWithAttempt(
            ['status' => PaymentStatus::PAID, 'paid_at' => now()],
            ['status' => PaymentAttemptStatus::PAID, 'paid_at' => now()],
        );

        $secondAttempt = PaymentAttempt::create([
            'payment_id' => $payment->id,
            'payment_gateway_id' => $this->gateway->id,
            'payment_channel_id' => $this->vaChannel->id,
            'gateway_order_id' => 'ATT-01J000000000000000000002',
            'gateway_reference_id' => '900002',
            'channel_code' => $this->vaChannel->code,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'status' => PaymentAttemptStatus::SUPERSEDED,
            'instruction_type' => 'VA_NUMBER',
            'instruction_payload' => ['vaNumber' => '9999999999'],
            'expires_at' => now()->addHour(),
        ]);

        $response = $this->post('/api/v1/gateways/e2pay_default/webhook', $this->buildE2PayPayload($secondAttempt, ['tranID' => '900002']));

        $response->assertOk();
        $this->assertSame(PaymentStatus::PAID, $payment->fresh()->status);
        $this->assertSame(PaymentAnomalyFlag::DUPLICATE_PAYMENT, $payment->fresh()->anomaly_flag);
        $this->assertSame(PaymentAttemptStatus::PAID, $secondAttempt->fresh()->status);
        $this->assertSame(PaymentAttemptStatus::PAID, $firstAttempt->fresh()->status);
        Event::assertNotDispatched(PaymentStatusChanged::class);
    }

    public function test_paid_webhook_for_expired_payment_sets_late_payment_anomaly_and_preserves_status(): void
    {
        Event::fake([PaymentStatusChanged::class]);
        Http::fake();

        ['payment' => $payment, 'attempt' => $attempt] = $this->createPaymentWithAttempt(
            ['status' => PaymentStatus::EXPIRED],
            ['status' => PaymentAttemptStatus::EXPIRED],
        );

        $response = $this->post('/api/v1/gateways/e2pay_default/webhook', $this->buildE2PayPayload($attempt));

        $response->assertOk();
        $this->assertSame(PaymentStatus::EXPIRED, $payment->fresh()->status);
        $this->assertSame(PaymentAnomalyFlag::LATE_PAYMENT, $payment->fresh()->anomaly_flag);
        $this->assertSame(PaymentAttemptStatus::PAID, $attempt->fresh()->status);
        Event::assertNotDispatched(PaymentStatusChanged::class);
    }

    public function test_failed_webhook_updates_only_attempt_and_keeps_payment_pending(): void
    {
        Event::fake([PaymentStatusChanged::class]);
        Http::fake();

        ['payment' => $payment, 'attempt' => $attempt] = $this->createPaymentWithAttempt();
        $payload = $this->buildE2PayPayload($attempt, ['status' => '11', 'error_code' => '99']);

        $response = $this->post('/api/v1/gateways/e2pay_default/webhook', $payload);

        $response->assertOk();
        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);
        $this->assertSame(PaymentAttemptStatus::FAILED, $attempt->fresh()->status);
        Event::assertNotDispatched(PaymentStatusChanged::class);
    }

    public function test_redirect_endpoint_redirects_with_303_to_tenant_redirect_url_preserving_query_params_when_paid(): void
    {
        Event::fake([PaymentStatusChanged::class]);
        Http::fake([
            'https://sandbox-payment.fiuu.com/RMS/API/chkstat/returnipn.php' => Http::response('OK', 200),
        ]);

        ['payment' => $payment, 'attempt' => $attempt] = $this->createPaymentWithAttempt();
        $payload = $this->buildE2PayPayload($attempt, ['nbcb' => '']);

        $response = $this->post('/api/v1/gateways/e2pay_default/redirect', $payload);

        $response->assertStatus(303);
        $location = $response->headers->get('Location');
        $this->assertNotNull($location);
        $this->assertStringStartsWith('https://connect.sig.co.id/payment/result?', $location);
        $this->assertStringContainsString('source=sig', $location);
        $this->assertStringContainsString("referenceId={$payment->reference_id}", $location);
        $this->assertStringContainsString("externalOrderId={$payment->external_order_id}", $location);
        $this->assertStringContainsString('status=PAID', $location);

        Http::assertSent(fn (HttpClientRequest $request): bool => str_contains($request->url(), '/RMS/API/chkstat/returnipn.php') && (string) ($request['treq'] ?? '') === '1');
    }

    public function test_redirect_endpoint_redirects_with_303_back_to_hosted_checkout_when_payment_still_pending(): void
    {
        Http::fake([
            'https://sandbox-payment.fiuu.com/RMS/API/chkstat/returnipn.php' => Http::response('OK', 200),
        ]);

        ['payment' => $payment, 'attempt' => $attempt] = $this->createPaymentWithAttempt();
        $payload = $this->buildE2PayPayload($attempt, ['status' => '11', 'error_code' => '36', 'nbcb' => '']);

        $response = $this->get('/api/v1/gateways/e2pay_default/redirect?'.http_build_query($payload));

        $response->assertStatus(303);
        $response->assertRedirect("https://pay.sig.co.id/checkout/{$payment->checkout_token}");
        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);
        $this->assertSame(PaymentAttemptStatus::CANCELLED, $attempt->fresh()->status);
    }
}
