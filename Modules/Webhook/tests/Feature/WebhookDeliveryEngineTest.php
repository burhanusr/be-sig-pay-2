<?php

namespace Modules\Webhook\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Events\PaymentStatusChanged;
use Modules\Payment\Models\Payment;
use Modules\Tenant\Models\Tenant;
use Modules\Vendor\Enums\VendorEnvironment;
use Modules\Webhook\Enums\WebhookDeliveryStatus;
use Modules\Webhook\Enums\WebhookEvent;
use Modules\Webhook\Jobs\DeliverTenantWebhookJob;
use Modules\Webhook\Models\WebhookDelivery;
use Tests\TestCase;

class WebhookDeliveryEngineTest extends TestCase
{
    use RefreshDatabase;

    private function createTenant(array $overrides = []): Tenant
    {
        return Tenant::create(array_merge([
            'name' => 'Test Tenant',
            'code' => 'TENANT-TEST',
            'app_id' => 'app-test-01',
            'sandbox_api_key' => 'sandbox-api-key-123456',
            'prod_api_key' => 'prod-api-key-789012',
            'sandbox_secret_key' => 'sandbox-secret-key-123456',
            'prod_secret_key' => 'prod-secret-key-789012',
            'sandbox_webhook_url' => 'https://sandbox.tenant.test/webhooks/sigpay',
            'prod_webhook_url' => 'https://prod.tenant.test/webhooks/sigpay',
            'is_active' => true,
        ], $overrides));
    }

    private function createPayment(Tenant $tenant, array $overrides = []): Payment
    {
        return Payment::create(array_merge([
            'tenant_id' => $tenant->id,
            'environment' => VendorEnvironment::SANDBOX,
            'reference_id' => 'PAY-20261208-0001',
            'external_order_id' => 'ORD-1001',
            'idempotency_key' => 'idem-key-0001',
            'checkout_token' => 'chk-token-0001',
            'amount' => 150000,
            'currency' => 'IDR',
            'status' => PaymentStatus::PAID,
            'payment_channel_code' => 'qris',
            'customer_name' => 'John Doe',
            'customer_email' => 'john@example.com',
            'paid_at' => now(),
            'expires_at' => now()->addDay(),
        ], $overrides));
    }

    public function test_payment_status_changed_enqueues_webhook_delivery_and_dispatches_job(): void
    {
        Queue::fake();

        $tenant = $this->createTenant();
        $payment = $this->createPayment($tenant);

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
            'amount' => 150000,
            'currency' => 'IDR',
            'status' => 'PAID',
            'paymentChannel' => 'qris',
        ], array_intersect_key($delivery->payload, array_flip([
            'event',
            'referenceId',
            'externalOrderId',
            'environment',
            'amount',
            'currency',
            'status',
            'paymentChannel',
        ])));
        $this->assertArrayHasKey('paidAt', $delivery->payload);
        $this->assertArrayHasKey('timestamp', $delivery->payload);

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

        $tenant = $this->createTenant(['sandbox_webhook_url' => null]);
        $payment = $this->createPayment($tenant, ['environment' => VendorEnvironment::SANDBOX]);

        event(new PaymentStatusChanged($payment, PaymentStatus::PENDING, PaymentStatus::PAID));

        $this->assertDatabaseCount('webhook_deliveries', 0);
        Queue::assertNothingPushed();
    }

    public function test_payment_channel_is_null_when_no_channel_selected_before_expiry(): void
    {
        Queue::fake();

        $tenant = $this->createTenant();
        $payment = $this->createPayment($tenant, [
            'status' => PaymentStatus::EXPIRED,
            'payment_channel_code' => null,
            'paid_at' => null,
        ]);

        event(new PaymentStatusChanged($payment, PaymentStatus::PENDING, PaymentStatus::EXPIRED));

        $delivery = WebhookDelivery::query()->first();

        $this->assertNotNull($delivery);
        $this->assertSame(WebhookEvent::PAYMENT_EXPIRED, $delivery->event);
        $this->assertNull($delivery->payload['paymentChannel']);
        $this->assertNull($delivery->payload['paidAt']);
    }

    public function test_job_delivers_signed_webhook_for_sandbox_and_production_and_marks_success(): void
    {
        Http::fake([
            'https://sandbox.tenant.test/*' => Http::response('{"received":true}', 200),
            'https://prod.tenant.test/*' => Http::response('OK', 202),
        ]);

        $tenant = $this->createTenant();

        $sandboxPayment = $this->createPayment($tenant, [
            'environment' => VendorEnvironment::SANDBOX,
            'reference_id' => 'PAY-SANDBOX-01',
            'idempotency_key' => 'idem-sbx-01',
            'checkout_token' => 'chk-sbx-01',
        ]);
        $prodPayment = $this->createPayment($tenant, [
            'environment' => VendorEnvironment::PRODUCTION,
            'reference_id' => 'PAY-PROD-01',
            'idempotency_key' => 'idem-prod-01',
            'checkout_token' => 'chk-prod-01',
        ]);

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

        (new DeliverTenantWebhookJob($delivery->id, false))->handle(app(\Modules\Webhook\Services\WebhookDeliveryService::class));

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

        $tenant = $this->createTenant(['sandbox_webhook_url' => 'http://127.0.0.1/webhooks/sigpay']);
        $payment = $this->createPayment($tenant);

        event(new PaymentStatusChanged($payment, PaymentStatus::PENDING, PaymentStatus::PAID));

        $delivery = WebhookDelivery::query()->firstOrFail();

        (new DeliverTenantWebhookJob($delivery->id, false))->handle(app(\Modules\Webhook\Services\WebhookDeliveryService::class));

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
        $service = app(\Modules\Webhook\Services\WebhookDeliveryService::class);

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
