<?php

namespace Modules\Vendor\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Vendor\Http\Requests\PaymentChannelIndexRequest;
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
}
