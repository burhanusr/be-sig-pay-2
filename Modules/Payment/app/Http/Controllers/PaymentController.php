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

        $dto = [
            'externalOrderId' => $request->validated('externalOrderId'),
            'amount' => $request->validated('amount'),
            'currency' => $request->validated('currency'),
            'description' => $request->validated('description'),
            'customer' => $request->validated('customer'),
            'metadata' => $request->validated('metadata'),
            'resultUrl' => $request->validated('resultUrl'),
            'cancelUrl' => $request->validated('cancelUrl'),
        ];

        $result = $this->paymentService->create($tenant, $idempotencyKey, $dto);

        return response()
            ->success((new PaymentResource($result['payment']))->resolve($request))
            ->setStatusCode($result['created'] ? 201 : 200);
    }

    public function show(Request $request, string $referenceId): JsonResponse
    {
        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');

        $payment = $this->paymentService->findForTenant($tenant, $referenceId);

        return response()->success((new PaymentResource($payment))->resolve($request));
    }

    public function cancel(Request $request, string $referenceId): JsonResponse
    {
        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');

        $payment = $this->paymentService->cancel($tenant, $referenceId);

        return response()->success((new PaymentResource($payment))->resolve($request));
    }
}
