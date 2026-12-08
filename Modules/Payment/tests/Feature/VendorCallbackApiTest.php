<?php

namespace Modules\Payment\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Modules\Payment\Enums\CallbackProcessingStatus;
use Modules\Payment\Enums\PaymentAnomalyFlag;
use Modules\Payment\Enums\PaymentAttemptStatus;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Events\PaymentStatusChanged;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentAttempt;
use Modules\Payment\Models\VendorCallback;
use Modules\Tenant\Models\Tenant;
use Modules\Vendor\Database\Seeders\VendorDatabaseSeeder;
use Modules\Vendor\Enums\VendorEnvironment;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorAccount;
use Modules\Vendor\Models\VendorChannel;
use Tests\TestCase;

class VendorCallbackApiTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private VendorAccount $simAccount;

    private VendorAccount $fiuuAccount;

    private VendorChannel $simChannel;

    private VendorChannel $fiuuChannel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(VendorDatabaseSeeder::class);

        $this->simAccount = VendorAccount::query()
            ->where('environment', VendorEnvironment::SANDBOX->value)
            ->whereHas('vendor', fn ($q) => $q->where('code', 'simulator'))
            ->firstOrFail();

        config(['vendor.accounts.simulator_sandbox.webhook_secret' => 'sim_webhook_secret']);

        $fiuuVendor = Vendor::query()->where('code', 'e2pay_fiuu')->firstOrFail();

        $this->fiuuAccount = VendorAccount::updateOrCreate(
            ['code' => 'e2pay_sandbox'],
            [
                'vendor_id' => $fiuuVendor->id,
                'name' => 'Fiuu Sandbox',
                'environment' => VendorEnvironment::SANDBOX,
                'credentials' => [],
                'is_active' => true,
            ],
        );
        config([
            'vendor.accounts.e2pay_sandbox' => [
                'merchant_id' => 'TEST_MERCHANT',
                'verify_key' => 'verify_key_123',
                'secret_key' => 'secret_key_123',
            ],
        ]);

        $this->simChannel = VendorChannel::query()
            ->where('vendor_id', $this->simAccount->vendor_id)
            ->firstOrFail();

        $this->fiuuChannel = VendorChannel::query()
            ->where('vendor_id', $this->fiuuAccount->vendor_id)
            ->firstOrFail();

        $this->tenant = Tenant::create([
            'name' => 'LIMS App',
            'app_id' => 'lims-app',
            'sandbox_api_key' => 'pk_sbx_callbacktest12345678901234567',
            'sandbox_secret_key' => 'sk_sbx_callbacksecret1234567890123456789012345',
            'sandbox_vendor_account_id' => $this->simAccount->id,
            'prod_api_key' => 'pk_live_callbacktest1234567890123456',
            'prod_secret_key' => 'sk_live_'.str_repeat('v', 48),
            'default_sandbox_redirect_url' => 'https://tenant.example.test/sandbox/done',
            'is_active' => true,
        ]);
    }

    public function test_simulator_paid_callback_transitions_pending_payment_to_paid(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        [$payment, $attempt] = $this->createPaymentWithAttempt(
            account: $this->simAccount,
            channel: $this->simChannel,
            vendorOrderId: 'SIM-ORD-1001',
        );

        $payload = [
            'vendorOrderId' => 'SIM-ORD-1001',
            'vendorReferenceId' => 'SIM-REF-1001',
            'status' => 'PAID',
            'amount' => 150000,
            'currency' => 'IDR',
        ];
        $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha256', $rawBody, 'sim_webhook_secret');

        $response = $this->postJson('/api/v1/callbacks/vendors/simulator', $payload, [
            'X-Simulator-Signature' => $signature,
        ]);

        $response->assertStatus(200)
            ->assertJson(['received' => true]);

        $payment->refresh();
        $attempt->refresh();

        $this->assertSame(PaymentStatus::PAID, $payment->status);
        $this->assertNotNull($payment->paid_at);
        $this->assertSame(PaymentAttemptStatus::PAID, $attempt->status);
        $this->assertSame('SIM-REF-1001', $attempt->vendor_reference_id);

        $callback = VendorCallback::query()->where('vendor_order_id', 'SIM-ORD-1001')->firstOrFail();
        $this->assertSame(CallbackProcessingStatus::PROCESSED, $callback->processing_status);
        $this->assertTrue($callback->signature_valid);
        $this->assertSame($attempt->id, $callback->payment_attempt_id);
        $this->assertSame($this->simAccount->id, $callback->vendor_account_id);

        Event::assertDispatched(PaymentStatusChanged::class, function (PaymentStatusChanged $event) use ($payment): bool {
            return $event->payment->id === $payment->id
                && $event->previousStatus === PaymentStatus::PENDING
                && $event->newStatus === PaymentStatus::PAID;
        });
    }

    public function test_fiuu_nbcb_1_returns_cbtoken_mpstatok_and_transitions_to_paid(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        [$payment, $attempt] = $this->createPaymentWithAttempt(
            account: $this->fiuuAccount,
            channel: $this->fiuuChannel,
            vendorOrderId: 'FIUU-ORD-1001',
        );

        $payload = $this->buildFiuuPayload('FIUU-ORD-1001', 'FIUU-TRAN-1', '00', '150000', 'IDR', '1');

        $response = $this->post('/api/v1/callbacks/vendors/e2pay_fiuu', $payload);

        $response->assertStatus(200)
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertSee('CBTOKEN:MPSTATOK');

        $this->assertSame(PaymentStatus::PAID, $payment->fresh()->status);
        $this->assertSame(PaymentAttemptStatus::PAID, $attempt->fresh()->status);
    }

    public function test_fiuu_nbcb_2_sends_treq_1_postback_acknowledgement(): void
    {
        Http::fake([
            '*' => Http::response('OK', 200),
        ]);

        [$payment, $attempt] = $this->createPaymentWithAttempt(
            account: $this->fiuuAccount,
            channel: $this->fiuuChannel,
            vendorOrderId: 'FIUU-ORD-1002',
        );

        $payload = $this->buildFiuuPayload('FIUU-ORD-1002', 'FIUU-TRAN-2', '00', '150000', 'IDR', '2');

        $response = $this->post('/api/v1/callbacks/vendors/e2pay_fiuu', $payload);

        $response->assertStatus(200);
        $this->assertSame(PaymentStatus::PAID, $payment->fresh()->status);

        Http::assertSent(function ($request): bool {
            return $request['orderid'] === 'FIUU-ORD-1002'
                && (int) $request['treq'] === 1;
        });
    }

    public function test_unknown_vendor_code_is_audited_as_failed_and_returns_404(): void
    {
        $response = $this->postJson('/api/v1/callbacks/vendors/unknown_vendor', [
            'vendorOrderId' => 'ORD-1',
        ]);

        $response->assertStatus(404);

        $callback = VendorCallback::query()->where('vendor_code', 'unknown_vendor')->firstOrFail();
        $this->assertSame(CallbackProcessingStatus::FAILED, $callback->processing_status);
    }

    public function test_unmatched_vendor_order_id_is_audited_as_ignored(): void
    {
        $response = $this->postJson('/api/v1/callbacks/vendors/simulator', [
            'vendorOrderId' => 'NON-EXISTENT-ORD',
            'status' => 'PAID',
        ]);

        $response->assertStatus(200);

        $callback = VendorCallback::query()->where('vendor_order_id', 'NON-EXISTENT-ORD')->firstOrFail();
        $this->assertSame(CallbackProcessingStatus::IGNORED, $callback->processing_status);
    }

    public function test_cross_vendor_callback_is_rejected_and_audited_as_failed(): void
    {
        [$payment] = $this->createPaymentWithAttempt(
            account: $this->fiuuAccount,
            channel: $this->fiuuChannel,
            vendorOrderId: 'FIUU-CROSS-1',
        );

        $response = $this->postJson('/api/v1/callbacks/vendors/simulator', [
            'vendorOrderId' => 'FIUU-CROSS-1',
            'status' => 'PAID',
        ]);

        $response->assertStatus(400);
        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);

        $callback = VendorCallback::query()->where('vendor_order_id', 'FIUU-CROSS-1')->firstOrFail();
        $this->assertSame(CallbackProcessingStatus::FAILED, $callback->processing_status);
    }

    public function test_invalid_signature_is_rejected_and_audited_as_failed(): void
    {
        [$payment] = $this->createPaymentWithAttempt(
            account: $this->simAccount,
            channel: $this->simChannel,
            vendorOrderId: 'SIM-BAD-SIG',
        );

        $response = $this->postJson('/api/v1/callbacks/vendors/simulator', [
            'vendorOrderId' => 'SIM-BAD-SIG',
            'status' => 'PAID',
            'amount' => 150000,
            'currency' => 'IDR',
        ], [
            'X-Simulator-Signature' => 'invalid-signature',
        ]);

        $response->assertStatus(400);
        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);

        $callback = VendorCallback::query()->where('vendor_order_id', 'SIM-BAD-SIG')->firstOrFail();
        $this->assertSame(CallbackProcessingStatus::FAILED, $callback->processing_status);
        $this->assertFalse($callback->signature_valid);
    }

    public function test_amount_mismatch_is_rejected_and_audited_as_failed(): void
    {
        [$payment] = $this->createPaymentWithAttempt(
            account: $this->simAccount,
            channel: $this->simChannel,
            vendorOrderId: 'SIM-AMT-MISMATCH',
        );

        $payload = [
            'vendorOrderId' => 'SIM-AMT-MISMATCH',
            'status' => 'PAID',
            'amount' => 1000,
            'currency' => 'IDR',
        ];
        $signature = hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), 'sim_webhook_secret');

        $response = $this->postJson('/api/v1/callbacks/vendors/simulator', $payload, [
            'X-Simulator-Signature' => $signature,
        ]);

        $response->assertStatus(400);
        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);

        $callback = VendorCallback::query()->where('vendor_order_id', 'SIM-AMT-MISMATCH')->firstOrFail();
        $this->assertSame(CallbackProcessingStatus::FAILED, $callback->processing_status);
    }

    public function test_paid_callback_for_superseded_attempt_transitions_pending_payment_to_paid(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        [$payment, $attempt] = $this->createPaymentWithAttempt(
            account: $this->simAccount,
            channel: $this->simChannel,
            vendorOrderId: 'SIM-SUP-1',
            attemptStatus: PaymentAttemptStatus::SUPERSEDED,
        );

        $payload = [
            'vendorOrderId' => 'SIM-SUP-1',
            'status' => 'PAID',
            'amount' => 150000,
            'currency' => 'IDR',
        ];
        $signature = hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), 'sim_webhook_secret');

        $this->postJson('/api/v1/callbacks/vendors/simulator', $payload, [
            'X-Simulator-Signature' => $signature,
        ])->assertStatus(200);

        $this->assertSame(PaymentStatus::PAID, $payment->fresh()->status);
        $this->assertSame(PaymentAttemptStatus::PAID, $attempt->fresh()->status);
        Event::assertDispatched(PaymentStatusChanged::class);
    }

    public function test_duplicate_paid_callback_for_same_attempt_is_idempotent(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        [$payment] = $this->createPaymentWithAttempt(
            account: $this->simAccount,
            channel: $this->simChannel,
            vendorOrderId: 'SIM-DUP-SAME',
            paymentStatus: PaymentStatus::PAID,
            attemptStatus: PaymentAttemptStatus::PAID,
        );

        $payload = [
            'vendorOrderId' => 'SIM-DUP-SAME',
            'status' => 'PAID',
            'amount' => 150000,
            'currency' => 'IDR',
        ];
        $signature = hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), 'sim_webhook_secret');

        $this->postJson('/api/v1/callbacks/vendors/simulator', $payload, [
            'X-Simulator-Signature' => $signature,
        ])->assertStatus(200);

        $callback = VendorCallback::query()->where('vendor_order_id', 'SIM-DUP-SAME')->firstOrFail();
        $this->assertSame(CallbackProcessingStatus::DUPLICATE, $callback->processing_status);
        Event::assertNotDispatched(PaymentStatusChanged::class);
    }

    public function test_paid_callback_for_different_attempt_when_already_paid_sets_duplicate_payment_anomaly(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        [$payment, $secondAttempt] = $this->createPaymentWithAttempt(
            account: $this->simAccount,
            channel: $this->simChannel,
            vendorOrderId: 'SIM-DUP-DIFF',
            paymentStatus: PaymentStatus::PAID,
            attemptStatus: PaymentAttemptStatus::SUPERSEDED,
        );

        $payload = [
            'vendorOrderId' => 'SIM-DUP-DIFF',
            'status' => 'PAID',
            'amount' => 150000,
            'currency' => 'IDR',
        ];
        $signature = hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), 'sim_webhook_secret');

        $this->postJson('/api/v1/callbacks/vendors/simulator', $payload, [
            'X-Simulator-Signature' => $signature,
        ])->assertStatus(200);

        $this->assertSame(PaymentStatus::PAID, $payment->fresh()->status);
        $this->assertSame(PaymentAnomalyFlag::DUPLICATE_PAYMENT, $payment->fresh()->anomaly_flag);
        $this->assertSame(PaymentAttemptStatus::PAID, $secondAttempt->fresh()->status);
        Event::assertNotDispatched(PaymentStatusChanged::class);
    }

    public function test_paid_callback_for_expired_payment_sets_late_payment_anomaly_and_preserves_status(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        [$payment, $attempt] = $this->createPaymentWithAttempt(
            account: $this->simAccount,
            channel: $this->simChannel,
            vendorOrderId: 'SIM-LATE-1',
            paymentStatus: PaymentStatus::EXPIRED,
            attemptStatus: PaymentAttemptStatus::PENDING,
        );

        $payload = [
            'vendorOrderId' => 'SIM-LATE-1',
            'status' => 'PAID',
            'amount' => 150000,
            'currency' => 'IDR',
        ];
        $signature = hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), 'sim_webhook_secret');

        $this->postJson('/api/v1/callbacks/vendors/simulator', $payload, [
            'X-Simulator-Signature' => $signature,
        ])->assertStatus(200);

        $this->assertSame(PaymentStatus::EXPIRED, $payment->fresh()->status);
        $this->assertSame(PaymentAnomalyFlag::LATE_PAYMENT, $payment->fresh()->anomaly_flag);
        $this->assertSame(PaymentAttemptStatus::PAID, $attempt->fresh()->status);
        Event::assertNotDispatched(PaymentStatusChanged::class);
    }

    public function test_failed_callback_updates_only_attempt_and_keeps_payment_pending(): void
    {
        [$payment, $attempt] = $this->createPaymentWithAttempt(
            account: $this->simAccount,
            channel: $this->simChannel,
            vendorOrderId: 'SIM-FAIL-1',
        );

        $payload = [
            'vendorOrderId' => 'SIM-FAIL-1',
            'status' => 'FAILED',
            'amount' => 150000,
            'currency' => 'IDR',
        ];
        $signature = hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), 'sim_webhook_secret');

        $this->postJson('/api/v1/callbacks/vendors/simulator', $payload, [
            'X-Simulator-Signature' => $signature,
        ])->assertStatus(200);

        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);
        $this->assertSame(PaymentAttemptStatus::FAILED, $attempt->fresh()->status);
    }

    public function test_return_endpoint_redirects_with_303_to_payment_redirect_url_when_final(): void
    {
        Http::fake(['*' => Http::response('OK', 200)]);

        [$payment] = $this->createPaymentWithAttempt(
            account: $this->fiuuAccount,
            channel: $this->fiuuChannel,
            vendorOrderId: 'FIUU-RET-1',
            redirectUrl: 'https://merchant.example.test/thank-you',
        );

        $payload = $this->buildFiuuPayload('FIUU-RET-1', 'FIUU-TRAN-RET', '00', '150000', 'IDR', '2');

        $response = $this->post('/api/v1/callbacks/vendors/e2pay_fiuu/return', $payload);

        $response->assertStatus(303)
            ->assertRedirect('https://merchant.example.test/thank-you');

        $this->assertSame(PaymentStatus::PAID, $payment->fresh()->status);
    }

    public function test_get_return_endpoint_redirects_with_303_to_checkout_when_pending(): void
    {
        [$payment] = $this->createPaymentWithAttempt(
            account: $this->fiuuAccount,
            channel: $this->fiuuChannel,
            vendorOrderId: 'FIUU-RET-PENDING',
        );

        $payload = $this->buildFiuuPayload('FIUU-RET-PENDING', 'FIUU-TRAN-P', '22', '150000', 'IDR', '2');

        $response = $this->get('/api/v1/callbacks/vendors/e2pay_fiuu/return?'.http_build_query($payload));

        $response->assertStatus(303);
        $location = (string) $response->headers->get('Location');
        $this->assertStringEndsWith('/'.$payment->checkout_token, $location);
    }

    /**
     * @return array<string, string>
     */
    private function buildFiuuPayload(
        string $orderId,
        string $tranId,
        string $status,
        string $amount,
        string $currency,
        string $nbcb,
    ): array {
        $domain = 'TEST_MERCHANT';
        $secretKey = 'secret_key_123';
        $appCode = 'APP01';
        $payDate = '2026-12-08 10:00:00';

        $key0 = md5($tranId.$orderId.$status.$domain.$amount.$currency);
        $skey = md5($payDate.$domain.$key0.$appCode.$secretKey);

        return [
            'tranID' => $tranId,
            'orderid' => $orderId,
            'status' => $status,
            'domain' => $domain,
            'amount' => $amount,
            'currency' => $currency,
            'appcode' => $appCode,
            'paydate' => $payDate,
            'skey' => $skey,
            'nbcb' => $nbcb,
        ];
    }

    /**
     * @return array{0: Payment, 1: PaymentAttempt}
     */
    private function createPaymentWithAttempt(
        VendorAccount $account,
        VendorChannel $channel,
        string $vendorOrderId,
        PaymentStatus $paymentStatus = PaymentStatus::PENDING,
        PaymentAttemptStatus $attemptStatus = PaymentAttemptStatus::PENDING,
        int $amount = 150000,
        string $currency = 'IDR',
        ?string $redirectUrl = null,
    ): array {
        $payment = Payment::create([
            'tenant_id' => $this->tenant->id,
            'environment' => VendorEnvironment::SANDBOX,
            'reference_id' => 'PAY-'.uniqid(),
            'external_order_id' => 'EXT-'.uniqid(),
            'idempotency_key' => 'idem-'.uniqid(),
            'checkout_token' => 'chk_'.uniqid(),
            'amount' => $amount,
            'currency' => $currency,
            'customer_name' => 'Test Customer',
            'customer_email' => 'customer@example.test',
            'customer_phone' => '081234567890',
            'status' => $paymentStatus,
            'redirect_url' => $redirectUrl,
            'expires_at' => now()->addMinutes(30),
        ]);

        $attempt = PaymentAttempt::create([
            'payment_id' => $payment->id,
            'vendor_account_id' => $account->id,
            'vendor_channel_id' => $channel->id,
            'payment_channel_code' => $channel->payment_channel_code ?? 'QRIS',
            'attempt_number' => 1,
            'vendor_order_id' => $vendorOrderId,
            'amount' => $amount,
            'status' => $attemptStatus,
        ]);

        return [$payment, $attempt];
    }
}
