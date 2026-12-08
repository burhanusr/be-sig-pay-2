<?php

namespace Modules\Payment\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Modules\Payment\Enums\PaymentAttemptStatus;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Events\PaymentStatusChanged;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentAttempt;
use Modules\Tenant\Models\Tenant;
use Modules\Vendor\Database\Seeders\VendorDatabaseSeeder;
use Modules\Vendor\Enums\VendorEnvironment;
use Modules\Vendor\Models\VendorAccount;
use Modules\Vendor\Models\VendorChannel;
use Tests\TestCase;

class HostedCheckoutApiTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private VendorAccount $simAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(VendorDatabaseSeeder::class);

        $this->simAccount = VendorAccount::query()
            ->where('environment', VendorEnvironment::SANDBOX->value)
            ->whereHas('vendor', fn ($q) => $q->where('code', 'simulator'))
            ->firstOrFail();

        $this->tenant = Tenant::create([
            'name' => 'LIMS App',
            'app_id' => 'lims-app',
            'sandbox_api_key' => 'pk_sbx_checkouttest12345678901234567',
            'sandbox_secret_key' => 'sk_sbx_checkoutsecret1234567890123456789012345',
            'sandbox_vendor_account_id' => $this->simAccount->id,
            'prod_api_key' => 'pk_live_checkouttest1234567890123456',
            'prod_secret_key' => 'sk_live_'.str_repeat('c', 48),
            'is_active' => true,
        ]);
    }

    public function test_get_checkout_returns_404_for_unknown_token(): void
    {
        $this->getJson('/api/v1/checkout/chk_unknown_token')
            ->assertStatus(404);
    }

    public function test_get_checkout_returns_payment_details_and_grouped_available_channels(): void
    {
        $payment = Payment::create([
            'tenant_id' => $this->tenant->id,
            'environment' => VendorEnvironment::SANDBOX->value,
            'reference_id' => 'PAY-01J000000000000000000001',
            'checkout_token' => 'chk_01J000000000000000000001',
            'idempotency_key' => 'idem-checkout-1',
            'external_order_id' => 'ORD-1001',
            'amount' => 150000,
            'currency' => 'IDR',
            'description' => 'Lab Test',
            'customer_name' => 'Budi',
            'customer_email' => 'budi@example.com',
            'status' => PaymentStatus::PENDING,
            'redirect_url' => 'https://lims.example.com/return',
            'expires_at' => now()->addMinutes(60),
        ]);

        $response = $this->getJson("/api/v1/checkout/{$payment->checkout_token}")
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.tenantName', 'LIMS App')
            ->assertJsonPath('data.referenceId', 'PAY-01J000000000000000000001')
            ->assertJsonPath('data.externalOrderId', 'ORD-1001')
            ->assertJsonPath('data.amount', 150000)
            ->assertJsonPath('data.currency', 'IDR')
            ->assertJsonPath('data.status', 'PENDING')
            ->assertJsonPath('data.redirectUrl', 'https://lims.example.com/return')
            ->assertJsonPath('data.isSandbox', true)
            ->assertJsonPath('data.activeAttempt', null);

        $groups = $response->json('data.availablePaymentChannels');
        $this->assertIsArray($groups);
        $this->assertNotEmpty($groups);
        $this->assertArrayHasKey('method', $groups[0]);
        $this->assertArrayHasKey('channels', $groups[0]);
    }

    public function test_get_checkout_lazily_expires_pending_payment_and_attempts_and_dispatches_event(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        $payment = Payment::create([
            'tenant_id' => $this->tenant->id,
            'environment' => VendorEnvironment::SANDBOX->value,
            'reference_id' => 'PAY-01J000000000000000000002',
            'checkout_token' => 'chk_01J000000000000000000002',
            'idempotency_key' => 'idem-checkout-2',
            'external_order_id' => 'ORD-1002',
            'amount' => 50000,
            'currency' => 'IDR',
            'customer_name' => 'Budi',
            'customer_email' => 'budi@example.com',
            'status' => PaymentStatus::PENDING,
            'expires_at' => now()->subMinute(),
        ]);

        $vendorChannel = VendorChannel::query()
            ->where('vendor_id', $this->simAccount->vendor_id)
            ->whereHas('paymentChannel', fn ($q) => $q->where('code', 'QRIS'))
            ->firstOrFail();

        $attempt = PaymentAttempt::create([
            'payment_id' => $payment->id,
            'attempt_id' => 'ATT-01J000000000000000000001',
            'vendor_order_id' => 'ATT-01J000000000000000000001',
            'vendor_account_id' => $this->simAccount->id,
            'vendor_channel_id' => $vendorChannel->id,
            'payment_channel_code' => 'QRIS',
            'status' => PaymentAttemptStatus::PENDING,
            'amount' => 50000,
            'currency' => 'IDR',
            'expires_at' => now()->subMinute(),
        ]);

        $this->getJson("/api/v1/checkout/{$payment->checkout_token}")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'EXPIRED');

        $this->assertSame(PaymentStatus::EXPIRED, $payment->fresh()->status);
        $this->assertSame(PaymentAttemptStatus::EXPIRED, $attempt->fresh()->status);

        Event::assertDispatched(PaymentStatusChanged::class, function (PaymentStatusChanged $event) use ($payment): bool {
            return $event->payment->id === $payment->id
                && $event->previousStatus === PaymentStatus::PENDING
                && $event->newStatus === PaymentStatus::EXPIRED;
        });
    }

    public function test_select_channel_returns_409_when_payment_is_expired_or_non_pending(): void
    {
        $expiredPayment = Payment::create([
            'tenant_id' => $this->tenant->id,
            'environment' => VendorEnvironment::SANDBOX->value,
            'reference_id' => 'PAY-01J000000000000000000003',
            'checkout_token' => 'chk_01J000000000000000000003',
            'idempotency_key' => 'idem-checkout-3',
            'external_order_id' => 'ORD-1003',
            'amount' => 50000,
            'currency' => 'IDR',
            'customer_name' => 'Budi',
            'customer_email' => 'budi@example.com',
            'status' => PaymentStatus::PENDING,
            'expires_at' => now()->subMinute(),
        ]);

        $this->postJson("/api/v1/checkout/{$expiredPayment->checkout_token}/attempts", [
            'paymentChannel' => 'QRIS',
        ])->assertStatus(409);

        $this->assertSame(PaymentStatus::EXPIRED, $expiredPayment->fresh()->status);

        $paidPayment = Payment::create([
            'tenant_id' => $this->tenant->id,
            'environment' => VendorEnvironment::SANDBOX->value,
            'reference_id' => 'PAY-01J000000000000000000004',
            'checkout_token' => 'chk_01J000000000000000000004',
            'idempotency_key' => 'idem-checkout-4',
            'external_order_id' => 'ORD-1004',
            'amount' => 50000,
            'currency' => 'IDR',
            'customer_name' => 'Budi',
            'customer_email' => 'budi@example.com',
            'status' => PaymentStatus::PAID,
            'expires_at' => now()->addMinutes(30),
        ]);

        $this->postJson("/api/v1/checkout/{$paidPayment->checkout_token}/attempts", [
            'paymentChannel' => 'QRIS',
        ])->assertStatus(409);
    }

    public function test_select_channel_creates_attempt_and_reuses_same_channel_idempotently(): void
    {
        $payment = Payment::create([
            'tenant_id' => $this->tenant->id,
            'environment' => VendorEnvironment::SANDBOX->value,
            'reference_id' => 'PAY-01J000000000000000000005',
            'checkout_token' => 'chk_01J000000000000000000005',
            'idempotency_key' => 'idem-checkout-5',
            'external_order_id' => 'ORD-1005',
            'amount' => 100000,
            'currency' => 'IDR',
            'customer_name' => 'Budi',
            'customer_email' => 'budi@example.com',
            'status' => PaymentStatus::PENDING,
            'expires_at' => now()->addMinutes(10),
        ]);

        $first = $this->postJson("/api/v1/checkout/{$payment->checkout_token}/attempts", [
            'paymentChannel' => 'QRIS',
        ])
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.activeAttempt.paymentChannel', 'QRIS')
            ->assertJsonPath('data.activeAttempt.status', 'PENDING');

        $firstAttemptId = $first->json('data.activeAttempt.vendorOrderId');
        $this->assertStringStartsWith('ATT-', $firstAttemptId);

        $second = $this->postJson("/api/v1/checkout/{$payment->checkout_token}/attempts", [
            'paymentChannel' => 'QRIS',
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.activeAttempt.vendorOrderId', $firstAttemptId);

        $this->assertSame(1, $payment->attempts()->count());
        $this->assertSame($firstAttemptId, $second->json('data.activeAttempt.vendorOrderId'));
    }

    public function test_select_channel_switches_channel_with_best_effort_cancel_and_credit_card_form_post(): void
    {
        $payment = Payment::create([
            'tenant_id' => $this->tenant->id,
            'environment' => VendorEnvironment::SANDBOX->value,
            'reference_id' => 'PAY-01J000000000000000000006',
            'checkout_token' => 'chk_01J000000000000000000006',
            'idempotency_key' => 'idem-checkout-6',
            'external_order_id' => 'ORD-1006',
            'amount' => 250000,
            'currency' => 'IDR',
            'customer_name' => 'Budi',
            'customer_email' => 'budi@example.com',
            'status' => PaymentStatus::PENDING,
            'expires_at' => now()->addMinutes(60),
        ]);

        $first = $this->postJson("/api/v1/checkout/{$payment->checkout_token}/attempts", [
            'paymentChannel' => 'QRIS',
        ])->assertStatus(200);
        $firstAttemptId = $first->json('data.activeAttempt.vendorOrderId');

        // Switch to CREDIT_CARD
        $second = $this->postJson("/api/v1/checkout/{$payment->checkout_token}/attempts", [
            'paymentChannel' => 'CREDIT_CARD',
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.activeAttempt.paymentChannel', 'CREDIT_CARD')
            ->assertJsonPath('data.activeAttempt.status', 'PENDING');

        $this->assertNotSame($firstAttemptId, $second->json('data.activeAttempt.vendorOrderId'));
        $instructionType = $second->json('data.activeAttempt.instruction.type');
        $this->assertContains($instructionType, ['FORM_POST', 'REDIRECT_URL']);

        $firstAttempt = PaymentAttempt::where('vendor_order_id', $firstAttemptId)->firstOrFail();
        $this->assertContains($firstAttempt->status, [PaymentAttemptStatus::CANCELLED, PaymentAttemptStatus::SUPERSEDED]);
    }

    public function test_simulate_transitions_sandbox_simulator_payment_to_paid_and_dispatches_event(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        $payment = Payment::create([
            'tenant_id' => $this->tenant->id,
            'environment' => VendorEnvironment::SANDBOX->value,
            'reference_id' => 'PAY-01J000000000000000000007',
            'checkout_token' => 'chk_01J000000000000000000007',
            'idempotency_key' => 'idem-checkout-7',
            'external_order_id' => 'ORD-1007',
            'amount' => 100000,
            'currency' => 'IDR',
            'customer_name' => 'Budi',
            'customer_email' => 'budi@example.com',
            'status' => PaymentStatus::PENDING,
            'expires_at' => now()->addMinutes(30),
        ]);

        $this->postJson("/api/v1/checkout/{$payment->checkout_token}/attempts", [
            'paymentChannel' => 'QRIS',
        ])->assertStatus(200);

        $this->postJson("/api/v1/checkout/{$payment->checkout_token}/simulate", [
            'status' => 'PAID',
        ])
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'PAID')
            ->assertJsonPath('data.activeAttempt.status', 'PAID');

        $this->assertSame(PaymentStatus::PAID, $payment->fresh()->status);

        Event::assertDispatched(PaymentStatusChanged::class, function (PaymentStatusChanged $event) use ($payment): bool {
            return $event->payment->id === $payment->id
                && $event->previousStatus === PaymentStatus::PENDING
                && $event->newStatus === PaymentStatus::PAID;
        });
    }

    public function test_simulate_rejects_production_with_403_and_missing_attempt_with_422(): void
    {
        $prodPayment = Payment::create([
            'tenant_id' => $this->tenant->id,
            'environment' => VendorEnvironment::PRODUCTION->value,
            'reference_id' => 'PAY-01J000000000000000000008',
            'checkout_token' => 'chk_01J000000000000000000008',
            'idempotency_key' => 'idem-checkout-8',
            'external_order_id' => 'ORD-1008',
            'amount' => 100000,
            'currency' => 'IDR',
            'customer_name' => 'Budi',
            'customer_email' => 'budi@example.com',
            'status' => PaymentStatus::PENDING,
            'expires_at' => now()->addMinutes(30),
        ]);

        $this->postJson("/api/v1/checkout/{$prodPayment->checkout_token}/simulate", [
            'status' => 'PAID',
        ])->assertStatus(403);

        $noAttemptPayment = Payment::create([
            'tenant_id' => $this->tenant->id,
            'environment' => VendorEnvironment::SANDBOX->value,
            'reference_id' => 'PAY-01J000000000000000000009',
            'checkout_token' => 'chk_01J000000000000000000009',
            'idempotency_key' => 'idem-checkout-9',
            'external_order_id' => 'ORD-1009',
            'amount' => 100000,
            'currency' => 'IDR',
            'customer_name' => 'Budi',
            'customer_email' => 'budi@example.com',
            'status' => PaymentStatus::PENDING,
            'expires_at' => now()->addMinutes(30),
        ]);

        $this->postJson("/api/v1/checkout/{$noAttemptPayment->checkout_token}/simulate", [
            'status' => 'FAILED',
        ])->assertStatus(422);
    }
}
