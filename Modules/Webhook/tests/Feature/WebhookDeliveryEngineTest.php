<?php

namespace Modules\Webhook\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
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
use Modules\Webhook\Enums\WebhookDeliveryStatus;
use Modules\Webhook\Enums\WebhookEvent;
use Modules\Webhook\Jobs\DeliverTenantWebhookJob;
use Modules\Webhook\Models\WebhookDelivery;
use Modules\Webhook\Services\WebhookDeliveryService;
use Tests\TestCase;

class WebhookDeliveryEngineTest extends TestCase
{
    use RefreshDatabase;

    private PaymentGateway $gateway;

    private PaymentChannel $vaChannel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(GatewayDatabaseSeeder::class);

        $this->gateway = PaymentGateway::query()->where('code', 'e2pay_default')->firstOrFail();
        $this->vaChannel = PaymentChannel::query()
            ->where('payment_gateway_id', $this->gateway->id)
            ->where('code', 'E2PAY_BCA_VA')
            ->firstOrFail();
    }

    private function createTenant(array $overrides = []): Tenant
    {
        $suffix = Str::lower(Str::random(6));

        return Tenant::create(array_merge([
            'name' => 'Test Tenant',
            'app_id' => 'app-test-'.$suffix,
            'environment' => Environment::SANDBOX,
            'payment_gateway_id' => $this->gateway->id,
            'api_key' => 'sig_test_'.$suffix,
            'secret_key' => 'sandbox-secret-key-123456',
            'webhook_url' => 'https://sandbox.tenant.test/webhooks/sigpay',
            'redirect_url' => 'https://sandbox.tenant.test/payment/result',
            'is_active' => true,
        ], $overrides));
    }

    private function createPayment(Tenant $tenant, array $overrides = []): Payment
    {
        $idempotencyKey = $overrides['idempotency_key'] ?? 'idem-key-'.Str::random(8);

        return Payment::create(array_merge([
            'tenant_id' => $tenant->id,
            'payment_gateway_id' => $this->gateway->id,
            'environment' => $tenant->environment,
            'reference_id' => 'PAY-20261208-0001',
            'external_order_id' => 'ORD-1001',
            'idempotency_key' => $idempotencyKey,
            'idempotency_hash' => hash('sha256', $idempotencyKey),
            'checkout_token' => 'chk-token-'.Str::random(16),
            'amount' => 150000,
            'currency' => 'IDR',
            'status' => PaymentStatus::PAID,
            'customer_name' => 'John Doe',
            'customer_email' => 'john@example.com',
            'customer_phone' => '081299887766',
            'redirect_url' => 'https://sandbox.tenant.test/payment/result',
            'paid_at' => now(),
            'expires_at' => now()->addDay(),
        ], $overrides));
    }

    private function createAttempt(Payment $payment, array $overrides = []): PaymentAttempt
    {
        return PaymentAttempt::create(array_merge([
            'payment_id' => $payment->id,
            'payment_gateway_id' => $this->gateway->id,
            'payment_channel_id' => $this->vaChannel->id,
            'gateway_order_id' => 'ATT-'.Str::upper(Str::random(12)),
            'gateway_reference_id' => '900001',
            'channel_code' => $this->vaChannel->code,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'status' => PaymentAttemptStatus::PAID,
            'instruction_type' => 'VA_NUMBER',
            'instruction_payload' => ['vaNumber' => '3901081299887766'],
            'paid_at' => now(),
            'expires_at' => now()->addHour(),
        ], $overrides));
    }

    public function test_payment_status_changed_enqueues_webhook_delivery_and_dispatches_job(): void
    {
        Queue::fake();

        $tenant = $this->createTenant();
        $payment = $this->createPayment($tenant);
        $this->createAttempt($payment);

        event(new PaymentStatusChanged($payment, PaymentStatus::PENDING, PaymentStatus::PAID));

        $delivery = WebhookDelivery::query()->first();

        $this->assertNotNull($delivery);
        $this->assertSame($payment->id, $delivery->payment_id);
        $this->assertSame($tenant->id, $delivery->tenant_id);
        $this->assertSame(WebhookEvent::PAYMENT_PAID, $delivery->event);
        $this->assertSame('https://sandbox.tenant.test/webhooks/sigpay', $delivery->target_url);
        $this->assertSame(WebhookDeliveryStatus::PENDING, $delivery->status);
        $this->assertSame(0, $delivery->attempt_count);

        $this->assertSame([
            'event' => 'payment.paid',
            'referenceId' => 'PAY-20261208-0001',
            'externalOrderId' => 'ORD-1001',
            'environment' => 'sandbox',
            'gatewayCode' => 'e2pay_default',
            'amount' => 150000,
            'currency' => 'IDR',
            'status' => 'PAID',
            'channelCode' => 'E2PAY_BCA_VA',
        ], array_intersect_key($delivery->payload, array_flip([
            'event',
            'referenceId',
            'externalOrderId',
            'environment',
            'gatewayCode',
            'amount',
            'currency',
            'status',
            'channelCode',
        ])));
        $this->assertArrayHasKey('paidAt', $delivery->payload);
        $this->assertArrayHasKey('timestamp', $delivery->payload);
        $this->assertArrayNotHasKey('paymentChannel', $delivery->payload);

        Queue::assertPushed(DeliverTenantWebhookJob::class, function (DeliverTenantWebhookJob $job) use ($delivery) {
            return $job->deliveryId === $delivery->id && $job->isManualRetry === false;
        });
    }

    public function test_non_webhookable_statuses_are_ignored_cleanly(): void
    {
        Queue::fake();

        $tenant = $this->createTenant();
        $payment = $this->createPayment($tenant, ['status' => PaymentStatus::PENDING]);

        event(new PaymentStatusChanged($payment, PaymentStatus::PENDING, PaymentStatus::PENDING));

        $this->assertDatabaseCount('webhook_deliveries', 0);
        Queue::assertNothingPushed();
    }

    public function test_skips_cleanly_when_tenant_webhook_url_is_null(): void
    {
        Queue::fake();

        $tenant = $this->createTenant(['webhook_url' => null]);
        $payment = $this->createPayment($tenant, ['environment' => Environment::SANDBOX]);

        event(new PaymentStatusChanged($payment, PaymentStatus::PENDING, PaymentStatus::PAID));

        $this->assertDatabaseCount('webhook_deliveries', 0);
        Queue::assertNothingPushed();
    }

    public function test_channel_code_is_null_when_no_channel_selected_before_expiry(): void
    {
        Queue::fake();

        $tenant = $this->createTenant();
        $payment = $this->createPayment($tenant, [
            'status' => PaymentStatus::EXPIRED,
            'paid_at' => null,
        ]);

        event(new PaymentStatusChanged($payment, PaymentStatus::PENDING, PaymentStatus::EXPIRED));

        $delivery = WebhookDelivery::query()->first();

        $this->assertNotNull($delivery);
        $this->assertSame(WebhookEvent::PAYMENT_EXPIRED, $delivery->event);
        $this->assertSame('e2pay_default', $delivery->payload['gatewayCode']);
        $this->assertNull($delivery->payload['channelCode']);
        $this->assertNull($delivery->payload['paidAt']);
    }

    public function test_job_delivers_signed_webhook_for_sandbox_and_production_and_marks_success(): void
    {
        Http::fake([
            'https://sandbox.tenant.test/*' => Http::response('{"received":true}', 200),
            'https://prod.tenant.test/*' => Http::response('OK', 202),
        ]);

        $sandboxTenant = $this->createTenant();
        $prodTenant = $this->createTenant([
            'environment' => Environment::PRODUCTION,
            'api_key' => 'sig_prod_789012',
            'secret_key' => 'prod-secret-key-789012',
            'webhook_url' => 'https://prod.tenant.test/webhooks/sigpay',
        ]);

        $sandboxPayment = $this->createPayment($sandboxTenant, [
            'environment' => Environment::SANDBOX,
            'reference_id' => 'PAY-SANDBOX-01',
            'idempotency_key' => 'idem-sbx-01',
            'checkout_token' => 'chk-sbx-01',
        ]);
        $this->createAttempt($sandboxPayment);

        $prodPayment = $this->createPayment($prodTenant, [
            'environment' => Environment::PRODUCTION,
            'reference_id' => 'PAY-PROD-01',
            'idempotency_key' => 'idem-prod-01',
            'checkout_token' => 'chk-prod-01',
        ]);
        $this->createAttempt($prodPayment);

        event(new PaymentStatusChanged($sandboxPayment, PaymentStatus::PENDING, PaymentStatus::PAID));
        event(new PaymentStatusChanged($prodPayment, PaymentStatus::PENDING, PaymentStatus::PAID));

        $sandboxDelivery = WebhookDelivery::query()->where('payment_id', $sandboxPayment->id)->firstOrFail();
        $prodDelivery = WebhookDelivery::query()->where('payment_id', $prodPayment->id)->firstOrFail();

        $this->assertSame(WebhookDeliveryStatus::SUCCESS, $sandboxDelivery->status);
        $this->assertSame(200, $sandboxDelivery->http_status);
        $this->assertSame(1, $sandboxDelivery->attempt_count);
        $this->assertNull($sandboxDelivery->next_retry_at);
        $this->assertNotNull($sandboxDelivery->signature);

        $this->assertSame(WebhookDeliveryStatus::SUCCESS, $prodDelivery->status);
        $this->assertSame(202, $prodDelivery->http_status);
        $this->assertSame(1, $prodDelivery->attempt_count);
        $this->assertNotNull($prodDelivery->signature);

        Http::assertSent(function (Request $request) use ($sandboxDelivery) {
            if ($request->url() !== 'https://sandbox.tenant.test/webhooks/sigpay') {
                return false;
            }

            $timestamp = $request->header('X-Webhook-Timestamp')[0] ?? '';
            $expectedSig = hash_hmac('sha256', "{$timestamp}.{$request->body()}", 'sandbox-secret-key-123456');

            return $request->method() === 'POST'
                && ($request->header('X-Webhook-Event')[0] ?? '') === 'payment.paid'
                && ($request->header('X-Webhook-Signature')[0] ?? '') === $expectedSig
                && $sandboxDelivery->signature === $expectedSig;
        });

        Http::assertSent(function (Request $request) use ($prodDelivery) {
            if ($request->url() !== 'https://prod.tenant.test/webhooks/sigpay') {
                return false;
            }

            $timestamp = $request->header('X-Webhook-Timestamp')[0] ?? '';
            $expectedSig = hash_hmac('sha256', "{$timestamp}.{$request->body()}", 'prod-secret-key-789012');

            return ($request->header('X-Webhook-Signature')[0] ?? '') === $expectedSig
                && $prodDelivery->signature === $expectedSig;
        });
    }

    public function test_redirect_is_suppressed_and_response_body_is_truncated(): void
    {
        Queue::fake();

        $oversizedBody = str_repeat('A', 5000);

        Http::fake([
            'https://sandbox.tenant.test/*' => Http::response($oversizedBody, 302, ['Location' => 'https://evil.test']),
        ]);

        $tenant = $this->createTenant();
        $payment = $this->createPayment($tenant);

        event(new PaymentStatusChanged($payment, PaymentStatus::PENDING, PaymentStatus::PAID));

        $delivery = WebhookDelivery::query()->firstOrFail();

        (new DeliverTenantWebhookJob($delivery->id, false))->handle(app(WebhookDeliveryService::class));

        $delivery->refresh();

        $this->assertSame(WebhookDeliveryStatus::PENDING, $delivery->status);
        $this->assertSame(302, $delivery->http_status);
        $this->assertSame(1, $delivery->attempt_count);
        $this->assertSame(4000, mb_strlen((string) $delivery->response_body));
        $this->assertNotNull($delivery->next_retry_at);
    }

    public function test_private_ip_blocking_when_enabled(): void
    {
        Queue::fake();
        Http::fake();

        config(['sigpay.webhook.block_private_ips' => true]);

        $tenant = $this->createTenant(['webhook_url' => 'http://127.0.0.1/webhooks/sigpay']);
        $payment = $this->createPayment($tenant);

        event(new PaymentStatusChanged($payment, PaymentStatus::PENDING, PaymentStatus::PAID));

        $delivery = WebhookDelivery::query()->firstOrFail();

        (new DeliverTenantWebhookJob($delivery->id, false))->handle(app(WebhookDeliveryService::class));

        $delivery->refresh();

        $this->assertSame(WebhookDeliveryStatus::PENDING, $delivery->status);
        $this->assertNull($delivery->http_status);
        $this->assertSame(1, $delivery->attempt_count);
        $this->assertStringContainsString('private or reserved IP', (string) $delivery->response_body);
        Http::assertNothingSent();
    }

    public function test_five_attempt_backoff_progression_marks_failed_on_single_record(): void
    {
        Http::fake([
            'https://sandbox.tenant.test/*' => Http::response('Service Unavailable', 503),
        ]);

        $tenant = $this->createTenant();
        $payment = $this->createPayment($tenant);

        Queue::fake();
        event(new PaymentStatusChanged($payment, PaymentStatus::PENDING, PaymentStatus::PAID));

        $delivery = WebhookDelivery::query()->firstOrFail();
        $service = app(WebhookDeliveryService::class);

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            (new DeliverTenantWebhookJob($delivery->id, false))->handle($service);
            $delivery->refresh();

            $this->assertSame(WebhookDeliveryStatus::PENDING, $delivery->status);
            $this->assertSame($attempt, $delivery->attempt_count);
            $this->assertSame(503, $delivery->http_status);
            $this->assertNotNull($delivery->next_retry_at);
        }

        (new DeliverTenantWebhookJob($delivery->id, false))->handle($service);
        $delivery->refresh();

        $this->assertDatabaseCount('webhook_deliveries', 1);
        $this->assertSame(WebhookDeliveryStatus::FAILED, $delivery->status);
        $this->assertSame(5, $delivery->attempt_count);
        $this->assertSame(503, $delivery->http_status);
        $this->assertNull($delivery->next_retry_at);
    }
}
