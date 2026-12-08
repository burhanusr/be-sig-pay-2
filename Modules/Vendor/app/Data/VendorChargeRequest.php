<?php

namespace Modules\Vendor\Data;

use Carbon\CarbonInterface;

final readonly class VendorChargeRequest
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $vendorOrderId,
        public int $amount,
        public string $currency = 'IDR',
        public ?string $description = null,
        public ?string $customerName = null,
        public ?string $customerEmail = null,
        public ?string $customerPhone = null,
        public ?string $callbackUrl = null,
        public ?string $returnUrl = null,
        public ?CarbonInterface $expiresAt = null,
        public array $metadata = [],
        public ?string $cancelUrl = null,
    ) {}
}
