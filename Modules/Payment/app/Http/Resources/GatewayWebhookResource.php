<?php

namespace Modules\Payment\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Payment\Models\GatewayWebhook;

/**
 * @mixin GatewayWebhook
 */
class GatewayWebhookResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'paymentAttemptId' => $this->payment_attempt_id,
            'gatewayCode' => $this->gateway_code,
            'gatewayOrderId' => $this->gateway_order_id,
            'signatureValid' => (bool) $this->signature_valid,
            'headers' => $this->headers,
            'payload' => $this->payload,
            'processingStatus' => $this->processing_status->value,
            'note' => $this->note,
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ];
    }
}
