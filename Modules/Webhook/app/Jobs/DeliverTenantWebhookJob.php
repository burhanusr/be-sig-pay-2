<?php

namespace Modules\Webhook\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Webhook\Services\WebhookDeliveryService;

class DeliverTenantWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public readonly string $deliveryId,
        public readonly bool $isManualRetry = false,
    ) {}

    public function handle(WebhookDeliveryService $webhookDeliveryService): void
    {
        $webhookDeliveryService->deliver($this->deliveryId, $this->isManualRetry);
    }
}
