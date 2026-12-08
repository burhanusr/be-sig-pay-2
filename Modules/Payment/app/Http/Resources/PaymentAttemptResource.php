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
            'vendorOrderId' => $this->vendor_order_id,
            'vendorReferenceId' => $this->vendor_reference_id,
            'paymentChannel' => $this->payment_channel_code,
            'amount' => $this->amount,
            'status' => $this->status->value,
            'instruction' => $this->instruction_type !== null ? [
                'type' => $this->instruction_type,
                'payload' => $this->instruction_payload ?? [],
            ] : null,
            'failureCode' => $this->failure_code,
            'failureMessage' => $this->failure_message,
            'expiresAt' => $this->expires_at?->toIso8601String(),
            'completedAt' => $this->completed_at?->toIso8601String(),
        ];
    }
}
