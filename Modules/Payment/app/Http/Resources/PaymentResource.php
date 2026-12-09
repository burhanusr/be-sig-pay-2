<?php

namespace Modules\Payment\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Payment\Models\Payment;

/**
 * @mixin Payment
 */
class PaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $checkoutBaseUrl = rtrim((string) config('sigpay.frontend_checkout_url', 'http://localhost:4200/checkout'), '/');

        return [
            'referenceId' => $this->reference_id,
            'externalOrderId' => $this->external_order_id,
            'environment' => $this->environment->value,
            'checkoutToken' => $this->checkout_token,
            'checkoutUrl' => "{$checkoutBaseUrl}/{$this->checkout_token}",
            'amount' => $this->amount,
            'currency' => $this->currency,
            'status' => $this->status->value,
            'channelCode' => $this->channel_code,
            'gatewayReferenceId' => $this->gateway_reference_id,
            'instruction' => $this->instruction_type !== null
                ? [
                    'type' => $this->instruction_type,
                    'payload' => $this->instruction_payload,
                ]
                : null,
            'description' => $this->description,
            'resultUrl' => $this->result_url,
            'cancelUrl' => $this->cancel_url ?? $this->result_url,
            'metadata' => $this->metadata,
            'expiresAt' => $this->expires_at->toIso8601String(),
            'paidAt' => $this->paid_at?->toIso8601String(),
            'cancelledAt' => $this->cancelled_at?->toIso8601String(),
        ];
    }
}
