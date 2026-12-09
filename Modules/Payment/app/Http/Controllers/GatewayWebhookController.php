<?php

namespace Modules\Payment\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Modules\Payment\Services\GatewayWebhookService;

class GatewayWebhookController extends Controller
{
    public function __construct(
        private readonly GatewayWebhookService $gatewayWebhookService,
    ) {}

    public function webhook(Request $request, string $gatewayCode): Response
    {
        return $this->gatewayWebhookService->handleWebhook(
            gatewayCode: $gatewayCode,
            headers: $request->headers->all(),
            payload: $request->all(),
            rawBody: $request->getContent(),
        );
    }

    public function redirect(Request $request, string $gatewayCode): RedirectResponse
    {
        $targetUrl = $this->gatewayWebhookService->handleRedirect(
            gatewayCode: $gatewayCode,
            headers: $request->headers->all(),
            payload: $request->all(),
            rawBody: $request->getContent(),
        );

        return redirect()->away($targetUrl, 303);
    }
}
