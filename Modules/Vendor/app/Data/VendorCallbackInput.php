<?php

namespace Modules\Vendor\Data;

final readonly class VendorCallbackInput
{
    /**
     * @param  array<string, string|array<int, string>|null>  $headers
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $query
     */
    public function __construct(
        public array $headers = [],
        public string $rawBody = '',
        public array $payload = [],
        public array $query = [],
    ) {}
}
