<?php

namespace Modules\Payment\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Gateway\Enums\Environment;
use Modules\Payment\Models\Payment;

class HostedCheckoutResource extends JsonResource
{
    /**
     * @param  array{payment: Payment, availablePaymentChannels: array<int, array<string, mixed>>}  $resource
     */
    public function __construct($resource)
    {
        parent::__construct($resource);
    }

    /**
     * Transform the hosted checkout payload into a JSON-serializable array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Payment $payment */
        $payment = $this->resource['payment'];

        return [
            'tenantName' => $payment->tenant?->name,
            'referenceId' => $payment->reference_id,
            'externalOrderId' => $payment->external_order_id,
            'environment' => $payment->environment->value,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'description' => $payment->description,
            'status' => $payment->status->value,
            'expiresAt' => $payment->expires_at->toIso8601String(),
            'paidAt' => $payment->paid_at?->toIso8601String(),
            'cancelledAt' => $payment->cancelled_at?->toIso8601String(),
            'resultUrl' => $payment->result_url,
            'cancelUrl' => $payment->cancel_url,
            'isSandbox' => $payment->environment === Environment::SANDBOX,
            'customer' => [
                'name' => $payment->customer_name,
                'email' => $payment->customer_email,
                'phone' => $payment->customer_phone,
            ],
            'channelCode' => $payment->channel_code,
            'gatewayReferenceId' => $payment->gateway_reference_id,
            'instruction' => $payment->instruction_type !== null
                ? [
                    'type' => $payment->instruction_type,
                    'payload' => $payment->instruction_payload,
                ]
                : null,
            'availablePaymentChannels' => $this->resource['availablePaymentChannels'],
        ];
    }
}
