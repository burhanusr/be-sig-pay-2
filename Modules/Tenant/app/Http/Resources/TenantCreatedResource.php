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
            'secretKey' => $this->secret_key,
        ]);
    }
}
