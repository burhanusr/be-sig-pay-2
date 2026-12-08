<?php

namespace Modules\Vendor\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class VendorChannelResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'vendorId' => $this->vendor_id,
            'paymentChannelId' => $this->payment_channel_id,
            'vendorChannelCode' => $this->vendor_channel_code,
            'minAmount' => (int) $this->min_amount,
            'maxAmount' => $this->max_amount !== null ? (int) $this->max_amount : null,
            'defaultExpiryMinutes' => (int) $this->default_expiry_minutes,
            'supportsCancel' => (bool) $this->supports_cancel,
            'isActive' => (bool) $this->is_active,
            'vendor' => $this->whenLoaded('vendor', fn () => new VendorResource($this->vendor)),
            'paymentChannel' => $this->whenLoaded('paymentChannel', fn () => new PaymentChannelResource($this->paymentChannel)),
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ];
    }
}
