<?php

namespace Modules\Webhook\Listeners;

use Modules\Payment\Events\PaymentStatusChanged;
use Modules\Webhook\Services\WebhookDeliveryService;

class EnqueueWebhookOnPaymentStatusChanged
{
    public function __construct(
        private readonly WebhookDeliveryService $webhookDeliveryService,
    ) {}

    public function handle(PaymentStatusChanged $event): void
    {
        $this->webhookDeliveryService->enqueueForPaymentStatusChanged(
            $event->payment,
            $event->newStatus,
        );
    }
}
