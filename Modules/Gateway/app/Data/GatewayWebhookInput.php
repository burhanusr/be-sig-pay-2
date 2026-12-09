<?php

namespace Modules\Gateway\Data;

readonly class GatewayWebhookInput
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $headers
     */
    public function __construct(
        public array $payload = [],
        public string $rawBody = '',
        public array $headers = [],
    ) {}
}
