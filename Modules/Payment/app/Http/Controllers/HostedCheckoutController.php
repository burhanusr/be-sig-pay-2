<?php

namespace Modules\Payment\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Payment\Http\Requests\SelectPaymentChannelRequest;
use Modules\Payment\Http\Requests\SimulatePaymentRequest;
use Modules\Payment\Http\Resources\HostedCheckoutResource;
use Modules\Payment\Services\HostedCheckoutService;

class HostedCheckoutController extends Controller
{
    public function __construct(
        private readonly HostedCheckoutService $hostedCheckoutService,
    ) {}

    public function show(Request $request, string $checkoutToken): JsonResponse
    {
        $checkout = $this->hostedCheckoutService->getCheckout($checkoutToken);

        return response()->success((new HostedCheckoutResource($checkout))->resolve($request));
    }

    public function selectChannel(SelectPaymentChannelRequest $request, string $checkoutToken): JsonResponse
    {
        $dto = [
            'paymentChannel' => $request->validated('paymentChannel'),
        ];

        $checkout = $this->hostedCheckoutService->selectChannel($checkoutToken, $dto);

        return response()->success((new HostedCheckoutResource($checkout))->resolve($request));
    }

    public function simulate(SimulatePaymentRequest $request, string $checkoutToken): JsonResponse
    {
        $dto = [
            'status' => $request->validated('status'),
        ];

        $checkout = $this->hostedCheckoutService->simulate($checkoutToken, $dto);

        return response()->success((new HostedCheckoutResource($checkout))->resolve($request));
    }
}
