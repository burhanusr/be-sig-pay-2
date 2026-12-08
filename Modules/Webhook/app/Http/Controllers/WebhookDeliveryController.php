<?php

namespace Modules\Webhook\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Webhook\Http\Requests\IndexWebhookDeliveryRequest;
use Modules\Webhook\Http\Resources\WebhookDeliveryResource;
use Modules\Webhook\Services\WebhookDeliveryService;

class WebhookDeliveryController extends Controller
{
    public function __construct(
        private readonly WebhookDeliveryService $webhookDeliveryService,
    ) {}

    public function index(IndexWebhookDeliveryRequest $request): JsonResponse
    {
        $dto = [
            'page' => $request->validated('page', 1),
            'perPage' => $request->validated('perPage', 15),
            'tenantId' => $request->validated('tenantId'),
            'paymentId' => $request->validated('paymentId'),
            'status' => $request->validated('status'),
            'event' => $request->validated('event'),
            'search' => $request->validated('search'),
            'sortField' => $request->validated('sortField', 'createdAt'),
            'sortDirection' => $request->validated('sortDirection', 'desc'),
        ];

        $deliveries = $this->webhookDeliveryService->paginate($dto);

        return response()->success(
            WebhookDeliveryResource::collection($deliveries)->response()->getData(true),
            'Webhook deliveries retrieved successfully.'
        );
    }

    public function retry(string $id): JsonResponse
    {
        $delivery = $this->webhookDeliveryService->retry($id);

        return response()->success(
            new WebhookDeliveryResource($delivery),
            'Webhook delivery retried successfully.'
        );
    }
}
