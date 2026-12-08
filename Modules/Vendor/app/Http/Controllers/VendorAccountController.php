<?php

namespace Modules\Vendor\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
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
}
