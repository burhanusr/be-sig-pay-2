<?php

namespace Modules\Payment\Services;

use App\Exceptions\BusinessException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Gateway\Data\GatewayCancelRequest;
use Modules\Gateway\Data\GatewayChargeRequest;
use Modules\Gateway\Models\PaymentChannel;
use Modules\Gateway\Services\GatewayService;
use Modules\Payment\Enums\PaymentAttemptStatus;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Events\PaymentStatusChanged;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentAttempt;
use Throwable;

class HostedCheckoutService
{
    public function __construct(
        private readonly GatewayService $gatewayService,
    ) {}

    /**
     * Load the hosted checkout view for a payment token.
     *
     * @return array{payment: Payment, availablePaymentChannels: array<int, array<string, mixed>>}
     */
    public function getCheckout(string $checkoutToken): array
    {
        $payment = Payment::query()
            ->with(['tenant', 'paymentGateway', 'latestAttempt'])
            ->where('checkout_token', $checkoutToken)
            ->first();

        if ($payment === null) {
            throw new BusinessException('Checkout session not found.', 404, 'NOT_FOUND');
        }

        $payment = $this->expireIfNeeded($payment);

        $availableChannels = $this->gatewayService->getAvailableChannels($payment->paymentGateway, $payment->amount);

        return [
            'payment' => $payment,
            'availablePaymentChannels' => $this->groupChannelsByCategory($availableChannels),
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
        $channelCode = (string) $dto['channelCode'];

        $payment = Payment::query()
            ->with(['tenant', 'paymentGateway', 'latestAttempt'])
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

        $paymentGateway = $payment->paymentGateway;
        $availableChannels = $this->gatewayService->getAvailableChannels($paymentGateway, $payment->amount);
        $groupedChannels = $this->groupChannelsByCategory($availableChannels);

        $activeAttempt = $payment->latestAttempt;
        if (
            $activeAttempt !== null
            && $activeAttempt->status === PaymentAttemptStatus::PENDING
            && $activeAttempt->channel_code === $channelCode
            && now()->lt($activeAttempt->expires_at)
        ) {
            return [
                'payment' => $payment,
                'availablePaymentChannels' => $groupedChannels,
            ];
        }

        $channel = $this->gatewayService->resolveActiveChannel($paymentGateway, $channelCode, $payment->amount);
        $this->gatewayService->assertGatewayReadyForEnvironment($paymentGateway, $payment->environment);

        if ($activeAttempt !== null && $activeAttempt->status === PaymentAttemptStatus::PENDING) {
            $activeAttempt->loadMissing(['paymentGateway', 'paymentChannel']);
            $this->cancelPendingAttemptBestEffort($payment, $activeAttempt);
        }

        $gatewayOrderId = 'ATT-'.Str::ulid()->toBase32();
        $attemptExpiresAt = $this->computeAttemptExpiresAt($payment->expires_at, $channel->default_expiry_minutes);

        $gatewayCode = $paymentGateway->code;
        $redirectUrl = url("/api/v1/gateways/{$gatewayCode}/redirect");
        $webhookUrl = url("/api/v1/gateways/{$gatewayCode}/webhook");
        $cancelUrl = url("/api/v1/gateways/{$gatewayCode}/redirect?cancelled=1&orderid={$gatewayOrderId}");

        $chargeRequest = new GatewayChargeRequest(
            gatewayOrderId: $gatewayOrderId,
            amount: $payment->amount,
            currency: $payment->currency,
            customerName: $payment->customer_name,
            customerEmail: $payment->customer_email,
            customerPhone: $payment->customer_phone,
            description: $payment->description ?? "Payment {$payment->reference_id}",
            returnUrl: $redirectUrl,
            webhookUrl: $webhookUrl,
            cancelUrl: $cancelUrl,
            expiresAt: $attemptExpiresAt,
        );

        $adapter = $this->gatewayService->adapterFor($paymentGateway);
        $chargeResponse = $adapter->charge($paymentGateway, $channel, $chargeRequest, $payment->environment);

        $finalExpiresAt = $chargeResponse->expiresAt->lt($attemptExpiresAt)
            ? $chargeResponse->expiresAt
            : $attemptExpiresAt;

        PaymentAttempt::create([
            'payment_id' => $payment->id,
            'payment_gateway_id' => $paymentGateway->id,
            'payment_channel_id' => $channel->id,
            'gateway_order_id' => $gatewayOrderId,
            'gateway_reference_id' => $chargeResponse->gatewayReferenceId,
            'channel_code' => $channel->code,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'status' => PaymentAttemptStatus::PENDING,
            'instruction_type' => $chargeResponse->instructionType,
            'instruction_payload' => $chargeResponse->instructionPayload,
            'raw_gateway_response' => $chargeResponse->rawResponse,
            'expires_at' => $finalExpiresAt,
        ]);

        return [
            'payment' => $payment->fresh(['tenant', 'paymentGateway', 'latestAttempt']),
            'availablePaymentChannels' => $groupedChannels,
        ];
    }

    /**
     * Group available gateway-owned channels by category, preserving sort order.
     *
     * @param  Collection<int, PaymentChannel>  $channels
     * @return array<int, array<string, mixed>>
     */
    private function groupChannelsByCategory(Collection $channels): array
    {
        $grouped = [];

        foreach ($channels as $channel) {
            $categoryCode = $channel->category->value;

            if (!isset($grouped[$categoryCode])) {
                $grouped[$categoryCode] = [
                    'category' => $categoryCode,
                    'channels' => [],
                ];
            }

            $grouped[$categoryCode]['channels'][] = [
                'code' => $channel->code,
                'name' => $channel->name,
                'icon' => $channel->icon,
                'minAmount' => $channel->min_amount,
                'maxAmount' => $channel->max_amount,
                'defaultExpiryMinutes' => $channel->default_expiry_minutes,
                'sortOrder' => $channel->sort_order,
            ];
        }

        return array_values($grouped);
    }

    private function expireIfNeeded(Payment $payment): Payment
    {
        if ($payment->status !== PaymentStatus::PENDING || now()->lt($payment->expires_at)) {
            return $payment;
        }

        return DB::transaction(function () use ($payment): Payment {
            $locked = Payment::query()
                ->where('id', $payment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== PaymentStatus::PENDING || now()->lt($locked->expires_at)) {
                return $locked->load(['tenant', 'paymentGateway', 'latestAttempt']);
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

            return $locked->fresh(['tenant', 'paymentGateway', 'latestAttempt']);
        });
    }

    private function cancelPendingAttemptBestEffort(Payment $payment, PaymentAttempt $attempt): void
    {
        $cancelled = false;

        try {
            $adapter = $this->gatewayService->adapterFor($attempt->paymentGateway);
            $cancelResponse = $adapter->cancel(
                $attempt->paymentGateway,
                new GatewayCancelRequest(
                    gatewayOrderId: $attempt->gateway_order_id,
                    gatewayReferenceId: $attempt->gateway_reference_id,
                    channelCode: $attempt->channel_code,
                    channelCategory: $attempt->paymentChannel?->category,
                    amount: $attempt->amount,
                ),
                $payment->environment,
            );

            $cancelled = $cancelResponse->cancelled;
        } catch (Throwable) {
            $cancelled = false;
        }

        $attempt->update([
            'status' => $cancelled ? PaymentAttemptStatus::CANCELLED : PaymentAttemptStatus::SUPERSEDED,
            'cancelled_at' => now(),
        ]);
    }

    private function computeAttemptExpiresAt(Carbon $paymentExpiresAt, int $defaultExpiryMinutes): Carbon
    {
        $channelExpiry = now()->addMinutes($defaultExpiryMinutes);

        if ($paymentExpiresAt->lt($channelExpiry)) {
            return $paymentExpiresAt;
        }

        return $channelExpiry;
    }
}
