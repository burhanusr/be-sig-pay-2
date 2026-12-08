<?php

namespace Modules\Payment\Services;

use App\Exceptions\BusinessException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Payment\Enums\PaymentAttemptStatus;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Events\PaymentStatusChanged;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentAttempt;
use Modules\Vendor\Data\VendorCancelRequest;
use Modules\Vendor\Data\VendorChargeRequest;
use Modules\Vendor\Enums\VendorCode;
use Modules\Vendor\Enums\VendorEnvironment;
use Modules\Vendor\Models\VendorChannel;
use Modules\Vendor\Services\VendorService;
use Throwable;

class HostedCheckoutService
{
    public function __construct(
        private readonly VendorRoutingService $routingService,
        private readonly VendorService $vendorService,
    ) {}

    /**
     * Load the hosted checkout view for a payment token.
     *
     * @return array{payment: Payment, availablePaymentChannels: array<int, array<string, mixed>>}
     */
    public function getCheckout(string $checkoutToken): array
    {
        $payment = Payment::query()
            ->with(['tenant', 'latestAttempt'])
            ->where('checkout_token', $checkoutToken)
            ->first();

        if ($payment === null) {
            throw new BusinessException('Checkout session not found.', 404, 'NOT_FOUND');
        }

        $payment = $this->expireIfNeeded($payment);

        $vendorAccount = $this->routingService->resolve(
            $payment->tenant,
            $payment->environment,
            $payment->amount,
            null,
            $payment->metadata ?? [],
        );

        $vendorChannels = $this->vendorService->getAvailableChannelsForAccount($vendorAccount, $payment->amount);

        return [
            'payment' => $payment,
            'availablePaymentChannels' => $this->groupChannelsByMethod($vendorChannels),
        ];
    }

    /**
     * Select or switch a payment channel on a hosted checkout session.
     *
     * @param  array<string, mixed>  $dto
     * @return array{payment: Payment, availablePaymentChannels: array<int, array<string, mixed>>}
     */
    public function selectChannel(string $checkoutToken, array $dto): array
    {
        $paymentChannelCode = $dto['paymentChannel'];
        $payment = Payment::query()
            ->with(['tenant', 'latestAttempt'])
            ->where('checkout_token', $checkoutToken)
            ->first();

        if ($payment === null) {
            throw new BusinessException('Checkout session not found.', 404, 'NOT_FOUND');
        }

        $payment = $this->expireIfNeeded($payment);

        if ($payment->status === PaymentStatus::EXPIRED) {
            throw new BusinessException('Payment has expired.', 409, 'PAYMENT_EXPIRED');
        }

        if ($payment->status !== PaymentStatus::PENDING) {
            throw new BusinessException(
                "Payment in status {$payment->status->value} cannot accept channel selection.",
                409,
                'PAYMENT_NOT_PENDING',
            );
        }

        $vendorAccount = $this->routingService->resolve(
            $payment->tenant,
            $payment->environment,
            $payment->amount,
            $paymentChannelCode,
            $payment->metadata ?? [],
        );

        $availableChannels = $this->vendorService->getAvailableChannelsForAccount($vendorAccount, $payment->amount);
        $groupedChannels = $this->groupChannelsByMethod($availableChannels);

        $activeAttempt = $payment->latestAttempt;
        if (
            $activeAttempt !== null
            && $activeAttempt->status === PaymentAttemptStatus::PENDING
            && $activeAttempt->payment_channel_code === $paymentChannelCode
            && ($activeAttempt->expires_at === null || now()->lt($activeAttempt->expires_at))
        ) {
            return [
                'payment' => $payment,
                'availablePaymentChannels' => $groupedChannels,
            ];
        }

        $vendorChannel = $this->vendorService->resolveVendorChannel($vendorAccount, $paymentChannelCode, $payment->amount);

        if ($activeAttempt !== null && $activeAttempt->status === PaymentAttemptStatus::PENDING) {
            $activeAttempt->loadMissing(['vendorAccount.vendor', 'vendorChannel']);
            $this->cancelPendingAttemptBestEffort($activeAttempt);
        }

        $attemptId = 'ATT-'.(string) Str::ulid();
        $attemptExpiresAt = $this->computeAttemptExpiresAt($payment->expires_at, $vendorChannel->default_expiry_minutes);

        $chargeRequest = new VendorChargeRequest(
            vendorOrderId: $attemptId,
            amount: $payment->amount,
            currency: $payment->currency,
            description: $payment->description ?? "Payment {$payment->reference_id}",
            customerName: $payment->customer_name,
            customerEmail: $payment->customer_email,
            customerPhone: $payment->customer_phone,
            callbackUrl: url('/api/v1/webhooks/'.$vendorAccount->vendor->code->value),
            returnUrl: $payment->redirect_url,
            expiresAt: $attemptExpiresAt,
            metadata: $payment->metadata ?? [],
        );

        $adapter = $this->vendorService->adapterFor($vendorAccount);
        $vendorResponse = $adapter->charge($vendorAccount, $vendorChannel, $chargeRequest);

        $finalExpiresAt = $attemptExpiresAt;
        if ($vendorResponse->expiresAt !== null && $vendorResponse->expiresAt->lt($finalExpiresAt)) {
            $finalExpiresAt = $vendorResponse->expiresAt;
        }

        PaymentAttempt::create([
            'payment_id' => $payment->id,
            'attempt_id' => $attemptId,
            'vendor_order_id' => $attemptId,
            'vendor_account_id' => $vendorAccount->id,
            'vendor_channel_id' => $vendorChannel->id,
            'payment_channel_code' => $paymentChannelCode,
            'status' => PaymentAttemptStatus::PENDING,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'vendor_reference_id' => $vendorResponse->vendorReferenceId,
            'instruction_type' => $vendorResponse->instructionType,
            'instruction_payload' => $vendorResponse->instructionPayload,
            'raw_response_payload' => $vendorResponse->rawResponse,
            'expires_at' => $finalExpiresAt,
        ]);

        return [
            'payment' => $payment->fresh(['tenant', 'latestAttempt']),
            'availablePaymentChannels' => $groupedChannels,
        ];
    }

    /**
     * Simulate PAID or FAILED outcome for a sandbox simulator payment.
     *
     * @return array{payment: Payment, availablePaymentChannels: array<int, array<string, mixed>>}
     */
    public function simulate(string $checkoutToken, array $dto): array
    {
        $targetStatus = $dto['status'];
        $payment = Payment::query()
            ->with(['tenant', 'latestAttempt.vendorAccount.vendor'])
            ->where('checkout_token', $checkoutToken)
            ->first();

        if ($payment === null) {
            throw new BusinessException('Checkout session not found.', 404, 'NOT_FOUND');
        }

        $payment = $this->expireIfNeeded($payment);

        if ($payment->status === PaymentStatus::EXPIRED) {
            throw new BusinessException('Payment has expired.', 409, 'PAYMENT_EXPIRED');
        }

        if ($payment->status !== PaymentStatus::PENDING) {
            throw new BusinessException(
                "Payment in status {$payment->status->value} cannot be simulated.",
                409,
                'PAYMENT_NOT_PENDING',
            );
        }

        if ($payment->environment !== VendorEnvironment::SANDBOX) {
            throw new BusinessException('Simulation is only allowed in sandbox environment.', 403, 'SIMULATE_NOT_ALLOWED');
        }

        $activeAttempt = $payment->latestAttempt;
        if ($activeAttempt === null || $activeAttempt->status !== PaymentAttemptStatus::PENDING) {
            throw new BusinessException('No active pending attempt to simulate.', 422, 'NO_ACTIVE_ATTEMPT');
        }

        if ($activeAttempt->vendorAccount?->vendor?->code !== VendorCode::SIMULATOR) {
            throw new BusinessException('Simulation is only allowed for simulator vendor.', 403, 'SIMULATE_NOT_ALLOWED');
        }

        $newPaymentStatus = PaymentStatus::from($targetStatus);
        $newAttemptStatus = PaymentAttemptStatus::from($targetStatus);

        $updatedPayment = DB::transaction(function () use ($payment, $activeAttempt, $newPaymentStatus, $newAttemptStatus): Payment {
            $lockedPayment = Payment::query()
                ->where('id', $payment->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedAttempt = PaymentAttempt::query()
                ->where('id', $activeAttempt->id)
                ->lockForUpdate()
                ->firstOrFail();

            $previousStatus = $lockedPayment->status;

            $lockedAttempt->update([
                'status' => $newAttemptStatus,
                'completed_at' => $newAttemptStatus === PaymentAttemptStatus::PAID ? now() : null,
            ]);

            $lockedPayment->update([
                'status' => $newPaymentStatus,
                'paid_at' => $newPaymentStatus === PaymentStatus::PAID ? now() : null,
            ]);

            DB::afterCommit(function () use ($lockedPayment, $previousStatus, $newPaymentStatus): void {
                PaymentStatusChanged::dispatch($lockedPayment->fresh(), $previousStatus, $newPaymentStatus);
            });

            return $lockedPayment->fresh(['tenant', 'latestAttempt']);
        });

        $vendorAccount = $this->routingService->resolve(
            $updatedPayment->tenant,
            $updatedPayment->environment,
            $updatedPayment->amount,
            null,
            $updatedPayment->metadata ?? [],
        );

        $availableChannels = $this->vendorService->getAvailableChannelsForAccount($vendorAccount, $updatedPayment->amount);

        return [
            'payment' => $updatedPayment,
            'availablePaymentChannels' => $this->groupChannelsByMethod($availableChannels),
        ];
    }

    /**
     * Group available vendor channels by PaymentMethod, preserving sort order.
     *
     * @param  Collection<int, VendorChannel>  $vendorChannels
     * @return array<int, array<string, mixed>>
     */
    private function groupChannelsByMethod(Collection $vendorChannels): array
    {
        $grouped = [];

        foreach ($vendorChannels as $vendorChannel) {
            $channel = $vendorChannel->paymentChannel;
            $method = $channel->paymentMethod;

            if (!isset($grouped[$method->code])) {
                $grouped[$method->code] = [
                    'method' => [
                        'code' => $method->code,
                        'name' => $method->name,
                        'sortOrder' => $method->sort_order,
                    ],
                    'channels' => [],
                ];
            }

            $grouped[$method->code]['channels'][] = [
                'code' => $channel->code,
                'name' => $channel->name,
                'minAmount' => $vendorChannel->min_amount,
                'maxAmount' => $vendorChannel->max_amount,
                'defaultExpiryMinutes' => $vendorChannel->default_expiry_minutes,
                'sortOrder' => $channel->sort_order,
            ];
        }

        return array_values($grouped);
    }

    private function expireIfNeeded(Payment $payment): Payment
    {
        if ($payment->status !== PaymentStatus::PENDING || $payment->expires_at === null || now()->lt($payment->expires_at)) {
            return $payment;
        }

        return DB::transaction(function () use ($payment): Payment {
            $locked = Payment::query()
                ->where('id', $payment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== PaymentStatus::PENDING || $locked->expires_at === null || now()->lt($locked->expires_at)) {
                return $locked->load(['tenant', 'latestAttempt']);
            }

            $previousStatus = $locked->status;

            PaymentAttempt::query()
                ->where('payment_id', $locked->id)
                ->where('status', PaymentAttemptStatus::PENDING->value)
                ->update(['status' => PaymentAttemptStatus::EXPIRED->value]);

            $locked->update([
                'status' => PaymentStatus::EXPIRED,
            ]);

            DB::afterCommit(function () use ($locked, $previousStatus): void {
                PaymentStatusChanged::dispatch($locked->fresh(), $previousStatus, PaymentStatus::EXPIRED);
            });

            return $locked->fresh(['tenant', 'latestAttempt']);
        });
    }

    private function cancelPendingAttemptBestEffort(PaymentAttempt $attempt): void
    {
        try {
            $adapter = $this->vendorService->adapterFor($attempt->vendorAccount);
            $cancelResponse = $adapter->cancel(
                $attempt->vendorAccount,
                new VendorCancelRequest(
                    vendorOrderId: $attempt->vendor_order_id,
                    vendorReferenceId: $attempt->vendor_reference_id,
                    paymentChannelCode: $attempt->payment_channel_code,
                    amount: $attempt->amount,
                    vendorChannelCode: $attempt->vendorChannel?->vendor_channel_code,
                ),
            );

            $attempt->update([
                'status' => $cancelResponse->cancelled ? PaymentAttemptStatus::CANCELLED : PaymentAttemptStatus::SUPERSEDED,
                'cancelled_at' => now(),
            ]);
        } catch (Throwable) {
            $attempt->update([
                'status' => PaymentAttemptStatus::SUPERSEDED,
                'cancelled_at' => now(),
            ]);
        }
    }

    private function computeAttemptExpiresAt(?Carbon $paymentExpiresAt, int $defaultExpiryMinutes): Carbon
    {
        $channelExpiry = now()->addMinutes($defaultExpiryMinutes);

        if ($paymentExpiresAt !== null && $paymentExpiresAt->lt($channelExpiry)) {
            return $paymentExpiresAt;
        }

        return $channelExpiry;
    }
}
