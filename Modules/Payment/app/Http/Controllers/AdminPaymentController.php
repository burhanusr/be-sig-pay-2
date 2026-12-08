<?php

namespace Modules\Payment\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Payment\Http\Requests\CreateDemoPaymentRequest;
use Modules\Payment\Http\Requests\IndexPaymentRequest;
use Modules\Payment\Http\Requests\IndexVendorCallbackRequest;
use Modules\Payment\Http\Resources\AdminPaymentResource;
use Modules\Payment\Http\Resources\VendorCallbackResource;
use Modules\Payment\Services\AdminPaymentService;

class AdminPaymentController extends Controller
{
    public function __construct(
        private readonly AdminPaymentService $adminPaymentService,
    ) {}

    public function index(IndexPaymentRequest $request): JsonResponse
    {
        $dto = [
            'page' => $request->validated('page', 1),
            'perPage' => $request->validated('perPage', 15),
            'search' => $request->validated('search'),
            'tenantId' => $request->validated('tenantId'),
            'environment' => $request->validated('environment'),
            'status' => $request->validated('status'),
            'anomalyFlag' => $request->validated('anomalyFlag'),
            'sortField' => $request->validated('sortField', 'createdAt'),
            'sortDirection' => $request->validated('sortDirection', 'desc'),
        ];

        $payments = $this->adminPaymentService->paginate($dto);

        return response()->success(
            AdminPaymentResource::collection($payments)->response()->getData(true),
            'Payments retrieved successfully.'
        );
    }

    public function show(string $id): JsonResponse
    {
        $payment = $this->adminPaymentService->findOrFail($id);

        return response()->success(
            new AdminPaymentResource($payment),
            'Payment retrieved successfully.'
        );
    }

    public function createDemo(CreateDemoPaymentRequest $request): JsonResponse
    {
        $dto = [
            'tenantId' => $request->validated('tenantId'),
            'amount' => $request->validated('amount'),
            'externalOrderId' => $request->validated('externalOrderId'),
            'paymentChannel' => $request->validated('paymentChannel'),
            'customer' => $request->validated('customer'),
            'redirectUrl' => $request->validated('redirectUrl'),
        ];

        $payment = $this->adminPaymentService->createDemo($dto);

        return response()->success(
            new AdminPaymentResource($payment),
            'Demo payment created successfully.',
            201
        );
    }

    public function sync(string $id): JsonResponse
    {
        $payment = $this->adminPaymentService->sync($id);

        return response()->success(
            new AdminPaymentResource($payment),
            'Payment synced successfully.'
        );
    }

    public function vendorCallbacks(IndexVendorCallbackRequest $request): JsonResponse
    {
        $dto = [
            'page' => $request->validated('page', 1),
            'perPage' => $request->validated('perPage', 15),
            'search' => $request->validated('search'),
            'vendorCode' => $request->validated('vendorCode'),
            'processingStatus' => $request->validated('processingStatus'),
            'signatureValid' => $request->has('signatureValid') ? $request->boolean('signatureValid') : null,
            'sortField' => $request->validated('sortField', 'createdAt'),
            'sortDirection' => $request->validated('sortDirection', 'desc'),
        ];

        $callbacks = $this->adminPaymentService->paginateVendorCallbacks($dto);

        return response()->success(
            VendorCallbackResource::collection($callbacks)->response()->getData(true),
            'Vendor callbacks retrieved successfully.'
        );
    }
}
