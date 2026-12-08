<?php

namespace Modules\Vendor\Data;

final readonly class VendorStatusRequest
{
    public function __construct(
        public string $vendorOrderId,
        public ?string $vendorReferenceId = null,
        public ?int $amount = null,
        public string $currency = 'IDR',
    ) {}
}
