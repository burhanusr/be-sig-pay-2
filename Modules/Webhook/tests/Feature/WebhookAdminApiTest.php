<?php

namespace Modules\Webhook\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Auth\Enums\UserRole;
use Modules\Auth\Models\User;
use Modules\Gateway\Database\Seeders\GatewayDatabaseSeeder;
use Modules\Gateway\Enums\Environment;
use Modules\Gateway\Models\PaymentGateway;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Models\Payment;
use Modules\Tenant\Models\Tenant;
use Modules\Webhook\Enums\WebhookDeliveryStatus;
use Modules\Webhook\Enums\WebhookEvent;
use Modules\Webhook\Models\WebhookDelivery;
use Tests\TestCase;

class WebhookAdminApiTest extends TestCase
{
    use RefreshDatabase;

    private PaymentGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(GatewayDatabaseSeeder::class);

        $this->gateway = PaymentGateway::query()->where('code', 'e2pay_default')->firstOrFail();
    }

    private function createUser(UserRole $role = UserRole::SUPER_ADMIN, bool $isActive = true): User
    {
        return User::create([
            'name' => 'Test User',
            'email' => Str::uuid()->toString().'@sigpay.test',
            'password' => bcrypt('password'),
            'role' => $role,
            'is_active' => $isActive,
        ]);
    }

    private function createTenant(array $overrides = []): Tenant
    {
        $suffix = Str::lower(Str::random(6));

        return Tenant::create(array_merge([
            'name' => 'Test Tenant '.$suffix,
            'app_id' => 'app-'.$suffix,
            'environment' => Environment::SANDBOX,
            'payment_gateway_id' => $this->gateway->id,
            'api_key' => 'sig_'.$suffix,
            'secret_key' => 'sk_'.$suffix,
            'webhook_url' => 'https://sandbox.tenant.test/webhooks/sigpay',
            'redirect_url' => 'https://sandbox.tenant.test/payment/result',
            'is_active' => true,
        ], $overrides));
    }

    private function createPayment(Tenant $tenant, array $overrides = []): Payment
    {
        $idempotencyKey = $overrides['idempotency_key'] ?? Str::uuid()->toString();

        return Payment::create(array_merge([
            'tenant_id' => $tenant->id,
            'payment_gateway_id' => $this->gateway->id,
            'environment' => $tenant->environment,
            'reference_id' => 'PAY-'.Str::upper(Str::random(10)),
            'external_order_id' => 'ORD-'.Str::upper(Str::random(8)),
            'idempotency_key' => $idempotencyKey,
            'idempotency_hash' => hash('sha256', $idempotencyKey),
            'checkout_token' => Str::random(32),
            'amount' => 150000,
            'currency' => 'IDR',
            'status' => PaymentStatus::PAID,
            'customer_name' => 'John Doe',
            'customer_email' => 'john@example.com',
            'customer_phone' => '081299887766',
            'redirect_url' => 'https://sandbox.tenant.test/payment/result',
            'expires_at' => now()->addMinutes(30),
            'paid_at' => now(),
        ], $overrides));
    }

    private function createDelivery(Tenant $tenant, Payment $payment, array $overrides = []): WebhookDelivery
    {
        return WebhookDelivery::create(array_merge([
            'payment_id' => $payment->id,
            'tenant_id' => $tenant->id,
            'event' => WebhookEvent::PAYMENT_PAID,
            'target_url' => 'https://sandbox.tenant.test/webhooks/sigpay',
            'payload' => [
                'event' => 'payment.paid',
                'referenceId' => $payment->reference_id,
                'gatewayCode' => 'e2pay',
                'channelCode' => 'E2PAY_BCA_VA',
            ],
            'status' => WebhookDeliveryStatus::PENDING,
            'attempt_count' => 0,
        ], $overrides));
    }

    public function test_admin_can_list_webhook_deliveries_with_tenant_and_payment_summaries_and_no_secrets(): void
    {
        $user = $this->createUser(UserRole::SUPER_ADMIN);
        $tenant = $this->createTenant();
        $payment = $this->createPayment($tenant);
        $delivery = $this->createDelivery($tenant, $payment, [
            'status' => WebhookDeliveryStatus::SUCCESS,
            'http_status' => 200,
            'attempt_count' => 1,
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/admin/webhook-deliveries');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.data.0.id', $delivery->id)
            ->assertJsonPath('data.data.0.event', WebhookEvent::PAYMENT_PAID->value)
            ->assertJsonPath('data.data.0.status', WebhookDeliveryStatus::SUCCESS->value)
            ->assertJsonPath('data.data.0.tenant.id', $tenant->id)
            ->assertJsonPath('data.data.0.tenant.name', $tenant->name)
            ->assertJsonPath('data.data.0.tenant.appId', $tenant->app_id)
            ->assertJsonPath('data.data.0.payment.id', $payment->id)
            ->assertJsonPath('data.data.0.payment.referenceId', $payment->reference_id)
            ->assertJsonMissingPath('data.data.0.tenant.api_key')
            ->assertJsonMissingPath('data.data.0.tenant.secret_key')
            ->assertJsonMissingPath('data.data.0.tenant.secretKey');
    }

    public function test_admin_can_filter_search_sort_and_paginate_webhook_deliveries(): void
    {
        $user = $this->createUser(UserRole::VIEWER);
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $paymentA = $this->createPayment($tenantA, ['reference_id' => 'PAY-ALPHA-001']);
        $paymentB = $this->createPayment($tenantB, ['reference_id' => 'PAY-BETA-002']);

        $delivery1 = $this->createDelivery($tenantA, $paymentA, [
            'event' => WebhookEvent::PAYMENT_PAID,
            'status' => WebhookDeliveryStatus::FAILED,
            'target_url' => 'https://alpha.test/hook',
            'attempt_count' => 5,
        ]);
        $delivery2 = $this->createDelivery($tenantA, $paymentA, [
            'event' => WebhookEvent::PAYMENT_EXPIRED,
            'status' => WebhookDeliveryStatus::PENDING,
            'target_url' => 'https://alpha.test/hook-2',
            'attempt_count' => 1,
        ]);
        $this->createDelivery($tenantB, $paymentB, [
            'event' => WebhookEvent::PAYMENT_PAID,
            'status' => WebhookDeliveryStatus::SUCCESS,
            'target_url' => 'https://beta.test/hook',
            'attempt_count' => 2,
        ]);

        // Filter by tenantId, status, event
        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/admin/webhook-deliveries?tenantId={$tenantA->id}&status=FAILED&event=payment.paid")
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $delivery1->id);

        // Search by payment.reference_id
        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/admin/webhook-deliveries?search=PAY-BETA-002')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.payment.referenceId', 'PAY-BETA-002');

        // Search by target_url
        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/admin/webhook-deliveries?search=alpha.test/hook-2')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $delivery2->id);

        // Sort by attemptCount asc & paginate
        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/admin/webhook-deliveries?sortField=attemptCount&sortDirection=asc&perPage=2&page=1')
            ->assertOk()
            ->assertJsonCount(2, 'data.data')
            ->assertJsonPath('data.data.0.attemptCount', 1)
            ->assertJsonPath('data.data.1.attemptCount', 2)
            ->assertJsonPath('data.total', 3);
    }

    public function test_manual_retry_guards_404_409_and_422(): void
    {
        $user = $this->createUser(UserRole::OPERATOR);
        $tenant = $this->createTenant();
        $payment = $this->createPayment($tenant);

        // 404 unknown UUID
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/admin/webhook-deliveries/'.Str::uuid()->toString().'/retry')
            ->assertNotFound();

        // 409 SUCCESS
        $succeeded = $this->createDelivery($tenant, $payment, ['status' => WebhookDeliveryStatus::SUCCESS]);
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/admin/webhook-deliveries/{$succeeded->id}/retry")
            ->assertStatus(409)
            ->assertSee('WEBHOOK_ALREADY_SUCCEEDED');

        // 409 PENDING
        $pending = $this->createDelivery($tenant, $payment, [
            'event' => WebhookEvent::PAYMENT_EXPIRED,
            'status' => WebhookDeliveryStatus::PENDING,
        ]);
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/admin/webhook-deliveries/{$pending->id}/retry")
            ->assertStatus(409)
            ->assertSee('WEBHOOK_DELIVERY_IN_PROGRESS');

        // 422 TENANT_WEBHOOK_URL_NOT_CONFIGURED
        $tenant->update(['webhook_url' => null]);
        $failed = $this->createDelivery($tenant, $payment, [
            'event' => WebhookEvent::PAYMENT_FAILED,
            'status' => WebhookDeliveryStatus::FAILED,
        ]);
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/admin/webhook-deliveries/{$failed->id}/retry")
            ->assertStatus(422)
            ->assertSee('TENANT_WEBHOOK_URL_NOT_CONFIGURED');
    }

    public function test_manual_retry_refreshes_url_and_uses_rotated_secret_key_for_single_attempt(): void
    {
        Http::fake([
            'https://new-webhook.tenant.test/hook' => Http::response('OK', 200),
        ]);

        $user = $this->createUser(UserRole::OPERATOR);
        $tenant = $this->createTenant([
            'webhook_url' => 'https://old-webhook.tenant.test/hook',
            'secret_key' => 'old-secret-key',
        ]);
        $payment = $this->createPayment($tenant);
        $delivery = $this->createDelivery($tenant, $payment, [
            'target_url' => 'https://old-webhook.tenant.test/hook',
            'status' => WebhookDeliveryStatus::FAILED,
            'attempt_count' => 5,
            'next_retry_at' => now()->addMinutes(5),
        ]);

        // Rotate tenant URL and secret key
        $tenant->update([
            'webhook_url' => 'https://new-webhook.tenant.test/hook',
            'secret_key' => 'rotated-secret-key-999',
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/admin/webhook-deliveries/{$delivery->id}/retry");

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $delivery->id)
            ->assertJsonPath('data.targetUrl', 'https://new-webhook.tenant.test/hook')
            ->assertJsonPath('data.status', WebhookDeliveryStatus::SUCCESS->value)
            ->assertJsonPath('data.attemptCount', 6)
            ->assertJsonPath('data.nextRetryAt', null);

        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $timestamp = $request->header('X-Webhook-Timestamp')[0] ?? '';
            $signature = $request->header('X-Webhook-Signature')[0] ?? '';
            $expected = hash_hmac('sha256', $timestamp.'.'.$request->body(), 'rotated-secret-key-999');

            return $request->url() === 'https://new-webhook.tenant.test/hook'
                && hash_equals($expected, $signature);
        });
    }

    public function test_rbac_enforcement_for_webhook_admin_endpoints(): void
    {
        $tenant = $this->createTenant();
        $payment = $this->createPayment($tenant);
        $delivery = $this->createDelivery($tenant, $payment, ['status' => WebhookDeliveryStatus::FAILED]);

        $viewer = $this->createUser(UserRole::VIEWER);
        $inactive = $this->createUser(UserRole::SUPER_ADMIN, false);

        // Viewer can GET, but gets 403 on POST retry
        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/v1/admin/webhook-deliveries')
            ->assertOk();

        $this->actingAs($viewer, 'sanctum')
            ->postJson("/api/v1/admin/webhook-deliveries/{$delivery->id}/retry")
            ->assertForbidden();

        // Inactive user gets 403 on both
        $this->actingAs($inactive, 'sanctum')
            ->getJson('/api/v1/admin/webhook-deliveries')
            ->assertForbidden();

        $this->actingAs($inactive, 'sanctum')
            ->postJson("/api/v1/admin/webhook-deliveries/{$delivery->id}/retry")
            ->assertForbidden();
    }
}
