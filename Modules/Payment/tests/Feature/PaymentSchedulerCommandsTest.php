<?php

namespace Modules\Payment\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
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
use Tests\TestCase;

class PaymentSchedulerCommandsTest extends TestCase
{
    use RefreshDatabase;

    private PaymentGateway $gateway;

    private PaymentChannel $vaChannel;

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
        $this->vaChannel = PaymentChannel::query()
            ->where('payment_gateway_id', $this->gateway->id)
            ->where('code', 'E2PAY_BCA_VA')
            ->firstOrFail();

        $this->tenant = Tenant::create([
            'name' => 'SIG Connect',
            'app_id' => 'sig-connect',
            'environment' => Environment::SANDBOX,
            'payment_gateway_id' => $this->gateway->id,
            'api_key' => 'sig_schedulertest123456789012345678',
            'secret_key' => 'sk_schedulersecret1234567890123456789012345678',
            'redirect_url' => 'https://connect.sig.co.id/payment/result',
            'is_active' => true,
        ]);
    }

    public function test_expire_stale_payments_command_expires_past_due_pending_payments_and_attempts(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        $stalePayment = Payment::create([
            'tenant_id' => $this->tenant->id,
            'payment_gateway_id' => $this->gateway->id,
            'environment' => Environment::SANDBOX,
            'reference_id' => 'PAY-STALE-001',
            'external_order_id' => 'ORD-STALE-001',
            'idempotency_key' => 'idem-stale-1',
            'idempotency_hash' => hash('sha256', 'idem-stale-1'),
            'checkout_token' => bin2hex(random_bytes(32)),
            'amount' => 100000,
            'currency' => 'IDR',
            'status' => PaymentStatus::PENDING,
            'customer_name' => 'Budi',
            'customer_email' => 'budi@example.com',
            'customer_phone' => '081299887766',
            'redirect_url' => 'https://connect.sig.co.id/payment/result',
            'expires_at' => now()->subMinutes(5),
        ]);

        $staleAttempt = PaymentAttempt::create([
            'payment_id' => $stalePayment->id,
            'payment_gateway_id' => $this->gateway->id,
            'payment_channel_id' => $this->vaChannel->id,
            'gateway_order_id' => 'ATT-STALE-001',
            'channel_code' => $this->vaChannel->code,
            'amount' => 100000,
            'currency' => 'IDR',
            'status' => PaymentAttemptStatus::PENDING,
            'instruction_type' => 'VA_NUMBER',
            'instruction_payload' => ['vaNumber' => '123456'],
            'expires_at' => now()->subMinutes(5),
        ]);

        $freshPayment = Payment::create([
            'tenant_id' => $this->tenant->id,
            'payment_gateway_id' => $this->gateway->id,
            'environment' => Environment::SANDBOX,
            'reference_id' => 'PAY-FRESH-001',
            'external_order_id' => 'ORD-FRESH-001',
            'idempotency_key' => 'idem-fresh-1',
            'idempotency_hash' => hash('sha256', 'idem-fresh-1'),
            'checkout_token' => bin2hex(random_bytes(32)),
            'amount' => 100000,
            'currency' => 'IDR',
            'status' => PaymentStatus::PENDING,
            'customer_name' => 'Siti',
            'customer_email' => 'siti@example.com',
            'customer_phone' => '081299887755',
            'redirect_url' => 'https://connect.sig.co.id/payment/result',
            'expires_at' => now()->addHour(),
        ]);

        $this->artisan('payments:expire-stale')
            ->expectsOutputToContain('Expired 1 stale payment(s).')
            ->assertExitCode(0);

        $this->assertSame(PaymentStatus::EXPIRED, $stalePayment->fresh()->status);
        $this->assertSame(PaymentAttemptStatus::EXPIRED, $staleAttempt->fresh()->status);
        $this->assertSame(PaymentStatus::PENDING, $freshPayment->fresh()->status);

        Event::assertDispatched(PaymentStatusChanged::class, function (PaymentStatusChanged $event) use ($stalePayment): bool {
            return $event->payment->id === $stalePayment->id
                && $event->previousStatus === PaymentStatus::PENDING
                && $event->newStatus === PaymentStatus::EXPIRED;
        });
    }

    public function test_reconcile_pending_attempts_command_queries_gateway_and_transitions_paid_attempts(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        $amount = '150000.00';
        $tranId = '987654';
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
            'tenant_id' => $this->tenant->id,
            'payment_gateway_id' => $this->gateway->id,
            'environment' => Environment::SANDBOX,
            'reference_id' => 'PAY-RECON-001',
            'external_order_id' => 'ORD-RECON-001',
            'idempotency_key' => 'idem-recon-1',
            'idempotency_hash' => hash('sha256', 'idem-recon-1'),
            'checkout_token' => bin2hex(random_bytes(32)),
            'amount' => 150000,
            'currency' => 'IDR',
            'status' => PaymentStatus::PENDING,
            'customer_name' => 'Budi',
            'customer_email' => 'budi@example.com',
            'customer_phone' => '081299887766',
            'redirect_url' => 'https://connect.sig.co.id/payment/result',
            'expires_at' => now()->addHour(),
        ]);

        $attempt = PaymentAttempt::create([
            'payment_id' => $payment->id,
            'payment_gateway_id' => $this->gateway->id,
            'payment_channel_id' => $this->vaChannel->id,
            'gateway_order_id' => 'ATT-RECON-001',
            'gateway_reference_id' => $tranId,
            'channel_code' => $this->vaChannel->code,
            'amount' => 150000,
            'currency' => 'IDR',
            'status' => PaymentAttemptStatus::PENDING,
            'instruction_type' => 'VA_NUMBER',
            'instruction_payload' => ['vaNumber' => '123456'],
            'expires_at' => now()->addHour(),
        ]);

        $attempt->forceFill(['created_at' => now()->subMinutes(10)])->save();

        $this->artisan('payments:reconcile-pending')
            ->expectsOutputToContain('Reconciled 1 pending payment attempt(s).')
            ->assertExitCode(0);

        $this->assertSame(PaymentStatus::PAID, $payment->fresh()->status);
        $this->assertSame(PaymentAttemptStatus::PAID, $attempt->fresh()->status);
        $this->assertNotNull($attempt->fresh()->paid_at);

        Event::assertDispatched(PaymentStatusChanged::class, function (PaymentStatusChanged $event) use ($payment): bool {
            return $event->payment->id === $payment->id
                && $event->previousStatus === PaymentStatus::PENDING
                && $event->newStatus === PaymentStatus::PAID;
        });
    }
}
