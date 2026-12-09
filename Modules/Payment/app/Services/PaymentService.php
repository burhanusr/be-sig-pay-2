<?php

namespace Modules\Payment\Services;

use App\Exceptions\BusinessException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Gateway\Data\GatewayCancelRequest;
use Modules\Gateway\Services\GatewayService;
use Modules\Payment\Enums\PaymentAttemptStatus;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Events\PaymentStatusChanged;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentAttempt;
use Modules\Tenant\Models\Tenant;
use Modules\Tenant\Services\TenantService;
use Throwable;

class PaymentService
{
    public function __construct(
        private readonly GatewayService $gatewayService,
        private readonly TenantService $tenantService,
    ) {}

    /**
     * Create a Hosted Checkout payment idempotently with immutable environment & gateway snapshots.
     *
     * @param  array<string, mixed>  $dto
     * @return array{payment: Payment, created: bool}
     */
    public function create(
        Tenant $tenant,
        string $idempotencyKey,
        array $dto,
    ): array {
        $idempotencyHash = $this->computeIdempotencyHash($dto);

        $existing = $this->findByIdempotencyKey($tenant, $idempotencyKey);
        if ($existing !== null) {
            $this->assertIdempotencyHashMatches($existing, $idempotencyHash);
            $existing->loadMissing('latestAttempt');

            return ['payment' => $existing, 'created' => false];
        }

        $redirectUrl = $dto['redirectUrl'] ?? $this->tenantService->resolveRedirectUrl($tenant);
        if (!is_string($redirectUrl) || trim($redirectUrl) === '') {
            throw new BusinessException(
                'A redirectUrl is required either in the request or on the tenant configuration.',
                422,
                'REDIRECT_URL_REQUIRED',
            );
        }

        $paymentGateway = $this->gatewayService->findGatewayOrFail($tenant->payment_gateway_id);
        $this->gatewayService->assertGatewayReadyForEnvironment($paymentGateway, $tenant->environment);

        try {
            $payment = DB::transaction(function () use ($tenant, $paymentGateway, $idempotencyKey, $idempotencyHash, $redirectUrl, $dto): Payment {
                $expiresAt = now()->addMinutes((int) config('sigpay.payment.default_expiry_minutes', 1440));

                return Payment::create([
                    'tenant_id' => $tenant->id,
                    'payment_gateway_id' => $paymentGateway->id,
                    'environment' => $tenant->environment,
                    'reference_id' => 'PAY-'.Str::ulid()->toBase32(),
                    'external_order_id' => $dto['externalOrderId'],
                    'idempotency_key' => $idempotencyKey,
                    'idempotency_hash' => $idempotencyHash,
                    'checkout_token' => bin2hex(random_bytes(32)),
                    'amount' => (int) $dto['amount'],
                    'currency' => $dto['currency'] ?? 'IDR',
                    'description' => $dto['description'] ?? null,
                    'status' => PaymentStatus::PENDING,
                    'anomaly_flag' => null,
                    'customer_name' => $dto['customer']['name'],
                    'customer_email' => $dto['customer']['email'],
                    'customer_phone' => $dto['customer']['phone'],
                    'metadata' => $dto['metadata'] ?? null,
                    'redirect_url' => $redirectUrl,
                    'expires_at' => $expiresAt,
                ]);
            });

            $payment->loadMissing('latestAttempt');

            return ['payment' => $payment, 'created' => true];
        } catch (QueryException $e) {
            if ($this->isUniqueConstraintViolation($e)) {
                $existing = $this->findByIdempotencyKey($tenant, $idempotencyKey);
                if ($existing !== null) {
                    $this->assertIdempotencyHashMatches($existing, $idempotencyHash);
                    $existing->loadMissing('latestAttempt');

                    return ['payment' => $existing, 'created' => false];
                }
            }

            throw $e;
        }
    }

    public function findForTenant(Tenant $tenant, string $referenceId): Payment
    {
        $payment = Payment::query()
            ->with('latestAttempt')
            ->where('tenant_id', $tenant->id)
            ->where('reference_id', $referenceId)
            ->first();

        if ($payment === null) {
            throw new BusinessException('Payment not found.', 404, 'NOT_FOUND');
        }

        return $payment;
    }

    public function cancel(Tenant $tenant, string $referenceId): Payment
    {
        return DB::transaction(function () use ($tenant, $referenceId): Payment {
            $payment = Payment::query()
                ->where('tenant_id', $tenant->id)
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
                ->with(['paymentGateway', 'paymentChannel'])
                ->where('payment_id', $payment->id)
                ->where('status', PaymentAttemptStatus::PENDING->value)
                ->latest()
                ->lockForUpdate()
                ->first();

            if ($pendingAttempt !== null) {
                $this->cancelPendingAttemptBestEffort($payment, $pendingAttempt);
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
    }

    private function cancelPendingAttemptBestEffort(Payment $payment, PaymentAttempt $attempt): void
    {
        $cancelled = false;

        try {
            $adapter = $this->gatewayService->adapterFor($attempt->paymentGateway);
            $result = $adapter->cancel(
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

            $cancelled = $result->cancelled;
        } catch (Throwable) {
            $cancelled = false;
        }

        $attempt->update([
            'status' => $cancelled ? PaymentAttemptStatus::CANCELLED : PaymentAttemptStatus::SUPERSEDED,
            'cancelled_at' => now(),
        ]);
    }

    private function findByIdempotencyKey(Tenant $tenant, string $idempotencyKey): ?Payment
    {
        return Payment::query()
            ->where('tenant_id', $tenant->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $dto
     */
    private function computeIdempotencyHash(array $dto): string
    {
        $canonical = [
            'externalOrderId' => (string) $dto['externalOrderId'],
            'amount' => (int) $dto['amount'],
            'currency' => (string) ($dto['currency'] ?? 'IDR'),
            'description' => $dto['description'] ?? null,
            'redirectUrl' => $dto['redirectUrl'] ?? null,
            'customer' => [
                'name' => (string) $dto['customer']['name'],
                'email' => (string) $dto['customer']['email'],
                'phone' => (string) $dto['customer']['phone'],
            ],
            'metadata' => $dto['metadata'] ?? null,
        ];

        return hash('sha256', (string) json_encode($canonical));
    }

    private function assertIdempotencyHashMatches(Payment $existing, string $incomingHash): void
    {
        if (!hash_equals($existing->idempotency_hash, $incomingHash)) {
            throw new BusinessException(
                'Idempotency key already used with a different payment payload.',
                409,
                'IDEMPOTENCY_CONFLICT',
            );
        }
    }

    private function isUniqueConstraintViolation(QueryException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? null;
        $driverCode = $e->errorInfo[1] ?? null;

        return $sqlState === '23000' || $sqlState === '23505' || $driverCode === 1062 || $driverCode === 19;
    }
}
