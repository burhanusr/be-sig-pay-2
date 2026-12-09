<?php

namespace Modules\Payment\Services;

use App\Exceptions\BusinessException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Gateway\Data\GatewayCancelRequest;
use Modules\Gateway\Data\GatewayChargeRequest;
use Modules\Gateway\Data\GatewayStatusRequest;
use Modules\Gateway\Models\PaymentChannel;
use Modules\Gateway\Services\GatewayService;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Events\PaymentStatusChanged;
use Modules\Payment\Models\Payment;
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
            ->with(['tenant', 'paymentGateway'])
            ->where('checkout_token', $checkoutToken)
            ->first();

        if ($payment === null) {
            throw new BusinessException('Checkout session not found.', 404, 'NOT_FOUND');
        }

        $payment = $this->expireIfNeeded($payment);

        $activeChannels = $this->gatewayService->getActiveChannels($payment->paymentGateway);

        return [
            'payment' => $payment,
            'availablePaymentChannels' => $this->groupChannelsByCategory($activeChannels, $payment->amount),
        ];
    }

    /**
     * Select a single payment channel on a hosted checkout session.
     *
     * @param  array<string, mixed>  $dto
     * @return array{payment: Payment, availablePaymentChannels: array<int, array<string, mixed>>}
     */
    public function selectChannel(string $checkoutToken, array $dto): array
    {
        $channelCode = (string) $dto['channelCode'];

        $payment = DB::transaction(function () use ($checkoutToken, $channelCode): Payment {
            $locked = Payment::query()
                ->with(['tenant', 'paymentGateway'])
                ->where('checkout_token', $checkoutToken)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                throw new BusinessException('Checkout session not found.', 404, 'NOT_FOUND');
            }

            if ($locked->status === PaymentStatus::PENDING && now()->gte($locked->expires_at)) {
                $locked->update(['status' => PaymentStatus::EXPIRED]);

                DB::afterCommit(function () use ($locked): void {
                    PaymentStatusChanged::dispatch($locked->fresh(), PaymentStatus::PENDING, PaymentStatus::EXPIRED);
                });

                throw new BusinessException('Payment has expired.', 409, 'PAYMENT_EXPIRED');
            }

            if ($locked->status === PaymentStatus::EXPIRED) {
                throw new BusinessException('Payment has expired.', 409, 'PAYMENT_EXPIRED');
            }

            if ($locked->status !== PaymentStatus::PENDING) {
                throw new BusinessException(
                    "Payment in status {$locked->status->value} cannot accept channel selection.",
                    409,
                    'PAYMENT_NOT_PENDING',
                );
            }

            if ($locked->channel_code !== null) {
                if ($locked->channel_code === $channelCode) {
                    return $locked;
                }

                throw new BusinessException(
                    'A payment channel has already been selected for this payment.',
                    409,
                    'PAYMENT_CHANNEL_ALREADY_SELECTED',
                );
            }

            $paymentGateway = $locked->paymentGateway;
            $channel = $this->gatewayService->resolveActiveChannel($paymentGateway, $channelCode, $locked->amount);
            $this->gatewayService->assertGatewayReadyForEnvironment($paymentGateway, $locked->environment);

            $gatewayOrderId = $locked->reference_id;
            $channelExpiresAt = $this->computeChannelExpiresAt($locked->expires_at, $channel->default_expiry_minutes);

            $gatewayCode = $paymentGateway->code;
            $redirectUrl = url("/api/v1/gateways/{$gatewayCode}/redirect");
            $webhookUrl = url("/api/v1/gateways/{$gatewayCode}/webhook");
            $cancelUrl = url("/api/v1/gateways/{$gatewayCode}/redirect?cancelled=1&orderid={$gatewayOrderId}");

            $chargeRequest = new GatewayChargeRequest(
                gatewayOrderId: $gatewayOrderId,
                amount: $locked->amount,
                currency: $locked->currency,
                customerName: $locked->customer_name,
                customerEmail: $locked->customer_email,
                customerPhone: $locked->customer_phone,
                description: $locked->description ?? "Payment {$locked->reference_id}",
                returnUrl: $redirectUrl,
                webhookUrl: $webhookUrl,
                cancelUrl: $cancelUrl,
                expiresAt: $channelExpiresAt,
            );

            $adapter = $this->gatewayService->adapterFor($paymentGateway);
            $chargeResponse = $adapter->charge($paymentGateway, $channel, $chargeRequest, $locked->environment);

            $finalExpiresAt = $chargeResponse->expiresAt->lt($channelExpiresAt)
                ? $chargeResponse->expiresAt
                : $channelExpiresAt;

            $locked->update([
                'payment_channel_id' => $channel->id,
                'channel_code' => $channel->code,
                'gateway_reference_id' => $chargeResponse->gatewayReferenceId,
                'instruction_type' => $chargeResponse->instructionType,
                'instruction_payload' => $chargeResponse->instructionPayload,
                'raw_gateway_response' => $chargeResponse->rawResponse,
                'expires_at' => $finalExpiresAt,
            ]);

            return $locked->fresh(['tenant', 'paymentGateway']);
        });

        $activeChannels = $this->gatewayService->getActiveChannels($payment->paymentGateway);

        return [
            'payment' => $payment,
            'availablePaymentChannels' => $this->groupChannelsByCategory($activeChannels, $payment->amount),
        ];
    }

    /**
     * Cancel a pending hosted checkout session, verifying gateway status if a channel was selected.
     *
     * @return array{payment: Payment, availablePaymentChannels: array<int, array<string, mixed>>}
     */
    public function cancel(string $checkoutToken): array
    {
        $payment = DB::transaction(function () use ($checkoutToken): Payment {
            $locked = Payment::query()
                ->with(['tenant', 'paymentGateway', 'paymentChannel'])
                ->where('checkout_token', $checkoutToken)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                throw new BusinessException('Checkout session not found.', 404, 'NOT_FOUND');
            }

            if ($locked->status === PaymentStatus::PENDING && now()->gte($locked->expires_at)) {
                $locked->update(['status' => PaymentStatus::EXPIRED]);

                DB::afterCommit(function () use ($locked): void {
                    PaymentStatusChanged::dispatch($locked->fresh(), PaymentStatus::PENDING, PaymentStatus::EXPIRED);
                });

                throw new BusinessException('Payment has expired.', 409, 'PAYMENT_EXPIRED');
            }

            if ($locked->status === PaymentStatus::EXPIRED) {
                throw new BusinessException('Payment has expired.', 409, 'PAYMENT_EXPIRED');
            }

            if ($locked->status !== PaymentStatus::PENDING) {
                throw new BusinessException(
                    "Payment in status {$locked->status->value} cannot be cancelled.",
                    409,
                    'PAYMENT_NOT_PENDING',
                );
            }

            if ($locked->channel_code !== null) {
                $paymentGateway = $locked->paymentGateway;
                $adapter = $this->gatewayService->adapterFor($paymentGateway);

                try {
                    $statusResult = $adapter->checkStatus(
                        $paymentGateway,
                        new GatewayStatusRequest(
                            gatewayOrderId: $locked->reference_id,
                            gatewayReferenceId: $locked->gateway_reference_id,
                            amount: (int) $locked->amount,
                        ),
                        $locked->environment,
                    );
                } catch (Throwable) {
                    throw new BusinessException(
                        'Unable to verify payment status with gateway.',
                        503,
                        'GATEWAY_UNAVAILABLE',
                    );
                }

                $gatewayStatus = strtoupper(trim($statusResult->status));

                if ($gatewayStatus === 'PAID') {
                    $locked->update([
                        'status' => PaymentStatus::PAID,
                        'paid_at' => now(),
                        'gateway_reference_id' => $statusResult->gatewayReferenceId ?? $locked->gateway_reference_id,
                    ]);

                    DB::afterCommit(function () use ($locked): void {
                        PaymentStatusChanged::dispatch($locked->fresh(), PaymentStatus::PENDING, PaymentStatus::PAID);
                    });

                    return $locked->fresh(['tenant', 'paymentGateway']);
                }

                if ($gatewayStatus === 'FAILED') {
                    $locked->update(['status' => PaymentStatus::FAILED]);

                    DB::afterCommit(function () use ($locked): void {
                        PaymentStatusChanged::dispatch($locked->fresh(), PaymentStatus::PENDING, PaymentStatus::FAILED);
                    });

                    return $locked->fresh(['tenant', 'paymentGateway']);
                }

                if ($gatewayStatus === 'EXPIRED') {
                    $locked->update(['status' => PaymentStatus::EXPIRED]);

                    DB::afterCommit(function () use ($locked): void {
                        PaymentStatusChanged::dispatch($locked->fresh(), PaymentStatus::PENDING, PaymentStatus::EXPIRED);
                    });

                    return $locked->fresh(['tenant', 'paymentGateway']);
                }

                try {
                    $adapter->cancel(
                        $paymentGateway,
                        new GatewayCancelRequest(
                            gatewayOrderId: $locked->reference_id,
                            gatewayReferenceId: $locked->gateway_reference_id,
                            channelCode: $locked->channel_code,
                            channelCategory: $locked->paymentChannel?->category,
                            amount: $locked->amount,
                        ),
                        $locked->environment,
                    );
                } catch (Throwable) {
                    // Best-effort void; proceed to cancel locally.
                }
            }

            $locked->update([
                'status' => PaymentStatus::CANCELLED,
                'cancelled_at' => now(),
            ]);

            DB::afterCommit(function () use ($locked): void {
                PaymentStatusChanged::dispatch($locked->fresh(), PaymentStatus::PENDING, PaymentStatus::CANCELLED);
            });

            return $locked->fresh(['tenant', 'paymentGateway']);
        });

        $activeChannels = $this->gatewayService->getActiveChannels($payment->paymentGateway);

        return [
            'payment' => $payment,
            'availablePaymentChannels' => $this->groupChannelsByCategory($activeChannels, $payment->amount),
        ];
    }

    /**
     * Group available gateway-owned channels by category, preserving sort order.
     *
     * @param  Collection<int, PaymentChannel>  $channels
     * @return array<int, array<string, mixed>>
     */
    private function groupChannelsByCategory(Collection $channels, int $amount): array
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

            $isEligible = $channel->min_amount <= $amount
                && ($channel->max_amount === null || $channel->max_amount >= $amount);

            $grouped[$categoryCode]['channels'][] = [
                'code' => $channel->code,
                'name' => $channel->name,
                'icon' => $channel->icon,
                'minAmount' => $channel->min_amount,
                'maxAmount' => $channel->max_amount,
                'isEligible' => $isEligible,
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
                return $locked->load(['tenant', 'paymentGateway']);
            }

            $previousStatus = $locked->status;

            $locked->update([
                'status' => PaymentStatus::EXPIRED,
            ]);

            DB::afterCommit(function () use ($locked, $previousStatus): void {
                PaymentStatusChanged::dispatch($locked->fresh(), $previousStatus, PaymentStatus::EXPIRED);
            });

            return $locked->fresh(['tenant', 'paymentGateway']);
        });
    }

    private function computeChannelExpiresAt(Carbon $paymentExpiresAt, int $defaultExpiryMinutes): Carbon
    {
        $channelExpiry = now()->addMinutes($defaultExpiryMinutes);

        if ($paymentExpiresAt->lt($channelExpiry)) {
            return $paymentExpiresAt;
        }

        return $channelExpiry;
    }
}
