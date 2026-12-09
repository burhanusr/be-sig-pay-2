<?php

namespace Modules\Gateway\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Gateway\Http\Requests\PaymentChannelIndexRequest;
use Modules\Gateway\Http\Requests\UpdatePaymentChannelStatusRequest;
use Modules\Gateway\Http\Resources\PaymentChannelResource;
use Modules\Gateway\Services\GatewayService;

class PaymentChannelController extends Controller
{
    public function __construct(
        private readonly GatewayService $gatewayService,
    ) {}

    public function index(PaymentChannelIndexRequest $request): JsonResponse
    {
        $dto = [
            'page' => $request->validated('page', 1),
            'perPage' => $request->validated('perPage', 15),
            'search' => $request->validated('search'),
            'paymentGatewayId' => $request->validated('paymentGatewayId'),
            'category' => $request->validated('category'),
            'sortField' => $request->validated('sortField', 'sortOrder'),
            'sortDirection' => $request->validated('sortDirection', 'asc'),
            'isActive' => $request->has('isActive') ? $request->boolean('isActive') : null,
        ];

        $channels = $this->gatewayService->paginatePaymentChannels($dto);

        return response()->success(
            PaymentChannelResource::collection($channels)->response()->getData(true),
            'Payment channels retrieved successfully.'
        );
    }

    public function updateStatus(UpdatePaymentChannelStatusRequest $request, string $id): JsonResponse
    {
        $channel = $this->gatewayService->updatePaymentChannelStatus($id, $request->boolean('isActive'));

        return response()->success(
            new PaymentChannelResource($channel),
            'Payment channel status updated successfully.'
        );
    }
}
