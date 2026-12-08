<?php

namespace Modules\Vendor\Adapters;

use App\Exceptions\BusinessException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Vendor\Contracts\VendorAdapterInterface;
use Modules\Vendor\Data\ParsedVendorCallback;
use Modules\Vendor\Data\VendorCallbackInput;
use Modules\Vendor\Data\VendorCancelRequest;
use Modules\Vendor\Data\VendorCancelResult;
use Modules\Vendor\Data\VendorChargeRequest;
use Modules\Vendor\Data\VendorChargeResult;
use Modules\Vendor\Data\VendorStatusRequest;
use Modules\Vendor\Data\VendorStatusResult;
use Modules\Vendor\Enums\VendorCode;
use Modules\Vendor\Enums\VendorEnvironment;
use Modules\Vendor\Models\VendorAccount;
use Modules\Vendor\Models\VendorChannel;
use Throwable;

class E2PayFiuuAdapter implements VendorAdapterInterface
{
    private const HTTP_TIMEOUT_SECONDS = 20;

    private const USER_AGENT = 'curl';

    /**
     * @var array<int, string>
     */
    private const CANCELLABLE_OTC_CHANNELS = [
        'OTC_ALFAMART',
        'OTC_INDOMARET',
        'E2PAY_ALFAMART',
        'E2PAY_INDOMARET',
    ];

    public function vendorCode(): string
    {
        return VendorCode::E2PAY_FIUU->value;
    }

    public function charge(VendorAccount $account, VendorChannel $channel, VendorChargeRequest $request): VendorChargeResult
    {
        $channel->loadMissing('paymentChannel.paymentMethod');

        $merchantId = $this->requireCredential($account, 'merchantId');
        $verifyKey = $this->requireCredential($account, 'verifyKey');
        $baseUrl = $this->resolvePaymentBaseUrl($account);

        $formattedAmount = $this->formatAmount($request->amount);
        $signature = $this->generateVcode($formattedAmount, $merchantId, $request->vendorOrderId, $verifyKey);
        $normalizedPhone = $this->normalizePhone($request->customerPhone);
        $currency = $request->currency !== '' ? strtoupper($request->currency) : 'IDR';

        $canonicalChannelCode = $channel->paymentChannel?->code ?? $channel->vendor_channel_code;
        if ($canonicalChannelCode === 'CREDIT_CARD' || $channel->vendor_channel_code === 'CIMB_NIAGA') {
            $accountConfig = $this->resolveAccountConfig($account);
            $extendedVcode = filter_var($accountConfig['extended_vcode'] ?? $accountConfig['extendedVcode'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $hostedVcode = $extendedVcode
                ? $this->generateVcode($formattedAmount, $merchantId, $request->vendorOrderId, $verifyKey, $currency)
                : $signature;

            return $this->buildHostedCreditCardFormPost(
                account: $account,
                baseUrl: $baseUrl,
                merchantId: $merchantId,
                channel: $channel,
                request: $request,
                formattedAmount: $formattedAmount,
                currency: $currency,
                normalizedPhone: $normalizedPhone,
                signature: $hostedVcode,
            );
        }

        $directServerPath = $this->resolvePath($account, 'direct_server', '/RMS/API/Direct/1.4.0/index.php');
        $endpoint = $baseUrl.$directServerPath;

        $formParams = [
            'MerchantID' => $merchantId,
            'ReferenceNo' => $request->vendorOrderId,
            'TxnType' => 'SALS',
            'TxnChannel' => $channel->vendor_channel_code,
            'TxnCurrency' => $currency,
            'TxnAmount' => $formattedAmount,
            'CustName' => $request->customerName ?? 'Customer',
            'CustEmail' => $request->customerEmail ?? 'customer@example.com',
            'CustContact' => $normalizedPhone,
            'CustDesc' => $request->description ?? "Order {$request->vendorOrderId}",
            'Signature' => $signature,
            'ReturnURL' => $request->returnUrl ?? '',
            'NotificationURL' => $request->callbackUrl ?? '',
            'CallbackURL' => $request->callbackUrl ?? '',
        ];

        $responsePayload = $this->sendFormPost($endpoint, $formParams, 'charge', $request->vendorOrderId);
        $this->assertValidDirectServerChargeResponse($responsePayload, $request->vendorOrderId, $endpoint);

        $vendorReferenceId = (string) ($responsePayload['TxnID'] ?? $responsePayload['payTxnID'] ?? '');
        if ($vendorReferenceId === '') {
            $vendorReferenceId = $request->vendorOrderId;
        }

        $txnData = is_array($responsePayload['TxnData'] ?? null) ? $responsePayload['TxnData'] : [];
        $requestData = is_array($txnData['RequestData'] ?? null) ? $txnData['RequestData'] : [];

        [$instructionType, $instructionPayload] = $this->parseInstruction($channel, $txnData, $requestData);
        $expiresAt = $this->resolveExpiresAt($requestData['ExpireDate'] ?? null, $request, $channel);

        return new VendorChargeResult(
            vendorReferenceId: $vendorReferenceId,
            instructionType: $instructionType,
            instructionPayload: $instructionPayload,
            expiresAt: $expiresAt,
            rawResponse: $responsePayload,
        );
    }

    public function checkStatus(VendorAccount $account, VendorStatusRequest $request): VendorStatusResult
    {
        $merchantId = $this->requireCredential($account, 'merchantId');
        $verifyKey = $this->requireCredential($account, 'verifyKey');
        $secretKey = $this->requireCredential($account, 'secretKey');
        $apiBaseUrl = $this->resolveApiBaseUrl($account);

        $formattedAmount = $this->formatAmount($request->amount ?? 0);
        $rawRef = trim((string) ($request->vendorReferenceId ?? ''));
        $useTid = $rawRef !== '' && ctype_digit($rawRef);

        if ($useTid) {
            $idValue = $rawRef;
            $requeryPath = $this->resolvePath($account, 'q_by_tid', '/RMS/q_by_tid.php');
            $formParams = [
                'txID' => $idValue,
                'domain' => $merchantId,
                'amount' => $formattedAmount,
                'type' => 2,
                'skey' => md5($idValue.$merchantId.$verifyKey.$formattedAmount),
            ];
        } else {
            $idValue = $request->vendorOrderId;
            $requeryPath = $this->resolvePath($account, 'q_by_oid', '/RMS/query/q_by_oid.php');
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
            vendorOrderId: $request->vendorOrderId,
        );

        $errorCode = strtoupper(trim((string) ($responsePayload['ErrorCode'] ?? '')));
        if ($errorCode !== '') {
            if (in_array($errorCode, ['Q203', 'Q303', 'Q00005'], true)) {
                return new VendorStatusResult(
                    status: 'PENDING',
                    vendorReferenceId: $request->vendorReferenceId,
                    rawResponse: $responsePayload,
                );
            }

            throw new BusinessException(
                'E2Pay/Fiuu payment vendor returned an error response.',
                502,
                'VENDOR_REQUEST_FAILED',
                [
                    'operation' => 'checkStatus',
                    'vendorOrderId' => $request->vendorOrderId,
                    'errorCode' => $errorCode,
                    'rawResponse' => $responsePayload,
                ],
            );
        }

        $statCode = (string) ($responsePayload['StatCode'] ?? '');
        $vrfAmount = (string) ($responsePayload['Amount'] ?? $formattedAmount);
        $vrfDomain = (string) ($responsePayload['Domain'] ?? $merchantId);
        $vrfId = (string) ($responsePayload['TranID'] ?? $responsePayload['OrderID'] ?? $idValue);
        $expectedVrfKey = md5($vrfAmount.$secretKey.$vrfDomain.$vrfId.$statCode);
        $providedVrfKey = (string) ($responsePayload['VrfKey'] ?? '');

        if ($providedVrfKey === '' || ! hash_equals(strtolower($expectedVrfKey), strtolower($providedVrfKey))) {
            throw new BusinessException(
                'E2Pay/Fiuu payment vendor returned an invalid verification key.',
                502,
                'VENDOR_REQUEST_FAILED',
                [
                    'operation' => 'checkStatus',
                    'vendorOrderId' => $request->vendorOrderId,
                    'rawResponse' => $responsePayload,
                ],
            );
        }

        $statName = strtolower(trim((string) ($responsePayload['StatName'] ?? '')));

        $normalizedStatus = match (true) {
            $statCode === '00' || in_array($statName, ['captured', 'settled'], true) => 'PAID',
            $statName === 'cancelled' => 'CANCELLED',
            $statCode === '11' || $statName === 'failed' => 'FAILED',
            $statName === 'expired' => 'EXPIRED',
            default => 'PENDING',
        };

        $vendorReferenceId = isset($responsePayload['TranID']) && is_string($responsePayload['TranID']) && $responsePayload['TranID'] !== ''
            ? $responsePayload['TranID']
            : (isset($responsePayload['TxnID']) && is_string($responsePayload['TxnID']) && $responsePayload['TxnID'] !== ''
                ? $responsePayload['TxnID']
                : $request->vendorReferenceId);

        return new VendorStatusResult(
            status: $normalizedStatus,
            vendorReferenceId: $vendorReferenceId,
            rawResponse: $responsePayload,
        );
    }

    public function cancel(VendorAccount $account, VendorCancelRequest $request): VendorCancelResult
    {
        $channelCode = strtoupper(trim((string) ($request->paymentChannelCode ?? '')));
        $vendorChannelCode = trim((string) ($request->vendorChannelCode ?? ''));

        if ($channelCode === 'CREDIT_CARD' || strtolower($vendorChannelCode) === 'credit') {
            return new VendorCancelResult(
                cancelled: false,
                supported: false,
                reason: 'Cancellation is not supported for Hosted CREDIT_CARD.',
                rawResponse: [],
            );
        }

        $merchantId = $this->requireCredential($account, 'merchantId');
        $verifyKey = $this->requireCredential($account, 'verifyKey');

        $txnId = (string) ($request->vendorReferenceId ?? '');
        $formattedAmount = $this->formatAmount($request->amount ?? 0);
        $apiBaseUrl = $this->resolveApiBaseUrl($account);

        if (in_array($channelCode, self::CANCELLABLE_OTC_CHANNELS, true)) {
            $voidPath = $this->resolvePath($account, 'void_pending_cash', '/RMS/API/VoidPendingCash/index.php');
            $formParams = [
                'tranID' => $txnId,
                'amount' => $formattedAmount,
                'merchantID' => $merchantId,
                'checksum' => md5($txnId.$formattedAmount.$merchantId.$verifyKey),
            ];
            $rejectReason = 'VoidPendingCash rejected.';
        } else {
            if ($vendorChannelCode === '' && $channelCode !== '') {
                $vendorChannelCode = (string) (VendorChannel::query()
                    ->where('vendor_id', $account->vendor_id)
                    ->whereHas('paymentChannel', fn ($query) => $query->where('code', $channelCode))
                    ->value('vendor_channel_code') ?? '');
            }

            if ($vendorChannelCode === '') {
                return new VendorCancelResult(
                    cancelled: false,
                    supported: false,
                    reason: 'Unable to resolve vendor channel code for cancellation.',
                    rawResponse: [],
                );
            }

            $voidPath = $this->resolvePath($account, 'void_pending_non_cash', '/RMS/API/VoidPendingNonCash/index.php');
            $formParams = [
                'ReferenceNo' => $txnId,
                'TxnChannel' => $vendorChannelCode,
                'TxnAmount' => $formattedAmount,
                'MerchantID' => $merchantId,
                'Signature' => hash_hmac('sha256', $txnId.$formattedAmount.$merchantId, $verifyKey),
            ];
            $rejectReason = 'VoidPendingNonCash rejected.';
        }

        try {
            $response = Http::asForm()
                ->withHeaders(['User-Agent' => $this->resolveUserAgent()])
                ->timeout($this->resolveTimeout())
                ->post($apiBaseUrl.$voidPath, $formParams);

            $json = $response->json();
            $rawResponse = is_array($json) ? $json : ['body' => $response->body()];

            if ($response->failed()) {
                return new VendorCancelResult(
                    cancelled: false,
                    supported: true,
                    reason: "Vendor returned HTTP {$response->status()}.",
                    rawResponse: $rawResponse,
                );
            }

            $statCode = (string) ($rawResponse['StatCode'] ?? '');
            $statName = strtolower(trim((string) ($rawResponse['StatName'] ?? '')));
            $cancelled = $statCode === '00' || in_array($statName, ['voided', 'cancelled', 'success'], true);

            return new VendorCancelResult(
                cancelled: $cancelled,
                supported: true,
                reason: $cancelled ? null : (string) ($rawResponse['StatName'] ?? $rejectReason),
                rawResponse: $rawResponse,
            );
        } catch (Throwable $e) {
            return new VendorCancelResult(
                cancelled: false,
                supported: true,
                reason: $e->getMessage(),
                rawResponse: [],
            );
        }
    }

    public function extractCallbackReference(VendorCallbackInput $input): ?string
    {
        $payload = $this->resolveCallbackPayload($input);
        $orderId = $payload['orderid'] ?? null;

        if (! is_string($orderId) || trim($orderId) === '') {
            return null;
        }

        return trim($orderId);
    }

    public function verifyAndParseCallback(VendorAccount $account, VendorCallbackInput $input): ParsedVendorCallback
    {
        $payload = $this->resolveCallbackPayload($input);
        $merchantId = $this->requireCredential($account, 'merchantId');
        $secretKey = $this->requireCredential($account, 'secretKey');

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
            && is_string($secretKey)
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

        return new ParsedVendorCallback(
            signatureValid: $signatureValid,
            vendorOrderId: trim($orderId) !== '' ? trim($orderId) : null,
            vendorReferenceId: trim($tranId) !== '' ? trim($tranId) : null,
            status: $normalizedStatus,
            amount: $parsedAmount,
            currency: $parsedCurrency,
            ackBody: $ackBody,
            ackContentType: 'text/plain',
            ackStatusCode: 200,
            rawPayload: $payload,
        );
    }

    public function acknowledgeCallback(VendorAccount $account, VendorCallbackInput $input): void
    {
        $payload = $this->resolveCallbackPayload($input);
        $nbcb = trim((string) ($payload['nbcb'] ?? ''));
        $hasSkey = trim((string) ($payload['skey'] ?? '')) !== '';

        if ($nbcb === '1' || ($nbcb !== '2' && ! ($nbcb === '' && $hasSkey))) {
            return;
        }

        $callbackAckParams = $payload;
        $callbackAckParams['treq'] = 1;

        $paymentBaseUrl = $this->resolvePaymentBaseUrl($account);
        $returnIpnPath = $this->resolvePath($account, 'return_ipn', '/RMS/API/chkstat/returnipn.php');

        try {
            Http::asForm()
                ->withHeaders(['User-Agent' => $this->resolveUserAgent()])
                ->timeout($this->resolveTimeout())
                ->post($paymentBaseUrl.$returnIpnPath, $callbackAckParams);
        } catch (Throwable $e) {
            Log::warning('E2Pay/Fiuu callback treq=1 acknowledgment failed.', [
                'vendorAccountId' => $account->id,
                'orderId' => $payload['orderid'] ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function buildHostedCreditCardFormPost(
        VendorAccount $account,
        string $baseUrl,
        string $merchantId,
        VendorChannel $channel,
        VendorChargeRequest $request,
        string $formattedAmount,
        string $currency,
        string $normalizedPhone,
        string $signature,
    ): VendorChargeResult {
        $hostedPayPath = rtrim($this->resolvePath($account, 'hosted_pay', '/RMS/pay'), '/');
        $actionUrl = "{$baseUrl}{$hostedPayPath}/{$merchantId}/";
        $expiresAt = $request->expiresAt ?? Carbon::now('UTC')->addMinutes($channel->default_expiry_minutes);

        $formFields = [
            'merchant_id' => $merchantId,
            'orderid' => $request->vendorOrderId,
            'amount' => $formattedAmount,
            'currency' => $currency,
            'bill_name' => $request->customerName ?? 'Customer',
            'bill_email' => $request->customerEmail ?? 'customer@example.com',
            'bill_mobile' => $normalizedPhone,
            'bill_desc' => $request->description ?? "Order {$request->vendorOrderId}",
            'country' => 'ID',
            'channel' => 'credit',
            'vcode' => $signature,
            'returnurl' => $request->returnUrl ?? '',
            'callbackurl' => $request->callbackUrl ?? '',
            'PaymentExpirationTime' => $expiresAt->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
        ];

        if ($request->cancelUrl !== null && $request->cancelUrl !== '') {
            $formFields['cancelurl'] = $request->cancelUrl;
        }

        $instructionPayload = [
            'actionUrl' => $actionUrl,
            'method' => 'POST',
            'fields' => $formFields,
        ];

        return new VendorChargeResult(
            vendorReferenceId: null,
            instructionType: 'FORM_POST',
            instructionPayload: $instructionPayload,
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
    private function sendFormPost(string $endpoint, array $formParams, string $operation, string $vendorOrderId): array
    {
        try {
            $response = Http::asForm()
                ->withHeaders(['User-Agent' => $this->resolveUserAgent()])
                ->timeout($this->resolveTimeout())
                ->post($endpoint, $formParams);
        } catch (Throwable $e) {
            throw new BusinessException(
                'Failed to communicate with E2Pay/Fiuu payment vendor.',
                503,
                'VENDOR_REQUEST_FAILED',
                context: [
                    'vendor' => $this->vendorCode(),
                    'operation' => $operation,
                    'vendorOrderId' => $vendorOrderId,
                    'endpoint' => $endpoint,
                    'exception' => $e->getMessage(),
                ],
                previous: $e,
            );
        }

        if ($response->failed()) {
            throw new BusinessException(
                'E2Pay/Fiuu payment vendor returned an error response.',
                502,
                'VENDOR_REQUEST_FAILED',
                context: [
                    'vendor' => $this->vendorCode(),
                    'operation' => $operation,
                    'vendorOrderId' => $vendorOrderId,
                    'endpoint' => $endpoint,
                    'httpStatus' => $response->status(),
                    'rawBody' => $response->body(),
                ],
            );
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new BusinessException(
                'E2Pay/Fiuu payment vendor returned an invalid response.',
                502,
                'VENDOR_INVALID_RESPONSE',
                context: [
                    'vendor' => $this->vendorCode(),
                    'operation' => $operation,
                    'vendorOrderId' => $vendorOrderId,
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
    private function assertValidDirectServerChargeResponse(array $responsePayload, string $vendorOrderId, string $endpoint): void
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

        if ($hasErrorCode || ($txnId === '' && ! $hasInstruction)) {
            throw new BusinessException(
                'E2Pay/Fiuu payment vendor rejected the charge request.',
                502,
                'VENDOR_REQUEST_FAILED',
                context: [
                    'vendor' => $this->vendorCode(),
                    'operation' => 'charge',
                    'vendorOrderId' => $vendorOrderId,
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
    private function parseInstruction(VendorChannel $channel, array $txnData, array $requestData): array
    {
        $methodCode = $channel->paymentChannel?->paymentMethod?->code ?? '';
        $channelCode = $channel->paymentChannel?->code ?? $channel->vendor_channel_code;

        $vaNumber = $requestData['VirtualAccountAssigned'] ?? $requestData['va_number'] ?? null;
        if (is_string($vaNumber) && $vaNumber !== '') {
            return [
                'VA_NUMBER',
                [
                    'bankCode' => Str::after($channelCode, 'VA_'),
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
                    'retailer' => Str::after($channelCode, 'OTC_'),
                    'paymentCode' => $paymentCode,
                ],
            ];
        }

        $requestUrl = (string) ($txnData['RequestURL'] ?? '');
        $requestType = strtoupper((string) ($txnData['RequestType'] ?? ''));
        $requestMethod = strtoupper((string) ($txnData['RequestMethod'] ?? 'GET'));

        if ($requestType === 'FORM_POST' || ($requestMethod === 'POST' && ! empty($requestData))) {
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

    private function resolveExpiresAt(mixed $rawExpireDate, VendorChargeRequest $request, VendorChannel $channel): Carbon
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

    private function resolvePaymentBaseUrl(VendorAccount $account): string
    {
        $accountConfig = $this->resolveAccountConfig($account);
        $overrideBaseUrl = $accountConfig['payment_base_url'] ?? $accountConfig['paymentBaseUrl'] ?? $accountConfig['baseUrl'] ?? null;

        if (is_string($overrideBaseUrl) && trim($overrideBaseUrl) !== '') {
            return rtrim(trim($overrideBaseUrl), '/');
        }

        $defaultBaseUrl = $account->environment === VendorEnvironment::PRODUCTION
            ? 'https://pay.fiuu.com'
            : 'https://sandbox-payment.fiuu.com';

        return rtrim($defaultBaseUrl, '/');
    }

    private function resolveApiBaseUrl(VendorAccount $account): string
    {
        $accountConfig = $this->resolveAccountConfig($account);
        $overrideBaseUrl = $accountConfig['api_base_url'] ?? $accountConfig['apiBaseUrl'] ?? $accountConfig['baseUrl'] ?? null;

        if (is_string($overrideBaseUrl) && trim($overrideBaseUrl) !== '') {
            return rtrim(trim($overrideBaseUrl), '/');
        }

        $defaultBaseUrl = $account->environment === VendorEnvironment::PRODUCTION
            ? 'https://api.fiuu.com'
            : 'https://sandbox-api.fiuu.com';

        return rtrim($defaultBaseUrl, '/');
    }

    /**
     * @param  array<string, mixed>  $formParams
     * @return array<string, mixed>
     */
    private function sendRequeryPost(string $endpoint, array $formParams, string $vendorOrderId): array
    {
        try {
            $response = Http::asForm()
                ->withHeaders(['User-Agent' => $this->resolveUserAgent()])
                ->timeout($this->resolveTimeout())
                ->post($endpoint, $formParams);
        } catch (Throwable $e) {
            throw new BusinessException(
                'Unable to reach E2Pay/Fiuu payment vendor.',
                503,
                'VENDOR_REQUEST_FAILED',
                [
                    'operation' => 'checkStatus',
                    'vendorOrderId' => $vendorOrderId,
                    'endpoint' => $endpoint,
                    'exception' => $e->getMessage(),
                ],
            );
        }

        if ($response->failed()) {
            throw new BusinessException(
                'E2Pay/Fiuu payment vendor returned an error response.',
                502,
                'VENDOR_REQUEST_FAILED',
                [
                    'operation' => 'checkStatus',
                    'vendorOrderId' => $vendorOrderId,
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
            'E2Pay/Fiuu payment vendor returned an invalid response payload.',
            502,
            'VENDOR_REQUEST_FAILED',
            [
                'operation' => 'checkStatus',
                'vendorOrderId' => $vendorOrderId,
                'httpStatus' => $response->status(),
                'rawBody' => $response->body(),
            ],
        );
    }

    private function resolveBaseUrl(VendorAccount $account): string
    {
        $accountConfig = $this->resolveAccountConfig($account);
        $overrideBaseUrl = $accountConfig['base_url'] ?? $accountConfig['baseUrl'] ?? null;

        if (is_string($overrideBaseUrl) && trim($overrideBaseUrl) !== '') {
            return rtrim(trim($overrideBaseUrl), '/');
        }

        $defaultBaseUrl = $account->environment === VendorEnvironment::PRODUCTION
            ? 'https://pg.e2pay.co.id'
            : 'https://pg-sandbox.e2pay.co.id';

        return rtrim($defaultBaseUrl, '/');
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveAccountConfig(VendorAccount $account): array
    {
        if (! is_string($account->code) || trim($account->code) === '') {
            throw new BusinessException(
                'Vendor account credentials are not configured.',
                503,
                'VENDOR_CREDENTIALS_NOT_CONFIGURED',
                context: [
                    'vendor' => $this->vendorCode(),
                    'vendorAccountId' => $account->id,
                ],
            );
        }

        $config = config("vendor.accounts.{$account->code}");

        if (! is_array($config)) {
            throw new BusinessException(
                'Vendor account credentials are not configured.',
                503,
                'VENDOR_CREDENTIALS_NOT_CONFIGURED',
                context: [
                    'vendor' => $this->vendorCode(),
                    'vendorAccountId' => $account->id,
                ],
            );
        }

        return $config;
    }

    private function requireCredential(VendorAccount $account, string $key): string
    {
        $accountConfig = $this->resolveAccountConfig($account);
        $snakeKey = match ($key) {
            'merchantId' => 'merchant_id',
            'verifyKey' => 'verify_key',
            'secretKey' => 'secret_key',
            'extendedVcode' => 'extended_vcode',
            default => $key,
        };

        $value = $accountConfig[$snakeKey] ?? $accountConfig[$key] ?? null;

        if (! is_string($value) || trim($value) === '') {
            throw new BusinessException(
                'Vendor account credentials are not configured.',
                503,
                'VENDOR_CREDENTIALS_NOT_CONFIGURED',
                context: [
                    'vendor' => $this->vendorCode(),
                    'vendorAccountId' => $account->id,
                ],
            );
        }

        return trim($value);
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

    private function resolvePath(VendorAccount $account, string $key, string $default): string
    {
        $accountConfig = $this->resolveAccountConfig($account);
        $paths = $accountConfig['paths'] ?? null;

        if (is_array($paths) && is_string($paths[$key] ?? null) && trim($paths[$key]) !== '') {
            return trim($paths[$key]);
        }

        return $default;
    }

    private function resolveTimeout(): int
    {
        return self::HTTP_TIMEOUT_SECONDS;
    }

    private function resolveUserAgent(): string
    {
        return self::USER_AGENT;
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveCallbackPayload(VendorCallbackInput $input): array
    {
        if (! empty($input->payload)) {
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
