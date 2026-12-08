<?php

namespace Modules\Vendor\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Vendor\Http\Requests\PaymentMethodIndexRequest;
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
}
