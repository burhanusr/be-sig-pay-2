<?php

namespace Modules\Payment\Services;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Modules\Payment\Enums\CallbackProcessingStatus;
use Modules\Payment\Enums\PaymentAnomalyFlag;
use Modules\Payment\Enums\PaymentAttemptStatus;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Events\PaymentStatusChanged;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentAttempt;
use Modules\Payment\Models\VendorCallback;
use Modules\Tenant\Services\TenantService;
use Modules\Vendor\Data\VendorCallbackInput;
use Modules\Vendor\Services\VendorService;
use Throwable;

class VendorCallbackService
{
    public function __construct(
        private readonly VendorService $vendorService,
        private readonly TenantService $tenantService,
    ) {}

    /**
     * @param  array<string, mixed>  $headers
     * @param  array<string, mixed>  $payload
     */
    public function handleCallback(string $vendorCode, array $headers, array $payload, string $method = 'POST', string $rawBody = ''): Response
    {
        $result = $this->process($vendorCode, $headers, $payload, $method, $rawBody);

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
    public function handleReturn(string $vendorCode, array $headers, array $payload, string $method = 'GET', string $rawBody = ''): string
    {
        $result = $this->process($vendorCode, $headers, $payload, $method, $rawBody);

        /** @var Payment|null $payment */
        $payment = $result['payment'];

        if (!$payment) {
            return $this->checkoutBaseUrl();
        }

        $checkoutUrl = $this->checkoutBaseUrl().'/'.$payment->checkout_token;

        if ($payment->status === PaymentStatus::PENDING) {
            return $checkoutUrl;
        }

        if (is_string($payment->redirect_url) && $payment->redirect_url !== '') {
            return $payment->redirect_url;
        }

        $defaultRedirect = $this->tenantService->resolveDefaultRedirectUrl(
            $payment->tenant,
            $payment->environment,
        );

        return $defaultRedirect ?? $checkoutUrl;
    }

    /**
     * @param  array<string, mixed>  $headers
     * @param  array<string, mixed>  $payload
     * @return array{body: string, status: int, contentType: string, payment: ?Payment}
     */
    private function process(string $vendorCode, array $headers, array $payload, string $method, string $rawBody): array
    {
        $callback = VendorCallback::create([
            'vendor_code' => $vendorCode,
            'headers' => $headers,
            'payload' => $payload,
            'processing_status' => CallbackProcessingStatus::RECEIVED,
        ]);

        try {
            $adapter = $this->vendorService->adapterFor($vendorCode);
        } catch (Throwable) {
            $callback->update([
                'processing_status' => CallbackProcessingStatus::FAILED,
                'error_message' => "Unknown vendor code: {$vendorCode}",
                'processed_at' => now(),
            ]);

            return [
                'body' => 'Unknown vendor',
                'status' => 404,
                'contentType' => 'text/plain',
                'payment' => null,
            ];
        }

        $input = new VendorCallbackInput(
            headers: $headers,
            rawBody: $rawBody,
            payload: $payload,
            query: $method === 'GET' ? $payload : [],
        );

        $vendorOrderId = $adapter->extractCallbackReference($input);
        $callback->update(['vendor_order_id' => $vendorOrderId]);

        if ($vendorOrderId === null) {
            $callback->update([
                'processing_status' => CallbackProcessingStatus::IGNORED,
                'error_message' => 'Missing vendor order reference',
                'processed_at' => now(),
            ]);

            return [
                'body' => 'OK',
                'status' => 200,
                'contentType' => 'text/plain',
                'payment' => null,
            ];
        }

        $attempt = PaymentAttempt::query()
            ->with(['vendorAccount.vendor', 'payment.tenant'])
            ->where('vendor_order_id', $vendorOrderId)
            ->first();

        if (!$attempt) {
            $callback->update([
                'processing_status' => CallbackProcessingStatus::IGNORED,
                'error_message' => 'Payment attempt not found',
                'processed_at' => now(),
            ]);

            return [
                'body' => 'OK',
                'status' => 200,
                'contentType' => 'text/plain',
                'payment' => null,
            ];
        }

        $payment = $attempt->payment;
        $account = $attempt->vendorAccount;

        if ($account->vendor->code->value !== strtolower($vendorCode)) {
            $callback->update([
                'vendor_account_id' => $account->id,
                'payment_attempt_id' => $attempt->id,
                'processing_status' => CallbackProcessingStatus::FAILED,
                'error_message' => 'Cross-vendor callback mismatch',
                'processed_at' => now(),
            ]);

            return [
                'body' => 'Cross-vendor mismatch',
                'status' => 400,
                'contentType' => 'text/plain',
                'payment' => $payment,
            ];
        }

        $parsed = $adapter->verifyAndParseCallback($account, $input);

        $callback->update([
            'vendor_account_id' => $account->id,
            'payment_attempt_id' => $attempt->id,
            'vendor_reference_id' => $parsed->vendorReferenceId,
            'signature_valid' => $parsed->signatureValid,
        ]);

        if (!$parsed->signatureValid) {
            $callback->update([
                'processing_status' => CallbackProcessingStatus::FAILED,
                'error_message' => 'Invalid callback signature',
                'processed_at' => now(),
            ]);

            return [
                'body' => 'Invalid signature',
                'status' => 400,
                'contentType' => 'text/plain',
                'payment' => $payment,
            ];
        }

        if ($parsed->amount !== null && $parsed->amount !== $payment->amount) {
            $callback->update([
                'processing_status' => CallbackProcessingStatus::FAILED,
                'error_message' => 'Amount mismatch',
                'processed_at' => now(),
            ]);

            return [
                'body' => 'Amount mismatch',
                'status' => 400,
                'contentType' => 'text/plain',
                'payment' => $payment,
            ];
        }

        if ($parsed->currency !== null && strtoupper($parsed->currency) !== strtoupper($payment->currency)) {
            $callback->update([
                'processing_status' => CallbackProcessingStatus::FAILED,
                'error_message' => 'Currency mismatch',
                'processed_at' => now(),
            ]);

            return [
                'body' => 'Currency mismatch',
                'status' => 400,
                'contentType' => 'text/plain',
                'payment' => $payment,
            ];
        }

        DB::transaction(function () use ($payment, $attempt, $callback, $parsed): void {
            /** @var Payment $lockedPayment */
            $lockedPayment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            /** @var PaymentAttempt $lockedAttempt */
            $lockedAttempt = PaymentAttempt::query()->lockForUpdate()->findOrFail($attempt->id);

            $vendorRef = $parsed->vendorReferenceId ?? $lockedAttempt->vendor_reference_id;

            if ($parsed->status === 'PAID') {
                if ($lockedPayment->status === PaymentStatus::PENDING) {
                    $lockedAttempt->update([
                        'status' => PaymentAttemptStatus::PAID,
                        'vendor_reference_id' => $vendorRef,
                    ]);

                    $lockedPayment->update([
                        'status' => PaymentStatus::PAID,
                        'paid_at' => now(),
                    ]);

                    $callback->update([
                        'processing_status' => CallbackProcessingStatus::PROCESSED,
                        'processed_at' => now(),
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
                        $callback->update([
                            'processing_status' => CallbackProcessingStatus::DUPLICATE,
                            'processed_at' => now(),
                        ]);

                        return;
                    }

                    $lockedAttempt->update([
                        'status' => PaymentAttemptStatus::PAID,
                        'vendor_reference_id' => $vendorRef,
                    ]);

                    $lockedPayment->update([
                        'anomaly_flag' => PaymentAnomalyFlag::DUPLICATE_PAYMENT,
                    ]);

                    $callback->update([
                        'processing_status' => CallbackProcessingStatus::PROCESSED,
                        'processed_at' => now(),
                    ]);

                    return;
                }

                // Terminal payment (EXPIRED, CANCELLED, FAILED)
                $lockedAttempt->update([
                    'status' => PaymentAttemptStatus::PAID,
                    'vendor_reference_id' => $vendorRef,
                ]);

                $lockedPayment->update([
                    'anomaly_flag' => PaymentAnomalyFlag::LATE_PAYMENT,
                ]);

                $callback->update([
                    'processing_status' => CallbackProcessingStatus::PROCESSED,
                    'processed_at' => now(),
                ]);

                return;
            }

            if (in_array($parsed->status, ['FAILED', 'EXPIRED', 'CANCELLED'], true)) {
                if ($lockedAttempt->status !== PaymentAttemptStatus::PAID) {
                    $lockedAttempt->update([
                        'status' => PaymentAttemptStatus::from($parsed->status),
                        'vendor_reference_id' => $vendorRef,
                    ]);
                }
            }

            $callback->update([
                'processing_status' => CallbackProcessingStatus::PROCESSED,
                'processed_at' => now(),
            ]);
        });

        $adapter->acknowledgeCallback($account, $input);

        return [
            'body' => $parsed->ackBody,
            'status' => $parsed->ackStatusCode,
            'contentType' => $parsed->ackContentType,
            'payment' => $payment->fresh(['tenant']),
        ];
    }

    private function checkoutBaseUrl(): string
    {
        return rtrim((string) config('sigpay.frontend_checkout_url', 'http://localhost:4200/checkout'), '/');
    }
}
