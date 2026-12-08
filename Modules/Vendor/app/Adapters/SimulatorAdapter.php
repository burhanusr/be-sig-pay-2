<?php

namespace Modules\Vendor\Adapters;

use App\Exceptions\BusinessException;
use Illuminate\Support\Carbon;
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
use Modules\Vendor\Models\VendorAccount;
use Modules\Vendor\Models\VendorChannel;

class SimulatorAdapter implements VendorAdapterInterface
{
    public function vendorCode(): string
    {
        return VendorCode::SIMULATOR->value;
    }

    public function charge(VendorAccount $account, VendorChannel $channel, VendorChargeRequest $request): VendorChargeResult
    {
        $channel->loadMissing('paymentChannel.paymentMethod');

        $paymentChannel = $channel->paymentChannel;
        $methodCode = $paymentChannel?->paymentMethod?->code ?? 'VA';
        $channelCode = $paymentChannel?->code ?? $channel->vendor_channel_code;

        $vendorReferenceId = 'SIM-'.Str::upper(Str::ulid()->toBase32());
        $expiresAt = $request->expiresAt ?? Carbon::now('UTC')->addMinutes($channel->default_expiry_minutes);
        $deterministicDigits = sprintf('%010u', crc32($request->vendorOrderId.'|'.$channelCode));
        $redirectToken = substr(hash('sha256', $request->vendorOrderId.'|'.$channelCode), 0, 16);

        [$instructionType, $instructionPayload] = match ($methodCode) {
            'VA' => [
                'VA_NUMBER',
                [
                    'bankCode' => Str::after($channelCode, 'VA_'),
                    'vaNumber' => '8808'.$deterministicDigits,
                ],
            ],
            'QRIS' => [
                'QR_STRING',
                [
                    'qrString' => '00020101021226680016ID.CO.SIGPAY.SIM011893600999'.$deterministicDigits.'53033605406'.$request->amount.'5802ID5910SIGPAY SIM6304ABCD',
                ],
            ],
            'OTC' => [
                'PAYMENT_CODE',
                [
                    'retailer' => Str::after($channelCode, 'OTC_'),
                    'paymentCode' => 'SIG'.$deterministicDigits,
                ],
            ],
            default => [
                'REDIRECT_URL',
                [
                    'redirectUrl' => 'https://simulator.sigpay.local/pay/'.rawurlencode($redirectToken).'?channel='.rawurlencode($channelCode),
                ],
            ],
        };

        $rawResponse = [
            'vendor' => $this->vendorCode(),
            'status' => 'PENDING',
            'vendorOrderId' => $request->vendorOrderId,
            'vendorReferenceId' => $vendorReferenceId,
            'paymentChannel' => $channelCode,
            'amount' => $request->amount,
            'currency' => $request->currency,
            'instructionType' => $instructionType,
            'instructionPayload' => $instructionPayload,
            'expiresAt' => $expiresAt->toIso8601String(),
        ];

        return new VendorChargeResult(
            vendorReferenceId: $vendorReferenceId,
            instructionType: $instructionType,
            instructionPayload: $instructionPayload,
            expiresAt: $expiresAt,
            rawResponse: $rawResponse,
        );
    }

    public function checkStatus(VendorAccount $account, VendorStatusRequest $request): VendorStatusResult
    {
        return new VendorStatusResult(
            status: 'PENDING',
            vendorReferenceId: $request->vendorReferenceId,
            rawResponse: [
                'vendor' => $this->vendorCode(),
                'status' => 'PENDING',
                'vendorOrderId' => $request->vendorOrderId,
                'vendorReferenceId' => $request->vendorReferenceId,
            ],
        );
    }

    public function cancel(VendorAccount $account, VendorCancelRequest $request): VendorCancelResult
    {
        return new VendorCancelResult(
            cancelled: true,
            supported: true,
            reason: null,
            rawResponse: [
                'vendor' => $this->vendorCode(),
                'status' => 'CANCELLED',
                'vendorOrderId' => $request->vendorOrderId,
                'vendorReferenceId' => $request->vendorReferenceId,
            ],
        );
    }

    public function extractCallbackReference(VendorCallbackInput $input): ?string
    {
        $payload = $this->resolveCallbackPayload($input);
        $vendorOrderId = $payload['vendorOrderId'] ?? null;

        if (! is_string($vendorOrderId) || trim($vendorOrderId) === '') {
            return null;
        }

        return $vendorOrderId;
    }

    public function verifyAndParseCallback(VendorAccount $account, VendorCallbackInput $input): ParsedVendorCallback
    {
        $payload = $this->resolveCallbackPayload($input);
        $webhookSecret = $this->requireWebhookSecret($account);
        $providedSignature = $this->extractHeader($input->headers, 'X-Simulator-Signature');

        $signatureValid = false;
        if (is_string($providedSignature) && $providedSignature !== '') {
            $expectedSignature = hash_hmac('sha256', $input->rawBody, $webhookSecret);
            $signatureValid = hash_equals($expectedSignature, $providedSignature);
        }

        $vendorOrderId = isset($payload['vendorOrderId']) && is_string($payload['vendorOrderId']) && $payload['vendorOrderId'] !== ''
            ? $payload['vendorOrderId']
            : null;
        $vendorReferenceId = isset($payload['vendorReferenceId']) && is_string($payload['vendorReferenceId']) && $payload['vendorReferenceId'] !== ''
            ? $payload['vendorReferenceId']
            : null;
        $status = isset($payload['status']) && is_string($payload['status']) && $payload['status'] !== ''
            ? strtoupper($payload['status'])
            : null;
        $amount = isset($payload['amount']) && is_numeric($payload['amount'])
            ? (int) $payload['amount']
            : null;
        $currency = isset($payload['currency']) && is_string($payload['currency']) && $payload['currency'] !== ''
            ? strtoupper($payload['currency'])
            : null;

        return new ParsedVendorCallback(
            signatureValid: $signatureValid,
            vendorOrderId: $vendorOrderId,
            vendorReferenceId: $vendorReferenceId,
            status: $status,
            amount: $amount,
            currency: $currency,
            ackBody: json_encode(['received' => true]) ?: '{"received":true}',
            ackContentType: 'application/json',
            ackStatusCode: 200,
            rawPayload: $payload,
        );
    }

    public function acknowledgeCallback(VendorAccount $account, VendorCallbackInput $input): void
    {
        // No-op for simulator.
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

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, string|array<int, string>|null>  $headers
     */
    private function extractHeader(array $headers, string $targetName): ?string
    {
        $normalizedTarget = strtolower($targetName);

        foreach ($headers as $name => $value) {
            if (strtolower($name) !== $normalizedTarget) {
                continue;
            }

            if (is_array($value)) {
                $firstValue = $value[0] ?? null;

                return is_string($firstValue) ? $firstValue : null;
            }

            return is_string($value) ? $value : null;
        }

        return null;
    }

    private function requireWebhookSecret(VendorAccount $account): string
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
        $webhookSecret = is_array($config) ? ($config['webhook_secret'] ?? $config['webhookSecret'] ?? null) : null;

        if (! is_string($webhookSecret) || trim($webhookSecret) === '') {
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

        return trim($webhookSecret);
    }
}
