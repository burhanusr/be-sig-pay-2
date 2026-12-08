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
            'sortField' => $request->validated('sortField', 'name'),
            'sortDirection' => $request->validated('sortDirection', 'asc'),
            'isActive' => $request->has('isActive') ? $request->boolean('isActive') : null,
        ];

        $tenants = $this->tenantService->paginate($dto);

        return response()->success(
            TenantResource::collection($tenants)->response()->getData(true),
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
            'sandboxVendorAccountId' => $request->validated('sandboxVendorAccountId'),
            'prodVendorAccountId' => $request->validated('prodVendorAccountId'),
            'sandboxWebhookUrl' => $request->validated('sandboxWebhookUrl'),
            'prodWebhookUrl' => $request->validated('prodWebhookUrl'),
            'sandboxDefaultRedirectUrl' => $request->validated('sandboxDefaultRedirectUrl'),
            'prodDefaultRedirectUrl' => $request->validated('prodDefaultRedirectUrl'),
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
            'sandboxVendorAccountId',
            'prodVendorAccountId',
            'sandboxWebhookUrl',
            'prodWebhookUrl',
            'sandboxDefaultRedirectUrl',
            'prodDefaultRedirectUrl',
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
        $rotatedKeys = $this->tenantService->rotateKeys($id, $request->validated('environment'));

        return response()->success(
            new TenantKeyRotatedResource($rotatedKeys),
            'Tenant keys rotated successfully.'
        );
    }
}
