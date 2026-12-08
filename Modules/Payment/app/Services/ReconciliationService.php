<?php

namespace Modules\Payment\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Payment\Enums\PaymentAnomalyFlag;
use Modules\Payment\Enums\PaymentAttemptStatus;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Events\PaymentStatusChanged;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentAttempt;
use Modules\Vendor\Data\VendorStatusRequest;
use Modules\Vendor\Services\VendorService;

class ReconciliationService
{
    public function __construct(
        private readonly VendorService $vendorService,
    ) {}

    public function expireStalePayments(): int
    {
        $paymentIds = Payment::query()
            ->where('status', PaymentStatus::PENDING)
            ->where('expires_at', '<=', now())
            ->pluck('id');

        $expiredCount = 0;

        foreach ($paymentIds as $paymentId) {
            $expired = DB::transaction(function () use ($paymentId): bool {
                /** @var Payment|null $lockedPayment */
                $lockedPayment = Payment::query()->lockForUpdate()->find($paymentId);

                if ($lockedPayment === null
                    || $lockedPayment->status !== PaymentStatus::PENDING
                    || $lockedPayment->expires_at === null
                    || $lockedPayment->expires_at->isFuture()
                ) {
                    return false;
                }

                $lockedPayment->update([
                    'status' => PaymentStatus::EXPIRED,
                ]);

                PaymentAttempt::query()
                    ->where('payment_id', $lockedPayment->id)
                    ->where('status', PaymentAttemptStatus::PENDING)
                    ->lockForUpdate()
                    ->update([
                        'status' => PaymentAttemptStatus::EXPIRED,
                    ]);

                DB::afterCommit(function () use ($lockedPayment): void {
                    PaymentStatusChanged::dispatch(
                        $lockedPayment->fresh(),
                        PaymentStatus::PENDING,
                        PaymentStatus::EXPIRED,
                    );
                });

                return true;
            });

            if ($expired) {
                $expiredCount++;
            }
        }

        return $expiredCount;
    }

    public function reconcilePendingAttempts(): int
    {
        $minAgeMinutes = (int) config('sigpay.reconciliation.min_age_minutes', 2);
        $graceMinutes = (int) config('sigpay.reconciliation.post_expiry_grace_minutes', 15);

        $attempts = PaymentAttempt::query()
            ->with(['payment', 'vendorAccount.vendor'])
            ->where('status', PaymentAttemptStatus::PENDING)
            ->where('created_at', '<=', now()->subMinutes($minAgeMinutes))
            ->whereHas('payment', function ($query) use ($graceMinutes): void {
                $query->where('expires_at', '>=', now()->subMinutes($graceMinutes));
            })
            ->get();

        $reconciledCount = 0;

        foreach ($attempts as $attempt) {
            try {
                if ($this->reconcileAttempt($attempt)) {
                    $reconciledCount++;
                }
            } catch (\Throwable $exception) {
                Log::warning('Payment attempt reconciliation failed', [
                    'payment_attempt_id' => $attempt->id,
                    'payment_id' => $attempt->payment_id,
                    'vendor_order_id' => $attempt->vendor_order_id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return $reconciledCount;
    }

    public function reconcileAttempt(PaymentAttempt $attempt): bool
    {
        $account = $attempt->vendorAccount;
        $payment = $attempt->payment;

        if ($account === null || $payment === null) {
            return false;
        }

        $adapter = $this->vendorService->adapterFor($account);
        $result = $adapter->checkStatus($account, new VendorStatusRequest(
            vendorOrderId: (string) $attempt->vendor_order_id,
            vendorReferenceId: $attempt->vendor_reference_id,
            amount: (int) $payment->amount,
            currency: (string) $payment->currency,
        ));

        $vendorStatus = strtoupper(trim($result->status));

        if ($vendorStatus === 'PENDING') {
            return false;
        }

        return DB::transaction(function () use ($payment, $attempt, $result, $vendorStatus): bool {
            /** @var Payment $lockedPayment */
            $lockedPayment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            /** @var PaymentAttempt $lockedAttempt */
            $lockedAttempt = PaymentAttempt::query()->lockForUpdate()->findOrFail($attempt->id);

            if ($lockedAttempt->status !== PaymentAttemptStatus::PENDING) {
                return false;
            }

            $vendorRef = $result->vendorReferenceId ?? $lockedAttempt->vendor_reference_id;

            if ($vendorStatus === 'PAID') {
                if ($lockedPayment->status === PaymentStatus::PENDING) {
                    $lockedAttempt->update([
                        'status' => PaymentAttemptStatus::PAID,
                        'vendor_reference_id' => $vendorRef,
                    ]);

                    $lockedPayment->update([
                        'status' => PaymentStatus::PAID,
                        'paid_at' => now(),
                    ]);

                    DB::afterCommit(function () use ($lockedPayment): void {
                        PaymentStatusChanged::dispatch(
                            $lockedPayment->fresh(),
                            PaymentStatus::PENDING,
                            PaymentStatus::PAID,
                        );
                    });

                    return true;
                }

                if ($lockedPayment->status === PaymentStatus::PAID) {
                    $lockedAttempt->update([
                        'status' => PaymentAttemptStatus::PAID,
                        'vendor_reference_id' => $vendorRef,
                    ]);

                    $lockedPayment->update([
                        'anomaly_flag' => PaymentAnomalyFlag::DUPLICATE_PAYMENT,
                    ]);

                    return true;
                }

                $lockedAttempt->update([
                    'status' => PaymentAttemptStatus::PAID,
                    'vendor_reference_id' => $vendorRef,
                ]);

                $lockedPayment->update([
                    'anomaly_flag' => PaymentAnomalyFlag::LATE_PAYMENT,
                ]);

                return true;
            }

            if (in_array($vendorStatus, ['FAILED', 'EXPIRED', 'CANCELLED'], true)) {
                $lockedAttempt->update([
                    'status' => PaymentAttemptStatus::from($vendorStatus),
                    'vendor_reference_id' => $vendorRef,
                ]);

                return true;
            }

            return false;
        });
    }
}
