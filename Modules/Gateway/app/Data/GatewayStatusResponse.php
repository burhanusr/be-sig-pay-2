<?php

namespace Modules\Gateway\Data;

readonly class GatewayStatusResponse
{
    /**
     * @param  array<string, mixed>  $rawResponse
     */
    public function __construct(
        public string $status,
        public ?string $gatewayReferenceId = null,
        public array $rawResponse = [],
    ) {}
}
