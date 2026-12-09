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
        $activeAttempt = $payment->latestAttempt;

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
            'redirectUrl' => $payment->redirect_url,
            'isSandbox' => $payment->environment === Environment::SANDBOX,
            'activeAttempt' => $activeAttempt !== null ? (new PaymentAttemptResource($activeAttempt))->resolve($request) : null,
            'availablePaymentChannels' => $this->resource['availablePaymentChannels'],
        ];
    }
}
