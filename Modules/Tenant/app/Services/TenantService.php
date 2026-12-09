<?php

namespace Modules\Tenant\Services;

use App\Exceptions\BusinessException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Gateway\Enums\Environment;
use Modules\Gateway\Services\GatewayService;
use Modules\Tenant\Models\Tenant;

class TenantService
{
    public function __construct(
        private readonly GatewayService $gatewayService,
    ) {}

    /**
     * @param  array<string, mixed>  $dto
     */
    public function paginate(array $dto): LengthAwarePaginator
    {
        $query = Tenant::query()->with(['paymentGateway']);

        if (!empty($dto['search'])) {
            $searchTerm = $dto['search'];
            $query->where(function ($subQuery) use ($searchTerm): void {
                $subQuery->where('name', 'like', "%{$searchTerm}%")
                    ->orWhere('app_id', 'like', "%{$searchTerm}%");
            });
        }

        if (!empty($dto['environment'])) {
            $query->where('environment', $dto['environment']);
        }

        if (!empty($dto['paymentGatewayId'])) {
            $query->where('payment_gateway_id', $dto['paymentGatewayId']);
        }

        if (array_key_exists('isActive', $dto) && $dto['isActive'] !== null) {
            $query->where('is_active', (bool) $dto['isActive']);
        }

        $sortColumnMap = [
            'name' => 'name',
            'appId' => 'app_id',
            'environment' => 'environment',
            'createdAt' => 'created_at',
            'updatedAt' => 'updated_at',
            'isActive' => 'is_active',
        ];

        $sortColumn = $sortColumnMap[$dto['sortField'] ?? 'name'] ?? 'name';
        $sortDirection = ($dto['sortDirection'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        $perPage = (int) ($dto['perPage'] ?? 15);
        $page = (int) ($dto['page'] ?? 1);

        return $query
            ->orderBy($sortColumn, $sortDirection)
            ->paginate($perPage, ['*'], 'page', $page);
    }

    public function findOrFail(string $id): Tenant
    {
        return Tenant::query()
            ->with(['paymentGateway'])
            ->findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $dto
     */
    public function create(array $dto): Tenant
    {
        $environment = Environment::from($dto['environment']);
        $paymentGateway = $this->gatewayService->findGatewayOrFail($dto['paymentGatewayId']);
        $this->gatewayService->assertGatewayReadyForEnvironment($paymentGateway, $environment);

        $keys = $this->generateKeyPair();
        $appId = !empty($dto['appId']) ? (string) $dto['appId'] : $this->generateUniqueAppId((string) $dto['name']);

        $tenant = Tenant::create([
            'name' => $dto['name'],
            'app_id' => $appId,
            'environment' => $environment,
            'payment_gateway_id' => $paymentGateway->id,
            'api_key' => $keys['apiKey'],
            'secret_key' => $keys['secretKey'],
            'webhook_url' => $dto['webhookUrl'] ?? null,
            'result_url' => $dto['resultUrl'] ?? null,
            'cancel_url' => $dto['cancelUrl'] ?? $dto['resultUrl'] ?? null,
            'is_active' => $dto['isActive'] ?? true,
        ]);

        return $tenant->load(['paymentGateway']);
    }

    /**
     * @param  array<string, mixed>  $dto
     */
    public function update(string $id, array $dto): Tenant
    {
        $tenant = $this->findOrFail($id);

        $targetEnvironment = array_key_exists('environment', $dto)
            ? Environment::from($dto['environment'])
            : $tenant->environment;

        $targetGatewayId = array_key_exists('paymentGatewayId', $dto)
            ? $dto['paymentGatewayId']
            : $tenant->payment_gateway_id;

        $environmentChanged = $targetEnvironment !== $tenant->environment;
        $gatewayChanged = $targetGatewayId !== $tenant->payment_gateway_id;

        if ($environmentChanged || $gatewayChanged) {
            $paymentGateway = $this->gatewayService->findGatewayOrFail($targetGatewayId);
            $this->gatewayService->assertGatewayReadyForEnvironment($paymentGateway, $targetEnvironment);
        }

        $fieldMap = [
            'name' => 'name',
            'paymentGatewayId' => 'payment_gateway_id',
            'webhookUrl' => 'webhook_url',
            'resultUrl' => 'result_url',
            'cancelUrl' => 'cancel_url',
        ];

        $updates = [];
        foreach ($fieldMap as $dtoKey => $column) {
            if (array_key_exists($dtoKey, $dto)) {
                $updates[$column] = $dto[$dtoKey];
            }
        }

        if (array_key_exists('environment', $dto)) {
            $updates['environment'] = $targetEnvironment;
        }

        if ($updates !== []) {
            $tenant->update($updates);
        }

        return $tenant->refresh()->load(['paymentGateway']);
    }

    public function updateStatus(string $id, bool $isActive): Tenant
    {
        $tenant = $this->findOrFail($id);
        $tenant->update(['is_active' => $isActive]);

        return $tenant->load(['paymentGateway']);
    }

    /**
     * @return array{id: string, appId: string, environment: string, apiKey: string, secretKey: string, rotatedAt: string}
     */
    public function rotateKeys(string $id): array
    {
        return DB::transaction(function () use ($id): array {
            $tenant = Tenant::query()->lockForUpdate()->findOrFail($id);

            $keys = $this->generateKeyPair();

            $tenant->update([
                'api_key' => $keys['apiKey'],
                'secret_key' => $keys['secretKey'],
            ]);

            return [
                'id' => $tenant->id,
                'appId' => $tenant->app_id,
                'environment' => $tenant->environment->value,
                'apiKey' => $keys['apiKey'],
                'secretKey' => $keys['secretKey'],
                'rotatedAt' => now()->toIso8601String(),
            ];
        });
    }

    /**
     * @return array{apiKey: string, secretKey: string}
     */
    private function generateKeyPair(): array
    {
        return [
            'apiKey' => $this->generateKey('sig_', 32),
            'secretKey' => $this->generateKey('sk_', 48),
        ];
    }

    private function generateKey(string $prefix, int $length): string
    {
        return $prefix . Str::random($length);
    }

    private function generateUniqueAppId(string $name): string
    {
        $baseSlug = Str::slug($name);
        if ($baseSlug === '') {
            $baseSlug = 'tenant';
        }

        $baseSlug = substr($baseSlug, 0, 56);
        $candidate = $baseSlug;

        while (Tenant::query()->where('app_id', $candidate)->exists()) {
            $suffix = Str::lower(Str::random(5));
            $candidate = substr($baseSlug, 0, 58).'-'.$suffix;
        }

        return $candidate;
    }

    /**
     * @return array{tenant: Tenant, environment: Environment}
     */
    public function verifyS2SRequest(
        string $method,
        string $path,
        string $rawBody,
        ?string $apiKey,
        ?string $timestamp,
        ?string $signature,
    ): array {
        if (empty($apiKey) || empty($timestamp) || empty($signature)) {
            throw new BusinessException(
                'Missing required authentication headers.',
                401,
                'MISSING_AUTH_HEADERS',
            );
        }

        if (!ctype_digit($timestamp)) {
            throw new BusinessException(
                'Invalid timestamp format.',
                401,
                'INVALID_TIMESTAMP',
            );
        }

        $toleranceSeconds = (int) config('sigpay.s2s.timestamp_tolerance_seconds', 300);

        if (abs(time() - (int) $timestamp) > $toleranceSeconds) {
            throw new BusinessException(
                'Request timestamp has expired.',
                401,
                'TIMESTAMP_EXPIRED',
            );
        }

        if (!str_starts_with($apiKey, 'sig_')) {
            throw new BusinessException(
                'Invalid tenant credentials.',
                401,
                'INVALID_TENANT_CREDENTIALS',
            );
        }

        $tenant = Tenant::query()->where('api_key', $apiKey)->first();

        if (!$tenant) {
            throw new BusinessException(
                'Invalid tenant credentials.',
                401,
                'INVALID_TENANT_CREDENTIALS',
            );
        }

        $secretKey = (string) $tenant->secret_key;
        $canonicalPayload = strtoupper($method) . "\n" . $path . "\n" . $timestamp . "\n" . hash('sha256', $rawBody);
        $expectedSignature = hash_hmac('sha256', $canonicalPayload, $secretKey);

        if (!hash_equals($expectedSignature, strtolower($signature))) {
            throw new BusinessException(
                'Invalid tenant credentials.',
                401,
                'INVALID_TENANT_CREDENTIALS',
            );
        }

        if (!$tenant->is_active) {
            throw new BusinessException(
                'Tenant account is inactive.',
                403,
                'TENANT_INACTIVE',
            );
        }

        return [
            'tenant' => $tenant,
            'environment' => $tenant->environment,
        ];
    }

    public function signOutboundWebhook(
        Tenant $tenant,
        int $timestamp,
        string $rawJsonBody,
    ): string {
        return hash_hmac('sha256', "{$timestamp}.{$rawJsonBody}", (string) $tenant->secret_key);
    }

    public function resolveWebhookUrl(Tenant $tenant): ?string
    {
        return $tenant->webhook_url;
    }

    public function resolveResultUrl(Tenant $tenant): ?string
    {
        return $tenant->result_url;
    }

    public function resolveCancelUrl(Tenant $tenant): ?string
    {
        return $tenant->cancel_url ?? $tenant->result_url;
    }
}
