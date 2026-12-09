<?php

namespace Modules\Payment\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Payment\Http\Requests\SelectPaymentChannelRequest;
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
            'channelCode' => $request->validated('channelCode'),
        ];

        $checkout = $this->hostedCheckoutService->selectChannel($checkoutToken, $dto);

        return response()->success((new HostedCheckoutResource($checkout))->resolve($request));
    }

    public function cancel(Request $request, string $checkoutToken): JsonResponse
    {
        $checkout = $this->hostedCheckoutService->cancel($checkoutToken);

        return response()->success((new HostedCheckoutResource($checkout))->resolve($request));
    }
}
