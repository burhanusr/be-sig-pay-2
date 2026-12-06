<?php

namespace Modules\Auth\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SsoStatusResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'activeProvider' => $this->resource['activeProvider'],
            'ssoEnabled' => (bool) $this->resource['ssoEnabled'],
            'ssoLoginUrl' => $this->resource['ssoLoginUrl'],
        ];
    }
}
