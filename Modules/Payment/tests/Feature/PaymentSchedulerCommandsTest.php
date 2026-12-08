<?php

namespace Modules\Payment\Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Modules\Payment\Enums\PaymentAnomalyFlag;
use Modules\Payment\Enums\PaymentAttemptStatus;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Events\PaymentStatusChanged;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentAttempt;
use Modules\Tenant\Models\Tenant;
use Modules\Vendor\Database\Seeders\VendorDatabaseSeeder;
use Modules\Vendor\Enums\VendorEnvironment;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorAccount;
use Modules\Vendor\Models\VendorChannel;
use Tests\TestCase;

class PaymentSchedulerCommandsTest extends TestCase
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

        $this->tenant = Tenant::create([
            'name' => 'Acme Corp',
            'app_id' => 'app_acme',
            'sandbox_api_key' => 'sbx_key_'.uniqid(),
            'sandbox_secret_key' => 'sbx_sec_'.uniqid(),
            'prod_api_key' => 'prd_key_'.uniqid(),
            'prod_secret_key' => 'prd_sec_'.uniqid(),
        ]);

        $this->simAccount = VendorAccount::query()
            ->where('environment', VendorEnvironment::SANDBOX->value)
            ->whereHas('vendor', fn ($q) => $q->where('code', 'simulator'))
            ->firstOrFail();
        $this->simChannel = VendorChannel::query()->where('vendor_id', $this->simAccount->vendor_id)->firstOrFail();

        $fiuuVendor = Vendor::query()->where('code', 'e2pay_fiuu')->firstOrFail();
        $this->fiuuAccount = VendorAccount::updateOrCreate(
            ['code' => 'e2pay_sandbox'],
            [
                'vendor_id' => $fiuuVendor->id,
                'name' => 'Fiuu Account',
                'environment' => VendorEnvironment::SANDBOX,
                'credentials' => [],
                'is_active' => true,
            ],
        );
        config([
            'vendor.accounts.e2pay_sandbox' => [
                'merchant_id' => 'fiuu_merchant',
                'verify_key' => 'fiuu_verify_key',
                'secret_key' => 'fiuu_secret_key',
            ],
        ]);
        $this->fiuuChannel = VendorChannel::query()->where('vendor_id', $fiuuVendor->id)->firstOrFail();
    }

    public function test_expire_stale_payments_command_expires_eligible_payments_and_attempts(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        $stalePayment = $this->createPayment(PaymentStatus::PENDING, now()->subMinutes(5));
        $stalePendingAttempt = $this->createAttempt($stalePayment, $this->simAccount, $this->simChannel, PaymentAttemptStatus::PENDING);
        $staleFailedAttempt = $this->createAttempt($stalePayment, $this->simAccount, $this->simChannel, PaymentAttemptStatus::FAILED);

        $futurePayment = $this->createPayment(PaymentStatus::PENDING, now()->addMinutes(30));
        $futureAttempt = $this->createAttempt($futurePayment, $this->simAccount, $this->simChannel, PaymentAttemptStatus::PENDING);

        $paidPayment = $this->createPayment(PaymentStatus::PAID, now()->subMinutes(10));

        $this->artisan('payments:expire-stale')
            ->assertSuccessful();

        $this->assertSame(PaymentStatus::EXPIRED, $stalePayment->fresh()->status);
        $this->assertSame(PaymentAttemptStatus::EXPIRED, $stalePendingAttempt->fresh()->status);
        $this->assertSame(PaymentAttemptStatus::FAILED, $staleFailedAttempt->fresh()->status);

        $this->assertSame(PaymentStatus::PENDING, $futurePayment->fresh()->status);
        $this->assertSame(PaymentAttemptStatus::PENDING, $futureAttempt->fresh()->status);
        $this->assertSame(PaymentStatus::PAID, $paidPayment->fresh()->status);

        Event::assertDispatchedTimes(PaymentStatusChanged::class, 1);
        Event::assertDispatched(PaymentStatusChanged::class, function (PaymentStatusChanged $event) use ($stalePayment): bool {
            return $event->payment->id === $stalePayment->id
                && $event->previousStatus === PaymentStatus::PENDING
                && $event->newStatus === PaymentStatus::EXPIRED;
        });
    }

    public function test_reconcile_pending_attempts_transitions_to_paid_via_e2pay_fiuu(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        Http::fake([
            '*/RMS/query/q_by_oid.php' => Http::response(
                $this->fiuuRequeryResponse('00', 'captured', '99887766', 'VORD-FIUU-PAID'),
                200,
            ),
        ]);

        $payment = $this->createPayment(PaymentStatus::PENDING, now()->addMinutes(30));
        $attempt = $this->createAttempt(
            $payment,
            $this->fiuuAccount,
            $this->fiuuChannel,
            PaymentAttemptStatus::PENDING,
            'VORD-FIUU-PAID',
            createdAt: now()->subMinutes(5),
        );

        $this->artisan('payments:reconcile-pending')
            ->assertSuccessful();

        $this->assertSame(PaymentStatus::PAID, $payment->fresh()->status);
        $this->assertNotNull($payment->fresh()->paid_at);
        $this->assertSame(PaymentAttemptStatus::PAID, $attempt->fresh()->status);
        $this->assertSame('99887766', $attempt->fresh()->vendor_reference_id);

        Event::assertDispatched(PaymentStatusChanged::class, function (PaymentStatusChanged $event) use ($payment): bool {
            return $event->payment->id === $payment->id
                && $event->previousStatus === PaymentStatus::PENDING
                && $event->newStatus === PaymentStatus::PAID;
        });
    }

    public function test_reconcile_pending_attempts_transitions_attempt_only_to_failed_and_expired(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        Http::fake([
            '*/RMS/query/q_by_oid.php' => Http::sequence()
                ->push($this->fiuuRequeryResponse('11', 'failed', '112233', 'VORD-FIUU-FAIL'), 200)
                ->push($this->fiuuRequeryResponse('22', 'expired', '445566', 'VORD-FIUU-EXP'), 200),
        ]);

        $payment1 = $this->createPayment(PaymentStatus::PENDING, now()->addMinutes(30));
        $attempt1 = $this->createAttempt(
            $payment1,
            $this->fiuuAccount,
            $this->fiuuChannel,
            PaymentAttemptStatus::PENDING,
            'VORD-FIUU-FAIL',
            createdAt: now()->subMinutes(5),
        );

        $payment2 = $this->createPayment(PaymentStatus::PENDING, now()->addMinutes(30));
        $attempt2 = $this->createAttempt(
            $payment2,
            $this->fiuuAccount,
            $this->fiuuChannel,
            PaymentAttemptStatus::PENDING,
            'VORD-FIUU-EXP',
            createdAt: now()->subMinutes(5),
        );

        $this->artisan('payments:reconcile-pending')
            ->assertSuccessful();

        $this->assertSame(PaymentAttemptStatus::FAILED, $attempt1->fresh()->status);
        $this->assertSame(PaymentStatus::PENDING, $payment1->fresh()->status);

        $this->assertSame(PaymentAttemptStatus::EXPIRED, $attempt2->fresh()->status);
        $this->assertSame(PaymentStatus::PENDING, $payment2->fresh()->status);

        Event::assertNotDispatched(PaymentStatusChanged::class);
    }

    public function test_reconcile_pending_attempts_handles_simulator_and_respects_age_and_grace_windows(): void
    {
        $tooYoungPayment = $this->createPayment(PaymentStatus::PENDING, now()->addMinutes(30));
        $tooYoungAttempt = $this->createAttempt(
            $tooYoungPayment,
            $this->simAccount,
            $this->simChannel,
            PaymentAttemptStatus::PENDING,
            'VORD-SIM-YOUNG',
            createdAt: now()->subSeconds(30),
        );

        $pastGracePayment = $this->createPayment(PaymentStatus::EXPIRED, now()->subMinutes(20));
        $pastGraceAttempt = $this->createAttempt(
            $pastGracePayment,
            $this->simAccount,
            $this->simChannel,
            PaymentAttemptStatus::PENDING,
            'VORD-SIM-OLD',
            createdAt: now()->subMinutes(40),
        );

        $eligiblePayment = $this->createPayment(PaymentStatus::PENDING, now()->addMinutes(30));
        $eligibleAttempt = $this->createAttempt(
            $eligiblePayment,
            $this->simAccount,
            $this->simChannel,
            PaymentAttemptStatus::PENDING,
            'VORD-SIM-ELIGIBLE',
            createdAt: now()->subMinutes(5),
        );

        $this->artisan('payments:reconcile-pending')
            ->assertSuccessful();

        $this->assertSame(PaymentAttemptStatus::PENDING, $tooYoungAttempt->fresh()->status);
        $this->assertSame(PaymentAttemptStatus::PENDING, $pastGraceAttempt->fresh()->status);
        $this->assertSame(PaymentAttemptStatus::PENDING, $eligibleAttempt->fresh()->status);
    }

    public function test_reconcile_pending_attempts_works_after_vendor_account_and_channel_deactivation(): void
    {
        Http::fake([
            '*/RMS/query/q_by_oid.php' => Http::response(
                $this->fiuuRequeryResponse('00', 'captured', '77665544', 'VORD-DEACTIVATED'),
                200,
            ),
        ]);

        $payment = $this->createPayment(PaymentStatus::PENDING, now()->addMinutes(30));
        $attempt = $this->createAttempt(
            $payment,
            $this->fiuuAccount,
            $this->fiuuChannel,
            PaymentAttemptStatus::PENDING,
            'VORD-DEACTIVATED',
            createdAt: now()->subMinutes(5),
        );

        // Deactivate vendor, vendor account, vendor channel, payment channel, and payment method
        $this->fiuuAccount->update(['is_active' => false]);
        $this->fiuuChannel->update(['is_active' => false]);
        $this->fiuuAccount->vendor()->update(['is_active' => false]);
        $this->fiuuChannel->paymentChannel()->update(['is_active' => false]);
        $this->fiuuChannel->paymentChannel->paymentMethod()->update(['is_active' => false]);

        $this->artisan('payments:reconcile-pending')
            ->assertSuccessful();

        $this->assertSame(PaymentStatus::PAID, $payment->fresh()->status);
        $this->assertSame(PaymentAttemptStatus::PAID, $attempt->fresh()->status);
    }

    public function test_reconcile_pending_attempts_isolates_per_attempt_errors(): void
    {
        Http::fake([
            '*/RMS/query/q_by_oid.php' => Http::sequence()
                ->push(['error' => 'Gateway timeout'], 500)
                ->push($this->fiuuRequeryResponse('00', 'captured', '33445566', 'VORD-RECOVERED'), 200),
        ]);

        $failingPayment = $this->createPayment(PaymentStatus::PENDING, now()->addMinutes(30));
        $failingAttempt = $this->createAttempt(
            $failingPayment,
            $this->fiuuAccount,
            $this->fiuuChannel,
            PaymentAttemptStatus::PENDING,
            'VORD-FAILING',
            createdAt: now()->subMinutes(6),
        );

        $succeedingPayment = $this->createPayment(PaymentStatus::PENDING, now()->addMinutes(30));
        $succeedingAttempt = $this->createAttempt(
            $succeedingPayment,
            $this->fiuuAccount,
            $this->fiuuChannel,
            PaymentAttemptStatus::PENDING,
            'VORD-RECOVERED',
            createdAt: now()->subMinutes(5),
        );

        $this->artisan('payments:reconcile-pending')
            ->assertSuccessful();

        $this->assertSame(PaymentStatus::PENDING, $failingPayment->fresh()->status);
        $this->assertSame(PaymentAttemptStatus::PENDING, $failingAttempt->fresh()->status);

        $this->assertSame(PaymentStatus::PAID, $succeedingPayment->fresh()->status);
        $this->assertSame(PaymentAttemptStatus::PAID, $succeedingAttempt->fresh()->status);
    }

    public function test_reconcile_marks_duplicate_and_late_payment_anomalies(): void
    {
        Http::fake([
            '*/RMS/query/q_by_oid.php' => Http::sequence()
                ->push($this->fiuuRequeryResponse('00', 'captured', '111111', 'VORD-DUP'), 200)
                ->push($this->fiuuRequeryResponse('00', 'captured', '222222', 'VORD-LATE'), 200),
        ]);

        $paidPayment = $this->createPayment(PaymentStatus::PAID, now()->addMinutes(30));
        $dupAttempt = $this->createAttempt(
            $paidPayment,
            $this->fiuuAccount,
            $this->fiuuChannel,
            PaymentAttemptStatus::PENDING,
            'VORD-DUP',
            createdAt: now()->subMinutes(5),
        );

        $expiredPayment = $this->createPayment(PaymentStatus::EXPIRED, now()->subMinutes(5));
        $lateAttempt = $this->createAttempt(
            $expiredPayment,
            $this->fiuuAccount,
            $this->fiuuChannel,
            PaymentAttemptStatus::PENDING,
            'VORD-LATE',
            createdAt: now()->subMinutes(10),
        );

        $this->artisan('payments:reconcile-pending')
            ->assertSuccessful();

        $this->assertSame(PaymentAttemptStatus::PAID, $dupAttempt->fresh()->status);
        $this->assertSame(PaymentAnomalyFlag::DUPLICATE_PAYMENT, $paidPayment->fresh()->anomaly_flag);

        $this->assertSame(PaymentAttemptStatus::PAID, $lateAttempt->fresh()->status);
        $this->assertSame(PaymentAnomalyFlag::LATE_PAYMENT, $expiredPayment->fresh()->anomaly_flag);
    }

    public function test_scheduler_registers_expire_stale_and_reconcile_pending_commands(): void
    {
        $events = collect(app(Schedule::class)->events());

        $expireEvent = $events->first(fn ($event): bool => str_contains((string) $event->command, 'payments:expire-stale'));
        $reconcileEvent = $events->first(fn ($event): bool => str_contains((string) $event->command, 'payments:reconcile-pending'));

        $this->assertNotNull($expireEvent, 'payments:expire-stale is not registered in Schedule');
        $this->assertSame('* * * * *', $expireEvent->expression);

        $this->assertNotNull($reconcileEvent, 'payments:reconcile-pending is not registered in Schedule');
        $this->assertSame('*/5 * * * *', $reconcileEvent->expression);
    }

    private function createPayment(PaymentStatus $status, Carbon $expiresAt): Payment
    {
        return Payment::create([
            'tenant_id' => $this->tenant->id,
            'environment' => VendorEnvironment::SANDBOX,
            'reference_id' => 'REF-'.uniqid(),
            'idempotency_key' => 'IDEM-'.uniqid(),
            'checkout_token' => 'CHK-'.uniqid(),
            'external_order_id' => 'ORD-'.uniqid(),
            'customer_name' => 'John Doe',
            'customer_email' => 'john@example.com',
            'customer_phone' => '+6281234567890',
            'amount' => 100000,
            'currency' => 'IDR',
            'status' => $status,
            'expires_at' => $expiresAt,
            'paid_at' => $status === PaymentStatus::PAID ? now() : null,
        ]);
    }

    private function createAttempt(
        Payment $payment,
        VendorAccount $account,
        VendorChannel $channel,
        PaymentAttemptStatus $status,
        ?string $vendorOrderId = null,
        ?Carbon $createdAt = null,
    ): PaymentAttempt {
        $attempt = PaymentAttempt::create([
            'payment_id' => $payment->id,
            'vendor_account_id' => $account->id,
            'vendor_channel_id' => $channel->id,
            'payment_channel_code' => $channel->paymentChannel->code,
            'attempt_number' => $payment->attempts()->count() + 1,
            'vendor_order_id' => $vendorOrderId ?? 'VORD-'.uniqid(),
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'status' => $status,
        ]);

        if ($createdAt !== null) {
            PaymentAttempt::query()->where('id', $attempt->id)->update(['created_at' => $createdAt]);
            $attempt->refresh();
        }

        return $attempt;
    }

    /**
     * @return array<string, string>
     */
    private function fiuuRequeryResponse(
        string $statCode,
        string $statName,
        string $tranId,
        string $orderId,
        string $amount = '100000.00',
    ): array {
        $domain = 'fiuu_merchant';
        $secretKey = 'fiuu_secret_key';

        return [
            'StatCode' => $statCode,
            'StatName' => $statName,
            'TranID' => $tranId,
            'OrderID' => $orderId,
            'Amount' => $amount,
            'Domain' => $domain,
            'VrfKey' => md5($amount.$secretKey.$domain.$tranId.$statCode),
        ];
    }
}
