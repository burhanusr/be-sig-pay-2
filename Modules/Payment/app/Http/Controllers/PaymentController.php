<?php

namespace Modules\Payment\Http\Controllers;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Payment\Http\Requests\CreatePaymentRequest;
use Modules\Payment\Http\Resources\PaymentResource;
use Modules\Payment\Services\PaymentService;
use Modules\Tenant\Models\Tenant;
use Modules\Vendor\Enums\VendorEnvironment;

class PaymentController extends Controller
{
    public function __construct(
        private readonly PaymentService $paymentService,
    ) {}

    public function store(CreatePaymentRequest $request): JsonResponse
    {
        $idempotencyKey = $request->header('X-Idempotency-Key');
        if (!is_string($idempotencyKey) || $idempotencyKey === '' || strlen($idempotencyKey) > 128) {
            throw new BusinessException(
                'X-Idempotency-Key header is required and must be at most 128 characters.',
                422,
                'IDEMPOTENCY_KEY_REQUIRED',
            );
        }

        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');
        /** @var VendorEnvironment $environment */
        $environment = $request->attributes->get('tenant_environment');

        $dto = [
            'externalOrderId' => $request->validated('externalOrderId'),
            'amount' => $request->validated('amount'),
            'currency' => $request->validated('currency'),
            'description' => $request->validated('description'),
            'paymentChannel' => $request->validated('paymentChannel'),
            'customer' => $request->validated('customer'),
            'metadata' => $request->validated('metadata'),
            'expiresAt' => $request->validated('expiresAt'),
            'redirectUrl' => $request->validated('redirectUrl'),
        ];

        $result = $this->paymentService->create($tenant, $environment, $idempotencyKey, $dto);

        return response()
            ->success((new PaymentResource($result['payment']))->resolve($request))
            ->setStatusCode($result['created'] ? 201 : 200);
    }

    public function show(Request $request, string $referenceId): JsonResponse
    {
        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');
        /** @var VendorEnvironment $environment */
        $environment = $request->attributes->get('tenant_environment');

        $payment = $this->paymentService->findForTenant($tenant, $environment, $referenceId);

        return response()->success((new PaymentResource($payment))->resolve($request));
    }

    public function cancel(Request $request, string $referenceId): JsonResponse
    {
        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');
        /** @var VendorEnvironment $environment */
        $environment = $request->attributes->get('tenant_environment');

        $payment = $this->paymentService->cancel($tenant, $environment, $referenceId);

        return response()->success((new PaymentResource($payment))->resolve($request));
    }
}
