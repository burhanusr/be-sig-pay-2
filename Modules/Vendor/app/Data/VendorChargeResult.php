<?php

namespace Modules\Vendor\Data;

use Carbon\CarbonInterface;

final readonly class VendorChargeResult
{
    /**
     * @param  array<string, mixed>  $instructionPayload
     * @param  array<string, mixed>  $rawResponse
     */
    public function __construct(
        public ?string $vendorReferenceId,
        public string $instructionType,
        public array $instructionPayload,
        public ?CarbonInterface $expiresAt = null,
        public array $rawResponse = [],
    ) {}
}
