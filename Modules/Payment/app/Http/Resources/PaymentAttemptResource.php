<?php

namespace Modules\Payment\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Payment\Models\PaymentAttempt;

/**
 * @mixin PaymentAttempt
 */
class PaymentAttemptResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'gatewayOrderId' => $this->gateway_order_id,
            'gatewayReferenceId' => $this->gateway_reference_id,
            'channelCode' => $this->channel_code,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'status' => $this->status->value,
            'instruction' => [
                'type' => $this->instruction_type,
                'payload' => $this->instruction_payload ?? [],
            ],
            'expiresAt' => $this->expires_at->toIso8601String(),
            'paidAt' => $this->paid_at?->toIso8601String(),
            'cancelledAt' => $this->cancelled_at?->toIso8601String(),
        ];
    }
}
