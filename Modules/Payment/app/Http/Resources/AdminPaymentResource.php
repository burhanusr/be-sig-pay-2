<?php

namespace Modules\Payment\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Payment\Models\Payment;

/**
 * @mixin Payment
 */
class AdminPaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $checkoutBaseUrl = rtrim((string) config('sigpay.frontend_checkout_url', 'http://localhost:4200/checkout'), '/');

        return [
            'id' => $this->id,
            'tenantId' => $this->tenant_id,
            'environment' => $this->environment->value,
            'referenceId' => $this->reference_id,
            'externalOrderId' => $this->external_order_id,
            'checkoutToken' => $this->checkout_token,
            'checkoutUrl' => "{$checkoutBaseUrl}/{$this->checkout_token}",
            'amount' => $this->amount,
            'currency' => $this->currency,
            'status' => $this->status->value,
            'anomalyFlag' => $this->anomaly_flag->value,
            'paymentChannel' => $this->payment_channel_code,
            'customerName' => $this->customer_name,
            'customerEmail' => $this->customer_email,
            'customerPhone' => $this->customer_phone,
            'description' => $this->description,
            'redirectUrl' => $this->redirect_url,
            'metadata' => $this->metadata,
            'expiresAt' => $this->expires_at?->toIso8601String(),
            'paidAt' => $this->paid_at?->toIso8601String(),
            'cancelledAt' => $this->cancelled_at?->toIso8601String(),
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
            'tenant' => $this->whenLoaded('tenant', function (): ?array {
                if ($this->tenant === null) {
                    return null;
                }

                return [
                    'id' => $this->tenant->id,
                    'name' => $this->tenant->name,
                    'appId' => $this->tenant->app_id,
                    'isActive' => (bool) $this->tenant->is_active,
                ];
            }),
            'attempts' => $this->whenLoaded('attempts', function () use ($request): array {
                return $this->attempts->map(function ($attempt) use ($request): array {
                    $data = (new PaymentAttemptResource($attempt))->resolve($request);
                    $data['id'] = $attempt->id;
                    $data['createdAt'] = $attempt->created_at?->toIso8601String();
                    $data['vendorAccount'] = $attempt->relationLoaded('vendorAccount') && $attempt->vendorAccount !== null
                        ? [
                            'id' => $attempt->vendorAccount->id,
                            'name' => $attempt->vendorAccount->name,
                            'environment' => $attempt->vendorAccount->environment->value,
                            'vendor' => $attempt->vendorAccount->relationLoaded('vendor') && $attempt->vendorAccount->vendor !== null
                                ? [
                                    'id' => $attempt->vendorAccount->vendor->id,
                                    'code' => $attempt->vendorAccount->vendor->code->value,
                                    'name' => $attempt->vendorAccount->vendor->name,
                                ]
                                : null,
                        ]
                        : null;

                    return $data;
                })->values()->all();
            }),
            'webhookDeliveries' => $this->whenLoaded('webhookDeliveries', function (): array {
                return $this->webhookDeliveries->map(fn ($delivery): array => [
                    'id' => $delivery->id,
                    'event' => $delivery->event->value,
                    'targetUrl' => $delivery->target_url,
                    'status' => $delivery->status->value,
                    'httpStatus' => $delivery->http_status,
                    'attemptCount' => $delivery->attempt_count,
                    'nextRetryAt' => $delivery->next_retry_at?->toIso8601String(),
                    'updatedAt' => $delivery->updated_at?->toIso8601String(),
                ])->values()->all();
            }),
        ];
    }
}
