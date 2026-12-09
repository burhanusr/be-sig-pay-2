<?php

namespace Modules\Gateway\Data;

readonly class GatewayCancelResponse
{
    /**
     * @param  array<string, mixed>  $rawResponse
     */
    public function __construct(
        public bool $cancelled,
        public bool $supported,
        public ?string $reason = null,
        public array $rawResponse = [],
    ) {}
}
