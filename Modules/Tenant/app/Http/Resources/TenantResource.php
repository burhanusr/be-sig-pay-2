<?php

namespace Modules\Tenant\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Gateway\Http\Resources\PaymentGatewayResource;

class TenantResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'appId' => $this->app_id,
            'environment' => $this->environment->value,
            'apiKey' => $this->api_key,
            'secretKey' => $this->secret_key,
            'paymentGatewayId' => $this->payment_gateway_id,
            'paymentGateway' => $this->whenLoaded(
                'paymentGateway',
                fn () => $this->paymentGateway ? new PaymentGatewayResource($this->paymentGateway) : null
            ),
            'webhookUrl' => $this->webhook_url,
            'resultUrl' => $this->result_url,
            'cancelUrl' => $this->cancel_url ?? $this->result_url,
            'isActive' => (bool) $this->is_active,
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ];
    }
}
