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
            'result_url' => 'https://connect.sig.co.id/payment/result?source=sig',
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $paymentOverrides
     */
    private function createPayment(array $paymentOverrides = []): Payment
    {
        return Payment::create(array_merge([
            'tenant_id' => $this->tenant->id,
            'payment_gateway_id' => $this->gateway->id,
            'payment_channel_id' => $this->vaChannel->id,
            'channel_code' => $this->vaChannel->code,
            'gateway_reference_id' => '900001',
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
            'instruction_type' => 'VA_NUMBER',
            'instruction_payload' => ['vaNumber' => '1234567890'],
            'result_url' => 'https://connect.sig.co.id/payment/result?source=sig',
            'expires_at' => now()->addHour(),
        ], $paymentOverrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildE2PayPayload(Payment $payment, array $overrides = []): array
    {
        $base = array_merge([
            'tranID' => '900001',
            'orderid' => $payment->reference_id,
            'status' => '00',
            'domain' => 'SB_test_merchant',
            'amount' => number_format($payment->amount, 2, '.', ''),
            'currency' => $payment->currency,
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

        $payment = $this->createPayment();

        $payload = $this->buildE2PayPayload($payment, ['nbcb' => '1']);

        $response = $this->post('/api/v1/gateways/e2pay_default/webhook', $payload);

        $response->assertOk();
        $this->assertSame('CBTOKEN:MPSTATOK', $response->getContent());

        $payment->refresh();

        $this->assertSame(PaymentStatus::PAID, $payment->status);
        $this->assertNotNull($payment->paid_at);

        Event::assertDispatched(PaymentStatusChanged::class, function (PaymentStatusChanged $event) use ($payment): bool {
            return $event->payment->id === $payment->id
                && $event->previousStatus === PaymentStatus::PENDING
                && $event->newStatus === PaymentStatus::PAID;
        });

        $webhook = GatewayWebhook::query()->first();
        $this->assertNotNull($webhook);
        $this->assertTrue($webhook->signature_valid);
        $this->assertSame(GatewayWebhookProcessingStatus::PROCESSED, $webhook->processing_status);
        $this->assertSame($payment->id, $webhook->payment_id);
    }

    public function test_valid_e2pay_ipn_notification_sends_treq_ack(): void
    {
        Event::fake([PaymentStatusChanged::class]);
        Http::fake([
            'https://sandbox-payment.fiuu.com/RMS/API/chkstat/returnipn.php' => Http::response('OK', 200),
        ]);

        $payment = $this->createPayment();
        $payload = $this->buildE2PayPayload($payment, ['nbcb' => '2']);

        $response = $this->post('/api/v1/gateways/e2pay_default/webhook', $payload);

        $response->assertOk();
        $this->assertSame('OK', $response->getContent());

        Http::assertSent(function (HttpClientRequest $request) use ($payment): bool {
            return str_contains($request->url(), '/RMS/API/chkstat/returnipn.php')
                && (string) ($request['treq'] ?? '') === '1'
                && ($request['orderid'] ?? null) === $payment->reference_id;
        });
    }

    public function test_invalid_signature_is_rejected_and_logged_as_failed(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        $payment = $this->createPayment();
        $payload = $this->buildE2PayPayload($payment, ['skey' => 'invalid-signature']);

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

        $payment = $this->createPayment();

        $crossResponse = $this->post("/api/v1/gateways/{$otherGateway->code}/webhook", $this->buildE2PayPayload($payment));
        $crossResponse->assertStatus(400);

        $amountResponse = $this->post('/api/v1/gateways/e2pay_default/webhook', $this->buildE2PayPayload($payment, ['amount' => '200000.00']));
        $amountResponse->assertStatus(400);

        $currencyResponse = $this->post('/api/v1/gateways/e2pay_default/webhook', $this->buildE2PayPayload($payment, ['currency' => 'USD']));
        $currencyResponse->assertStatus(400);

        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);
        Event::assertNotDispatched(PaymentStatusChanged::class);
    }

    public function test_duplicate_paid_webhook_for_same_attempt_is_idempotent(): void
    {
        Event::fake([PaymentStatusChanged::class]);
        Http::fake();

        $payment = $this->createPayment();
        $payload = $this->buildE2PayPayload($payment);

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

    public function test_paid_webhook_for_expired_payment_sets_late_payment_anomaly_and_preserves_status(): void
    {
        Event::fake([PaymentStatusChanged::class]);
        Http::fake();

        $payment = $this->createPayment(['status' => PaymentStatus::EXPIRED]);

        $response = $this->post('/api/v1/gateways/e2pay_default/webhook', $this->buildE2PayPayload($payment));

        $response->assertOk();
        $this->assertSame(PaymentStatus::EXPIRED, $payment->fresh()->status);
        $this->assertSame(PaymentAnomalyFlag::LATE_PAYMENT, $payment->fresh()->anomaly_flag);
        Event::assertNotDispatched(PaymentStatusChanged::class);
    }

    public function test_failed_webhook_transitions_pending_payment_to_failed_and_dispatches_event(): void
    {
        Event::fake([PaymentStatusChanged::class]);
        Http::fake();

        $payment = $this->createPayment();
        $payload = $this->buildE2PayPayload($payment, ['status' => '11', 'error_code' => '99']);

        $response = $this->post('/api/v1/gateways/e2pay_default/webhook', $payload);

        $response->assertOk();
        $this->assertSame(PaymentStatus::FAILED, $payment->fresh()->status);
        Event::assertDispatched(PaymentStatusChanged::class, function (PaymentStatusChanged $event) use ($payment): bool {
            return $event->payment->id === $payment->id
                && $event->previousStatus === PaymentStatus::PENDING
                && $event->newStatus === PaymentStatus::FAILED;
        });
    }

    public function test_redirect_endpoint_redirects_with_303_to_result_url_preserving_query_params_when_paid(): void
    {
        Event::fake([PaymentStatusChanged::class]);
        Http::fake([
            'https://sandbox-payment.fiuu.com/RMS/API/chkstat/returnipn.php' => Http::response('OK', 200),
        ]);

        $payment = $this->createPayment();
        $payload = $this->buildE2PayPayload($payment, ['nbcb' => '']);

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

    public function test_redirect_endpoint_redirects_with_303_to_cancel_url_when_cancelled(): void
    {
        Http::fake([
            'https://sandbox-payment.fiuu.com/RMS/API/chkstat/returnipn.php' => Http::response('OK', 200),
        ]);

        $payment = $this->createPayment([
            'cancel_url' => 'https://connect.sig.co.id/payment/cancelled',
        ]);
        $payload = $this->buildE2PayPayload($payment, ['status' => '11', 'error_code' => '36', 'nbcb' => '']);

        $response = $this->get('/api/v1/gateways/e2pay_default/redirect?'.http_build_query($payload));

        $response->assertStatus(303);
        $location = $response->headers->get('Location');
        $this->assertNotNull($location);
        $this->assertStringStartsWith('https://connect.sig.co.id/payment/cancelled?', $location);
        $this->assertStringContainsString("referenceId={$payment->reference_id}", $location);
        $this->assertStringContainsString("externalOrderId={$payment->external_order_id}", $location);
        $this->assertStringContainsString('status=CANCELLED', $location);
        $this->assertSame(PaymentStatus::CANCELLED, $payment->fresh()->status);
    }
}
