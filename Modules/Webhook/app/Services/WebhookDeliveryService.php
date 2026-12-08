<?php

namespace Modules\Webhook\Services;

use App\Exceptions\BusinessException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Models\Payment;
use Modules\Tenant\Services\TenantService;
use Modules\Webhook\Enums\WebhookDeliveryStatus;
use Modules\Webhook\Enums\WebhookEvent;
use Modules\Webhook\Jobs\DeliverTenantWebhookJob;
use Modules\Webhook\Models\WebhookDelivery;

class WebhookDeliveryService
{
    public function __construct(
        private readonly TenantService $tenantService,
    ) {}

    /**
     * @param  array<string, mixed>  $dto
     */
    public function paginate(array $dto): LengthAwarePaginator
    {
        $sortMap = [
            'createdAt' => 'created_at',
            'updatedAt' => 'updated_at',
            'attemptCount' => 'attempt_count',
            'status' => 'status',
        ];

        $sortColumn = $sortMap[$dto['sortField'] ?? 'createdAt'] ?? 'created_at';
        $sortDirection = strtolower((string) ($dto['sortDirection'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

        $query = WebhookDelivery::query()->with(['tenant', 'payment']);

        if (!empty($dto['tenantId'])) {
            $query->where('tenant_id', $dto['tenantId']);
        }

        if (!empty($dto['paymentId'])) {
            $query->where('payment_id', $dto['paymentId']);
        }

        if (!empty($dto['status'])) {
            $query->where('status', $dto['status']);
        }

        if (!empty($dto['event'])) {
            $query->where('event', $dto['event']);
        }

        if (!empty($dto['search'])) {
            $search = (string) $dto['search'];
            $query->where(function ($subQuery) use ($search): void {
                $subQuery->where('target_url', 'like', "%{$search}%")
                    ->orWhereHas('payment', function ($paymentQuery) use ($search): void {
                        $paymentQuery->where('reference_id', 'like', "%{$search}%");
                    });
            });
        }

        $perPage = (int) ($dto['perPage'] ?? 15);
        $page = (int) ($dto['page'] ?? 1);

        return $query
            ->orderBy($sortColumn, $sortDirection)
            ->paginate($perPage, ['*'], 'page', $page);
    }

    public function retry(string $id): WebhookDelivery
    {
        $delivery = WebhookDelivery::query()
            ->with(['tenant', 'payment'])
            ->findOrFail($id);

        if ($delivery->status === WebhookDeliveryStatus::SUCCESS) {
            throw new BusinessException('WEBHOOK_ALREADY_SUCCEEDED', 409, 'Webhook delivery has already succeeded.');
        }

        if ($delivery->status === WebhookDeliveryStatus::PENDING) {
            throw new BusinessException('WEBHOOK_DELIVERY_IN_PROGRESS', 409, 'Webhook delivery is currently in progress.');
        }

        $targetUrl = $this->tenantService->resolveWebhookUrl($delivery->tenant, $delivery->payment->environment);

        if ($targetUrl === null || $targetUrl === '') {
            throw new BusinessException(
                'TENANT_WEBHOOK_URL_NOT_CONFIGURED',
                422,
                'Tenant webhook URL is not configured for this environment.'
            );
        }

        $delivery->update([
            'target_url' => $targetUrl,
            'status' => WebhookDeliveryStatus::PENDING,
            'next_retry_at' => null,
        ]);

        DeliverTenantWebhookJob::dispatch($delivery->id, true);

        return $delivery->fresh(['tenant', 'payment']);
    }

    public function enqueueForPaymentStatusChanged(Payment $payment, PaymentStatus $newStatus): ?WebhookDelivery
    {
        $webhookEvent = WebhookEvent::fromPaymentStatus($newStatus);

        if ($webhookEvent === null) {
            return null;
        }

        $payment->loadMissing(['tenant', 'attempts']);
        $tenant = $payment->tenant;

        $targetUrl = $this->tenantService->resolveWebhookUrl($tenant, $payment->environment);

        if ($targetUrl === null || $targetUrl === '') {
            Log::info('Skipping outbound webhook: tenant webhook URL not configured.', [
                'payment_id' => $payment->id,
                'tenant_id' => $tenant->id,
                'environment' => $payment->environment->value,
                'event' => $webhookEvent->value,
            ]);

            return null;
        }

        $paidAttempt = $payment->attempts
            ->where('status', PaymentStatus::PAID)
            ->sortByDesc('created_at')
            ->first();

        $latestAttempt = $payment->attempts
            ->sortByDesc('created_at')
            ->first();

        $paymentChannel = $paidAttempt?->payment_channel_code
            ?? $latestAttempt?->payment_channel_code
            ?? $payment->payment_channel_code;

        $payload = [
            'event' => $webhookEvent->value,
            'referenceId' => $payment->reference_id,
            'externalOrderId' => $payment->external_order_id,
            'environment' => $payment->environment->value,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'status' => $newStatus->value,
            'paymentChannel' => $paymentChannel,
            'paidAt' => $payment->paid_at?->toIso8601String(),
            'timestamp' => now()->toIso8601String(),
        ];

        $delivery = WebhookDelivery::query()->firstOrCreate(
            [
                'payment_id' => $payment->id,
                'event' => $webhookEvent,
            ],
            [
                'tenant_id' => $tenant->id,
                'target_url' => $targetUrl,
                'payload' => $payload,
                'status' => WebhookDeliveryStatus::PENDING,
                'attempt_count' => 0,
            ]
        );

        DeliverTenantWebhookJob::dispatch($delivery->id, false);

        return $delivery;
    }

    public function deliver(string $deliveryId, bool $isManualRetry = false): void
    {
        $delivery = WebhookDelivery::query()
            ->with(['payment', 'tenant'])
            ->find($deliveryId);

        if ($delivery === null || $delivery->status === WebhookDeliveryStatus::SUCCESS) {
            return;
        }

        $payment = $delivery->payment;
        $tenant = $delivery->tenant;

        $rawJsonBody = (string) json_encode($delivery->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timestamp = time();
        $signature = $this->tenantService->signOutboundWebhook(
            $tenant,
            $payment->environment,
            $timestamp,
            $rawJsonBody,
        );

        $ssrfError = $this->validateTargetUrl($delivery->target_url);

        if ($ssrfError !== null) {
            $this->recordFailure($delivery, $signature, null, $ssrfError, $isManualRetry);

            return;
        }

        try {
            $timeoutSeconds = (int) config('sigpay.webhook.timeout_seconds', 10);

            $response = Http::withoutRedirecting()
                ->timeout($timeoutSeconds)
                ->withHeaders([
                    'X-Webhook-Event' => $delivery->event->value,
                    'X-Webhook-Timestamp' => (string) $timestamp,
                    'X-Webhook-Signature' => $signature,
                ])
                ->withBody($rawJsonBody, 'application/json')
                ->post($delivery->target_url);

            $httpStatus = $response->status();
            $responseBody = $this->truncateResponseBody($response->body());

            if ($response->successful()) {
                $delivery->update([
                    'attempt_count' => $delivery->attempt_count + 1,
                    'signature' => $signature,
                    'http_status' => $httpStatus,
                    'response_body' => $responseBody,
                    'next_retry_at' => null,
                    'status' => WebhookDeliveryStatus::SUCCESS,
                ]);

                return;
            }

            $this->recordFailure($delivery, $signature, $httpStatus, $responseBody, $isManualRetry);
        } catch (\Throwable $exception) {
            $this->recordFailure(
                $delivery,
                $signature,
                null,
                $this->truncateResponseBody($exception->getMessage()),
                $isManualRetry,
            );
        }
    }

    private function recordFailure(
        WebhookDelivery $delivery,
        string $signature,
        ?int $httpStatus,
        string $responseBody,
        bool $isManualRetry,
    ): void {
        $attemptCount = $delivery->attempt_count + 1;
        $maxAttempts = (int) config('sigpay.webhook.max_attempts', 5);
        $backoffSeconds = (array) config('sigpay.webhook.backoff_seconds', [60, 300, 1800, 7200, 21600]);

        if (!$isManualRetry && $attemptCount < $maxAttempts) {
            $delay = (int) ($backoffSeconds[$attemptCount - 1] ?? end($backoffSeconds) ?: 60);

            $delivery->update([
                'attempt_count' => $attemptCount,
                'signature' => $signature,
                'http_status' => $httpStatus,
                'response_body' => $this->truncateResponseBody($responseBody),
                'next_retry_at' => now()->addSeconds($delay),
                'status' => WebhookDeliveryStatus::PENDING,
            ]);

            DeliverTenantWebhookJob::dispatch($delivery->id, false)->delay($delay);

            return;
        }

        $delivery->update([
            'attempt_count' => $attemptCount,
            'signature' => $signature,
            'http_status' => $httpStatus,
            'response_body' => $this->truncateResponseBody($responseBody),
            'next_retry_at' => null,
            'status' => WebhookDeliveryStatus::FAILED,
        ]);
    }

    private function truncateResponseBody(string $body): string
    {
        return mb_substr($body, 0, 4000);
    }

    private function validateTargetUrl(string $targetUrl): ?string
    {
        $parts = parse_url($targetUrl);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');

        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return 'Invalid webhook URL scheme or host.';
        }

        if (!config('sigpay.webhook.block_private_ips', false)) {
            return null;
        }

        $ip = filter_var($host, FILTER_VALIDATE_IP) !== false ? $host : gethostbyname($host);

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return 'Target webhook host resolves to a private or reserved IP address.';
        }

        return null;
    }
}
