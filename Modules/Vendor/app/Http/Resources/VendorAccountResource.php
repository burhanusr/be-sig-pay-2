<?php

namespace Modules\Vendor\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class VendorAccountResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $credentials = is_array($this->credentials) ? $this->credentials : [];
        $configuredKeys = array_keys(array_filter(
            $credentials,
            static fn ($value): bool => $value !== null && $value !== ''
        ));
        sort($configuredKeys);

        return [
            'id' => $this->id,
            'vendorId' => $this->vendor_id,
            'name' => $this->name,
            'environment' => $this->environment->value,
            'isActive' => (bool) $this->is_active,
            'configuredCredentialKeys' => $configuredKeys,
            'vendor' => $this->whenLoaded('vendor', fn () => new VendorResource($this->vendor)),
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ];
    }
}
