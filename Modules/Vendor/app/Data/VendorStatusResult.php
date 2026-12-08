<?php

namespace Modules\Vendor\Data;

final readonly class VendorStatusResult
{
    /**
     * @param  array<string, mixed>  $rawResponse
     */
    public function __construct(
        public string $status,
        public ?string $vendorReferenceId = null,
        public array $rawResponse = [],
    ) {}
}
