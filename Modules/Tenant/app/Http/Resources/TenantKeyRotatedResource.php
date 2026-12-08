<?php

namespace Modules\Tenant\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin array{id: string, appId: string, environment: string, apiKey: string, secretKey: string, rotatedAt: string}
 */
class TenantKeyRotatedResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource['id'],
            'appId' => $this->resource['appId'],
            'environment' => $this->resource['environment'],
            'apiKey' => $this->resource['apiKey'],
            'secretKey' => $this->resource['secretKey'],
            'rotatedAt' => $this->resource['rotatedAt'],
        ];
    }
}
