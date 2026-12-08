<?php

namespace Modules\Vendor\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Vendor\Http\Requests\StoreVendorAccountRequest;
use Modules\Vendor\Http\Requests\UpdateVendorAccountRequest;
use Modules\Vendor\Http\Requests\UpdateVendorAccountStatusRequest;
use Modules\Vendor\Http\Requests\VendorAccountIndexRequest;
use Modules\Vendor\Http\Resources\VendorAccountResource;
use Modules\Vendor\Services\VendorService;

class VendorAccountController extends Controller
{
    public function __construct(
        private readonly VendorService $vendorService,
    ) {}

    public function index(VendorAccountIndexRequest $request): JsonResponse
    {
        $dto = [
            'page' => $request->validated('page', 1),
            'perPage' => $request->validated('perPage', 15),
            'search' => $request->validated('search'),
            'sortField' => $request->validated('sortField', 'name'),
            'sortDirection' => $request->validated('sortDirection', 'asc'),
            'vendorId' => $request->validated('vendorId'),
            'environment' => $request->validated('environment'),
            'isActive' => $request->has('isActive') ? $request->boolean('isActive') : null,
        ];

        $vendorAccounts = $this->vendorService->paginateAccounts($dto);

        return response()->success(
            VendorAccountResource::collection($vendorAccounts),
            'Vendor accounts retrieved successfully.'
        );
    }

    public function show(string $id): JsonResponse
    {
        $vendorAccount = $this->vendorService->findAccountOrFail($id);

        return response()->success(
            new VendorAccountResource($vendorAccount),
            'Vendor account retrieved successfully.'
        );
    }

    public function store(StoreVendorAccountRequest $request): JsonResponse
    {
        $dto = [
            'vendorId' => $request->validated('vendorId'),
            'name' => $request->validated('name'),
            'environment' => $request->validated('environment'),
            'credentials' => $request->validated('credentials', []),
            'isActive' => $request->has('isActive') ? $request->boolean('isActive') : true,
        ];

        $createdAccount = $this->vendorService->createAccount($dto);

        return response()->success(
            new VendorAccountResource($createdAccount),
            'Vendor account created successfully.',
            201
        );
    }

    public function update(UpdateVendorAccountRequest $request, string $id): JsonResponse
    {
        $dto = [];

        if ($request->has('name')) {
            $dto['name'] = $request->validated('name');
        }

        if ($request->has('credentials')) {
            $dto['credentials'] = $request->validated('credentials', []);
        }

        if ($request->has('isActive')) {
            $dto['isActive'] = $request->boolean('isActive');
        }

        $updatedAccount = $this->vendorService->updateAccount($id, $dto);

        return response()->success(
            new VendorAccountResource($updatedAccount),
            'Vendor account updated successfully.'
        );
    }

    public function updateStatus(UpdateVendorAccountStatusRequest $request, string $id): JsonResponse
    {
        $dto = [
            'isActive' => (bool) $request->validated('isActive'),
        ];

        $updatedAccount = $this->vendorService->updateAccountStatus($id, $dto);

        return response()->success(
            new VendorAccountResource($updatedAccount),
            'Vendor account status updated successfully.'
        );
    }
}
