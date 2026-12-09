<?php

namespace Modules\Payment\Services;

use App\Exceptions\BusinessException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Modules\Gateway\Enums\Environment;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Models\GatewayWebhook;
use Modules\Payment\Models\Payment;
use Modules\Tenant\Models\Tenant;

class AdminPaymentService
{
    public function __construct(
        private readonly PaymentService $paymentService,
        private readonly ReconciliationService $reconciliationService,
    ) {}

    /**
     * @param  array<string, mixed>  $dto
     */
    public function paginate(array $dto): LengthAwarePaginator
    {
        $sortMap = [
            'createdAt' => 'created_at',
            'amount' => 'amount',
            'status' => 'status',
            'paidAt' => 'paid_at',
            'expiresAt' => 'expires_at',
        ];

        $sortColumn = $sortMap[$dto['sortField'] ?? 'createdAt'] ?? 'created_at';
        $sortDirection = strtolower((string) ($dto['sortDirection'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

        $query = Payment::query()->with(['tenant', 'paymentGateway']);

        if (!empty($dto['search'])) {
            $search = (string) $dto['search'];
            $query->where(function ($subQuery) use ($search): void {
                $subQuery->where('reference_id', 'like', "%{$search}%")
                    ->orWhere('external_order_id', 'like', "%{$search}%");
            });
        }

        if (!empty($dto['tenantId'])) {
            $query->where('tenant_id', $dto['tenantId']);
        }

        if (!empty($dto['environment'])) {
            $query->where('environment', $dto['environment']);
        }

        if (!empty($dto['status'])) {
            $query->where('status', $dto['status']);
        }

        if (!empty($dto['anomalyFlag'])) {
            $query->where('anomaly_flag', $dto['anomalyFlag']);
        }

        $query->orderBy($sortColumn, $sortDirection);

        return $query->paginate(
            perPage: (int) ($dto['perPage'] ?? 15),
            page: (int) ($dto['page'] ?? 1),
        );
    }

    public function findOrFail(string $id): Payment
    {
        return Payment::query()
            ->with([
                'tenant',
                'paymentGateway',
                'attempts' => fn ($query) => $query->orderBy('created_at', 'desc'),
                'attempts.paymentGateway',
                'attempts.paymentChannel',
                'webhookDeliveries' => fn ($query) => $query->orderBy('created_at', 'desc'),
            ])
            ->findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $dto
     */
    public function createDemo(array $dto): Payment
    {
        $tenant = Tenant::query()->findOrFail($dto['tenantId']);

        if (!$tenant->is_active) {
            throw new BusinessException('Tenant account is inactive.', 422, 'TENANT_INACTIVE');
        }

        if ($tenant->environment !== Environment::SANDBOX) {
            throw new BusinessException('Demo payment is only allowed for sandbox tenants.', 422, 'DEMO_PAYMENT_REQUIRES_SANDBOX_TENANT');
        }

        $customer = $dto['customer'] ?? [];

        $result = $this->paymentService->create(
            $tenant,
            (string) Str::uuid(),
            [
                'externalOrderId' => $dto['externalOrderId'] ?? 'DEMO-'.strtoupper(Str::random(10)),
                'amount' => (int) $dto['amount'],
                'currency' => 'IDR',
                'customer' => [
                    'name' => $customer['name'] ?? 'Demo Customer',
                    'email' => $customer['email'] ?? 'demo@sigpay.id',
                    'phone' => $customer['phone'] ?? '081298765432',
                ],
                'description' => $dto['description'] ?? 'Admin Sandbox Demo Payment',
                'redirectUrl' => $dto['redirectUrl'] ?? null,
            ],
        );

        return $result['payment']->load(['tenant', 'paymentGateway']);
    }

    public function sync(string $id): Payment
    {
        $payment = Payment::query()
            ->with(['latestAttempt.paymentGateway', 'latestAttempt.payment'])
            ->findOrFail($id);

        if ($payment->status === PaymentStatus::PAID) {
            throw new BusinessException(
                'Payment is already paid and cannot be synced.',
                409,
                'PAYMENT_ALREADY_PAID',
            );
        }

        $attempt = $payment->latestAttempt;

        if ($attempt === null) {
            throw new BusinessException(
                'Payment has no attempt to sync.',
                422,
                'NO_ATTEMPT_TO_SYNC',
            );
        }

        $this->reconciliationService->reconcileAttempt($attempt);

        return $this->findOrFail($payment->id);
    }

    /**
     * @param  array<string, mixed>  $dto
     */
    public function paginateGatewayWebhooks(array $dto): LengthAwarePaginator
    {
        $sortDirection = strtolower((string) ($dto['sortDirection'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

        $query = GatewayWebhook::query();

        if (!empty($dto['search'])) {
            $search = (string) $dto['search'];
            $query->where('gateway_order_id', 'like', "%{$search}%");
        }

        if (!empty($dto['gatewayCode'])) {
            $query->where('gateway_code', strtolower((string) $dto['gatewayCode']));
        }

        if (!empty($dto['processingStatus'])) {
            $query->where('processing_status', $dto['processingStatus']);
        }

        if ($dto['signatureValid'] !== null) {
            $query->where('signature_valid', (bool) $dto['signatureValid']);
        }

        $query->orderBy('created_at', $sortDirection);

        return $query->paginate(
            perPage: (int) ($dto['perPage'] ?? 15),
            page: (int) ($dto['page'] ?? 1),
        );
    }
}
