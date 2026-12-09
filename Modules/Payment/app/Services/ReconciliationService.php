<?php

namespace Modules\Payment\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Gateway\Data\GatewayStatusRequest;
use Modules\Gateway\Services\GatewayService;
use Modules\Payment\Enums\PaymentAnomalyFlag;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Events\PaymentStatusChanged;
use Modules\Payment\Models\Payment;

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

    public function reconcilePendingPayments(): int
    {
        $minAgeMinutes = (int) config('sigpay.reconciliation.min_age_minutes', 2);
        $graceMinutes = (int) config('sigpay.reconciliation.post_expiry_grace_minutes', 15);

        $payments = Payment::query()
            ->with(['paymentGateway'])
            ->where('status', PaymentStatus::PENDING)
            ->whereNotNull('channel_code')
            ->where('created_at', '<=', now()->subMinutes($minAgeMinutes))
            ->where('expires_at', '>=', now()->subMinutes($graceMinutes))
            ->get();

        $reconciledCount = 0;

        foreach ($payments as $payment) {
            try {
                if ($this->reconcilePayment($payment)) {
                    $reconciledCount++;
                }
            } catch (\Throwable $exception) {
                Log::warning('Payment reconciliation failed', [
                    'payment_id' => $payment->id,
                    'reference_id' => $payment->reference_id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return $reconciledCount;
    }

    public function reconcilePayment(Payment $payment): bool
    {
        $paymentGateway = $payment->paymentGateway;

        if ($paymentGateway === null) {
            return false;
        }

        $adapter = $this->gatewayService->adapterFor($paymentGateway);
        $result = $adapter->checkStatus($paymentGateway, new GatewayStatusRequest(
            gatewayOrderId: (string) $payment->reference_id,
            gatewayReferenceId: $payment->gateway_reference_id,
            amount: (int) $payment->amount,
        ), $payment->environment);

        $gatewayStatus = strtoupper(trim($result->status));

        if ($gatewayStatus === 'PENDING') {
            return false;
        }

        return DB::transaction(function () use ($payment, $result, $gatewayStatus): bool {
            /** @var Payment $lockedPayment */
            $lockedPayment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            $gatewayRef = $result->gatewayReferenceId ?? $lockedPayment->gateway_reference_id;

            if ($gatewayStatus === 'PAID') {
                $now = now();

                if ($lockedPayment->status === PaymentStatus::PENDING) {
                    $lockedPayment->update([
                        'status' => PaymentStatus::PAID,
                        'gateway_reference_id' => $gatewayRef,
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
                    return false;
                }

                $lockedPayment->update([
                    'anomaly_flag' => PaymentAnomalyFlag::LATE_PAYMENT,
                ]);

                return true;
            }

            if (in_array($gatewayStatus, ['FAILED', 'EXPIRED', 'CANCELLED'], true)
                && $lockedPayment->status === PaymentStatus::PENDING) {
                $targetStatus = PaymentStatus::from($gatewayStatus);

                $lockedPayment->update([
                    'status' => $targetStatus,
                    'gateway_reference_id' => $gatewayRef,
                ]);

                DB::afterCommit(function () use ($lockedPayment, $targetStatus): void {
                    PaymentStatusChanged::dispatch(
                        $lockedPayment->fresh(),
                        PaymentStatus::PENDING,
                        $targetStatus,
                    );
                });

                return true;
            }

            return false;
        });
    }
}
