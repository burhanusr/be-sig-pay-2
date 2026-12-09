<?php

namespace Modules\Payment\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Database\Seeders\AuthDatabaseSeeder;
use Modules\Auth\Enums\UserRole;
use Modules\Auth\Models\User;
use Modules\Gateway\Database\Seeders\GatewayDatabaseSeeder;
use Modules\Gateway\Enums\Environment;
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

class PaymentAdminApiTest extends TestCase
{
    use RefreshDatabase;

    private PaymentGateway $gateway;

    private PaymentChannel $vaChannel;

    private Tenant $sandboxTenant;

    private Tenant $productionTenant;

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
            'gateway.gateways.e2pay_default.production' => [
                'merchant_id' => 'PROD_test_merchant',
                'verify_key' => 'prod_verify_key',
                'secret_key' => 'prod_secret_key',
                'extended_vcode' => false,
                'payment_base_url' => 'https://pay.fiuu.com',
                'api_base_url' => 'https://api.fiuu.com',
            ],
        ]);

        $this->seed(AuthDatabaseSeeder::class);
        $this->seed(GatewayDatabaseSeeder::class);

        $this->gateway = PaymentGateway::query()->where('code', 'e2pay_default')->firstOrFail();
        $this->vaChannel = PaymentChannel::query()
            ->where('payment_gateway_id', $this->gateway->id)
            ->where('code', 'E2PAY_BCA_VA')
            ->firstOrFail();

        $this->sandboxTenant = Tenant::create([
            'name' => 'SIG Connect Sandbox',
            'app_id' => 'sig-connect-sb',
            'environment' => Environment::SANDBOX,
            'payment_gateway_id' => $this->gateway->id,
            'api_key' => 'sig_adminsb123456789012345678901234',
            'secret_key' => 'sk_adminsbsecret123456789012345678901234567890',
            'redirect_url' => 'https://sandbox.connect.sig.co.id/payment/result',
            'is_active' => true,
        ]);

        $this->productionTenant = Tenant::create([
            'name' => 'SIG Connect Production',
            'app_id' => 'sig-connect-prod',
            'environment' => Environment::PRODUCTION,
            'payment_gateway_id' => $this->gateway->id,
            'api_key' => 'sig_adminprod1234567890123456789012',
            'secret_key' => 'sk_adminprodsecret1234567890123456789012345678',
            'redirect_url' => 'https://connect.sig.co.id/payment/result',
            'is_active' => true,
        ]);
    }

    private function createUserWithRole(string $role, bool $isActive = true): User
    {
        return User::create([
            'name' => ucfirst($role),
            'email' => $role.'-'.uniqid().'@sigpay.id',
            'password' => 'password123',
            'role' => UserRole::from($role),
            'is_active' => $isActive,
        ]);
    }

    public function test_admin_payments_index_supports_pagination_search_filters_and_sorting(): void
    {
        Sanctum::actingAs($this->createUserWithRole('viewer'));

        Payment::create([
            'tenant_id' => $this->sandboxTenant->id,
            'payment_gateway_id' => $this->gateway->id,
            'environment' => Environment::SANDBOX,
            'reference_id' => 'PAY-ADM-001',
            'external_order_id' => 'ORD-ADM-001',
            'idempotency_key' => 'idem-adm-1',
            'idempotency_hash' => hash('sha256', 'idem-adm-1'),
            'checkout_token' => bin2hex(random_bytes(32)),
            'amount' => 100000,
            'currency' => 'IDR',
            'status' => PaymentStatus::PENDING,
            'customer_name' => 'Budi',
            'customer_email' => 'budi@example.com',
            'customer_phone' => '081299887766',
            'redirect_url' => 'https://sandbox.connect.sig.co.id/payment/result',
            'expires_at' => now()->addHour(),
        ]);

        Payment::create([
            'tenant_id' => $this->productionTenant->id,
            'payment_gateway_id' => $this->gateway->id,
            'environment' => Environment::PRODUCTION,
            'reference_id' => 'PAY-ADM-002',
            'external_order_id' => 'ORD-ADM-002',
            'idempotency_key' => 'idem-adm-2',
            'idempotency_hash' => hash('sha256', 'idem-adm-2'),
            'checkout_token' => bin2hex(random_bytes(32)),
            'amount' => 250000,
            'currency' => 'IDR',
            'status' => PaymentStatus::EXPIRED,
            'anomaly_flag' => PaymentAnomalyFlag::LATE_PAYMENT,
            'customer_name' => 'Siti',
            'customer_email' => 'siti@example.com',
            'customer_phone' => '081299887755',
            'redirect_url' => 'https://connect.sig.co.id/payment/result',
            'expires_at' => now()->subHour(),
        ]);

        $response = $this->getJson('/api/v1/admin/payments?environment=production&anomalyFlag=LATE_PAYMENT&search=ORD-ADM-002');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.referenceId', 'PAY-ADM-002')
            ->assertJsonPath('data.data.0.anomalyFlag', 'LATE_PAYMENT')
            ->assertJsonPath('data.data.0.paymentGateway.code', 'e2pay_default');
    }

    public function test_admin_payments_show_returns_detail_with_attempts_and_404_for_unknown_uuid(): void
    {
        Sanctum::actingAs($this->createUserWithRole('viewer'));

        $payment = Payment::create([
            'tenant_id' => $this->sandboxTenant->id,
            'payment_gateway_id' => $this->gateway->id,
            'environment' => Environment::SANDBOX,
            'reference_id' => 'PAY-SHOW-001',
            'external_order_id' => 'ORD-SHOW-001',
            'idempotency_key' => 'idem-show-1',
            'idempotency_hash' => hash('sha256', 'idem-show-1'),
            'checkout_token' => bin2hex(random_bytes(32)),
            'amount' => 150000,
            'currency' => 'IDR',
            'status' => PaymentStatus::PENDING,
            'customer_name' => 'Budi',
            'customer_email' => 'budi@example.com',
            'customer_phone' => '081299887766',
            'redirect_url' => 'https://sandbox.connect.sig.co.id/payment/result',
            'expires_at' => now()->addHour(),
        ]);

        PaymentAttempt::create([
            'payment_id' => $payment->id,
            'payment_gateway_id' => $this->gateway->id,
            'payment_channel_id' => $this->vaChannel->id,
            'gateway_order_id' => 'ATT-SHOW-001',
            'channel_code' => $this->vaChannel->code,
            'amount' => 150000,
            'currency' => 'IDR',
            'status' => PaymentAttemptStatus::PENDING,
            'instruction_type' => 'VA_NUMBER',
            'instruction_payload' => ['vaNumber' => '123456'],
            'expires_at' => now()->addHour(),
        ]);

        $this->getJson("/api/v1/admin/payments/{$payment->id}")
            ->assertOk()
            ->assertJsonPath('data.referenceId', 'PAY-SHOW-001')
            ->assertJsonPath('data.attempts.0.gatewayOrderId', 'ATT-SHOW-001')
            ->assertJsonPath('data.attempts.0.paymentGateway.code', 'e2pay_default')
            ->assertJsonPath('data.attempts.0.paymentChannel.code', 'E2PAY_BCA_VA');

        $this->getJson('/api/v1/admin/payments/00000000-0000-0000-0000-000000000000')
            ->assertStatus(404);
    }

    public function test_admin_can_create_sandbox_demo_payment_and_rejects_production_tenant_and_viewer(): void
    {
        Sanctum::actingAs($this->createUserWithRole('viewer'));

        $this->postJson('/api/v1/admin/payments/demo', [
            'tenantId' => $this->sandboxTenant->id,
            'amount' => 50000,
        ])->assertStatus(403);

        Sanctum::actingAs($this->createUserWithRole('operator'));

        $this->postJson('/api/v1/admin/payments/demo', [
            'tenantId' => $this->productionTenant->id,
            'amount' => 50000,
        ])->assertStatus(422)
            ->assertJsonPath('errorCode', 'DEMO_PAYMENT_REQUIRES_SANDBOX_TENANT');

        $response = $this->postJson('/api/v1/admin/payments/demo', [
            'tenantId' => $this->sandboxTenant->id,
            'amount' => 50000,
            'description' => 'Manual Sandbox QA',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.environment', 'sandbox')
            ->assertJsonPath('data.amount', 50000)
            ->assertJsonPath('data.status', 'PENDING');

        $checkoutUrl = $response->json('data.checkoutUrl');
        $this->assertIsString($checkoutUrl);
        $this->assertStringStartsWith('https://pay.sig.co.id/checkout/', $checkoutUrl);
    }

    public function test_admin_manual_sync_handles_success_and_error_states_and_rbac(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        $amount = '150000.00';
        $tranId = '555123';
        $statCode = '00';
        $vrfKey = md5("{$amount}test_secret_keySB_test_merchant{$tranId}{$statCode}");

        Http::fake([
            'https://sandbox-api.fiuu.com/RMS/q_by_tid.php' => Http::response([
                'StatCode' => $statCode,
                'StatName' => 'captured',
                'TranID' => $tranId,
                'Amount' => $amount,
                'Domain' => 'SB_test_merchant',
                'VrfKey' => $vrfKey,
            ], 200),
        ]);

        $payment = Payment::create([
            'tenant_id' => $this->sandboxTenant->id,
            'payment_gateway_id' => $this->gateway->id,
            'environment' => Environment::SANDBOX,
            'reference_id' => 'PAY-SYNC-001',
            'external_order_id' => 'ORD-SYNC-001',
            'idempotency_key' => 'idem-sync-1',
            'idempotency_hash' => hash('sha256', 'idem-sync-1'),
            'checkout_token' => bin2hex(random_bytes(32)),
            'amount' => 150000,
            'currency' => 'IDR',
            'status' => PaymentStatus::PENDING,
            'customer_name' => 'Budi',
            'customer_email' => 'budi@example.com',
            'customer_phone' => '081299887766',
            'redirect_url' => 'https://sandbox.connect.sig.co.id/payment/result',
            'expires_at' => now()->addHour(),
        ]);

        Sanctum::actingAs($this->createUserWithRole('viewer'));
        $this->postJson("/api/v1/admin/payments/{$payment->id}/sync")->assertStatus(403);

        Sanctum::actingAs($this->createUserWithRole('operator'));
        $this->postJson("/api/v1/admin/payments/{$payment->id}/sync")
            ->assertStatus(422)
            ->assertJsonPath('errorCode', 'NO_ATTEMPT_TO_SYNC');

        PaymentAttempt::create([
            'payment_id' => $payment->id,
            'payment_gateway_id' => $this->gateway->id,
            'payment_channel_id' => $this->vaChannel->id,
            'gateway_order_id' => 'ATT-SYNC-001',
            'gateway_reference_id' => $tranId,
            'channel_code' => $this->vaChannel->code,
            'amount' => 150000,
            'currency' => 'IDR',
            'status' => PaymentAttemptStatus::PENDING,
            'instruction_type' => 'VA_NUMBER',
            'instruction_payload' => ['vaNumber' => '123456'],
            'expires_at' => now()->addHour(),
        ]);

        $this->postJson("/api/v1/admin/payments/{$payment->id}/sync")
            ->assertOk()
            ->assertJsonPath('data.status', 'PAID');

        $this->postJson("/api/v1/admin/payments/{$payment->id}/sync")
            ->assertStatus(409)
            ->assertJsonPath('errorCode', 'PAYMENT_ALREADY_PAID');
    }

    public function test_admin_gateway_webhooks_index_supports_filters_and_sorting(): void
    {
        Sanctum::actingAs($this->createUserWithRole('viewer'));

        GatewayWebhook::create([
            'gateway_code' => 'e2pay_default',
            'gateway_order_id' => 'ATT-WH-001',
            'signature_valid' => true,
            'headers' => ['content-type' => ['application/x-www-form-urlencoded']],
            'payload' => ['orderid' => 'ATT-WH-001'],
            'processing_status' => GatewayWebhookProcessingStatus::PROCESSED,
            'note' => null,
        ]);

        GatewayWebhook::create([
            'gateway_code' => 'e2pay_default',
            'gateway_order_id' => 'ATT-WH-002',
            'signature_valid' => false,
            'headers' => [],
            'payload' => ['orderid' => 'ATT-WH-002'],
            'processing_status' => GatewayWebhookProcessingStatus::FAILED,
            'note' => 'Invalid webhook signature',
        ]);

        $response = $this->getJson('/api/v1/admin/gateway-webhooks?gatewayCode=e2pay_default&processingStatus=FAILED&signatureValid=0&search=ATT-WH-002');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.gatewayOrderId', 'ATT-WH-002')
            ->assertJsonPath('data.data.0.signatureValid', false)
            ->assertJsonPath('data.data.0.processingStatus', 'FAILED');
    }
}
