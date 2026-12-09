<?php

namespace Modules\Payment\Services;

use App\Exceptions\BusinessException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Gateway\Data\GatewayCancelRequest;
use Modules\Gateway\Services\GatewayService;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Events\PaymentStatusChanged;
use Modules\Payment\Models\Payment;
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

            return ['payment' => $existing, 'created' => false];
        }

        $resultUrl = $dto['resultUrl'] ?? $this->tenantService->resolveResultUrl($tenant);

        if (!is_string($resultUrl) || trim($resultUrl) === '') {
            throw new BusinessException(
                'A resultUrl is required either in the request or on the tenant configuration.',
                422,
                'RESULT_URL_REQUIRED',
            );
        }

        $cancelUrl = $dto['cancelUrl'] ?? $this->tenantService->resolveCancelUrl($tenant) ?? $resultUrl;

        $paymentGateway = $this->gatewayService->findGatewayOrFail($tenant->payment_gateway_id);
        $this->gatewayService->assertGatewayReadyForEnvironment($paymentGateway, $tenant->environment);

        try {
            $payment = DB::transaction(function () use ($tenant, $paymentGateway, $idempotencyKey, $idempotencyHash, $resultUrl, $cancelUrl, $dto): Payment {
                $expiresAt = now()->addMinutes((int) config('sigpay.payment.default_expiry_minutes', 1440));

                return Payment::create([
                    'tenant_id' => $tenant->id,
                    'payment_gateway_id' => $paymentGateway->id,
                    'environment' => $tenant->environment,
                    'reference_id' => 'PAY-' . Str::ulid()->toBase32(),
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
                    'result_url' => $resultUrl,
                    'cancel_url' => $cancelUrl,
                    'expires_at' => $expiresAt,
                ]);
            });

            return ['payment' => $payment, 'created' => true];
        } catch (QueryException $e) {
            if ($this->isUniqueConstraintViolation($e)) {
                $existing = $this->findByIdempotencyKey($tenant, $idempotencyKey);
                if ($existing !== null) {
                    $this->assertIdempotencyHashMatches($existing, $idempotencyHash);

                    return ['payment' => $existing, 'created' => false];
                }
            }

            throw $e;
        }
    }

    public function findForTenant(Tenant $tenant, string $referenceId): Payment
    {
        $payment = Payment::query()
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

            if ($payment->payment_channel_id !== null) {
                $payment->loadMissing(['paymentGateway', 'paymentChannel']);
                $this->cancelGatewayPaymentBestEffort($payment);
            }

            $payment->update([
                'status' => PaymentStatus::CANCELLED,
                'cancelled_at' => now(),
            ]);

            DB::afterCommit(function () use ($payment, $previousStatus): void {
                PaymentStatusChanged::dispatch($payment->fresh(), $previousStatus, PaymentStatus::CANCELLED);
            });

            return $payment->fresh();
        });
    }

    private function cancelGatewayPaymentBestEffort(Payment $payment): void
    {
        try {
            $adapter = $this->gatewayService->adapterFor($payment->paymentGateway);
            $adapter->cancel(
                $payment->paymentGateway,
                new GatewayCancelRequest(
                    gatewayOrderId: $payment->reference_id,
                    gatewayReferenceId: $payment->gateway_reference_id,
                    channelCode: $payment->channel_code,
                    channelCategory: $payment->paymentChannel?->category,
                    amount: $payment->amount,
                ),
                $payment->environment,
            );
        } catch (Throwable) {
            // Best-effort gateway void
        }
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
            'resultUrl' => $dto['resultUrl'] ?? null,
            'cancelUrl' => $dto['cancelUrl'] ?? null,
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
