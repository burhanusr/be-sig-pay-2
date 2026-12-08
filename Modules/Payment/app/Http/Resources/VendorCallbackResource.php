<?php

namespace Modules\Payment\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Payment\Models\VendorCallback;

/**
 * @mixin VendorCallback
 */
class VendorCallbackResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'vendorCode' => $this->vendor_code,
            'vendorAccountId' => $this->vendor_account_id,
            'paymentAttemptId' => $this->payment_attempt_id,
            'vendorOrderId' => $this->vendor_order_id,
            'vendorReferenceId' => $this->vendor_reference_id,
            'headers' => $this->headers,
            'payload' => $this->payload,
            'signatureValid' => (bool) $this->signature_valid,
            'processingStatus' => $this->processing_status->value,
            'errorMessage' => $this->error_message,
            'processedAt' => $this->processed_at?->toIso8601String(),
            'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }
}
