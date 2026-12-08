<?php

namespace Modules\Vendor\Http\Resources;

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
            'paymentMethodId' => $this->payment_method_id,
            'code' => $this->code,
            'name' => $this->name,
            'sortOrder' => (int) $this->sort_order,
            'isActive' => (bool) $this->is_active,
            'paymentMethod' => $this->whenLoaded('paymentMethod', fn () => new PaymentMethodResource($this->paymentMethod)),
            'vendorChannels' => $this->whenLoaded('vendorChannels', fn () => VendorChannelResource::collection($this->vendorChannels)),
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ];
    }
}
