<?php

namespace Modules\Vendor\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class VendorResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code->value,
            'name' => $this->name,
            'isActive' => (bool) $this->is_active,
            'vendorAccountsCount' => $this->whenCounted('vendorAccounts', $this->vendor_accounts_count),
            'vendorChannelsCount' => $this->whenCounted('vendorChannels', $this->vendor_channels_count),
            'vendorChannels' => $this->whenLoaded('vendorChannels', fn () => VendorChannelResource::collection($this->vendorChannels)),
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ];
    }
}
