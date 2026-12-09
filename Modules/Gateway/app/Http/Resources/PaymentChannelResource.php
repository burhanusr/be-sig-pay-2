<?php

namespace Modules\Gateway\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PaymentChannelResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'paymentGatewayId' => $this->payment_gateway_id,
            'code' => $this->code,
            'category' => $this->category->value,
            'name' => $this->name,
            'icon' => $this->icon,
            'minAmount' => (int) $this->min_amount,
            'maxAmount' => $this->max_amount !== null ? (int) $this->max_amount : null,
            'defaultExpiryMinutes' => (int) $this->default_expiry_minutes,
            'supportsCancel' => (bool) $this->supports_cancel,
            'sortOrder' => (int) $this->sort_order,
            'isActive' => (bool) $this->is_active,
            'paymentGateway' => $this->whenLoaded('paymentGateway', fn () => [
                'id' => $this->paymentGateway->id,
                'code' => $this->paymentGateway->code,
                'driver' => $this->paymentGateway->driver->value,
                'name' => $this->paymentGateway->name,
                'isActive' => (bool) $this->paymentGateway->is_active,
            ]),
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ];
    }
}
