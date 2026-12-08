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
        $latestAttempt = $this->relationLoaded('latestAttempt') ? $this->latestAttempt : null;

        return [
            'referenceId' => $this->reference_id,
            'externalOrderId' => $this->external_order_id,
            'checkoutToken' => $this->checkout_token,
            'checkoutUrl' => "{$checkoutBaseUrl}/{$this->checkout_token}",
            'amount' => $this->amount,
            'currency' => $this->currency,
            'status' => $this->status->value,
            'paymentChannel' => $this->payment_channel_code,
            'description' => $this->description,
            'redirectUrl' => $this->redirect_url,
            'metadata' => $this->metadata,
            'expiresAt' => $this->expires_at->toIso8601String(),
            'paidAt' => $this->paid_at?->toIso8601String(),
            'cancelledAt' => $this->cancelled_at?->toIso8601String(),
            'activeAttempt' => $latestAttempt !== null ? (new PaymentAttemptResource($latestAttempt))->resolve($request) : null,
        ];
    }
}
