<?php

namespace Modules\Tenant\Services;

use App\Exceptions\BusinessException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Tenant\Models\Tenant;
use Modules\Vendor\Enums\VendorEnvironment;
use Modules\Vendor\Models\VendorAccount;
use Modules\Vendor\Services\VendorService;

class TenantService
{
    public function __construct(
        private readonly VendorService $vendorService,
    ) {}

    /**
     * @param  array<string, mixed>  $dto
     */
    public function paginate(array $dto): LengthAwarePaginator
    {
        $query = Tenant::query()->with([
            'sandboxVendorAccount.vendor',
            'prodVendorAccount.vendor',
        ]);

        if (!empty($dto['search'])) {
            $searchTerm = $dto['search'];
            $query->where(function ($subQuery) use ($searchTerm): void {
                $subQuery->where('name', 'like', "%{$searchTerm}%")
                    ->orWhere('app_id', 'like', "%{$searchTerm}%");
            });
        }

        if (array_key_exists('isActive', $dto) && $dto['isActive'] !== null) {
            $query->where('is_active', (bool) $dto['isActive']);
        }

        $sortColumnMap = [
            'name' => 'name',
            'appId' => 'app_id',
            'createdAt' => 'created_at',
            'isActive' => 'is_active',
        ];

        $sortColumn = $sortColumnMap[$dto['sortField'] ?? 'name'] ?? 'name';
        $sortDirection = $dto['sortDirection'] ?? 'asc';
        $perPage = (int) ($dto['perPage'] ?? 15);
        $page = (int) ($dto['page'] ?? 1);

        return $query
            ->orderBy($sortColumn, $sortDirection)
            ->paginate($perPage, ['*'], 'page', $page);
    }

    public function findOrFail(string $id): Tenant
    {
        return Tenant::query()
            ->with(['sandboxVendorAccount.vendor', 'prodVendorAccount.vendor'])
            ->findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $dto
     */
    public function create(array $dto): Tenant
    {
        $this->validateVendorAccountIfPresent($dto['sandboxVendorAccountId'] ?? null, VendorEnvironment::SANDBOX);
        $this->validateVendorAccountIfPresent($dto['prodVendorAccountId'] ?? null, VendorEnvironment::PRODUCTION);

        $sandboxKeys = $this->generateKeyPair(VendorEnvironment::SANDBOX);
        $prodKeys = $this->generateKeyPair(VendorEnvironment::PRODUCTION);

        $tenant = Tenant::create([
            'name' => $dto['name'],
            'app_id' => $dto['appId'],
            'sandbox_api_key' => $sandboxKeys['apiKey'],
            'sandbox_secret_key' => $sandboxKeys['secretKey'],
            'prod_api_key' => $prodKeys['apiKey'],
            'prod_secret_key' => $prodKeys['secretKey'],
            'sandbox_vendor_account_id' => $dto['sandboxVendorAccountId'] ?? null,
            'prod_vendor_account_id' => $dto['prodVendorAccountId'] ?? null,
            'sandbox_webhook_url' => $dto['sandboxWebhookUrl'] ?? null,
            'prod_webhook_url' => $dto['prodWebhookUrl'] ?? null,
            'sandbox_default_redirect_url' => $dto['sandboxDefaultRedirectUrl'] ?? null,
            'prod_default_redirect_url' => $dto['prodDefaultRedirectUrl'] ?? null,
            'is_active' => $dto['isActive'] ?? true,
        ]);

        return $tenant->load(['sandboxVendorAccount.vendor', 'prodVendorAccount.vendor']);
    }

    /**
     * @param  array<string, mixed>  $dto
     */
    public function update(string $id, array $dto): Tenant
    {
        $tenant = $this->findOrFail($id);

        if (array_key_exists('sandboxVendorAccountId', $dto)) {
            $this->validateVendorAccountIfPresent(
                $dto['sandboxVendorAccountId'],
                VendorEnvironment::SANDBOX,
                $tenant->sandbox_vendor_account_id
            );
        }

        if (array_key_exists('prodVendorAccountId', $dto)) {
            $this->validateVendorAccountIfPresent(
                $dto['prodVendorAccountId'],
                VendorEnvironment::PRODUCTION,
                $tenant->prod_vendor_account_id
            );
        }

        $fieldMap = [
            'name' => 'name',
            'sandboxVendorAccountId' => 'sandbox_vendor_account_id',
            'prodVendorAccountId' => 'prod_vendor_account_id',
            'sandboxWebhookUrl' => 'sandbox_webhook_url',
            'prodWebhookUrl' => 'prod_webhook_url',
            'sandboxDefaultRedirectUrl' => 'sandbox_default_redirect_url',
            'prodDefaultRedirectUrl' => 'prod_default_redirect_url',
        ];

        $updates = [];
        foreach ($fieldMap as $dtoKey => $column) {
            if (array_key_exists($dtoKey, $dto)) {
                $updates[$column] = $dto[$dtoKey];
            }
        }

        if ($updates !== []) {
            $tenant->update($updates);
        }

        return $tenant->load(['sandboxVendorAccount.vendor', 'prodVendorAccount.vendor']);
    }

    public function updateStatus(string $id, bool $isActive): Tenant
    {
        $tenant = $this->findOrFail($id);
        $tenant->update(['is_active' => $isActive]);

        return $tenant->load(['sandboxVendorAccount.vendor', 'prodVendorAccount.vendor']);
    }

    /**
     * @return array{id: string, appId: string, environment: string, apiKey: string, secretKey: string, rotatedAt: string}
     */
    public function rotateKeys(string $id, string $environment): array
    {
        return DB::transaction(function () use ($id, $environment): array {
            $tenant = Tenant::query()->lockForUpdate()->findOrFail($id);

            $vendorEnvironment = VendorEnvironment::from($environment);
            $keys = $this->generateKeyPair($vendorEnvironment);

            $tenant->update($vendorEnvironment === VendorEnvironment::SANDBOX ? [
                'sandbox_api_key' => $keys['apiKey'],
                'sandbox_secret_key' => $keys['secretKey'],
            ] : [
                'prod_api_key' => $keys['apiKey'],
                'prod_secret_key' => $keys['secretKey'],
            ]);

            return [
                'id' => $tenant->id,
                'appId' => $tenant->app_id,
                'environment' => $environment,
                'apiKey' => $keys['apiKey'],
                'secretKey' => $keys['secretKey'],
                'rotatedAt' => now()->toIso8601String(),
            ];
        });
    }

    private function validateVendorAccountIfPresent(
        ?string $vendorAccountId,
        VendorEnvironment $environment,
        ?string $currentVendorAccountId = null,
    ): void {
        if (empty($vendorAccountId) || $vendorAccountId === $currentVendorAccountId) {
            return;
        }

        $this->vendorService->findActiveAccount($vendorAccountId, $environment);
    }

    /**
     * @return array{apiKey: string, secretKey: string}
     */
    private function generateKeyPair(VendorEnvironment $environment): array
    {
        $isSandbox = $environment === VendorEnvironment::SANDBOX;

        return [
            'apiKey' => $this->generateKey($isSandbox ? 'pk_sbx_' : 'pk_live_', 32),
            'secretKey' => $this->generateKey($isSandbox ? 'sk_sbx_' : 'sk_live_', 48),
        ];
    }

    private function generateKey(string $prefix, int $length): string
    {
        return $prefix.Str::random($length);
    }

    /**
     * @return array{tenant: Tenant, environment: VendorEnvironment}
     */
    public function verifyS2SRequest(
        string $method,
        string $path,
        string $rawBody,
        ?string $apiKey,
        ?string $timestamp,
        ?string $signature,
    ): array
    {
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

        if (str_starts_with($apiKey, 'pk_sbx_')) {
            $environment = VendorEnvironment::SANDBOX;
            $apiKeyColumn = 'sandbox_api_key';
            $secretColumn = 'sandbox_secret_key';
        } elseif (str_starts_with($apiKey, 'pk_live_')) {
            $environment = VendorEnvironment::PRODUCTION;
            $apiKeyColumn = 'prod_api_key';
            $secretColumn = 'prod_secret_key';
        } else {
            throw new BusinessException(
                'Invalid tenant credentials.',
                401,
                'INVALID_TENANT_CREDENTIALS',
            );
        }

        $tenant = Tenant::query()->where($apiKeyColumn, $apiKey)->first();

        if (!$tenant) {
            throw new BusinessException(
                'Invalid tenant credentials.',
                401,
                'INVALID_TENANT_CREDENTIALS',
            );
        }

        $secretKey = (string) $tenant->getAttribute($secretColumn);
        $canonicalPayload = strtoupper($method)."\n".$path."\n".$timestamp."\n".hash('sha256', $rawBody);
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
            'environment' => $environment,
        ];
    }

    public function resolveDefaultVendorAccount(Tenant $tenant, VendorEnvironment $environment): VendorAccount
    {
        $vendorAccountId = match ($environment) {
            VendorEnvironment::SANDBOX => $tenant->sandbox_vendor_account_id,
            VendorEnvironment::PRODUCTION => $tenant->prod_vendor_account_id,
        };

        if (!$vendorAccountId) {
            throw new BusinessException(
                'Tenant default vendor account is not configured for this environment.',
                422,
                'TENANT_VENDOR_ACCOUNT_NOT_CONFIGURED',
            );
        }

        return $this->vendorService->findActiveAccount($vendorAccountId, $environment);
    }

    public function signOutboundWebhook(
        Tenant $tenant,
        VendorEnvironment $environment,
        int $timestamp,
        string $rawJsonBody,
    ): string {
        $secretKey = match ($environment) {
            VendorEnvironment::SANDBOX => (string) $tenant->sandbox_secret_key,
            VendorEnvironment::PRODUCTION => (string) $tenant->prod_secret_key,
        };

        return hash_hmac('sha256', "{$timestamp}.{$rawJsonBody}", $secretKey);
    }

    public function resolveWebhookUrl(Tenant $tenant, VendorEnvironment $environment): ?string
    {
        return match ($environment) {
            VendorEnvironment::SANDBOX => $tenant->sandbox_webhook_url,
            VendorEnvironment::PRODUCTION => $tenant->prod_webhook_url,
        };
    }

    public function resolveDefaultRedirectUrl(Tenant $tenant, VendorEnvironment $environment): ?string
    {
        return match ($environment) {
            VendorEnvironment::SANDBOX => $tenant->sandbox_default_redirect_url,
            VendorEnvironment::PRODUCTION => $tenant->prod_default_redirect_url,
        };
    }
}
