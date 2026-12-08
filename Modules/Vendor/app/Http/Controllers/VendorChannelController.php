<?php

namespace Modules\Vendor\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Vendor\Http\Requests\VendorChannelIndexRequest;
use Modules\Vendor\Http\Resources\VendorChannelResource;
use Modules\Vendor\Services\VendorService;

class VendorChannelController extends Controller
{
    public function __construct(
        private readonly VendorService $vendorService,
    ) {}

    public function index(VendorChannelIndexRequest $request): JsonResponse
    {
        $dto = [
            'page' => $request->validated('page', 1),
            'perPage' => $request->validated('perPage', 15),
            'search' => $request->validated('search'),
            'sortField' => $request->validated('sortField', 'vendorChannelCode'),
            'sortDirection' => $request->validated('sortDirection', 'asc'),
            'vendorId' => $request->validated('vendorId'),
            'paymentChannelId' => $request->validated('paymentChannelId'),
            'isActive' => $request->has('isActive') ? $request->boolean('isActive') : null,
        ];

        $vendorChannels = $this->vendorService->paginateVendorChannels($dto);

        return response()->success(
            VendorChannelResource::collection($vendorChannels),
            'Vendor channels retrieved successfully.'
        );
    }
}
