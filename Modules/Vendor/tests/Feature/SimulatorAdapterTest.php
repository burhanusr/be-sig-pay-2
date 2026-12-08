<?php

namespace Modules\Vendor\Tests\Feature;

use App\Exceptions\BusinessException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Vendor\Adapters\SimulatorAdapter;
use Modules\Vendor\Data\VendorCallbackInput;
use Modules\Vendor\Data\VendorCancelRequest;
use Modules\Vendor\Data\VendorChargeRequest;
use Modules\Vendor\Data\VendorStatusRequest;
use Modules\Vendor\Database\Seeders\VendorDatabaseSeeder;
use Modules\Vendor\Enums\VendorCode;
use Modules\Vendor\Models\PaymentChannel;
use Modules\Vendor\Models\PaymentMethod;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorAccount;
use Modules\Vendor\Models\VendorChannel;
use Modules\Vendor\Services\VendorService;
use Tests\TestCase;

class SimulatorAdapterTest extends TestCase
{
    use RefreshDatabase;

    private SimulatorAdapter $adapter;

    private VendorAccount $simulatorAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(VendorDatabaseSeeder::class);
        $this->adapter = app(SimulatorAdapter::class);
        $simulatorVendor = Vendor::where('code', VendorCode::SIMULATOR)->firstOrFail();
        $this->simulatorAccount = VendorAccount::with('vendor')
            ->where('vendor_id', $simulatorVendor->id)
            ->firstOrFail();
    }

    public function test_charge_supports_every_canonical_channel_with_expected_instruction_type_expiry_and_unique_reference(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-02-01 10:00:00', 'UTC'));

        $expectedInstructionTypesByMethod = [
            'VA' => 'VA_NUMBER',
            'QRIS' => 'QR_STRING',
            'OTC' => 'PAYMENT_CODE',
            'EWALLET' => 'REDIRECT_URL',
            'CARD' => 'REDIRECT_URL',
            'IB' => 'REDIRECT_URL',
            'BNPL' => 'REDIRECT_URL',
        ];

        $vendorChannels = VendorChannel::with('paymentChannel.paymentMethod')
            ->where('vendor_id', $this->simulatorAccount->vendor_id)
            ->get();

        $this->assertCount(20, $vendorChannels);

        $seenReferences = [];

        foreach ($vendorChannels as $vendorChannel) {
            $methodCode = $vendorChannel->paymentChannel->paymentMethod->code;
            $channelCode = $vendorChannel->paymentChannel->code;
            $vendorOrderId = 'SIM-ORD-'.$channelCode;

            $chargeRequest = new VendorChargeRequest(
                vendorOrderId: $vendorOrderId,
                amount: 100000,
                currency: 'IDR',
                description: 'Test payment',
                customerName: 'Budi Santoso',
                customerEmail: 'budi@example.com',
                customerPhone: '08123456789',
            );

            $result = $this->adapter->charge($this->simulatorAccount, $vendorChannel, $chargeRequest);

            $this->assertSame($expectedInstructionTypesByMethod[$methodCode], $result->instructionType, "Failed instructionType for {$channelCode}");
            $this->assertNotEmpty($result->vendorReferenceId);
            $this->assertArrayNotHasKey($result->vendorReferenceId, $seenReferences, 'Expected unique vendorReferenceId per charge');
            $seenReferences[$result->vendorReferenceId] = true;

            $this->assertNotNull($result->expiresAt);
            $expectedExpiry = Carbon::now('UTC')->addMinutes($vendorChannel->default_expiry_minutes);
            $this->assertTrue($result->expiresAt->equalTo($expectedExpiry), "Unexpected expiry for {$channelCode}");

            $this->assertNotEmpty($result->instructionPayload);
            $this->assertSame('simulator', $result->rawResponse['vendor']);
            $this->assertSame($vendorOrderId, $result->rawResponse['vendorOrderId']);
            $this->assertSame($result->vendorReferenceId, $result->rawResponse['vendorReferenceId']);
            $this->assertSame($channelCode, $result->rawResponse['paymentChannel']);
            $this->assertSame(100000, $result->rawResponse['amount']);
            $this->assertSame('IDR', $result->rawResponse['currency']);
        }

        Carbon::setTestNow();
    }

    public function test_charge_returns_deterministic_redirect_url_for_same_vendor_order_id_and_channel(): void
    {
        $danaChannel = PaymentChannel::where('code', 'EWALLET_DANA')->firstOrFail();
        $vendorChannel = VendorChannel::with('paymentChannel.paymentMethod')
            ->where('vendor_id', $this->simulatorAccount->vendor_id)
            ->where('payment_channel_id', $danaChannel->id)
            ->firstOrFail();

        $chargeRequest = new VendorChargeRequest(
            vendorOrderId: 'SIM-ORD-DETERMINISTIC-001',
            amount: 50000,
            currency: 'IDR',
        );

        $first = $this->adapter->charge($this->simulatorAccount, $vendorChannel, $chargeRequest);
        $second = $this->adapter->charge($this->simulatorAccount, $vendorChannel, $chargeRequest);

        $this->assertSame('REDIRECT_URL', $first->instructionType);
        $this->assertSame($first->instructionPayload, $second->instructionPayload);
        $this->assertNotSame($first->vendorReferenceId, $second->vendorReferenceId);
    }

    public function test_check_status_returns_normalized_pending_result(): void
    {
        $statusRequest = new VendorStatusRequest(
            vendorOrderId: 'SIM-ORD-1001',
            vendorReferenceId: 'SIM-REF-1001',
            amount: 50000,
        );

        $result = $this->adapter->checkStatus($this->simulatorAccount, $statusRequest);

        $this->assertSame('PENDING', $result->status);
        $this->assertSame('SIM-REF-1001', $result->vendorReferenceId);
        $this->assertSame('simulator', $result->rawResponse['vendor']);
        $this->assertSame('SIM-ORD-1001', $result->rawResponse['vendorOrderId']);
    }

    public function test_cancel_returns_supported_and_cancelled_result(): void
    {
        $cancelRequest = new VendorCancelRequest(
            vendorOrderId: 'SIM-ORD-1001',
            vendorReferenceId: 'SIM-REF-1001',
            paymentChannelCode: 'VA_BCA',
            amount: 50000,
        );

        $result = $this->adapter->cancel($this->simulatorAccount, $cancelRequest);

        $this->assertTrue($result->supported);
        $this->assertTrue($result->cancelled);
        $this->assertNull($result->reason);
        $this->assertSame('simulator', $result->rawResponse['vendor']);
        $this->assertSame('CANCELLED', $result->rawResponse['status']);
    }

    public function test_extract_callback_reference_reads_vendor_order_id_from_payload_or_raw_body(): void
    {
        $fromPayload = new VendorCallbackInput(
            rawBody: '',
            payload: ['vendorOrderId' => 'SIM-ORD-2001'],
        );
        $this->assertSame('SIM-ORD-2001', $this->adapter->extractCallbackReference($fromPayload));

        $fromRawBody = new VendorCallbackInput(
            rawBody: json_encode(['vendorOrderId' => 'SIM-ORD-2002'], JSON_THROW_ON_ERROR),
            payload: [],
        );
        $this->assertSame('SIM-ORD-2002', $this->adapter->extractCallbackReference($fromRawBody));

        $missing = new VendorCallbackInput(rawBody: '{}', payload: []);
        $this->assertNull($this->adapter->extractCallbackReference($missing));
    }

    public function test_verify_and_parse_callback_succeeds_with_valid_hmac_signature_and_acknowledge_is_noop(): void
    {
        $webhookSecret = 'sim-secret-key-123';
        config(['vendor.accounts.simulator_sandbox.webhook_secret' => $webhookSecret]);

        $payload = [
            'vendorOrderId' => 'SIM-ORD-3001',
            'vendorReferenceId' => 'SIM-REF-3001',
            'status' => 'PAID',
            'amount' => 150000,
            'currency' => 'IDR',
        ];
        $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha256', $rawBody, $webhookSecret);

        $callbackInput = new VendorCallbackInput(
            headers: ['X-Simulator-Signature' => $signature],
            rawBody: $rawBody,
            payload: $payload,
        );

        $parsed = $this->adapter->verifyAndParseCallback($this->simulatorAccount, $callbackInput);

        $this->assertTrue($parsed->signatureValid);
        $this->assertSame('SIM-ORD-3001', $parsed->vendorOrderId);
        $this->assertSame('SIM-REF-3001', $parsed->vendorReferenceId);
        $this->assertSame('PAID', $parsed->status);
        $this->assertSame(150000, $parsed->amount);
        $this->assertSame('IDR', $parsed->currency);
        $this->assertSame(200, $parsed->ackStatusCode);
        $this->assertSame('application/json', $parsed->ackContentType);
        $this->assertSame(['received' => true], json_decode($parsed->ackBody, true, 512, JSON_THROW_ON_ERROR));

        $this->adapter->acknowledgeCallback($this->simulatorAccount, $callbackInput);
    }

    public function test_verify_and_parse_callback_fails_closed_for_invalid_signature_or_missing_secret(): void
    {
        $payload = [
            'vendorOrderId' => 'SIM-ORD-4001',
            'vendorReferenceId' => 'SIM-REF-4001',
            'status' => 'PAID',
            'amount' => 75000,
            'currency' => 'IDR',
        ];
        $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);

        // Case 1: missing webhook_secret in config
        config(['vendor.accounts.simulator_sandbox' => []]);
        $missingSecretInput = new VendorCallbackInput(
            headers: ['X-Simulator-Signature' => hash_hmac('sha256', $rawBody, '')],
            rawBody: $rawBody,
            payload: $payload,
        );
        try {
            $this->adapter->verifyAndParseCallback($this->simulatorAccount, $missingSecretInput);
            $this->fail('Expected BusinessException for missing webhook_secret.');
        } catch (BusinessException $exception) {
            $this->assertSame(503, $exception->status);
            $this->assertSame('VENDOR_CREDENTIALS_NOT_CONFIGURED', $exception->errorCode);
        }

        // Case 2: empty webhook_secret in config
        config(['vendor.accounts.simulator_sandbox.webhook_secret' => '']);
        try {
            $this->adapter->verifyAndParseCallback($this->simulatorAccount, $missingSecretInput);
            $this->fail('Expected BusinessException for empty webhook_secret.');
        } catch (BusinessException $exception) {
            $this->assertSame(503, $exception->status);
            $this->assertSame('VENDOR_CREDENTIALS_NOT_CONFIGURED', $exception->errorCode);
        }

        // Case 3: mismatched signature
        config(['vendor.accounts.simulator_sandbox.webhook_secret' => 'real-secret']);
        $wrongSignatureInput = new VendorCallbackInput(
            headers: ['X-Simulator-Signature' => 'invalid-signature'],
            rawBody: $rawBody,
            payload: $payload,
        );
        $this->assertFalse($this->adapter->verifyAndParseCallback($this->simulatorAccount, $wrongSignatureInput)->signatureValid);

        // Case 4: missing signature header
        $missingHeaderInput = new VendorCallbackInput(
            headers: [],
            rawBody: $rawBody,
            payload: $payload,
        );
        $this->assertFalse($this->adapter->verifyAndParseCallback($this->simulatorAccount, $missingHeaderInput)->signatureValid);
    }

    public function test_callback_check_status_and_cancel_still_succeed_when_all_five_levels_are_deactivated(): void
    {
        $webhookSecret = 'resilient-secret-key';
        config(['vendor.accounts.simulator_sandbox.webhook_secret' => $webhookSecret]);

        // Deactivate all five levels
        $this->simulatorAccount->vendor->update(['is_active' => false]);
        $this->simulatorAccount->update(['is_active' => false]);
        PaymentMethod::query()->update(['is_active' => false]);
        PaymentChannel::query()->update(['is_active' => false]);
        VendorChannel::query()->where('vendor_id', $this->simulatorAccount->vendor_id)->update(['is_active' => false]);

        $deactivatedAccount = $this->simulatorAccount->refresh()->load('vendor');
        $resolvedAdapter = app(VendorService::class)->adapterFor($deactivatedAccount);

        $payload = [
            'vendorOrderId' => 'SIM-ORD-INFLIGHT-1',
            'vendorReferenceId' => 'SIM-REF-INFLIGHT-1',
            'status' => 'PAID',
            'amount' => 250000,
            'currency' => 'IDR',
        ];
        $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);
        $callbackInput = new VendorCallbackInput(
            headers: ['x-simulator-signature' => hash_hmac('sha256', $rawBody, $webhookSecret)],
            rawBody: $rawBody,
            payload: $payload,
        );

        $this->assertSame('SIM-ORD-INFLIGHT-1', $resolvedAdapter->extractCallbackReference($callbackInput));

        $parsedCallback = $resolvedAdapter->verifyAndParseCallback($deactivatedAccount, $callbackInput);
        $this->assertTrue($parsedCallback->signatureValid);
        $this->assertSame('PAID', $parsedCallback->status);
        $resolvedAdapter->acknowledgeCallback($deactivatedAccount, $callbackInput);

        $statusResult = $resolvedAdapter->checkStatus(
            $deactivatedAccount,
            new VendorStatusRequest(vendorOrderId: 'SIM-ORD-INFLIGHT-1', vendorReferenceId: 'SIM-REF-INFLIGHT-1')
        );
        $this->assertSame('PENDING', $statusResult->status);

        $cancelResult = $resolvedAdapter->cancel(
            $deactivatedAccount,
            new VendorCancelRequest(vendorOrderId: 'SIM-ORD-INFLIGHT-1', vendorReferenceId: 'SIM-REF-INFLIGHT-1')
        );
        $this->assertTrue($cancelResult->supported);
        $this->assertTrue($cancelResult->cancelled);
    }
}
