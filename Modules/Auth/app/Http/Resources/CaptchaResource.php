<?php

namespace Modules\Auth\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CaptchaResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'captchaId' => $this->resource['captchaId'],
            'imageDataUri' => $this->resource['imageDataUri'],
            'expiresInSeconds' => $this->resource['expiresInSeconds'],
        ];
    }
}
