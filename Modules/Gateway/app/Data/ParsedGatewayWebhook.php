<?php

namespace Modules\Gateway\Data;

readonly class ParsedGatewayWebhook
{
    /**
     * @param  array<string, mixed>  $rawPayload
     */
    public function __construct(
        public bool $signatureValid,
        public ?string $gatewayOrderId,
        public ?string $gatewayReferenceId,
        public string $status,
        public ?int $amount,
        public ?string $currency,
        public string $ackBody,
        public string $ackContentType = 'text/plain',
        public int $ackStatusCode = 200,
        public array $rawPayload = [],
    ) {}
}
