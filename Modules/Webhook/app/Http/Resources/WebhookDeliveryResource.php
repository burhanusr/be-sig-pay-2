<?php

namespace Modules\Webhook\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Webhook\Models\WebhookDelivery;

/**
 * @mixin WebhookDelivery
 */
class WebhookDeliveryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'paymentId' => $this->payment_id,
            'tenantId' => $this->tenant_id,
            'event' => $this->event->value,
            'targetUrl' => $this->target_url,
            'payload' => $this->payload,
            'signature' => $this->signature,
            'httpStatus' => $this->http_status,
            'responseBody' => $this->response_body,
            'attemptCount' => $this->attempt_count,
            'nextRetryAt' => $this->next_retry_at?->toIso8601String(),
            'status' => $this->status->value,
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
            'tenant' => $this->whenLoaded('tenant', function (): ?array {
                if ($this->tenant === null) {
                    return null;
                }

                return [
                    'id' => $this->tenant->id,
                    'name' => $this->tenant->name,
                    'appId' => $this->tenant->app_id,
                ];
            }),
            'payment' => $this->whenLoaded('payment', function (): ?array {
                if ($this->payment === null) {
                    return null;
                }

                return [
                    'id' => $this->payment->id,
                    'referenceId' => $this->payment->reference_id,
                    'externalOrderId' => $this->payment->external_order_id,
                    'environment' => $this->payment->environment->value,
                    'status' => $this->payment->status->value,
                ];
            }),
        ];
    }
}
