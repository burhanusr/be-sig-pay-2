<?php

namespace Modules\Gateway\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Gateway\Services\GatewayService;

class PaymentGatewayResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $gatewayService = app(GatewayService::class);

        return [
            'id' => $this->id,
            'code' => $this->code,
            'driver' => $this->driver->value,
            'name' => $this->name,
            'isActive' => (bool) $this->is_active,
            'configuredEnvironments' => $gatewayService->configuredEnvironments($this->resource),
            'channelsCount' => $this->whenCounted('channels', $this->channels_count),
            'channels' => $this->whenLoaded('channels', fn () => PaymentChannelResource::collection($this->channels)),
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ];
    }
}
