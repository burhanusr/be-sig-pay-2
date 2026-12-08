<?php

namespace Modules\Vendor\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Vendor\Http\Requests\PaymentMethodIndexRequest;
use Modules\Vendor\Http\Requests\UpdatePaymentMethodRequest;
use Modules\Vendor\Http\Requests\UpdatePaymentMethodStatusRequest;
use Modules\Vendor\Http\Resources\PaymentMethodResource;
use Modules\Vendor\Services\VendorService;

class PaymentMethodController extends Controller
{
    public function __construct(
        private readonly VendorService $vendorService,
    ) {}

    public function index(PaymentMethodIndexRequest $request): JsonResponse
    {
        $dto = [
            'page' => $request->validated('page', 1),
            'perPage' => $request->validated('perPage', 15),
            'search' => $request->validated('search'),
            'sortField' => $request->validated('sortField', 'sortOrder'),
            'sortDirection' => $request->validated('sortDirection', 'asc'),
            'isActive' => $request->has('isActive') ? $request->boolean('isActive') : null,
        ];

        $paymentMethods = $this->vendorService->paginatePaymentMethods($dto);

        return response()->success(
            PaymentMethodResource::collection($paymentMethods),
            'Payment methods retrieved successfully.'
        );
    }

    public function update(UpdatePaymentMethodRequest $request, string $id): JsonResponse
    {
        $dto = [
            'name' => $request->validated('name'),
            'sortOrder' => (int) $request->validated('sortOrder'),
        ];

        $updatedPaymentMethod = $this->vendorService->updatePaymentMethod($id, $dto);

        return response()->success(
            new PaymentMethodResource($updatedPaymentMethod),
            'Payment method updated successfully.'
        );
    }

    public function updateStatus(UpdatePaymentMethodStatusRequest $request, string $id): JsonResponse
    {
        $dto = [
            'isActive' => (bool) $request->validated('isActive'),
        ];

        $updatedPaymentMethod = $this->vendorService->updatePaymentMethodStatus($id, $dto);

        return response()->success(
            new PaymentMethodResource($updatedPaymentMethod),
            'Payment method status updated successfully.'
        );
    }
}
