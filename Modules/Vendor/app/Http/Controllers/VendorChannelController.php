<?php

namespace Modules\Vendor\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Vendor\Http\Requests\UpdateVendorChannelRequest;
use Modules\Vendor\Http\Requests\UpdateVendorChannelStatusRequest;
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

    public function update(UpdateVendorChannelRequest $request, string $id): JsonResponse
    {
        $dto = [
            'minAmount' => (int) $request->validated('minAmount'),
            'maxAmount' => $request->validated('maxAmount') !== null ? (int) $request->validated('maxAmount') : null,
            'defaultExpiryMinutes' => (int) $request->validated('defaultExpiryMinutes'),
            'supportsCancel' => (bool) $request->validated('supportsCancel'),
        ];

        $updatedVendorChannel = $this->vendorService->updateVendorChannel($id, $dto);

        return response()->success(
            new VendorChannelResource($updatedVendorChannel),
            'Vendor channel updated successfully.'
        );
    }

    public function updateStatus(UpdateVendorChannelStatusRequest $request, string $id): JsonResponse
    {
        $dto = [
            'isActive' => (bool) $request->validated('isActive'),
        ];

        $updatedVendorChannel = $this->vendorService->updateVendorChannelStatus($id, $dto);

        return response()->success(
            new VendorChannelResource($updatedVendorChannel),
            'Vendor channel status updated successfully.'
        );
    }
}
