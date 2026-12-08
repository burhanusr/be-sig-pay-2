<?php

namespace Modules\Vendor\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Vendor\Http\Requests\UpdateVendorStatusRequest;
use Modules\Vendor\Http\Requests\VendorIndexRequest;
use Modules\Vendor\Http\Resources\VendorResource;
use Modules\Vendor\Services\VendorService;

class VendorController extends Controller
{
    public function __construct(
        private readonly VendorService $vendorService,
    ) {}

    public function index(VendorIndexRequest $request): JsonResponse
    {
        $dto = [
            'page' => $request->validated('page', 1),
            'perPage' => $request->validated('perPage', 15),
            'search' => $request->validated('search'),
            'sortField' => $request->validated('sortField', 'name'),
            'sortDirection' => $request->validated('sortDirection', 'asc'),
            'isActive' => $request->has('isActive') ? $request->boolean('isActive') : null,
        ];

        $vendors = $this->vendorService->paginate($dto);

        return response()->success(
            VendorResource::collection($vendors),
            'Vendors retrieved successfully.'
        );
    }

    public function show(string $id): JsonResponse
    {
        $vendor = $this->vendorService->findOrFail($id);

        return response()->success(
            new VendorResource($vendor),
            'Vendor retrieved successfully.'
        );
    }

    public function updateStatus(UpdateVendorStatusRequest $request, string $id): JsonResponse
    {
        $dto = [
            'isActive' => (bool) $request->validated('isActive'),
        ];

        $updatedVendor = $this->vendorService->updateStatus($id, $dto);

        return response()->success(
            new VendorResource($updatedVendor),
            'Vendor status updated successfully.'
        );
    }
}
