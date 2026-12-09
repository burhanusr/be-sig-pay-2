<?php

namespace Modules\Gateway\Adapters;

use App\Exceptions\BusinessException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Gateway\Contracts\PaymentGatewayAdapterInterface;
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
use Modules\Gateway\Enums\PaymentChannelCategory;
use Modules\Gateway\Models\PaymentChannel;
use Modules\Gateway\Models\PaymentGateway;
use Throwable;

class E2PayAdapter implements PaymentGatewayAdapterInterface
{
    private const HTTP_TIMEOUT_SECONDS = 20;

    private const USER_AGENT = 'curl';

    /**
     * @var list<string>
     */
    private const CANCELLABLE_OTC_CHANNELS = [
        'E2PAY_ALFAMART',
        'E2PAY_INDOMARET',
    ];

    public function driver(): GatewayDriver
    {
        return GatewayDriver::E2PAY;
    }

    public function charge(
        PaymentGateway $gateway,
        PaymentChannel $channel,
        GatewayChargeRequest $request,
        Environment $environment,
    ): GatewayChargeResponse {
        $merchantId = $this->requireCredential($gateway, $environment, 'merchant_id');
        $verifyKey = $this->requireCredential($gateway, $environment, 'verify_key');
        $paymentBaseUrl = $this->resolvePaymentBaseUrl($gateway, $environment);

        $formattedAmount = $this->formatAmount($request->amount);
        $normalizedPhone = $this->normalizePhone($request->customerPhone);
        $currency = $request->currency !== '' ? strtoupper($request->currency) : 'IDR';
        $returnUrl = $this->resolveReturnUrl($gateway, $request->returnUrl);
        $webhookUrl = $this->resolveWebhookUrl($gateway, $request->webhookUrl);

        if ($channel->category === PaymentChannelCategory::CARD || strtolower($channel->code) === 'credit') {
            $envConfig = $this->resolveEnvironmentConfig($gateway, $environment);
            $extendedVcode = filter_var($envConfig['extended_vcode'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $vcode = $extendedVcode
                ? $this->generateVcode($formattedAmount, $merchantId, $request->gatewayOrderId, $verifyKey, $currency)
                : $this->generateVcode($formattedAmount, $merchantId, $request->gatewayOrderId, $verifyKey);

            return $this->buildHostedCreditCardFormPost(
                gateway: $gateway,
                environment: $environment,
                paymentBaseUrl: $paymentBaseUrl,
                merchantId: $merchantId,
                channel: $channel,
                request: $request,
                formattedAmount: $formattedAmount,
                currency: $currency,
                normalizedPhone: $normalizedPhone,
                vcode: $vcode,
                returnUrl: $returnUrl,
                webhookUrl: $webhookUrl,
            );
        }

        $signature = $this->generateVcode($formattedAmount, $merchantId, $request->gatewayOrderId, $verifyKey);
        $directServerPath = $this->resolvePath($gateway, $environment, 'direct_server');
        $endpoint = $paymentBaseUrl.$directServerPath;

        $formParams = [
            'MerchantID' => $merchantId,
            'ReferenceNo' => $request->gatewayOrderId,
            'TxnType' => 'SALS',
            'TxnChannel' => $channel->code,
            'TxnCurrency' => $currency,
            'TxnAmount' => $formattedAmount,
            'CustName' => $request->customerName ?? 'Customer',
            'CustEmail' => $request->customerEmail ?? 'customer@example.com',
            'CustContact' => $normalizedPhone,
            'CustDesc' => $request->description ?? "Order {$request->gatewayOrderId}",
            'Signature' => $signature,
            'ReturnURL' => $returnUrl,
            'NotificationURL' => $webhookUrl,
            'CallbackURL' => $webhookUrl,
        ];

        $responsePayload = $this->sendFormPost($endpoint, $formParams, 'charge', $request->gatewayOrderId);
        $this->assertValidDirectServerChargeResponse($responsePayload, $request->gatewayOrderId, $endpoint);

        $gatewayReferenceId = (string) ($responsePayload['TxnID'] ?? $responsePayload['payTxnID'] ?? '');
        if ($gatewayReferenceId === '') {
            $gatewayReferenceId = $request->gatewayOrderId;
        }

        $txnData = is_array($responsePayload['TxnData'] ?? null) ? $responsePayload['TxnData'] : [];
        $requestData = is_array($txnData['RequestData'] ?? null) ? $txnData['RequestData'] : [];

        [$instructionType, $instructionPayload] = $this->parseInstruction($channel, $txnData, $requestData);
        $expiresAt = $this->resolveExpiresAt($requestData['ExpireDate'] ?? null, $request, $channel);

        return new GatewayChargeResponse(
            gatewayReferenceId: $gatewayReferenceId,
            instructionType: $instructionType,
            instructionPayload: $instructionPayload,
            expiresAt: $expiresAt,
            rawResponse: $responsePayload,
        );
    }

    public function checkStatus(
        PaymentGateway $gateway,
        GatewayStatusRequest $request,
        Environment $environment,
    ): GatewayStatusResponse {
        $merchantId = $this->requireCredential($gateway, $environment, 'merchant_id');
        $verifyKey = $this->requireCredential($gateway, $environment, 'verify_key');
        $secretKey = $this->requireCredential($gateway, $environment, 'secret_key');
        $apiBaseUrl = $this->resolveApiBaseUrl($gateway, $environment);

        $formattedAmount = $this->formatAmount($request->amount ?? 0);
        $rawRef = trim((string) ($request->gatewayReferenceId ?? ''));
        $useTid = $rawRef !== '' && ctype_digit($rawRef);

        if ($useTid) {
            $idValue = $rawRef;
            $requeryPath = $this->resolvePath($gateway, $environment, 'requery_tid');
            $formParams = [
                'txID' => $idValue,
                'domain' => $merchantId,
                'amount' => $formattedAmount,
                'type' => 2,
                'skey' => md5($idValue.$merchantId.$verifyKey.$formattedAmount),
            ];
        } else {
            $idValue = $request->gatewayOrderId;
            $requeryPath = $this->resolvePath($gateway, $environment, 'requery_oid');
            $formParams = [
                'oID' => $idValue,
                'domain' => $merchantId,
                'amount' => $formattedAmount,
                'type' => 2,
                'skey' => md5($idValue.$merchantId.$verifyKey.$formattedAmount),
            ];
        }

        $responsePayload = $this->sendRequeryPost(
            endpoint: $apiBaseUrl.$requeryPath,
            formParams: $formParams,
            gatewayOrderId: $request->gatewayOrderId,
        );

        $errorCode = strtoupper(trim((string) ($responsePayload['ErrorCode'] ?? '')));
        if ($errorCode !== '') {
            if (in_array($errorCode, ['Q203', 'Q303', 'Q00005'], true)) {
                return new GatewayStatusResponse(
                    status: 'PENDING',
                    gatewayReferenceId: $request->gatewayReferenceId,
                    rawResponse: $responsePayload,
                );
            }

            throw new BusinessException(
                'E2Pay payment gateway returned an error response.',
                502,
                'GATEWAY_REQUEST_FAILED',
                [
                    'operation' => 'checkStatus',
                    'gatewayOrderId' => $request->gatewayOrderId,
                    'errorCode' => $errorCode,
                    'rawResponse' => $responsePayload,
                ],
            );
        }

        $statCode = (string) ($responsePayload['StatCode'] ?? '');
        $vrfAmount = (string) ($responsePayload['Amount'] ?? $formattedAmount);
        $vrfDomain = (string) ($responsePayload['Domain'] ?? $merchantId);
        $vrfId = $useTid
            ? (string) ($responsePayload['TranID'] ?? $idValue)
            : (string) ($responsePayload['OrderID'] ?? $idValue);
        $expectedVrfKey = md5($vrfAmount.$secretKey.$vrfDomain.$vrfId.$statCode);
        $providedVrfKey = (string) ($responsePayload['VrfKey'] ?? '');

        if ($providedVrfKey === '' || !hash_equals(strtolower($expectedVrfKey), strtolower($providedVrfKey))) {
            throw new BusinessException(
                'E2Pay payment gateway returned an invalid verification key.',
                502,
                'GATEWAY_REQUEST_FAILED',
                [
                    'operation' => 'checkStatus',
                    'gatewayOrderId' => $request->gatewayOrderId,
                    'rawResponse' => $responsePayload,
                ],
            );
        }

        $statName = strtolower(trim((string) ($responsePayload['StatName'] ?? '')));

        $normalizedStatus = match (true) {
            $statCode === '00' || in_array($statName, ['captured', 'settled', 'authorized'], true) => 'PAID',
            in_array($statName, ['cancelled', 'canceled', 'reqcancel'], true) => 'CANCELLED',
            $statName === 'expired' => 'EXPIRED',
            $statCode === '11' || in_array($statName, ['failed', 'blocked', 'reject/hold', 'release', 'chargeback', 'reqchargeback'], true) => 'FAILED',
            default => 'PENDING',
        };

        $gatewayReferenceId = isset($responsePayload['TranID']) && is_string($responsePayload['TranID']) && $responsePayload['TranID'] !== ''
            ? $responsePayload['TranID']
            : (isset($responsePayload['TxnID']) && is_string($responsePayload['TxnID']) && $responsePayload['TxnID'] !== ''
                ? $responsePayload['TxnID']
                : $request->gatewayReferenceId);

        return new GatewayStatusResponse(
            status: $normalizedStatus,
            gatewayReferenceId: $gatewayReferenceId,
            rawResponse: $responsePayload,
        );
    }

    public function cancel(
        PaymentGateway $gateway,
        GatewayCancelRequest $request,
        Environment $environment,
    ): GatewayCancelResponse {
        $channelCode = trim((string) ($request->channelCode ?? ''));
        $upperChannelCode = strtoupper($channelCode);

        if ($request->channelCategory === PaymentChannelCategory::CARD || strtolower($channelCode) === 'credit') {
            return new GatewayCancelResponse(
                cancelled: false,
                supported: false,
                reason: 'Cancellation is not supported for Hosted CREDIT_CARD.',
                rawResponse: [],
            );
        }

        try {
            $merchantId = $this->requireCredential($gateway, $environment, 'merchant_id');
            $verifyKey = $this->requireCredential($gateway, $environment, 'verify_key');
            $apiBaseUrl = $this->resolveApiBaseUrl($gateway, $environment);

            $formattedAmount = $this->formatAmount($request->amount ?? 0);
            $isOtc = $request->channelCategory === PaymentChannelCategory::OTC
                || in_array($upperChannelCode, self::CANCELLABLE_OTC_CHANNELS, true);

            if ($isOtc) {
                $tranId = (string) ($request->gatewayReferenceId ?? '');
                $voidPath = $this->resolvePath($gateway, $environment, 'void_pending_cash');
                $formParams = [
                    'tranID' => $tranId,
                    'amount' => $formattedAmount,
                    'merchantID' => $merchantId,
                    'checksum' => md5($tranId.$formattedAmount.$merchantId.$verifyKey),
                ];
                $rejectReason = 'VoidPendingCash rejected.';
            } else {
                if ($channelCode === '') {
                    return new GatewayCancelResponse(
                        cancelled: false,
                        supported: false,
                        reason: 'Unable to resolve payment channel code for cancellation.',
                        rawResponse: [],
                    );
                }

                $referenceNo = $request->gatewayOrderId;
                $voidPath = $this->resolvePath($gateway, $environment, 'void_pending_non_cash');
                $formParams = [
                    'ReferenceNo' => $referenceNo,
                    'TxnChannel' => $channelCode,
                    'TxnAmount' => $formattedAmount,
                    'MerchantID' => $merchantId,
                    'Signature' => hash_hmac('sha256', $referenceNo.$formattedAmount.$merchantId, $verifyKey),
                ];
                $rejectReason = 'VoidPendingNonCash rejected.';
            }

            $response = Http::asForm()
                ->withHeaders(['User-Agent' => self::USER_AGENT])
                ->timeout(self::HTTP_TIMEOUT_SECONDS)
                ->post($apiBaseUrl.$voidPath, $formParams);

            $json = $response->json();
            $rawResponse = is_array($json) ? $json : ['body' => $response->body()];

            if ($response->failed()) {
                return new GatewayCancelResponse(
                    cancelled: false,
                    supported: true,
                    reason: "Gateway returned HTTP {$response->status()}.",
                    rawResponse: $rawResponse,
                );
            }

            $statCode = (string) ($rawResponse['StatCode'] ?? '');
            $statName = strtolower(trim((string) ($rawResponse['StatName'] ?? '')));
            $cancelled = $statCode === '00' || in_array($statName, ['voided', 'cancelled', 'success'], true);

            return new GatewayCancelResponse(
                cancelled: $cancelled,
                supported: true,
                reason: $cancelled ? null : (string) ($rawResponse['StatName'] ?? $rejectReason),
                rawResponse: $rawResponse,
            );
        } catch (Throwable $e) {
            return new GatewayCancelResponse(
                cancelled: false,
                supported: true,
                reason: $e->getMessage(),
                rawResponse: [],
            );
        }
    }

    public function extractWebhookReference(GatewayWebhookInput $input): ?string
    {
        $payload = $this->resolveWebhookPayload($input);
        $orderId = $payload['orderid'] ?? null;

        if (!is_string($orderId) || trim($orderId) === '') {
            return null;
        }

        return trim($orderId);
    }

    public function verifyAndParseWebhook(
        PaymentGateway $gateway,
        GatewayWebhookInput $input,
        Environment $environment,
    ): ParsedGatewayWebhook {
        $payload = $this->resolveWebhookPayload($input);
        $merchantId = $this->requireCredential($gateway, $environment, 'merchant_id');
        $secretKey = $this->requireCredential($gateway, $environment, 'secret_key');

        $tranId = (string) ($payload['tranID'] ?? '');
        $orderId = (string) ($payload['orderid'] ?? '');
        $rawStatus = (string) ($payload['status'] ?? '');
        $domain = (string) ($payload['domain'] ?? '');
        $rawAmount = (string) ($payload['amount'] ?? '');
        $rawCurrency = (string) ($payload['currency'] ?? 'IDR');
        $appCode = (string) ($payload['appcode'] ?? '');
        $payDate = (string) ($payload['paydate'] ?? '');
        $providedSkey = (string) ($payload['skey'] ?? '');
        $errorCode = trim((string) ($payload['error_code'] ?? ''));

        $signatureValid = false;
        if (
            $merchantId !== ''
            && $domain === $merchantId
            && $secretKey !== ''
            && $providedSkey !== ''
        ) {
            $key0 = md5($tranId.$orderId.$rawStatus.$domain.$rawAmount.$rawCurrency);
            $key1 = md5($payDate.$domain.$key0.$appCode.$secretKey);
            $signatureValid = hash_equals(strtolower($key1), strtolower($providedSkey));
        }

        $trimmedStatus = strtoupper(trim($rawStatus));
        $normalizedStatus = match (true) {
            $trimmedStatus === '00' => 'PAID',
            $trimmedStatus === '11' && $errorCode === '33' => 'EXPIRED',
            $trimmedStatus === '11' && $errorCode === '36' => 'CANCELLED',
            $trimmedStatus === '11' => 'FAILED',
            $trimmedStatus === 'EXPIRED' => 'EXPIRED',
            default => 'PENDING',
        };

        $parsedAmount = is_numeric($rawAmount) ? (int) round((float) $rawAmount) : null;
        $parsedCurrency = trim($rawCurrency) !== '' ? strtoupper(trim($rawCurrency)) : null;
        $ackBody = (string) ($payload['nbcb'] ?? '') === '1' ? 'CBTOKEN:MPSTATOK' : 'OK';

        return new ParsedGatewayWebhook(
            signatureValid: $signatureValid,
            gatewayOrderId: trim($orderId) !== '' ? trim($orderId) : null,
            gatewayReferenceId: trim($tranId) !== '' ? trim($tranId) : null,
            status: $normalizedStatus,
            amount: $parsedAmount,
            currency: $parsedCurrency,
            ackBody: $ackBody,
            ackContentType: 'text/plain',
            ackStatusCode: 200,
            rawPayload: $payload,
        );
    }

    public function acknowledgeWebhook(
        PaymentGateway $gateway,
        GatewayWebhookInput $input,
        Environment $environment,
    ): void {
        $payload = $this->resolveWebhookPayload($input);
        $nbcb = trim((string) ($payload['nbcb'] ?? ''));
        $hasSkey = trim((string) ($payload['skey'] ?? '')) !== '';

        if ($nbcb === '1' || ($nbcb !== '2' && !($nbcb === '' && $hasSkey))) {
            return;
        }

        $ackParams = $payload;
        $ackParams['treq'] = 1;

        $paymentBaseUrl = $this->resolvePaymentBaseUrl($gateway, $environment);
        $ipnAckPath = $this->resolvePath($gateway, $environment, 'ipn_ack');

        try {
            Http::asForm()
                ->withHeaders(['User-Agent' => self::USER_AGENT])
                ->timeout(self::HTTP_TIMEOUT_SECONDS)
                ->post($paymentBaseUrl.$ipnAckPath, $ackParams);
        } catch (Throwable $e) {
            Log::warning('E2Pay webhook treq=1 acknowledgment failed.', [
                'paymentGatewayId' => $gateway->id,
                'gatewayCode' => $gateway->code,
                'orderId' => $payload['orderid'] ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function buildHostedCreditCardFormPost(
        PaymentGateway $gateway,
        Environment $environment,
        string $paymentBaseUrl,
        string $merchantId,
        PaymentChannel $channel,
        GatewayChargeRequest $request,
        string $formattedAmount,
        string $currency,
        string $normalizedPhone,
        string $vcode,
        string $returnUrl,
        string $webhookUrl,
    ): GatewayChargeResponse {
        $hostedPayPath = rtrim($this->resolvePath($gateway, $environment, 'hosted_pay'), '/');
        $actionUrl = "{$paymentBaseUrl}{$hostedPayPath}/{$merchantId}/";
        $expiresAt = $request->expiresAt !== null
            ? Carbon::instance($request->expiresAt)
            : Carbon::now('UTC')->addMinutes($channel->default_expiry_minutes);

        $cancelUrl = $this->resolveCancelUrl($gateway, $request->gatewayOrderId, $request->cancelUrl);

        $formFields = [
            'merchant_id' => $merchantId,
            'orderid' => $request->gatewayOrderId,
            'amount' => $formattedAmount,
            'currency' => $currency,
            'bill_name' => $request->customerName ?? 'Customer',
            'bill_email' => $request->customerEmail ?? 'customer@example.com',
            'bill_mobile' => $normalizedPhone,
            'bill_desc' => $request->description ?? "Order {$request->gatewayOrderId}",
            'country' => 'ID',
            'channel' => 'credit',
            'vcode' => $vcode,
            'returnurl' => $returnUrl,
            'callbackurl' => $webhookUrl,
            'cancelurl' => $cancelUrl,
            'PaymentExpirationTime' => $expiresAt->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
        ];

        return new GatewayChargeResponse(
            gatewayReferenceId: null,
            instructionType: 'FORM_POST',
            instructionPayload: [
                'actionUrl' => $actionUrl,
                'method' => 'POST',
                'fields' => $formFields,
            ],
            expiresAt: $expiresAt,
            rawResponse: [
                'hostedPaymentPage' => true,
                'actionUrl' => $actionUrl,
                'channel' => 'credit',
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $formParams
     * @return array<string, mixed>
     */
    private function sendFormPost(string $endpoint, array $formParams, string $operation, string $gatewayOrderId): array
    {
        try {
            $response = Http::asForm()
                ->withHeaders(['User-Agent' => self::USER_AGENT])
                ->timeout(self::HTTP_TIMEOUT_SECONDS)
                ->post($endpoint, $formParams);
        } catch (Throwable $e) {
            throw new BusinessException(
                'Failed to communicate with E2Pay payment gateway.',
                503,
                'GATEWAY_REQUEST_FAILED',
                context: [
                    'driver' => $this->driver()->value,
                    'operation' => $operation,
                    'gatewayOrderId' => $gatewayOrderId,
                    'endpoint' => $endpoint,
                    'exception' => $e->getMessage(),
                ],
                previous: $e,
            );
        }

        if ($response->failed()) {
            throw new BusinessException(
                'E2Pay payment gateway returned an error response.',
                502,
                'GATEWAY_REQUEST_FAILED',
                context: [
                    'driver' => $this->driver()->value,
                    'operation' => $operation,
                    'gatewayOrderId' => $gatewayOrderId,
                    'endpoint' => $endpoint,
                    'httpStatus' => $response->status(),
                    'rawBody' => $response->body(),
                ],
            );
        }

        $json = $response->json();
        if (!is_array($json)) {
            throw new BusinessException(
                'E2Pay payment gateway returned an invalid response.',
                502,
                'GATEWAY_REQUEST_FAILED',
                context: [
                    'driver' => $this->driver()->value,
                    'operation' => $operation,
                    'gatewayOrderId' => $gatewayOrderId,
                    'endpoint' => $endpoint,
                    'rawBody' => $response->body(),
                ],
            );
        }

        return $json;
    }

    /**
     * @param  array<string, mixed>  $responsePayload
     */
    private function assertValidDirectServerChargeResponse(array $responsePayload, string $gatewayOrderId, string $endpoint): void
    {
        $hasErrorCode = (isset($responsePayload['error_code']) && $responsePayload['error_code'] !== '' && $responsePayload['error_code'] !== null)
            || (isset($responsePayload['ErrorCode']) && $responsePayload['ErrorCode'] !== '' && $responsePayload['ErrorCode'] !== null)
            || (($responsePayload['status'] ?? null) === false);

        $txnId = (string) ($responsePayload['TxnID'] ?? $responsePayload['payTxnID'] ?? '');
        $txnData = is_array($responsePayload['TxnData'] ?? null) ? $responsePayload['TxnData'] : [];
        $requestData = is_array($txnData['RequestData'] ?? null) ? $txnData['RequestData'] : [];
        $requestUrl = (string) ($txnData['RequestURL'] ?? '');

        $hasInstruction = $requestUrl !== ''
            || (isset($requestData['VirtualAccountAssigned']) && $requestData['VirtualAccountAssigned'] !== '')
            || (isset($requestData['va_number']) && $requestData['va_number'] !== '')
            || (isset($requestData['QRCode']) && $requestData['QRCode'] !== '')
            || (isset($requestData['qr_string']) && $requestData['qr_string'] !== '')
            || (isset($requestData['PaymentCode']) && $requestData['PaymentCode'] !== '');

        if ($hasErrorCode || ($txnId === '' && !$hasInstruction)) {
            throw new BusinessException(
                'E2Pay payment gateway rejected the charge request.',
                502,
                'GATEWAY_REQUEST_FAILED',
                context: [
                    'driver' => $this->driver()->value,
                    'operation' => 'charge',
                    'gatewayOrderId' => $gatewayOrderId,
                    'endpoint' => $endpoint,
                    'rawResponse' => $responsePayload,
                ],
            );
        }
    }

    /**
     * @param  array<string, mixed>  $txnData
     * @param  array<string, mixed>  $requestData
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function parseInstruction(PaymentChannel $channel, array $txnData, array $requestData): array
    {
        $vaNumber = $requestData['VirtualAccountAssigned'] ?? $requestData['va_number'] ?? null;
        if (is_string($vaNumber) && $vaNumber !== '') {
            return [
                'VA_NUMBER',
                [
                    'bankCode' => strtoupper(Str::before(Str::after($channel->code, 'E2PAY_'), '_VA')),
                    'vaNumber' => $vaNumber,
                ],
            ];
        }

        $qrString = $requestData['QRCode'] ?? $requestData['qr_string'] ?? null;
        if (is_string($qrString) && $qrString !== '') {
            return [
                'QR_STRING',
                [
                    'qrString' => $qrString,
                ],
            ];
        }

        $paymentCode = $requestData['PaymentCode'] ?? null;
        if (is_string($paymentCode) && $paymentCode !== '') {
            return [
                'PAYMENT_CODE',
                [
                    'retailer' => strtoupper(Str::after($channel->code, 'E2PAY_')),
                    'paymentCode' => $paymentCode,
                ],
            ];
        }

        $requestUrl = (string) ($txnData['RequestURL'] ?? '');
        $requestType = strtoupper((string) ($txnData['RequestType'] ?? ''));
        $requestMethod = strtoupper((string) ($txnData['RequestMethod'] ?? 'GET'));

        if ($requestType === 'FORM_POST' || ($requestMethod === 'POST' && !empty($requestData))) {
            return [
                'FORM_POST',
                [
                    'actionUrl' => $requestUrl,
                    'method' => 'POST',
                    'fields' => $requestData,
                ],
            ];
        }

        return [
            'REDIRECT_URL',
            [
                'redirectUrl' => $requestUrl,
            ],
        ];
    }

    private function resolveExpiresAt(mixed $rawExpireDate, GatewayChargeRequest $request, PaymentChannel $channel): Carbon
    {
        if (is_string($rawExpireDate) && trim($rawExpireDate) !== '') {
            $trimmed = trim($rawExpireDate);
            try {
                if (preg_match('/^\d{14}$/', $trimmed) === 1) {
                    return Carbon::createFromFormat('YmdHis', $trimmed, 'UTC');
                }

                return Carbon::parse($trimmed, 'UTC');
            } catch (Throwable) {
                // Fall back to request or channel default expiry.
            }
        }

        if ($request->expiresAt !== null) {
            return Carbon::instance($request->expiresAt);
        }

        return Carbon::now('UTC')->addMinutes($channel->default_expiry_minutes);
    }

    /**
     * @param  array<string, mixed>  $formParams
     * @return array<string, mixed>
     */
    private function sendRequeryPost(string $endpoint, array $formParams, string $gatewayOrderId): array
    {
        try {
            $response = Http::asForm()
                ->withHeaders(['User-Agent' => self::USER_AGENT])
                ->timeout(self::HTTP_TIMEOUT_SECONDS)
                ->post($endpoint, $formParams);
        } catch (Throwable $e) {
            throw new BusinessException(
                'Unable to reach E2Pay payment gateway.',
                503,
                'GATEWAY_REQUEST_FAILED',
                [
                    'operation' => 'checkStatus',
                    'gatewayOrderId' => $gatewayOrderId,
                    'endpoint' => $endpoint,
                    'exception' => $e->getMessage(),
                ],
                previous: $e,
            );
        }

        if ($response->failed()) {
            throw new BusinessException(
                'E2Pay payment gateway returned an error response.',
                502,
                'GATEWAY_REQUEST_FAILED',
                [
                    'operation' => 'checkStatus',
                    'gatewayOrderId' => $gatewayOrderId,
                    'httpStatus' => $response->status(),
                    'rawBody' => $response->body(),
                ],
            );
        }

        $decoded = $response->json();
        if (is_array($decoded)) {
            return $decoded;
        }

        $body = trim($response->body());
        if ($body !== '') {
            $parsed = [];
            foreach (preg_split('/\r\n|\r|\n/', $body) ?: [] as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                if (preg_match('/^([^=:]+)[=:](.*)$/', $line, $matches) === 1) {
                    $parsed[trim($matches[1])] = trim($matches[2]);
                }
            }

            if ($parsed !== []) {
                return $parsed;
            }
        }

        throw new BusinessException(
            'E2Pay payment gateway returned an invalid response payload.',
            502,
            'GATEWAY_REQUEST_FAILED',
            [
                'operation' => 'checkStatus',
                'gatewayOrderId' => $gatewayOrderId,
                'httpStatus' => $response->status(),
                'rawBody' => $response->body(),
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveEnvironmentConfig(PaymentGateway $gateway, Environment $environment): array
    {
        if (!is_string($gateway->code) || trim($gateway->code) === '') {
            throw new BusinessException(
                'Payment gateway credentials are not configured.',
                503,
                'GATEWAY_CREDENTIALS_NOT_CONFIGURED',
                context: [
                    'driver' => $this->driver()->value,
                    'paymentGatewayId' => $gateway->id,
                    'environment' => $environment->value,
                ],
            );
        }

        $config = config("gateway.gateways.{$gateway->code}.{$environment->value}");

        if (!is_array($config)) {
            throw new BusinessException(
                'Payment gateway credentials are not configured.',
                503,
                'GATEWAY_CREDENTIALS_NOT_CONFIGURED',
                context: [
                    'driver' => $this->driver()->value,
                    'gatewayCode' => $gateway->code,
                    'environment' => $environment->value,
                ],
            );
        }

        return $config;
    }

    private function requireCredential(PaymentGateway $gateway, Environment $environment, string $key): string
    {
        $envConfig = $this->resolveEnvironmentConfig($gateway, $environment);
        $value = $envConfig[$key] ?? null;

        if (!is_string($value) || trim($value) === '') {
            throw new BusinessException(
                'Payment gateway credentials are not configured.',
                503,
                'GATEWAY_CREDENTIALS_NOT_CONFIGURED',
                context: [
                    'driver' => $this->driver()->value,
                    'gatewayCode' => $gateway->code,
                    'environment' => $environment->value,
                ],
            );
        }

        return trim($value);
    }

    private function resolvePaymentBaseUrl(PaymentGateway $gateway, Environment $environment): string
    {
        $envConfig = $this->resolveEnvironmentConfig($gateway, $environment);
        $overrideBaseUrl = $envConfig['payment_base_url'] ?? null;

        if (is_string($overrideBaseUrl) && trim($overrideBaseUrl) !== '') {
            return rtrim(trim($overrideBaseUrl), '/');
        }

        $defaultBaseUrl = config("gateway.drivers.e2pay.hosts.{$environment->value}.payment_base_url");

        if (!is_string($defaultBaseUrl) || trim($defaultBaseUrl) === '') {
            throw new BusinessException(
                'Payment gateway credentials are not configured.',
                503,
                'GATEWAY_CREDENTIALS_NOT_CONFIGURED',
                context: [
                    'driver' => $this->driver()->value,
                    'gatewayCode' => $gateway->code,
                    'environment' => $environment->value,
                ],
            );
        }

        return rtrim(trim($defaultBaseUrl), '/');
    }

    private function resolveApiBaseUrl(PaymentGateway $gateway, Environment $environment): string
    {
        $envConfig = $this->resolveEnvironmentConfig($gateway, $environment);
        $overrideBaseUrl = $envConfig['api_base_url'] ?? null;

        if (is_string($overrideBaseUrl) && trim($overrideBaseUrl) !== '') {
            return rtrim(trim($overrideBaseUrl), '/');
        }

        $defaultBaseUrl = config("gateway.drivers.e2pay.hosts.{$environment->value}.api_base_url");

        if (!is_string($defaultBaseUrl) || trim($defaultBaseUrl) === '') {
            throw new BusinessException(
                'Payment gateway credentials are not configured.',
                503,
                'GATEWAY_CREDENTIALS_NOT_CONFIGURED',
                context: [
                    'driver' => $this->driver()->value,
                    'gatewayCode' => $gateway->code,
                    'environment' => $environment->value,
                ],
            );
        }

        return rtrim(trim($defaultBaseUrl), '/');
    }

    private function resolvePath(PaymentGateway $gateway, Environment $environment, string $key): string
    {
        $envConfig = $this->resolveEnvironmentConfig($gateway, $environment);
        $paths = $envConfig['paths'] ?? null;

        if (is_array($paths) && is_string($paths[$key] ?? null) && trim($paths[$key]) !== '') {
            return trim($paths[$key]);
        }

        $defaultPath = config("gateway.drivers.e2pay.paths.{$key}");

        if (!is_string($defaultPath) || trim($defaultPath) === '') {
            throw new BusinessException(
                'Payment gateway credentials are not configured.',
                503,
                'GATEWAY_CREDENTIALS_NOT_CONFIGURED',
                context: [
                    'driver' => $this->driver()->value,
                    'gatewayCode' => $gateway->code,
                    'environment' => $environment->value,
                ],
            );
        }

        return trim($defaultPath);
    }

    private function resolveReturnUrl(PaymentGateway $gateway, ?string $returnUrl): string
    {
        if (is_string($returnUrl) && trim($returnUrl) !== '') {
            return trim($returnUrl);
        }

        return rtrim((string) config('app.url'), '/')."/api/v1/gateways/{$gateway->code}/redirect";
    }

    private function resolveWebhookUrl(PaymentGateway $gateway, ?string $webhookUrl): string
    {
        if (is_string($webhookUrl) && trim($webhookUrl) !== '') {
            return trim($webhookUrl);
        }

        return rtrim((string) config('app.url'), '/')."/api/v1/gateways/{$gateway->code}/webhook";
    }

    private function resolveCancelUrl(PaymentGateway $gateway, string $gatewayOrderId, ?string $cancelUrl): string
    {
        if (is_string($cancelUrl) && trim($cancelUrl) !== '') {
            return trim($cancelUrl);
        }

        return rtrim((string) config('app.url'), '/')."/api/v1/gateways/{$gateway->code}/redirect?cancelled=1&orderid=".urlencode($gatewayOrderId);
    }

    private function generateVcode(string $formattedAmount, string $merchantId, string $referenceNo, string $verifyKey, ?string $currency = null): string
    {
        return md5($formattedAmount.$merchantId.$referenceNo.$verifyKey.($currency ?? ''));
    }

    private function formatAmount(int $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }

    private function normalizePhone(?string $phone): string
    {
        $digits = preg_replace('/\D/', '', (string) ($phone ?? '')) ?? '';
        if (strlen($digits) < 8) {
            throw new BusinessException(
                'Customer phone number is required and must contain at least 8 digits.',
                422,
                'CUSTOMER_PHONE_REQUIRED',
            );
        }

        return substr($digits, 0, 14);
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveWebhookPayload(GatewayWebhookInput $input): array
    {
        if (!empty($input->payload)) {
            return $input->payload;
        }

        if ($input->rawBody === '') {
            return [];
        }

        $decoded = json_decode($input->rawBody, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        $parsedForm = [];
        parse_str($input->rawBody, $parsedForm);

        return is_array($parsedForm) ? $parsedForm : [];
    }
}
