<?php

namespace Modules\Payment\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Gateway\Data\GatewayStatusRequest;
use Modules\Gateway\Services\GatewayService;
use Modules\Payment\Enums\PaymentAnomalyFlag;
use Modules\Payment\Enums\PaymentAttemptStatus;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Events\PaymentStatusChanged;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentAttempt;

class ReconciliationService
{
    public function __construct(
        private readonly GatewayService $gatewayService,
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
            ->with(['payment', 'paymentGateway'])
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
                    'gateway_order_id' => $attempt->gateway_order_id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return $reconciledCount;
    }

    public function reconcileAttempt(PaymentAttempt $attempt): bool
    {
        $paymentGateway = $attempt->paymentGateway;
        $payment = $attempt->payment;

        if ($paymentGateway === null || $payment === null) {
            return false;
        }

        $adapter = $this->gatewayService->adapterFor($paymentGateway);
        $result = $adapter->checkStatus($paymentGateway, new GatewayStatusRequest(
            gatewayOrderId: (string) $attempt->gateway_order_id,
            gatewayReferenceId: $attempt->gateway_reference_id,
            amount: (int) $payment->amount,
        ), $payment->environment);

        $gatewayStatus = strtoupper(trim($result->status));

        if ($gatewayStatus === 'PENDING') {
            return false;
        }

        return DB::transaction(function () use ($payment, $attempt, $result, $gatewayStatus): bool {
            /** @var Payment $lockedPayment */
            $lockedPayment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            /** @var PaymentAttempt $lockedAttempt */
            $lockedAttempt = PaymentAttempt::query()->lockForUpdate()->findOrFail($attempt->id);

            if ($lockedAttempt->status !== PaymentAttemptStatus::PENDING) {
                return false;
            }

            $gatewayRef = $result->gatewayReferenceId ?? $lockedAttempt->gateway_reference_id;

            if ($gatewayStatus === 'PAID') {
                $now = now();

                if ($lockedPayment->status === PaymentStatus::PENDING) {
                    $lockedAttempt->update([
                        'status' => PaymentAttemptStatus::PAID,
                        'gateway_reference_id' => $gatewayRef,
                        'paid_at' => $now,
                    ]);

                    $lockedPayment->update([
                        'status' => PaymentStatus::PAID,
                        'paid_at' => $now,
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
                        'gateway_reference_id' => $gatewayRef,
                        'paid_at' => $now,
                    ]);

                    $lockedPayment->update([
                        'anomaly_flag' => PaymentAnomalyFlag::DUPLICATE_PAYMENT,
                    ]);

                    return true;
                }

                $lockedAttempt->update([
                    'status' => PaymentAttemptStatus::PAID,
                    'gateway_reference_id' => $gatewayRef,
                    'paid_at' => $now,
                ]);

                $lockedPayment->update([
                    'anomaly_flag' => PaymentAnomalyFlag::LATE_PAYMENT,
                ]);

                return true;
            }

            if (in_array($gatewayStatus, ['FAILED', 'EXPIRED', 'CANCELLED'], true)) {
                $lockedAttempt->update([
                    'status' => PaymentAttemptStatus::from($gatewayStatus),
                    'gateway_reference_id' => $gatewayRef,
                ]);

                return true;
            }

            return false;
        });
    }
}
