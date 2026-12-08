<?php

namespace Modules\Tenant\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Vendor\Http\Resources\VendorAccountResource;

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
            'sandboxApiKey' => $this->sandbox_api_key,
            'prodApiKey' => $this->prod_api_key,
            'sandboxVendorAccountId' => $this->sandbox_vendor_account_id,
            'prodVendorAccountId' => $this->prod_vendor_account_id,
            'sandboxVendorAccount' => $this->whenLoaded(
                'sandboxVendorAccount',
                fn () => $this->sandboxVendorAccount ? new VendorAccountResource($this->sandboxVendorAccount) : null
            ),
            'prodVendorAccount' => $this->whenLoaded(
                'prodVendorAccount',
                fn () => $this->prodVendorAccount ? new VendorAccountResource($this->prodVendorAccount) : null
            ),
            'sandboxWebhookUrl' => $this->sandbox_webhook_url,
            'prodWebhookUrl' => $this->prod_webhook_url,
            'sandboxDefaultRedirectUrl' => $this->sandbox_default_redirect_url,
            'prodDefaultRedirectUrl' => $this->prod_default_redirect_url,
            'isActive' => (bool) $this->is_active,
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ];
    }
}
