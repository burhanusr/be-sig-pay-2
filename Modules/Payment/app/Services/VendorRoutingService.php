<?php

namespace Modules\Payment\Services;

use Modules\Tenant\Models\Tenant;
use Modules\Tenant\Services\TenantService;
use Modules\Vendor\Enums\VendorEnvironment;
use Modules\Vendor\Models\VendorAccount;

class VendorRoutingService
{
    public function __construct(
        private readonly TenantService $tenantService,
    ) {}

    /**
     * Resolve the VendorAccount for a payment attempt.
     * Phase 1 delegates to the tenant's default vendor account per environment.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function resolve(
        Tenant $tenant,
        VendorEnvironment $environment,
        int $amount,
        ?string $paymentChannelCode = null,
        array $metadata = [],
    ): VendorAccount {
        return $this->tenantService->resolveDefaultVendorAccount($tenant, $environment);
    }
}
