<?php

namespace Modules\Payment\Services;

use App\Exceptions\BusinessException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Payment\Enums\PaymentAnomalyFlag;
use Modules\Payment\Enums\PaymentAttemptStatus;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Events\PaymentStatusChanged;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentAttempt;
use Modules\Tenant\Models\Tenant;
use Modules\Vendor\Data\VendorCancelRequest;
use Modules\Vendor\Data\VendorChargeRequest;
use Modules\Vendor\Enums\VendorEnvironment;
use Modules\Vendor\Services\VendorService;
use Throwable;

class PaymentService
{
    public function __construct(
        private readonly VendorRoutingService $routingService,
        private readonly VendorService $vendorService,
    ) {}

    /**
     * Create a payment idempotently in Hosted Checkout or Direct API mode.
     *
     * @param  array<string, mixed>  $dto
     * @return array{payment: Payment, created: bool}
     */
    public function create(
        Tenant $tenant,
        VendorEnvironment $environment,
        string $idempotencyKey,
        array $dto,
    ): array {
        $existing = $this->findByIdempotencyKey($tenant, $environment, $idempotencyKey);
        if ($existing !== null) {
            $this->assertIdempotencyPayloadMatches($existing, $dto);
            $existing->loadMissing('latestAttempt');

            return ['payment' => $existing, 'created' => false];
        }

        $paymentChannelCode = $dto['paymentChannel'] ?? null;

        if ($paymentChannelCode !== null) {
            return $this->createDirectApiPayment($tenant, $environment, $idempotencyKey, $dto, $paymentChannelCode);
        }

        return $this->createHostedCheckoutPayment($tenant, $environment, $idempotencyKey, $dto);
    }

    public function findForTenant(Tenant $tenant, VendorEnvironment $environment, string $referenceId): Payment
    {
        $payment = Payment::query()
            ->with('latestAttempt')
            ->where('tenant_id', $tenant->id)
            ->where('environment', $environment->value)
            ->where('reference_id', $referenceId)
            ->first();

        if ($payment === null) {
            throw new BusinessException('Payment not found.', 404, 'NOT_FOUND');
        }

        return $payment;
    }

    public function cancel(Tenant $tenant, VendorEnvironment $environment, string $referenceId): Payment
    {
        $payment = DB::transaction(function () use ($tenant, $environment, $referenceId): Payment {
            $payment = Payment::query()
                ->where('tenant_id', $tenant->id)
                ->where('environment', $environment->value)
                ->where('reference_id', $referenceId)
                ->lockForUpdate()
                ->first();

            if ($payment === null) {
                throw new BusinessException('Payment not found.', 404, 'NOT_FOUND');
            }

            if ($payment->status->isTerminal()) {
                throw new BusinessException(
                    "Payment in status {$payment->status->value} cannot be cancelled.",
                    409,
                    'PAYMENT_NOT_CANCELLABLE',
                );
            }

            $previousStatus = $payment->status;

            $pendingAttempt = PaymentAttempt::query()
                ->with(['vendorAccount.vendor', 'vendorChannel'])
                ->where('payment_id', $payment->id)
                ->where('status', PaymentAttemptStatus::PENDING->value)
                ->latest()
                ->first();

            if ($pendingAttempt !== null) {
                $this->cancelPendingAttemptBestEffort($pendingAttempt);
            }

            $payment->update([
                'status' => PaymentStatus::CANCELLED,
                'cancelled_at' => now(),
            ]);

            DB::afterCommit(function () use ($payment, $previousStatus): void {
                PaymentStatusChanged::dispatch($payment->fresh(), $previousStatus, PaymentStatus::CANCELLED);
            });

            return $payment->fresh(['latestAttempt']);
        });

        return $payment;
    }

    /**
     * @param  array<string, mixed>  $dto
     * @return array{payment: Payment, created: bool}
     */
    private function createHostedCheckoutPayment(
        Tenant $tenant,
        VendorEnvironment $environment,
        string $idempotencyKey,
        array $dto,
    ): array {
        try {
            $payment = DB::transaction(fn (): Payment => $this->persistPayment($tenant, $environment, $idempotencyKey, $dto));
            $payment->loadMissing('latestAttempt');

            return ['payment' => $payment, 'created' => true];
        } catch (QueryException $e) {
            if ($this->isUniqueConstraintViolation($e)) {
                $existing = $this->findByIdempotencyKey($tenant, $environment, $idempotencyKey);
                if ($existing !== null) {
                    $this->assertIdempotencyPayloadMatches($existing, $dto);
                    $existing->loadMissing('latestAttempt');

                    return ['payment' => $existing, 'created' => false];
                }
            }

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $dto
     * @return array{payment: Payment, created: bool}
     */
    private function createDirectApiPayment(
        Tenant $tenant,
        VendorEnvironment $environment,
        string $idempotencyKey,
        array $dto,
        string $paymentChannelCode,
    ): array {
        $amount = (int) $dto['amount'];
        $metadata = $dto['metadata'] ?? [];

        $account = $this->routingService->resolve($tenant, $environment, $amount, $paymentChannelCode, $metadata);
        $vendorChannel = $this->vendorService->resolveVendorChannel($account, $paymentChannelCode, $amount);

        $vendorOrderId = $this->generateVendorOrderId();
        $defaultExpiresAt = now()->addMinutes((int) config('sigpay.payment.default_expiry_minutes', 1440));

        $chargeRequest = new VendorChargeRequest(
            vendorOrderId: $vendorOrderId,
            amount: $amount,
            currency: $dto['currency'] ?? 'IDR',
            description: $dto['description'] ?? null,
            customerName: $dto['customer']['name'],
            customerEmail: $dto['customer']['email'],
            customerPhone: $dto['customer']['phone'] ?? null,
            callbackUrl: null,
            returnUrl: $dto['redirectUrl'] ?? null,
            expiresAt: $defaultExpiresAt,
            metadata: $metadata,
            cancelUrl: null,
        );

        $adapter = $this->vendorService->adapterFor($account);
        $chargeResult = $adapter->charge($account, $vendorChannel, $chargeRequest);

        try {
            $payment = DB::transaction(function () use (
                $tenant,
                $environment,
                $idempotencyKey,
                $dto,
                $account,
                $vendorChannel,
                $vendorOrderId,
                $paymentChannelCode,
                $amount,
                $defaultExpiresAt,
                $chargeResult,
            ): Payment {
                $expiresAt = $chargeResult->expiresAt ?? $defaultExpiresAt;

                $payment = $this->persistPayment($tenant, $environment, $idempotencyKey, $dto, $expiresAt);

                PaymentAttempt::create([
                    'payment_id' => $payment->id,
                    'vendor_account_id' => $account->id,
                    'vendor_channel_id' => $vendorChannel->id,
                    'vendor_order_id' => $vendorOrderId,
                    'vendor_reference_id' => $chargeResult->vendorReferenceId,
                    'payment_channel_code' => $paymentChannelCode,
                    'amount' => $amount,
                    'status' => PaymentAttemptStatus::PENDING,
                    'instruction_type' => $chargeResult->instructionType,
                    'instruction_payload' => $chargeResult->instructionPayload,
                    'vendor_raw_response' => $chargeResult->rawResponse,
                    'expires_at' => $expiresAt,
                ]);

                return $payment->load('latestAttempt');
            });

            return ['payment' => $payment, 'created' => true];
        } catch (QueryException $e) {
            if ($this->isUniqueConstraintViolation($e)) {
                $existing = $this->findByIdempotencyKey($tenant, $environment, $idempotencyKey);
                if ($existing !== null) {
                    $this->assertIdempotencyPayloadMatches($existing, $dto);
                    $existing->loadMissing('latestAttempt');

                    return ['payment' => $existing, 'created' => false];
                }
            }

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $dto
     */
    private function persistPayment(
        Tenant $tenant,
        VendorEnvironment $environment,
        string $idempotencyKey,
        array $dto,
        ?Carbon $expiresAt = null,
    ): Payment {
        $resolvedExpiry = $expiresAt ?? now()->addMinutes((int) config('sigpay.payment.default_expiry_minutes', 1440));

        return Payment::create([
            'tenant_id' => $tenant->id,
            'environment' => $environment,
            'reference_id' => 'PAY-'.Str::ulid()->toBase32(),
            'external_order_id' => $dto['externalOrderId'],
            'idempotency_key' => $idempotencyKey,
            'checkout_token' => bin2hex(random_bytes(32)),
            'amount' => (int) $dto['amount'],
            'currency' => $dto['currency'] ?? 'IDR',
            'status' => PaymentStatus::PENDING,
            'anomaly_flag' => PaymentAnomalyFlag::NONE,
            'payment_channel_code' => $dto['paymentChannel'] ?? null,
            'customer_name' => $dto['customer']['name'],
            'customer_email' => $dto['customer']['email'],
            'customer_phone' => $dto['customer']['phone'] ?? null,
            'description' => $dto['description'] ?? null,
            'redirect_url' => $dto['redirectUrl'] ?? null,
            'metadata' => $dto['metadata'] ?? null,
            'expires_at' => $resolvedExpiry,
        ]);
    }

    private function cancelPendingAttemptBestEffort(PaymentAttempt $attempt): void
    {
        $cancelled = false;

        try {
            $adapter = $this->vendorService->adapterFor($attempt->vendorAccount);
            $result = $adapter->cancel($attempt->vendorAccount, new VendorCancelRequest(
                vendorOrderId: $attempt->vendor_order_id,
                vendorReferenceId: $attempt->vendor_reference_id,
                paymentChannelCode: $attempt->payment_channel_code,
                amount: $attempt->amount,
                vendorChannelCode: $attempt->vendorChannel?->vendor_channel_code,
            ));

            $cancelled = $result->cancelled;
        } catch (Throwable) {
            $cancelled = false;
        }

        $attempt->update([
            'status' => $cancelled ? PaymentAttemptStatus::CANCELLED : PaymentAttemptStatus::SUPERSEDED,
            'completed_at' => now(),
        ]);
    }

    private function findByIdempotencyKey(Tenant $tenant, VendorEnvironment $environment, string $idempotencyKey): ?Payment
    {
        return Payment::query()
            ->where('tenant_id', $tenant->id)
            ->where('environment', $environment->value)
            ->where('idempotency_key', $idempotencyKey)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $dto
     */
    private function assertIdempotencyPayloadMatches(Payment $existing, array $dto): void
    {
        $incomingCurrency = $dto['currency'] ?? 'IDR';
        $incomingChannel = $dto['paymentChannel'] ?? null;

        if (
            $existing->external_order_id !== $dto['externalOrderId']
            || $existing->amount !== (int) $dto['amount']
            || $existing->currency !== $incomingCurrency
            || $existing->payment_channel_code !== $incomingChannel
        ) {
            throw new BusinessException(
                'Idempotency key already used with a different payment payload.',
                409,
                'IDEMPOTENCY_CONFLICT',
            );
        }
    }

    private function generateVendorOrderId(): string
    {
        return 'ATT-'.Str::ulid()->toBase32();
    }

    private function isUniqueConstraintViolation(QueryException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? null;
        $driverCode = $e->errorInfo[1] ?? null;

        return $sqlState === '23000' || $sqlState === '23505' || $driverCode === 1062 || $driverCode === 19;
    }
}
