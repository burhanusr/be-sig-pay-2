<?php

namespace Modules\Gateway\Data;

use Modules\Gateway\Enums\PaymentChannelCategory;

readonly class GatewayCancelRequest
{
    public function __construct(
        public string $gatewayOrderId,
        public ?string $gatewayReferenceId = null,
        public ?string $channelCode = null,
        public ?PaymentChannelCategory $channelCategory = null,
        public ?int $amount = null,
    ) {}
}
