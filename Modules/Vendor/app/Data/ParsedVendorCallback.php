<?php

namespace Modules\Vendor\Data;

final readonly class ParsedVendorCallback
{
    /**
     * @param  array<string, mixed>  $rawPayload
     */
    public function __construct(
        public bool $signatureValid,
        public ?string $vendorOrderId,
        public ?string $vendorReferenceId,
        public ?string $status,
        public ?int $amount,
        public ?string $currency,
        public string $ackBody,
        public string $ackContentType = 'application/json',
        public int $ackStatusCode = 200,
        public array $rawPayload = [],
    ) {}
}
