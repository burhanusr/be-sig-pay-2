<?php

namespace Modules\Tenant\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Tenant\Http\Requests\IndexTenantRequest;
use Modules\Tenant\Http\Requests\RotateTenantKeysRequest;
use Modules\Tenant\Http\Requests\StoreTenantRequest;
use Modules\Tenant\Http\Requests\UpdateTenantRequest;
use Modules\Tenant\Http\Requests\UpdateTenantStatusRequest;
use Modules\Tenant\Http\Resources\TenantCreatedResource;
use Modules\Tenant\Http\Resources\TenantKeyRotatedResource;
use Modules\Tenant\Http\Resources\TenantResource;
use Modules\Tenant\Services\TenantService;

class TenantController extends Controller
{
    public function __construct(
        private readonly TenantService $tenantService,
    ) {}

    public function index(IndexTenantRequest $request): JsonResponse
    {
        $dto = [
            'page' => $request->validated('page', 1),
            'perPage' => $request->validated('perPage', 15),
            'search' => $request->validated('search'),
            'environment' => $request->validated('environment'),
            'paymentGatewayId' => $request->validated('paymentGatewayId'),
            'sortField' => $request->validated('sortField', 'name'),
            'sortDirection' => $request->validated('sortDirection', 'asc'),
            'isActive' => $request->has('isActive') ? $request->boolean('isActive') : null,
        ];

        $tenants = $this->tenantService->paginate($dto);

        return response()->success(
            TenantResource::collection($tenants),
            'Tenants retrieved successfully.'
        );
    }

    public function show(string $id): JsonResponse
    {
        $tenant = $this->tenantService->findOrFail($id);

        return response()->success(
            new TenantResource($tenant),
            'Tenant retrieved successfully.'
        );
    }

    public function store(StoreTenantRequest $request): JsonResponse
    {
        $dto = [
            'name' => $request->validated('name'),
            'appId' => $request->validated('appId'),
            'environment' => $request->validated('environment'),
            'paymentGatewayId' => $request->validated('paymentGatewayId'),
            'webhookUrl' => $request->validated('webhookUrl'),
            'resultUrl' => $request->validated('resultUrl'),
            'cancelUrl' => $request->validated('cancelUrl'),
            'isActive' => $request->has('isActive') ? $request->boolean('isActive') : true,
        ];

        $tenant = $this->tenantService->create($dto);

        return response()->success(
            new TenantCreatedResource($tenant),
            'Tenant created successfully.',
            201
        );
    }

    public function update(UpdateTenantRequest $request, string $id): JsonResponse
    {
        $validated = $request->validated();
        $allowedKeys = [
            'name',
            'environment',
            'paymentGatewayId',
            'webhookUrl',
            'resultUrl',
            'cancelUrl',
        ];
        $dto = array_intersect_key($validated, array_flip($allowedKeys));

        $tenant = $this->tenantService->update($id, $dto);

        return response()->success(
            new TenantResource($tenant),
            'Tenant updated successfully.'
        );
    }

    public function updateStatus(UpdateTenantStatusRequest $request, string $id): JsonResponse
    {
        $tenant = $this->tenantService->updateStatus($id, $request->boolean('isActive'));

        return response()->success(
            new TenantResource($tenant),
            'Tenant status updated successfully.'
        );
    }

    public function rotateKeys(RotateTenantKeysRequest $request, string $id): JsonResponse
    {
        $rotatedKeys = $this->tenantService->rotateKeys($id);

        return response()->success(
            new TenantKeyRotatedResource($rotatedKeys),
            'Tenant keys rotated successfully.'
        );
    }
}
