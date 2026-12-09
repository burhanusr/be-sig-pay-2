<?php

namespace Modules\Payment\Services;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Modules\Gateway\Data\GatewayWebhookInput;
use Modules\Gateway\Models\PaymentGateway;
use Modules\Gateway\Services\GatewayService;
use Modules\Payment\Enums\GatewayWebhookProcessingStatus;
use Modules\Payment\Enums\PaymentAnomalyFlag;
use Modules\Payment\Enums\PaymentAttemptStatus;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Events\PaymentStatusChanged;
use Modules\Payment\Models\GatewayWebhook;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentAttempt;
use Modules\Tenant\Services\TenantService;

class GatewayWebhookService
{
    public function __construct(
        private readonly GatewayService $gatewayService,
        private readonly TenantService $tenantService,
    ) {}

    /**
     * @param  array<string, mixed>  $headers
     * @param  array<string, mixed>  $payload
     */
    public function handleWebhook(string $gatewayCode, array $headers, array $payload, string $rawBody = ''): Response
    {
        $result = $this->process($gatewayCode, $headers, $payload, $rawBody);

        return response(
            $result['body'],
            $result['status'],
            ['Content-Type' => $result['contentType']],
        );
    }

    /**
     * @param  array<string, mixed>  $headers
     * @param  array<string, mixed>  $payload
     */
    public function handleRedirect(string $gatewayCode, array $headers, array $payload, string $rawBody = ''): string
    {
        $result = $this->process($gatewayCode, $headers, $payload, $rawBody);

        /** @var Payment|null $payment */
        $payment = $result['payment'];

        if (!$payment) {
            return $this->checkoutBaseUrl();
        }

        $checkoutUrl = $this->checkoutBaseUrl().'/'.$payment->checkout_token;

        if ($payment->status === PaymentStatus::PENDING) {
            return $checkoutUrl;
        }

        $redirectUrl = is_string($payment->redirect_url) && $payment->redirect_url !== ''
            ? $payment->redirect_url
            : $this->tenantService->resolveRedirectUrl($payment->tenant);

        if (!is_string($redirectUrl) || $redirectUrl === '') {
            return $checkoutUrl;
        }

        return $this->appendQueryParams($redirectUrl, [
            'referenceId' => $payment->reference_id,
            'externalOrderId' => $payment->external_order_id,
            'status' => $payment->status->value,
        ]);
    }

    /**
     * @param  array<string, mixed>  $headers
     * @param  array<string, mixed>  $payload
     * @return array{body: string, status: int, contentType: string, payment: ?Payment}
     */
    private function process(string $gatewayCode, array $headers, array $payload, string $rawBody): array
    {
        $normalizedGatewayCode = strtolower($gatewayCode);

        $webhook = GatewayWebhook::create([
            'gateway_code' => $normalizedGatewayCode,
            'signature_valid' => false,
            'headers' => $headers,
            'payload' => $payload,
            'processing_status' => GatewayWebhookProcessingStatus::FAILED,
        ]);

        $paymentGateway = PaymentGateway::query()
            ->where('code', $normalizedGatewayCode)
            ->first();

        if ($paymentGateway === null) {
            $webhook->update([
                'processing_status' => GatewayWebhookProcessingStatus::FAILED,
                'note' => "Unknown gateway code: {$gatewayCode}",
            ]);

            return [
                'body' => 'Unknown gateway',
                'status' => 404,
                'contentType' => 'text/plain',
                'payment' => null,
            ];
        }

        $adapter = $this->gatewayService->adapterFor($paymentGateway);

        $input = new GatewayWebhookInput(
            payload: $payload,
            rawBody: $rawBody,
            headers: $headers,
        );

        $gatewayOrderId = $adapter->extractWebhookReference($input);
        $webhook->update(['gateway_order_id' => $gatewayOrderId]);

        if ($gatewayOrderId === null) {
            $webhook->update([
                'processing_status' => GatewayWebhookProcessingStatus::IGNORED,
                'note' => 'Missing gateway order reference',
            ]);

            return [
                'body' => 'OK',
                'status' => 200,
                'contentType' => 'text/plain',
                'payment' => null,
            ];
        }

        $attempt = PaymentAttempt::query()
            ->with(['paymentGateway', 'payment.tenant'])
            ->where('gateway_order_id', $gatewayOrderId)
            ->first();

        if (!$attempt) {
            $webhook->update([
                'processing_status' => GatewayWebhookProcessingStatus::IGNORED,
                'note' => 'Payment attempt not found',
            ]);

            return [
                'body' => 'OK',
                'status' => 200,
                'contentType' => 'text/plain',
                'payment' => null,
            ];
        }

        $payment = $attempt->payment;
        $attemptGateway = $attempt->paymentGateway;

        if ($attemptGateway === null || strtolower($attemptGateway->code) !== $normalizedGatewayCode) {
            $webhook->update([
                'payment_attempt_id' => $attempt->id,
                'processing_status' => GatewayWebhookProcessingStatus::FAILED,
                'note' => 'Cross-gateway webhook mismatch',
            ]);

            return [
                'body' => 'Cross-gateway mismatch',
                'status' => 400,
                'contentType' => 'text/plain',
                'payment' => $payment,
            ];
        }

        $parsed = $adapter->verifyAndParseWebhook($attemptGateway, $input, $payment->environment);

        $webhook->update([
            'payment_attempt_id' => $attempt->id,
            'signature_valid' => $parsed->signatureValid,
        ]);

        if (!$parsed->signatureValid) {
            $webhook->update([
                'processing_status' => GatewayWebhookProcessingStatus::FAILED,
                'note' => 'Invalid webhook signature',
            ]);

            return [
                'body' => 'Invalid signature',
                'status' => 400,
                'contentType' => 'text/plain',
                'payment' => $payment,
            ];
        }

        if ($parsed->amount !== null && $parsed->amount !== $payment->amount) {
            $webhook->update([
                'processing_status' => GatewayWebhookProcessingStatus::FAILED,
                'note' => 'Amount mismatch',
            ]);

            return [
                'body' => 'Amount mismatch',
                'status' => 400,
                'contentType' => 'text/plain',
                'payment' => $payment,
            ];
        }

        if ($parsed->currency !== null && strtoupper($parsed->currency) !== strtoupper($payment->currency)) {
            $webhook->update([
                'processing_status' => GatewayWebhookProcessingStatus::FAILED,
                'note' => 'Currency mismatch',
            ]);

            return [
                'body' => 'Currency mismatch',
                'status' => 400,
                'contentType' => 'text/plain',
                'payment' => $payment,
            ];
        }

        DB::transaction(function () use ($payment, $attempt, $webhook, $parsed): void {
            /** @var Payment $lockedPayment */
            $lockedPayment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            /** @var PaymentAttempt $lockedAttempt */
            $lockedAttempt = PaymentAttempt::query()->lockForUpdate()->findOrFail($attempt->id);

            $gatewayRef = $parsed->gatewayReferenceId ?? $lockedAttempt->gateway_reference_id;

            if ($parsed->status === 'PAID') {
                if ($lockedPayment->status === PaymentStatus::PENDING) {
                    $now = now();

                    $lockedAttempt->update([
                        'status' => PaymentAttemptStatus::PAID,
                        'gateway_reference_id' => $gatewayRef,
                        'paid_at' => $now,
                    ]);

                    $lockedPayment->update([
                        'status' => PaymentStatus::PAID,
                        'paid_at' => $now,
                    ]);

                    $webhook->update([
                        'processing_status' => GatewayWebhookProcessingStatus::PROCESSED,
                    ]);

                    DB::afterCommit(function () use ($lockedPayment): void {
                        PaymentStatusChanged::dispatch(
                            $lockedPayment->fresh(),
                            PaymentStatus::PENDING,
                            PaymentStatus::PAID,
                        );
                    });

                    return;
                }

                if ($lockedPayment->status === PaymentStatus::PAID) {
                    if ($lockedAttempt->status === PaymentAttemptStatus::PAID) {
                        $webhook->update([
                            'processing_status' => GatewayWebhookProcessingStatus::DUPLICATE,
                            'note' => 'Duplicate PAID webhook for same attempt',
                        ]);

                        return;
                    }

                    $lockedAttempt->update([
                        'status' => PaymentAttemptStatus::PAID,
                        'gateway_reference_id' => $gatewayRef,
                        'paid_at' => now(),
                    ]);

                    $lockedPayment->update([
                        'anomaly_flag' => PaymentAnomalyFlag::DUPLICATE_PAYMENT,
                    ]);

                    $webhook->update([
                        'processing_status' => GatewayWebhookProcessingStatus::PROCESSED,
                        'note' => 'Duplicate payment detected on another attempt',
                    ]);

                    return;
                }

                // Terminal payment (EXPIRED, CANCELLED, FAILED, REFUNDED)
                $lockedAttempt->update([
                    'status' => PaymentAttemptStatus::PAID,
                    'gateway_reference_id' => $gatewayRef,
                    'paid_at' => now(),
                ]);

                $lockedPayment->update([
                    'anomaly_flag' => PaymentAnomalyFlag::LATE_PAYMENT,
                ]);

                $webhook->update([
                    'processing_status' => GatewayWebhookProcessingStatus::PROCESSED,
                    'note' => 'Late payment received after terminal status',
                ]);

                return;
            }

            if (in_array($parsed->status, ['FAILED', 'EXPIRED', 'CANCELLED'], true)) {
                if ($lockedAttempt->status !== PaymentAttemptStatus::PAID) {
                    $lockedAttempt->update([
                        'status' => PaymentAttemptStatus::from($parsed->status),
                        'gateway_reference_id' => $gatewayRef,
                    ]);
                }
            }

            $webhook->update([
                'processing_status' => GatewayWebhookProcessingStatus::PROCESSED,
            ]);
        });

        $adapter->acknowledgeWebhook($attemptGateway, $input, $payment->environment);

        return [
            'body' => $parsed->ackBody,
            'status' => $parsed->ackStatusCode,
            'contentType' => $parsed->ackContentType,
            'payment' => $payment->fresh(['tenant']),
        ];
    }

    /**
     * @param  array<string, string>  $params
     */
    private function appendQueryParams(string $url, array $params): string
    {
        $parts = parse_url($url);

        if ($parts === false) {
            return $url;
        }

        $query = [];
        if (isset($parts['query'])) {
            parse_str($parts['query'], $query);
        }

        $mergedQuery = http_build_query(array_merge($query, $params));

        $rebuilt = '';
        if (isset($parts['scheme'])) {
            $rebuilt .= $parts['scheme'].'://';
        }
        if (isset($parts['user'])) {
            $rebuilt .= $parts['user'];
            if (isset($parts['pass'])) {
                $rebuilt .= ':'.$parts['pass'];
            }
            $rebuilt .= '@';
        }
        if (isset($parts['host'])) {
            $rebuilt .= $parts['host'];
        }
        if (isset($parts['port'])) {
            $rebuilt .= ':'.$parts['port'];
        }
        if (isset($parts['path'])) {
            $rebuilt .= $parts['path'];
        }
        if ($mergedQuery !== '') {
            $rebuilt .= '?'.$mergedQuery;
        }
        if (isset($parts['fragment'])) {
            $rebuilt .= '#'.$parts['fragment'];
        }

        return $rebuilt;
    }

    private function checkoutBaseUrl(): string
    {
        return rtrim((string) config('sigpay.frontend_checkout_url', 'http://localhost:4200/checkout'), '/');
    }
}
