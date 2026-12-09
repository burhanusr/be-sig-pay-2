<?php

namespace Modules\Gateway\Data;

readonly class GatewayStatusRequest
{
    public function __construct(
        public string $gatewayOrderId,
        public ?string $gatewayReferenceId = null,
        public ?int $amount = null,
    ) {}
}
