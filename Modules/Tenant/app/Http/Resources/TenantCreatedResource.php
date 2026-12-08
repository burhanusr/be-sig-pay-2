<?php

namespace Modules\Tenant\Http\Resources;

use Illuminate\Http\Request;

class TenantCreatedResource extends TenantResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return array_merge(parent::toArray($request), [
            'sandboxSecretKey' => $this->sandbox_secret_key,
            'prodSecretKey' => $this->prod_secret_key,
        ]);
    }
}
