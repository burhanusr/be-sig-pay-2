<?php

namespace Modules\Gateway\Data;

use Illuminate\Support\Carbon;

readonly class GatewayChargeResponse
{
    /**
     * @param  array<string, mixed>  $instructionPayload
     * @param  array<string, mixed>  $rawResponse
     */
    public function __construct(
        public ?string $gatewayReferenceId,
        public string $instructionType,
        public array $instructionPayload,
        public Carbon $expiresAt,
        public array $rawResponse = [],
    ) {}
}
