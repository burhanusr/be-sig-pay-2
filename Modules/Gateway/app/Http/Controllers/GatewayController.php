<?php

namespace Modules\Gateway\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Gateway\Http\Requests\GatewayIndexRequest;
use Modules\Gateway\Http\Requests\UpdateGatewayStatusRequest;
use Modules\Gateway\Http\Resources\PaymentGatewayResource;
use Modules\Gateway\Services\GatewayService;

class GatewayController extends Controller
{
    public function __construct(
        private readonly GatewayService $gatewayService,
    ) {}

    public function index(GatewayIndexRequest $request): JsonResponse
    {
        $dto = [
            'page' => $request->validated('page', 1),
            'perPage' => $request->validated('perPage', 15),
            'search' => $request->validated('search'),
            'driver' => $request->validated('driver'),
            'sortField' => $request->validated('sortField', 'name'),
            'sortDirection' => $request->validated('sortDirection', 'asc'),
            'isActive' => $request->has('isActive') ? $request->boolean('isActive') : null,
        ];

        $gateways = $this->gatewayService->paginateGateways($dto);

        return response()->success(
            PaymentGatewayResource::collection($gateways)->response()->getData(true),
            'Payment gateways retrieved successfully.'
        );
    }

    public function show(string $id): JsonResponse
    {
        $gateway = $this->gatewayService->findGatewayOrFail($id);

        return response()->success(
            new PaymentGatewayResource($gateway),
            'Payment gateway retrieved successfully.'
        );
    }

    public function updateStatus(UpdateGatewayStatusRequest $request, string $id): JsonResponse
    {
        $gateway = $this->gatewayService->updateGatewayStatus($id, $request->boolean('isActive'));

        return response()->success(
            new PaymentGatewayResource($gateway),
            'Payment gateway status updated successfully.'
        );
    }
}
