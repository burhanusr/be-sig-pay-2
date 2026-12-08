<?php

namespace Modules\Payment\Services;

use App\Exceptions\BusinessException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\VendorCallback;
use Modules\Tenant\Models\Tenant;
use Modules\Vendor\Enums\VendorEnvironment;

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

        $query = Payment::query()->with(['tenant']);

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
                'attempts' => fn ($query) => $query->orderBy('created_at', 'desc'),
                'attempts.vendorAccount.vendor',
                'webhookDeliveries' => fn ($query) => $query->orderBy('created_at', 'desc'),
            ])
            ->findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $dto
     */
    public function createDemo(array $dto): Payment
    {
        $tenant = Tenant::query()
            ->where('id', $dto['tenantId'])
            ->where('is_active', true)
            ->firstOrFail();

        $customer = $dto['customer'] ?? [];

        $result = $this->paymentService->create(
            $tenant,
            VendorEnvironment::SANDBOX,
            (string) Str::uuid(),
            [
                'externalOrderId' => $dto['externalOrderId'] ?? 'DEMO-'.strtoupper(Str::random(10)),
                'amount' => (int) $dto['amount'],
                'currency' => 'IDR',
                'paymentChannel' => $dto['paymentChannel'] ?? null,
                'customer' => [
                    'name' => $customer['name'] ?? 'Demo Customer',
                    'email' => $customer['email'] ?? 'demo@sigpay.id',
                    'phone' => $customer['phone'] ?? '08123456789',
                ],
                'description' => 'Admin Sandbox Demo Payment',
                'redirectUrl' => $dto['redirectUrl'] ?? null,
            ],
        );

        return $result['payment']->load('tenant');
    }

    public function sync(string $id): Payment
    {
        $payment = Payment::query()
            ->with(['latestAttempt.vendorAccount.vendor', 'latestAttempt.payment'])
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
    public function paginateVendorCallbacks(array $dto): LengthAwarePaginator
    {
        $sortDirection = strtolower((string) ($dto['sortDirection'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

        $query = VendorCallback::query();

        if (!empty($dto['search'])) {
            $search = (string) $dto['search'];
            $query->where('vendor_order_id', 'like', "%{$search}%");
        }

        if (!empty($dto['vendorCode'])) {
            $query->where('vendor_code', $dto['vendorCode']);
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
