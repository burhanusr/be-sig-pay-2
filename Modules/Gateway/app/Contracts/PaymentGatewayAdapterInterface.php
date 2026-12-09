<?php

namespace Modules\Gateway\Contracts;

use Modules\Gateway\Data\GatewayCancelRequest;
use Modules\Gateway\Data\GatewayCancelResponse;
use Modules\Gateway\Data\GatewayChargeRequest;
use Modules\Gateway\Data\GatewayChargeResponse;
use Modules\Gateway\Data\GatewayStatusRequest;
use Modules\Gateway\Data\GatewayStatusResponse;
use Modules\Gateway\Data\GatewayWebhookInput;
use Modules\Gateway\Data\ParsedGatewayWebhook;
use Modules\Gateway\Enums\Environment;
use Modules\Gateway\Enums\GatewayDriver;
use Modules\Gateway\Models\PaymentChannel;
use Modules\Gateway\Models\PaymentGateway;

interface PaymentGatewayAdapterInterface
{
    public function driver(): GatewayDriver;

    /**
     * @return list<string>
     */
    public function requiredCredentials(): array;

    public function charge(
        PaymentGateway $gateway,
        PaymentChannel $channel,
        GatewayChargeRequest $request,
        Environment $environment,
    ): GatewayChargeResponse;

    public function checkStatus(
        PaymentGateway $gateway,
        GatewayStatusRequest $request,
        Environment $environment,
    ): GatewayStatusResponse;

    public function cancel(
        PaymentGateway $gateway,
        GatewayCancelRequest $request,
        Environment $environment,
    ): GatewayCancelResponse;

    public function extractWebhookReference(GatewayWebhookInput $input): ?string;

    public function verifyAndParseWebhook(
        PaymentGateway $gateway,
        GatewayWebhookInput $input,
        Environment $environment,
    ): ParsedGatewayWebhook;

    public function acknowledgeWebhook(
        PaymentGateway $gateway,
        GatewayWebhookInput $input,
        Environment $environment,
    ): void;
}
