<?php

namespace Modules\Vendor\Data;

final readonly class VendorCancelRequest
{
    public function __construct(
        public string $vendorOrderId,
        public ?string $vendorReferenceId = null,
        public ?string $paymentChannelCode = null,
        public ?int $amount = null,
        public ?string $vendorChannelCode = null,
    ) {}
}
