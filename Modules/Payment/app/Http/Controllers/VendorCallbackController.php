<?php

namespace Modules\Payment\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Modules\Payment\Services\VendorCallbackService;

class VendorCallbackController extends Controller
{
    public function __construct(
        private readonly VendorCallbackService $vendorCallbackService,
    ) {}

    public function handle(Request $request, string $vendorCode): Response
    {
        return $this->vendorCallbackService->handleCallback(
            vendorCode: $vendorCode,
            headers: $request->headers->all(),
            payload: $request->all(),
            method: $request->method(),
            rawBody: $request->getContent(),
        );
    }

    public function return(Request $request, string $vendorCode): RedirectResponse
    {
        $targetUrl = $this->vendorCallbackService->handleReturn(
            vendorCode: $vendorCode,
            headers: $request->headers->all(),
            payload: $request->all(),
            method: $request->method(),
            rawBody: $request->getContent(),
        );

        return redirect()->away($targetUrl, 303);
    }
}
