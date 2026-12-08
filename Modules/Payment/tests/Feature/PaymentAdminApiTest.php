<?php

namespace Modules\Payment\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Enums\UserRole;
use Modules\Auth\Models\User;
use Modules\Payment\Enums\CallbackProcessingStatus;
use Modules\Payment\Enums\PaymentAnomalyFlag;
use Modules\Payment\Enums\PaymentAttemptStatus;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentAttempt;
use Modules\Payment\Models\VendorCallback;
use Modules\Tenant\Models\Tenant;
use Modules\Vendor\Database\Seeders\VendorDatabaseSeeder;
use Modules\Vendor\Enums\VendorEnvironment;
use Modules\Vendor\Models\VendorAccount;
use Modules\Vendor\Models\VendorChannel;
use Tests\TestCase;

class PaymentAdminApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(VendorDatabaseSeeder::class);
    }

    private function createUser(UserRole $role, bool $isActive = true): User
    {
        return User::create([
            'name' => 'Test '.$role->value,
            'email' => $role->value.($isActive ? '' : '.inactive').'@sigpay.id',
            'password' => 'Password@123!',
            'role' => $role,
            'is_active' => $isActive,
            'auth_provider' => 'local_rbac',
        ]);
    }

    private function createTenant(string $appId = 'lims-app', bool $isActive = true): Tenant
    {
        return Tenant::create([
            'name' => 'Tenant '.$appId,
            'app_id' => $appId,
            'sandbox_api_key' => 'sbx_key_'.$appId,
            'sandbox_secret_key' => 'sbx_secret_'.$appId,
            'prod_api_key' => 'prd_key_'.$appId,
            'prod_secret_key' => 'prd_secret_'.$appId,
            'is_active' => $isActive,
        ]);
    }

    public function test_admin_payments_index_supports_pagination_search_filters_and_sorting(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::VIEWER));

        $tenantA = $this->createTenant('tenant-a');
        $tenantB = $this->createTenant('tenant-b');

        $payment1 = Payment::create([
            'tenant_id' => $tenantA->id,
            'environment' => VendorEnvironment::SANDBOX,
            'reference_id' => 'PAY-ALPHA-001',
            'external_order_id' => 'ORD-ALPHA-001',
            'idempotency_key' => 'idem-1',
            'checkout_token' => 'chk-1',
            'amount' => 10000,
            'currency' => 'IDR',
            'status' => PaymentStatus::PENDING,
            'anomaly_flag' => PaymentAnomalyFlag::NONE,
            'customer_name' => 'Alice',
            'customer_email' => 'alice@example.com',
            'customer_phone' => '08123456789',
            'expires_at' => now()->addMinutes(30),
        ]);

        Payment::create([
            'tenant_id' => $tenantB->id,
            'environment' => VendorEnvironment::PRODUCTION,
            'reference_id' => 'PAY-BETA-002',
            'external_order_id' => 'ORD-BETA-002',
            'idempotency_key' => 'idem-2',
            'checkout_token' => 'chk-2',
            'amount' => 50000,
            'currency' => 'IDR',
            'status' => PaymentStatus::PAID,
            'anomaly_flag' => PaymentAnomalyFlag::LATE_PAYMENT_AFTER_EXPIRY,
            'customer_name' => 'Bob',
            'customer_email' => 'bob@example.com',
            'customer_phone' => '08123456780',
            'expires_at' => now()->addMinutes(30),
            'paid_at' => now(),
        ]);

        $response = $this->getJson('/api/v1/admin/payments?tenantId='.$tenantA->id.'&environment=sandbox&status=PENDING&anomalyFlag=NONE&search=ALPHA&sortField=amount&sortDirection=asc&perPage=10');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $payment1->id)
            ->assertJsonPath('data.data.0.referenceId', 'PAY-ALPHA-001')
            ->assertJsonPath('data.data.0.tenant.id', $tenantA->id)
            ->assertJsonPath('data.data.0.tenant.appId', 'tenant-a')
            ->assertJsonStructure([
                'data' => [
                    'data',
                    'links',
                    'meta',
                ],
            ]);
    }

    public function test_admin_payments_show_returns_detail_with_attempts_and_404_for_unknown_uuid(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::VIEWER));

        $tenant = $this->createTenant('tenant-show');
        $vendorAccount = VendorAccount::query()->firstOrFail();
        $vendorChannel = VendorChannel::query()->where('vendor_id', $vendorAccount->vendor_id)->firstOrFail();

        $payment = Payment::create([
            'tenant_id' => $tenant->id,
            'environment' => VendorEnvironment::SANDBOX,
            'reference_id' => 'PAY-SHOW-001',
            'external_order_id' => 'ORD-SHOW-001',
            'idempotency_key' => 'idem-show-1',
            'checkout_token' => 'chk-show-1',
            'amount' => 25000,
            'currency' => 'IDR',
            'status' => PaymentStatus::PENDING,
            'anomaly_flag' => PaymentAnomalyFlag::NONE,
            'customer_name' => 'Charlie',
            'customer_email' => 'charlie@example.com',
            'customer_phone' => '08123456781',
            'expires_at' => now()->addMinutes(30),
        ]);

        PaymentAttempt::create([
            'payment_id' => $payment->id,
            'vendor_account_id' => $vendorAccount->id,
            'vendor_channel_id' => $vendorChannel->id,
            'payment_channel_code' => 'QRIS',
            'vendor_order_id' => 'VORD-SHOW-001',
            'amount' => 25000,
            'status' => PaymentAttemptStatus::PENDING,
            'expires_at' => now()->addMinutes(15),
        ]);

        $response = $this->getJson('/api/v1/admin/payments/'.$payment->id);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $payment->id)
            ->assertJsonPath('data.tenant.id', $tenant->id)
            ->assertJsonCount(1, 'data.attempts')
            ->assertJsonPath('data.attempts.0.vendorOrderId', 'VORD-SHOW-001')
            ->assertJsonPath('data.attempts.0.vendorAccount.id', $vendorAccount->id)
            ->assertJsonPath('data.attempts.0.vendorAccount.vendor.code', $vendorAccount->vendor->code->value)
            ->assertJsonMissingPath('data.attempts.0.vendorAccount.credentials');

        $this->getJson('/api/v1/admin/payments/00000000-0000-0000-0000-000000000000')
            ->assertNotFound();
    }

    public function test_admin_can_create_sandbox_demo_payment_and_viewer_is_forbidden(): void
    {
        $tenant = $this->createTenant('tenant-demo');

        Sanctum::actingAs($this->createUser(UserRole::VIEWER));
        $this->postJson('/api/v1/admin/payments/demo', [
            'tenantId' => $tenant->id,
            'amount' => 15000,
        ])->assertForbidden();

        Sanctum::actingAs($this->createUser(UserRole::OPERATOR));
        $response = $this->postJson('/api/v1/admin/payments/demo', [
            'tenantId' => $tenant->id,
            'amount' => 15000,
            'externalOrderId' => 'DEMO-ORD-001',
            'customer' => [
                'name' => 'Demo User',
                'email' => 'demo@sigpay.id',
                'phone' => '08123456789',
            ],
            'redirectUrl' => 'https://sandbox.sigpay.id/return',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.tenantId', $tenant->id)
            ->assertJsonPath('data.environment', 'sandbox')
            ->assertJsonPath('data.amount', 15000)
            ->assertJsonPath('data.externalOrderId', 'DEMO-ORD-001')
            ->assertJsonPath('data.status', 'PENDING');

        $this->assertNotEmpty($response->json('data.checkoutUrl'));
    }

    public function test_admin_manual_sync_handles_success_and_error_states_and_rbac(): void
    {
        $tenant = $this->createTenant('tenant-sync');
        $vendorAccount = VendorAccount::query()->firstOrFail();
        $vendorChannel = VendorChannel::query()->where('vendor_id', $vendorAccount->vendor_id)->firstOrFail();

        $paidPayment = Payment::create([
            'tenant_id' => $tenant->id,
            'environment' => VendorEnvironment::SANDBOX,
            'reference_id' => 'PAY-SYNC-PAID',
            'external_order_id' => 'ORD-SYNC-PAID',
            'idempotency_key' => 'idem-sync-paid',
            'checkout_token' => 'chk-sync-paid',
            'amount' => 10000,
            'currency' => 'IDR',
            'status' => PaymentStatus::PAID,
            'anomaly_flag' => PaymentAnomalyFlag::NONE,
            'customer_name' => 'Paid User',
            'customer_email' => 'paid@example.com',
            'customer_phone' => '08123456789',
            'expires_at' => now()->addMinutes(30),
            'paid_at' => now(),
        ]);

        $noAttemptPayment = Payment::create([
            'tenant_id' => $tenant->id,
            'environment' => VendorEnvironment::SANDBOX,
            'reference_id' => 'PAY-SYNC-NONE',
            'external_order_id' => 'ORD-SYNC-NONE',
            'idempotency_key' => 'idem-sync-none',
            'checkout_token' => 'chk-sync-none',
            'amount' => 10000,
            'currency' => 'IDR',
            'status' => PaymentStatus::PENDING,
            'anomaly_flag' => PaymentAnomalyFlag::NONE,
            'customer_name' => 'No Attempt User',
            'customer_email' => 'none@example.com',
            'customer_phone' => '08123456789',
            'expires_at' => now()->addMinutes(30),
        ]);

        $pendingPayment = Payment::create([
            'tenant_id' => $tenant->id,
            'environment' => VendorEnvironment::SANDBOX,
            'reference_id' => 'PAY-SYNC-PEND',
            'external_order_id' => 'ORD-SYNC-PEND',
            'idempotency_key' => 'idem-sync-pend',
            'checkout_token' => 'chk-sync-pend',
            'amount' => 10000,
            'currency' => 'IDR',
            'status' => PaymentStatus::PENDING,
            'anomaly_flag' => PaymentAnomalyFlag::NONE,
            'customer_name' => 'Pending User',
            'customer_email' => 'pend@example.com',
            'customer_phone' => '08123456789',
            'expires_at' => now()->addMinutes(30),
        ]);

        PaymentAttempt::create([
            'payment_id' => $pendingPayment->id,
            'vendor_account_id' => $vendorAccount->id,
            'vendor_channel_id' => $vendorChannel->id,
            'payment_channel_code' => 'QRIS',
            'vendor_order_id' => 'VORD-SYNC-PEND',
            'amount' => 10000,
            'status' => PaymentAttemptStatus::PENDING,
            'expires_at' => now()->addMinutes(15),
        ]);

        Sanctum::actingAs($this->createUser(UserRole::VIEWER));
        $this->postJson('/api/v1/admin/payments/'.$pendingPayment->id.'/sync')
            ->assertForbidden();

        Sanctum::actingAs($this->createUser(UserRole::OPERATOR));

        $this->postJson('/api/v1/admin/payments/'.$paidPayment->id.'/sync')
            ->assertStatus(409)
            ->assertJsonPath('errorCode', 'PAYMENT_ALREADY_PAID');

        $this->postJson('/api/v1/admin/payments/'.$noAttemptPayment->id.'/sync')
            ->assertStatus(422)
            ->assertJsonPath('errorCode', 'NO_ATTEMPT_TO_SYNC');

        $this->postJson('/api/v1/admin/payments/'.$pendingPayment->id.'/sync')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $pendingPayment->id);
    }

    public function test_admin_vendor_callbacks_index_supports_filters_sorting_and_inactive_user_is_blocked(): void
    {
        $inactiveUser = $this->createUser(UserRole::SUPER_ADMIN, false);
        Sanctum::actingAs($inactiveUser);
        $this->getJson('/api/v1/admin/vendor-callbacks')->assertForbidden();

        Sanctum::actingAs($this->createUser(UserRole::VIEWER));

        $callback1 = VendorCallback::create([
            'vendor_code' => 'midtrans',
            'vendor_order_id' => 'VORD-CB-001',
            'vendor_reference_id' => 'VREF-CB-001',
            'headers' => ['x-signature' => 'sig1'],
            'payload' => ['order_id' => 'VORD-CB-001'],
            'signature_valid' => true,
            'processing_status' => CallbackProcessingStatus::PROCESSED,
            'processed_at' => now(),
        ]);

        VendorCallback::create([
            'vendor_code' => 'xendit',
            'vendor_order_id' => 'VORD-CB-002',
            'headers' => [],
            'payload' => ['external_id' => 'VORD-CB-002'],
            'signature_valid' => false,
            'processing_status' => CallbackProcessingStatus::FAILED,
            'error_message' => 'Invalid signature',
        ]);

        $response = $this->getJson('/api/v1/admin/vendor-callbacks?vendorCode=midtrans&processingStatus=PROCESSED&signatureValid=1&search=CB-001&sortField=createdAt&sortDirection=asc&perPage=10');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $callback1->id)
            ->assertJsonPath('data.data.0.vendorCode', 'midtrans')
            ->assertJsonPath('data.data.0.vendorOrderId', 'VORD-CB-001')
            ->assertJsonPath('data.data.0.signatureValid', true)
            ->assertJsonPath('data.data.0.processingStatus', 'PROCESSED');
    }
}
