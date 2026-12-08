<?php

namespace Modules\Tenant\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Tenant\Services\TenantService;
use Symfony\Component\HttpFoundation\Response;

class VerifyTenantSignature
{
    public function __construct(
        private readonly TenantService $tenantService,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $authenticatedTenant = $this->tenantService->verifyS2SRequest(
            method: $request->getMethod(),
            path: $request->getPathInfo(),
            rawBody: $request->getContent(),
            apiKey: $request->header('X-Api-Key'),
            timestamp: $request->header('X-Timestamp'),
            signature: $request->header('X-Signature'),
        );

        $request->attributes->set('tenant', $authenticatedTenant['tenant']);
        $request->attributes->set('tenant_environment', $authenticatedTenant['environment']);

        return $next($request);
    }
}
