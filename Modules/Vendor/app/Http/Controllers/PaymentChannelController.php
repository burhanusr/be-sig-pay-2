<?php

namespace Modules\Vendor\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Vendor\Http\Requests\PaymentChannelIndexRequest;
use Modules\Vendor\Http\Requests\UpdatePaymentChannelRequest;
use Modules\Vendor\Http\Requests\UpdatePaymentChannelStatusRequest;
use Modules\Vendor\Http\Resources\PaymentChannelResource;
use Modules\Vendor\Services\VendorService;

class PaymentChannelController extends Controller
{
    public function __construct(
        private readonly VendorService $vendorService,
    ) {}

    public function index(PaymentChannelIndexRequest $request): JsonResponse
    {
        $dto = [
            'page' => $request->validated('page', 1),
            'perPage' => $request->validated('perPage', 15),
            'search' => $request->validated('search'),
            'sortField' => $request->validated('sortField', 'sortOrder'),
            'sortDirection' => $request->validated('sortDirection', 'asc'),
            'paymentMethodId' => $request->validated('paymentMethodId'),
            'isActive' => $request->has('isActive') ? $request->boolean('isActive') : null,
        ];

        $paymentChannels = $this->vendorService->paginatePaymentChannels($dto);

        return response()->success(
            PaymentChannelResource::collection($paymentChannels),
            'Payment channels retrieved successfully.'
        );
    }

    public function update(UpdatePaymentChannelRequest $request, string $id): JsonResponse
    {
        $dto = [
            'name' => $request->validated('name'),
            'sortOrder' => (int) $request->validated('sortOrder'),
        ];

        $updatedPaymentChannel = $this->vendorService->updatePaymentChannel($id, $dto);

        return response()->success(
            new PaymentChannelResource($updatedPaymentChannel),
            'Payment channel updated successfully.'
        );
    }

    public function updateStatus(UpdatePaymentChannelStatusRequest $request, string $id): JsonResponse
    {
        $dto = [
            'isActive' => (bool) $request->validated('isActive'),
        ];

        $updatedPaymentChannel = $this->vendorService->updatePaymentChannelStatus($id, $dto);

        return response()->success(
            new PaymentChannelResource($updatedPaymentChannel),
            'Payment channel status updated successfully.'
        );
    }
}
