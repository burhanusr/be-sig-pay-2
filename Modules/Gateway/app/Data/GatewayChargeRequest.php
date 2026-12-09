<?php

namespace Modules\Gateway\Data;

use DateTimeInterface;

readonly class GatewayChargeRequest
{
    public function __construct(
        public string $gatewayOrderId,
        public int $amount,
        public string $currency = 'IDR',
        public ?string $customerName = null,
        public ?string $customerEmail = null,
        public ?string $customerPhone = null,
        public ?string $description = null,
        public ?string $returnUrl = null,
        public ?string $webhookUrl = null,
        public ?string $cancelUrl = null,
        public ?DateTimeInterface $expiresAt = null,
    ) {}
}
