<?php

namespace Modules\Vendor\Tests\Feature;

use App\Exceptions\BusinessException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Modules\Vendor\Adapters\E2PayFiuuAdapter;
use Modules\Vendor\Contracts\VendorAdapterInterface;
use Modules\Vendor\Data\VendorCallbackInput;
use Modules\Vendor\Data\VendorCancelRequest;
use Modules\Vendor\Data\VendorChargeRequest;
use Modules\Vendor\Data\VendorStatusRequest;
use Modules\Vendor\Database\Seeders\VendorDatabaseSeeder;
use Modules\Vendor\Enums\VendorCode;
use Modules\Vendor\Enums\VendorEnvironment;
use Modules\Vendor\Models\PaymentChannel;
use Modules\Vendor\Models\PaymentMethod;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorAccount;
use Modules\Vendor\Models\VendorChannel;
use Modules\Vendor\Services\VendorService;
use Tests\TestCase;

class E2PayFiuuAdapterTest extends TestCase
{
    use RefreshDatabase;

    private Vendor $e2payVendor;

    private VendorAccount $sandboxAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(VendorDatabaseSeeder::class);
        $this->e2payVendor = Vendor::where('code', VendorCode::E2PAY_FIUU)->firstOrFail();
        $this->sandboxAccount = VendorAccount::where('code', 'e2pay_sandbox')->firstOrFail()->load('vendor');

        config([
            'vendor.accounts.e2pay_sandbox' => [
                'merchant_id' => 'SB_TEST_MID',
                'verify_key' => 'test_verify_key_123',
                'secret_key' => 'test_secret_key_456',
            ],
        ]);
    }

    public function test_vendor_service_resolves_e2pay_fiuu_adapter(): void
    {
        $vendorService = app(VendorService::class);

        $fromVendor = $vendorService->adapterFor($this->e2payVendor);
        $fromAccount = $vendorService->adapterFor($this->sandboxAccount);
        $fromString = $vendorService->adapterFor('e2pay_fiuu');

        $this->assertInstanceOf(VendorAdapterInterface::class, $fromVendor);
        $this->assertInstanceOf(E2PayFiuuAdapter::class, $fromVendor);
        $this->assertInstanceOf(E2PayFiuuAdapter::class, $fromAccount);
        $this->assertInstanceOf(E2PayFiuuAdapter::class, $fromString);
        $this->assertSame('e2pay_fiuu', $fromVendor->vendorCode());
    }

    public function test_charge_signs_direct_server_request_normalizes_phone_and_parses_va_qris_otc_and_redirect_instructions(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-02-01 10:00:00', 'UTC'));

        Http::fake([
            'https://sandbox-payment.fiuu.com/RMS/API/Direct/1.4.0/index.php' => Http::sequence()
                ->push([
                    'MerchantID' => 'SB_TEST_MID',
                    'ReferenceNo' => 'ATT-VA-001',
                    'TxnID' => 'FIUU-TXN-VA-1',
                    'TxnChannel' => 'E2PAY_BCA_VA',
                    'TxnData' => [
                        'RequestType' => 'RESPONSE',
                        'RequestData' => [
                            'VirtualAccountAssigned' => '388801000012345',
                            'ExpireDate' => '20260202100000',
                        ],
                    ],
                ], 200)
                ->push([
                    'MerchantID' => 'SB_TEST_MID',
                    'ReferenceNo' => 'ATT-QRIS-001',
                    'TxnID' => 'FIUU-TXN-QRIS-1',
                    'TxnChannel' => 'E2PAY_CIMB_QRIS',
                    'TxnData' => [
                        'RequestType' => 'RESPONSE',
                        'RequestData' => [
                            'QRCode' => '00020101021226680016ID.CO.E2PAY.WWW',
                        ],
                    ],
                ], 200)
                ->push([
                    'MerchantID' => 'SB_TEST_MID',
                    'ReferenceNo' => 'ATT-OTC-001',
                    'TxnID' => 'FIUU-TXN-OTC-1',
                    'TxnChannel' => 'E2PAY_ALFAMART',
                    'TxnData' => [
                        'RequestType' => 'RESPONSE',
                        'RequestData' => [
                            'PaymentCode' => 'ALFA99887766',
                        ],
                    ],
                ], 200)
                ->push([
                    'MerchantID' => 'SB_TEST_MID',
                    'ReferenceNo' => 'ATT-EW-001',
                    'TxnID' => 'FIUU-TXN-EW-1',
                    'TxnChannel' => 'E2PAY_DANA',
                    'TxnData' => [
                        'RequestType' => 'REDIRECT',
                        'RequestURL' => 'https://pg-sandbox.e2pay.co.id/RMS/redirect/dana/1',
                        'RequestData' => [],
                    ],
                ], 200),
        ]);

        $adapter = app(E2PayFiuuAdapter::class);

        // 1. VA_BCA
        $vaChannel = $this->findVendorChannel('VA_BCA');
        $vaResult = $adapter->charge($this->sandboxAccount, $vaChannel, new VendorChargeRequest(
            vendorOrderId: 'ATT-VA-001',
            amount: 150000,
            currency: 'IDR',
            description: 'Invoice #1',
            customerName: 'Budi Santoso',
            customerEmail: 'budi@example.com',
            customerPhone: '+62 812-3456-789012345',
            callbackUrl: 'https://pay.siglab.co.id/api/v1/callbacks/vendors/e2pay_fiuu',
            returnUrl: 'https://app.siglab.co.id/return',
        ));

        $this->assertSame('FIUU-TXN-VA-1', $vaResult->vendorReferenceId);
        $this->assertSame('VA_NUMBER', $vaResult->instructionType);
        $this->assertSame('BCA', $vaResult->instructionPayload['bankCode']);
        $this->assertSame('388801000012345', $vaResult->instructionPayload['vaNumber']);
        $this->assertNotNull($vaResult->expiresAt);

        // 2. QRIS
        $qrisChannel = $this->findVendorChannel('QRIS');
        $qrisResult = $adapter->charge($this->sandboxAccount, $qrisChannel, new VendorChargeRequest(
            vendorOrderId: 'ATT-QRIS-001',
            amount: 25000,
            customerPhone: '081234567890',
        ));
        $this->assertSame('FIUU-TXN-QRIS-1', $qrisResult->vendorReferenceId);
        $this->assertSame('QR_STRING', $qrisResult->instructionType);
        $this->assertSame('00020101021226680016ID.CO.E2PAY.WWW', $qrisResult->instructionPayload['qrString']);

        // 3. OTC_ALFAMART
        $otcChannel = $this->findVendorChannel('OTC_ALFAMART');
        $otcResult = $adapter->charge($this->sandboxAccount, $otcChannel, new VendorChargeRequest(
            vendorOrderId: 'ATT-OTC-001',
            amount: 50000,
            customerPhone: '081298765432',
        ));
        $this->assertSame('FIUU-TXN-OTC-1', $otcResult->vendorReferenceId);
        $this->assertSame('PAYMENT_CODE', $otcResult->instructionType);
        $this->assertSame('ALFAMART', $otcResult->instructionPayload['retailer']);
        $this->assertSame('ALFA99887766', $otcResult->instructionPayload['paymentCode']);

        // 4. EWALLET_DANA
        $ewalletChannel = $this->findVendorChannel('EWALLET_DANA');
        $ewalletResult = $adapter->charge($this->sandboxAccount, $ewalletChannel, new VendorChargeRequest(
            vendorOrderId: 'ATT-EW-001',
            amount: 75000,
            customerPhone: '081298765432',
        ));
        $this->assertSame('FIUU-TXN-EW-1', $ewalletResult->vendorReferenceId);
        $this->assertSame('REDIRECT_URL', $ewalletResult->instructionType);
        $this->assertSame('https://pg-sandbox.e2pay.co.id/RMS/redirect/dana/1', $ewalletResult->instructionPayload['redirectUrl']);

        $expectedVaSignature = md5('150000.00SB_TEST_MIDATT-VA-001test_verify_key_123');
        Http::assertSent(function (HttpClientRequest $request) use ($expectedVaSignature): bool {
            if ($request['ReferenceNo'] !== 'ATT-VA-001') {
                return false;
            }

            return $request->url() === 'https://sandbox-payment.fiuu.com/RMS/API/Direct/1.4.0/index.php'
                && $request->isForm()
                && $request->header('User-Agent')[0] === 'curl'
                && $request['MerchantID'] === 'SB_TEST_MID'
                && $request['TxnChannel'] === 'E2PAY_BCA_VA'
                && $request['TxnAmount'] === '150000.00'
                && $request['Signature'] === $expectedVaSignature
                && $request['CustContact'] === '62812345678901'
                && strlen($request['CustContact']) === 14;
        });

        Http::assertSent(function (HttpClientRequest $request): bool {
            if ($request['ReferenceNo'] !== 'ATT-QRIS-001') {
                return false;
            }

            return $request['CustContact'] === '081234567890'
                && strlen($request['CustContact']) === 12;
        });

        Carbon::setTestNow();
    }

    public function test_charge_honors_per_account_base_url_override(): void
    {
        $customAccount = VendorAccount::create([
            'vendor_id' => $this->e2payVendor->id,
            'code' => 'e2pay_custom_test',
            'name' => 'E2Pay Custom Host Account',
            'environment' => VendorEnvironment::PRODUCTION,
            'credentials' => [],
            'is_active' => true,
        ])->load('vendor');

        config([
            'vendor.accounts.e2pay_custom_test' => [
                'merchant_id' => 'PROD_MID',
                'verify_key' => 'prod_verify_key',
                'secret_key' => 'prod_secret_key',
                'payment_base_url' => 'https://custom-fiuu.internal.siglab.co.id/',
            ],
        ]);

        Http::fake([
            'https://custom-fiuu.internal.siglab.co.id/RMS/API/Direct/1.4.0/index.php' => Http::response([
                'TxnID' => 'FIUU-CUSTOM-1',
                'TxnData' => [
                    'RequestData' => [
                        'QRCode' => 'QR-CUSTOM-HOST',
                    ],
                ],
            ], 200),
        ]);

        $adapter = app(E2PayFiuuAdapter::class);
        $qrisChannel = $this->findVendorChannel('QRIS');

        $result = $adapter->charge($customAccount, $qrisChannel, new VendorChargeRequest(
            vendorOrderId: 'ATT-CUSTOM-1',
            amount: 10000,
            customerPhone: '081298765432',
        ));

        $this->assertSame('FIUU-CUSTOM-1', $result->vendorReferenceId);
        $this->assertSame('QR_STRING', $result->instructionType);
        Http::assertSentCount(1);
    }

    public function test_credit_card_charge_returns_hosted_form_post_without_pan_or_cvv(): void
    {
        Http::fake();

        $adapter = app(E2PayFiuuAdapter::class);
        $ccChannel = $this->findVendorChannel('CREDIT_CARD');

        $result = $adapter->charge($this->sandboxAccount, $ccChannel, new VendorChargeRequest(
            vendorOrderId: 'ATT-CC-001',
            amount: 500000,
            currency: 'IDR',
            description: 'Lab Payment',
            customerName: 'Siti Rahma',
            customerEmail: 'siti@example.com',
            customerPhone: '081234567890',
            callbackUrl: 'https://pay.siglab.co.id/api/v1/callbacks/vendors/e2pay_fiuu',
            returnUrl: 'https://app.siglab.co.id/return',
            metadata: [
                'cc_pan' => '4111111111111111',
                'cc_cvv2' => '123',
                'CC_PAN' => '4111111111111111',
                'CC_CVV2' => '123',
            ],
        ));

        Http::assertNothingSent();

        $this->assertSame('FORM_POST', $result->instructionType);
        $this->assertNull($result->vendorReferenceId);
        $this->assertSame('https://sandbox-payment.fiuu.com/RMS/pay/SB_TEST_MID/', $result->instructionPayload['actionUrl']);
        $this->assertSame('POST', $result->instructionPayload['method']);

        $fields = $result->instructionPayload['fields'];
        $expectedVcode = md5('500000.00SB_TEST_MIDATT-CC-001test_verify_key_123');
        $this->assertSame('SB_TEST_MID', $fields['merchant_id']);
        $this->assertSame('ATT-CC-001', $fields['orderid']);
        $this->assertSame('500000.00', $fields['amount']);
        $this->assertSame('credit', $fields['channel']);
        $this->assertSame($expectedVcode, $fields['vcode']);

        $serializedPayload = json_encode($result->instructionPayload, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('4111111111111111', $serializedPayload);
        $this->assertArrayNotHasKey('CC_PAN', $fields);
        $this->assertArrayNotHasKey('CC_CVV2', $fields);
        $this->assertArrayNotHasKey('cc_pan', $fields);
        $this->assertArrayNotHasKey('cc_cvv2', $fields);
    }

    public function test_check_status_routes_q_by_oid_and_q_by_tid_with_vrfkey_and_maps_statuses(): void
    {
        $vrf = static function (string $amount, string $domain, string $id, string $statCode): string {
            return md5($amount.'test_secret_key_456'.$domain.$id.$statCode);
        };

        Http::fake([
            'https://sandbox-api.fiuu.com/RMS/query/q_by_oid.php' => Http::sequence()
                ->push(['StatCode' => '00', 'StatName' => 'captured', 'TranID' => '100001', 'Amount' => '100000.00', 'Domain' => 'SB_TEST_MID', 'VrfKey' => $vrf('100000.00', 'SB_TEST_MID', '100001', '00')], 200)
                ->push(['StatCode' => '22', 'StatName' => 'settled', 'TranID' => '100002', 'Amount' => '100000.00', 'Domain' => 'SB_TEST_MID', 'VrfKey' => $vrf('100000.00', 'SB_TEST_MID', '100002', '22')], 200)
                ->push(['StatCode' => '11', 'StatName' => 'failed', 'TranID' => '100003', 'Amount' => '100000.00', 'Domain' => 'SB_TEST_MID', 'VrfKey' => $vrf('100000.00', 'SB_TEST_MID', '100003', '11')], 200)
                ->push(['StatCode' => '22', 'StatName' => 'cancelled', 'TranID' => '100004', 'Amount' => '100000.00', 'Domain' => 'SB_TEST_MID', 'VrfKey' => $vrf('100000.00', 'SB_TEST_MID', '100004', '22')], 200)
                ->push(['StatCode' => '22', 'StatName' => 'expired', 'TranID' => '100005', 'Amount' => '100000.00', 'Domain' => 'SB_TEST_MID', 'VrfKey' => $vrf('100000.00', 'SB_TEST_MID', '100005', '22')], 200)
                ->push(['StatCode' => '22', 'StatName' => 'pending', 'TranID' => '100006', 'Amount' => '100000.00', 'Domain' => 'SB_TEST_MID', 'VrfKey' => $vrf('100000.00', 'SB_TEST_MID', '100006', '22')], 200),
            'https://sandbox-api.fiuu.com/RMS/q_by_tid.php' => Http::response(
                "StatCode=00\nStatName=captured\nTranID=999888\nAmount=100000.00\nDomain=SB_TEST_MID\nVrfKey=".$vrf('100000.00', 'SB_TEST_MID', '999888', '00'),
                200,
                ['Content-Type' => 'text/plain']
            ),
        ]);

        $adapter = app(E2PayFiuuAdapter::class);
        $account = $this->makeApiAccount();

        $paidByCode = $adapter->checkStatus($account, new VendorStatusRequest('ORD-1', null, 100000));
        $paidByName = $adapter->checkStatus($account, new VendorStatusRequest('ORD-2', null, 100000));
        $failedByCode = $adapter->checkStatus($account, new VendorStatusRequest('ORD-3', null, 100000));
        $cancelled = $adapter->checkStatus($account, new VendorStatusRequest('ORD-4', null, 100000));
        $expired = $adapter->checkStatus($account, new VendorStatusRequest('ORD-5', null, 100000));
        $pending = $adapter->checkStatus($account, new VendorStatusRequest('ORD-6', null, 100000));
        $byTid = $adapter->checkStatus($account, new VendorStatusRequest('ORD-7', '999888', 100000));

        $this->assertSame('PAID', $paidByCode->status);
        $this->assertSame('100001', $paidByCode->vendorReferenceId);
        $this->assertSame('PAID', $paidByName->status);
        $this->assertSame('FAILED', $failedByCode->status);
        $this->assertSame('CANCELLED', $cancelled->status);
        $this->assertSame('EXPIRED', $expired->status);
        $this->assertSame('PENDING', $pending->status);
        $this->assertSame('PAID', $byTid->status);
        $this->assertSame('999888', $byTid->vendorReferenceId);

        $expectedOidSkey = md5('ORD-1SB_TEST_MIDtest_verify_key_123100000.00');
        Http::assertSent(function (HttpClientRequest $request) use ($expectedOidSkey): bool {
            return $request->url() === 'https://sandbox-api.fiuu.com/RMS/query/q_by_oid.php'
                && $request['oID'] === 'ORD-1'
                && $request['domain'] === 'SB_TEST_MID'
                && $request['amount'] === '100000.00'
                && (string) $request['type'] === '2'
                && $request['skey'] === $expectedOidSkey;
        });

        $expectedTidSkey = md5('999888SB_TEST_MIDtest_verify_key_123100000.00');
        Http::assertSent(function (HttpClientRequest $request) use ($expectedTidSkey): bool {
            return $request->url() === 'https://sandbox-api.fiuu.com/RMS/q_by_tid.php'
                && $request['txID'] === '999888'
                && $request['domain'] === 'SB_TEST_MID'
                && $request['amount'] === '100000.00'
                && (string) $request['type'] === '2'
                && $request['skey'] === $expectedTidSkey;
        });
    }

    public function test_check_status_maps_psq_not_found_to_pending_and_rejects_vrfkey_mismatch_or_other_psq_errors(): void
    {
        Http::fake([
            'https://sandbox-api.fiuu.com/RMS/query/q_by_oid.php' => Http::sequence()
                ->push(['ErrorCode' => 'Q203', 'ErrorDesc' => 'Record not found'], 200)
                ->push(['ErrorCode' => 'Q303', 'ErrorDesc' => 'Record not found'], 200)
                ->push(['ErrorCode' => 'Q00005', 'ErrorDesc' => 'Transaction not found'], 200)
                ->push(['ErrorCode' => 'Q101', 'ErrorDesc' => 'Invalid domain'], 200)
                ->push([
                    'StatCode' => '00',
                    'StatName' => 'captured',
                    'TranID' => '100001',
                    'Amount' => '100000.00',
                    'Domain' => 'SB_TEST_MID',
                    'VrfKey' => 'invalid_vrf_key',
                ], 200),
        ]);

        $adapter = app(E2PayFiuuAdapter::class);
        $account = $this->makeApiAccount();

        $this->assertSame('PENDING', $adapter->checkStatus($account, new VendorStatusRequest('ORD-NF-1', null, 100000))->status);
        $this->assertSame('PENDING', $adapter->checkStatus($account, new VendorStatusRequest('ORD-NF-2', null, 100000))->status);
        $this->assertSame('PENDING', $adapter->checkStatus($account, new VendorStatusRequest('ORD-NF-3', null, 100000))->status);

        try {
            $adapter->checkStatus($account, new VendorStatusRequest('ORD-ERR-PSQ', null, 100000));
            $this->fail('Expected BusinessException for non-not-found PSQ ErrorCode.');
        } catch (BusinessException $e) {
            $this->assertSame(502, $e->status);
            $this->assertSame('VENDOR_REQUEST_FAILED', $e->errorCode);
        }

        try {
            $adapter->checkStatus($account, new VendorStatusRequest('ORD-ERR-VRF', null, 100000));
            $this->fail('Expected BusinessException for VrfKey mismatch.');
        } catch (BusinessException $e) {
            $this->assertSame(502, $e->status);
            $this->assertSame('VENDOR_REQUEST_FAILED', $e->errorCode);
        }
    }

    public function test_cancel_routes_otc_and_direct_server_non_cash_and_rejects_credit_card(): void
    {
        Http::fake([
            'https://sandbox-api.fiuu.com/RMS/API/VoidPendingCash/index.php' => Http::sequence()
                ->push(['StatCode' => '00', 'StatName' => 'voided'], 200)
                ->push('Gateway Error', 500)
                ->whenEmpty(fn () => throw new ConnectionException('Connection timed out')),
            'https://sandbox-api.fiuu.com/RMS/API/VoidPendingNonCash/index.php' => Http::response(
                ['StatCode' => '00', 'StatName' => 'voided'],
                200
            ),
        ]);

        $adapter = app(E2PayFiuuAdapter::class);
        $account = $this->makeApiAccount();

        // Hosted CREDIT_CARD: unsupported, no HTTP call
        $ccCancel = $adapter->cancel($account, new VendorCancelRequest(
            vendorOrderId: 'ORD-CC-1',
            vendorReferenceId: 'TXN-CC-1',
            paymentChannelCode: 'CREDIT_CARD',
            amount: 100000,
            vendorChannelCode: 'credit',
        ));
        $this->assertFalse($ccCancel->supported);
        $this->assertFalse($ccCancel->cancelled);
        Http::assertNothingSent();

        // Direct Server non-cash (VA_BCA, vendorChannelCode resolved via VendorChannel fallback)
        $vaChannel = $this->findVendorChannel('VA_BCA');
        $vaCancel = $adapter->cancel($account, new VendorCancelRequest(
            vendorOrderId: 'ORD-VA-1',
            vendorReferenceId: 'TXN-VA-1',
            paymentChannelCode: 'VA_BCA',
            amount: 100000,
        ));
        $this->assertTrue($vaCancel->supported);
        $this->assertTrue($vaCancel->cancelled);

        $expectedSignature = hash_hmac('sha256', 'TXN-VA-1100000.00SB_TEST_MID', 'test_verify_key_123');
        Http::assertSent(function (HttpClientRequest $request) use ($vaChannel, $expectedSignature): bool {
            return $request->url() === 'https://sandbox-api.fiuu.com/RMS/API/VoidPendingNonCash/index.php'
                && $request['ReferenceNo'] === 'TXN-VA-1'
                && $request['TxnChannel'] === $vaChannel->vendor_channel_code
                && $request['TxnAmount'] === '100000.00'
                && $request['MerchantID'] === 'SB_TEST_MID'
                && $request['Signature'] === $expectedSignature;
        });

        // OTC_ALFAMART success -> VoidPendingCash
        $alfaCancel = $adapter->cancel($account, new VendorCancelRequest(
            vendorOrderId: 'ORD-ALFA-1',
            vendorReferenceId: 'TXN-ALFA-1',
            paymentChannelCode: 'OTC_ALFAMART',
            amount: 50000,
        ));
        $this->assertTrue($alfaCancel->supported);
        $this->assertTrue($alfaCancel->cancelled);

        $expectedChecksum = md5('TXN-ALFA-150000.00SB_TEST_MIDtest_verify_key_123');
        Http::assertSent(function (HttpClientRequest $request) use ($expectedChecksum): bool {
            return $request->url() === 'https://sandbox-api.fiuu.com/RMS/API/VoidPendingCash/index.php'
                && $request['tranID'] === 'TXN-ALFA-1'
                && $request['amount'] === '50000.00'
                && $request['merchantID'] === 'SB_TEST_MID'
                && $request['checksum'] === $expectedChecksum;
        });

        // OTC_INDOMARET HTTP 500 -> does not throw
        $indoHttpFail = $adapter->cancel($account, new VendorCancelRequest(
            vendorOrderId: 'ORD-INDO-1',
            vendorReferenceId: 'TXN-INDO-1',
            paymentChannelCode: 'OTC_INDOMARET',
            amount: 50000,
        ));
        $this->assertTrue($indoHttpFail->supported);
        $this->assertFalse($indoHttpFail->cancelled);

        // OTC_INDOMARET transport exception -> does not throw
        $indoTransportFail = $adapter->cancel($account, new VendorCancelRequest(
            vendorOrderId: 'ORD-INDO-2',
            vendorReferenceId: 'TXN-INDO-2',
            paymentChannelCode: 'OTC_INDOMARET',
            amount: 50000,
        ));
        $this->assertTrue($indoTransportFail->supported);
        $this->assertFalse($indoTransportFail->cancelled);
    }

    public function test_charge_and_check_status_map_transport_http_and_invalid_json_errors_to_business_exception(): void
    {
        $adapter = app(E2PayFiuuAdapter::class);
        $vaChannel = $this->findVendorChannel('VA_BCA');

        Http::fake([
            'https://sandbox-payment.fiuu.com/RMS/API/Direct/1.4.0/index.php' => Http::sequence()
                ->push('not-valid-json', 200, ['Content-Type' => 'text/plain'])
                ->whenEmpty(fn () => throw new ConnectionException('cURL error 28: Operation timed out')),
            'https://sandbox-api.fiuu.com/RMS/query/q_by_oid.php' => Http::response('Upstream HTML 502 Bad Gateway', 502),
            'https://pg-sandbox.e2pay.co.id/RMS/query/q_by_oid.php' => Http::response('Upstream HTML 502 Bad Gateway', 502),
        ]);

        // 1. Invalid JSON response -> 502 VENDOR_INVALID_RESPONSE
        try {
            $adapter->charge($this->sandboxAccount, $vaChannel, new VendorChargeRequest('ORD-ERR-3', 50000, customerPhone: '081298765432'));
            $this->fail('Expected BusinessException for invalid JSON.');
        } catch (BusinessException $e) {
            $this->assertSame(502, $e->status);
            $this->assertSame('VENDOR_INVALID_RESPONSE', $e->errorCode);
            $this->assertSame('not-valid-json', $e->context['rawBody']);
        }

        // 2. Transport exception -> 503 VENDOR_REQUEST_FAILED
        try {
            $adapter->charge($this->sandboxAccount, $vaChannel, new VendorChargeRequest('ORD-ERR-1', 50000, customerPhone: '081298765432'));
            $this->fail('Expected BusinessException for transport error.');
        } catch (BusinessException $e) {
            $this->assertSame(503, $e->status);
            $this->assertSame('VENDOR_REQUEST_FAILED', $e->errorCode);
            $this->assertStringNotContainsString('cURL error 28', $e->getMessage());
            $this->assertStringContainsString('cURL error 28', (string) ($e->context['exception'] ?? ''));
        }

        // 3. Non-2xx response -> 502 VENDOR_REQUEST_FAILED
        try {
            $adapter->checkStatus($this->sandboxAccount, new VendorStatusRequest('ORD-ERR-2', null, 50000));
            $this->fail('Expected BusinessException for HTTP 502.');
        } catch (BusinessException $e) {
            $this->assertSame(502, $e->status);
            $this->assertSame('VENDOR_REQUEST_FAILED', $e->errorCode);
            $this->assertSame(502, $e->context['httpStatus']);
            $this->assertSame('Upstream HTML 502 Bad Gateway', $e->context['rawBody']);
        }
    }

    public function test_callback_hardening_domain_error_codes_and_returnipn_routing(): void
    {
        Http::fake([
            'https://sandbox-payment.fiuu.com/RMS/API/chkstat/returnipn.php' => Http::sequence()
                ->push('OK', 200)
                ->push('OK', 200)
                ->whenEmpty(fn () => throw new ConnectionException('Timeout')),
        ]);

        $adapter = app(E2PayFiuuAdapter::class);
        $account = $this->makeApiAccount();

        $sign = static function (array $payload): array {
            $key0 = md5(
                $payload['tranID']
                .$payload['orderid']
                .$payload['status']
                .$payload['domain']
                .$payload['amount']
                .$payload['currency']
            );
            $payload['skey'] = md5(
                $payload['paydate']
                .$payload['domain']
                .$key0
                .$payload['appcode']
                .'test_secret_key_456'
            );

            return $payload;
        };

        // 1. Domain mismatch rejected even with valid skey
        $wrongDomain = $sign([
            'tranID' => 'TRAN-1',
            'orderid' => 'ORD-1',
            'status' => '00',
            'domain' => 'OTHER_MERCHANT',
            'amount' => '10000.00',
            'currency' => 'IDR',
            'appcode' => '',
            'paydate' => '2026-02-01 10:00:00',
            'nbcb' => '1',
        ]);
        $parsedWrongDomain = $adapter->verifyAndParseCallback($account, new VendorCallbackInput(payload: $wrongDomain));
        $this->assertFalse($parsedWrongDomain->signatureValid);

        // 2. error_code 33 -> EXPIRED, error_code 36 -> CANCELLED, other 11 -> FAILED, 22 -> PENDING
        $base = [
            'tranID' => 'TRAN-2',
            'orderid' => 'ORD-2',
            'domain' => 'SB_TEST_MID',
            'amount' => '10000.00',
            'currency' => 'IDR',
            'appcode' => '',
            'paydate' => '2026-02-01 10:00:00',
        ];
        $expired = $adapter->verifyAndParseCallback($account, new VendorCallbackInput(payload: $sign($base + ['status' => '11', 'error_code' => '33', 'nbcb' => '1'])));
        $this->assertTrue($expired->signatureValid);
        $this->assertSame('EXPIRED', $expired->status);
        $this->assertSame('CBTOKEN:MPSTATOK', $expired->ackBody);

        $cancelled = $adapter->verifyAndParseCallback($account, new VendorCallbackInput(payload: $sign($base + ['status' => '11', 'error_code' => '36', 'nbcb' => '2'])));
        $this->assertSame('CANCELLED', $cancelled->status);
        $this->assertSame('OK', $cancelled->ackBody);

        $failed = $adapter->verifyAndParseCallback($account, new VendorCallbackInput(payload: $sign($base + ['status' => '11', 'error_code' => '99', 'nbcb' => '2'])));
        $this->assertSame('FAILED', $failed->status);

        $pending = $adapter->verifyAndParseCallback($account, new VendorCallbackInput(payload: $sign($base + ['status' => '22'])));
        $this->assertSame('PENDING', $pending->status);
        $this->assertSame('OK', $pending->ackBody);

        // 3. nbcb=1 is a no-op for acknowledgeCallback
        $adapter->acknowledgeCallback($account, new VendorCallbackInput(payload: $wrongDomain));
        Http::assertNothingSent();

        // 4. nbcb=2 and Return URL (nbcb absent with skey present) both post treq=1 to paymentBaseUrl
        $nbcb2Payload = $sign($base + ['status' => '00', 'nbcb' => '2']);
        $adapter->acknowledgeCallback($account, new VendorCallbackInput(payload: $nbcb2Payload));

        $returnUrlPayload = $sign($base + ['status' => '00']);
        $adapter->acknowledgeCallback($account, new VendorCallbackInput(payload: $returnUrlPayload));

        Http::assertSentCount(2);
        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->url() === 'https://sandbox-payment.fiuu.com/RMS/API/chkstat/returnipn.php'
                && (int) $request['treq'] === 1;
        });

        // 5. Transport error in acknowledgeCallback logs without throwing
        $adapter->acknowledgeCallback($account, new VendorCallbackInput(payload: $nbcb2Payload));
    }

    public function test_callback_extraction_two_step_skey_verification_and_nbcb2_treq1_acknowledgment(): void
    {
        Http::fake([
            'https://pg-sandbox.e2pay.co.id/RMS/API/chkstat/returnipn.php' => Http::response('OK', 200),
        ]);

        $adapter = app(E2PayFiuuAdapter::class);

        $callbackPayload = [
            'tranID' => 'FIUU-TRAN-999',
            'orderid' => 'ATT-CB-001',
            'status' => '00',
            'domain' => 'SB_TEST_MID',
            'amount' => '150000.00',
            'currency' => 'IDR',
            'appcode' => 'APPCODE1',
            'paydate' => '2026-02-01 10:15:00',
            'nbcb' => '2',
        ];
        $key0 = md5(
            $callbackPayload['tranID']
            .$callbackPayload['orderid']
            .$callbackPayload['status']
            .$callbackPayload['domain']
            .$callbackPayload['amount']
            .$callbackPayload['currency']
        );
        $callbackPayload['skey'] = md5(
            $callbackPayload['paydate']
            .$callbackPayload['domain']
            .$key0
            .$callbackPayload['appcode']
            .'test_secret_key_456'
        );

        $input = new VendorCallbackInput(
            payload: $callbackPayload,
        );

        $this->assertSame('ATT-CB-001', $adapter->extractCallbackReference($input));

        $parsed = $adapter->verifyAndParseCallback($this->sandboxAccount, $input);
        $this->assertTrue($parsed->signatureValid);
        $this->assertSame('ATT-CB-001', $parsed->vendorOrderId);
        $this->assertSame('FIUU-TRAN-999', $parsed->vendorReferenceId);
        $this->assertSame('PAID', $parsed->status);
        $this->assertSame(150000, $parsed->amount);
        $this->assertSame('IDR', $parsed->currency);
        $this->assertSame('OK', $parsed->ackBody);
        $this->assertSame('text/plain', $parsed->ackContentType);
        $this->assertSame(200, $parsed->ackStatusCode);

        // nbcb=2 triggers treq=1 POST-back
        $adapter->acknowledgeCallback($this->sandboxAccount, $input);
        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->url() === 'https://sandbox-payment.fiuu.com/RMS/API/chkstat/returnipn.php'
                && $request->isForm()
                && (int) $request['treq'] === 1
                && $request['orderid'] === 'ATT-CB-001'
                && $request['nbcb'] === '2';
        });

        // Invalid skey fails closed
        $tamperedInput = new VendorCallbackInput(payload: array_merge($callbackPayload, ['skey' => 'bad-skey']));
        $this->assertFalse($adapter->verifyAndParseCallback($this->sandboxAccount, $tamperedInput)->signatureValid);

        // Missing secretKey on account fails closed
        $noSecretAccount = VendorAccount::create([
            'vendor_id' => $this->e2payVendor->id,
            'code' => 'e2pay_no_secret_test',
            'name' => 'E2Pay Missing Secret',
            'environment' => VendorEnvironment::SANDBOX,
            'credentials' => [],
            'is_active' => true,
        ]);
        config([
            'vendor.accounts.e2pay_no_secret_test' => [
                'merchant_id' => 'SB_TEST_MID',
                'verify_key' => 'v',
            ],
        ]);
        try {
            $adapter->verifyAndParseCallback($noSecretAccount, $input);
            $this->fail('Expected BusinessException for missing secret_key.');
        } catch (BusinessException $exception) {
            $this->assertSame(503, $exception->status);
            $this->assertSame('VENDOR_CREDENTIALS_NOT_CONFIGURED', $exception->errorCode);
        }

        // Transport failure during acknowledgeCallback never throws
        Http::fake(fn () => throw new ConnectionException('IPN timeout'));
        $adapter->acknowledgeCallback($this->sandboxAccount, $input);
    }

    public function test_callback_check_status_and_cancel_still_execute_when_all_five_levels_are_deactivated(): void
    {
        Http::fake([
            'https://pg-sandbox.e2pay.co.id/RMS/API/gate-query/index.php' => Http::response([
                'StatCode' => '00',
                'StatName' => 'captured',
                'TranID' => 'TRAN-DEACT-1',
            ], 200),
            'https://pg-sandbox.e2pay.co.id/RMS/API/VoidPendingCash/index.php' => Http::response([
                'StatCode' => '00',
                'StatName' => 'voided',
            ], 200),
        ]);

        // Deactivate all 5 levels
        $this->e2payVendor->update(['is_active' => false]);
        $this->sandboxAccount->update(['is_active' => false]);
        PaymentMethod::query()->update(['is_active' => false]);
        PaymentChannel::query()->update(['is_active' => false]);
        VendorChannel::query()->where('vendor_id', $this->e2payVendor->id)->update(['is_active' => false]);

        $deactivatedAccount = $this->sandboxAccount->refresh()->load('vendor');
        $adapter = app(VendorService::class)->adapterFor($deactivatedAccount);

        $callbackPayload = [
            'tranID' => 'TRAN-DEACT-1',
            'orderid' => 'ORD-DEACT-1',
            'status' => '00',
            'domain' => 'SB_TEST_MID',
            'amount' => '50000.00',
            'currency' => 'IDR',
            'appcode' => 'APP1',
            'paydate' => '2026-02-01 11:00:00',
            'nbcb' => '1',
        ];
        $key0 = md5('TRAN-DEACT-1ORD-DEACT-100SB_TEST_MID50000.00IDR');
        $callbackPayload['skey'] = md5('2026-02-01 11:00:00SB_TEST_MID'.$key0.'APP1test_secret_key_456');

        $parsed = $adapter->verifyAndParseCallback($deactivatedAccount, new VendorCallbackInput(payload: $callbackPayload));
        $this->assertTrue($parsed->signatureValid);
        $this->assertSame('PAID', $parsed->status);

        Http::fake([
            'https://pg-sandbox.e2pay.co.id/RMS/query/q_by_oid.php' => Http::response([
                'StatCode' => '00',
                'StatName' => 'captured',
                'TranID' => 'TRAN-DEACT-1',
                'Amount' => '50000.00',
                'Domain' => 'SB_TEST_MID',
                'VrfKey' => md5('50000.00test_secret_key_456SB_TEST_MIDTRAN-DEACT-100'),
            ], 200),
            'https://pg-sandbox.e2pay.co.id/RMS/API/VoidPendingCash/index.php' => Http::response([
                'StatCode' => '00',
                'StatName' => 'voided',
            ], 200),
        ]);
    }

    public function test_charge_routes_to_configured_payment_host_and_respects_payment_base_url_override(): void
    {
        Http::fake([
            'https://sandbox-payment.fiuu.com/RMS/API/Direct/1.4.0/index.php' => Http::response([
                'TxnID' => 'TXN-SB-1',
                'TxnData' => ['RequestData' => ['VirtualAccountAssigned' => '11112222']],
            ], 200),
            'https://pay.fiuu.com/RMS/API/Direct/1.4.0/index.php' => Http::response([
                'TxnID' => 'TXN-PROD-1',
                'TxnData' => ['RequestData' => ['VirtualAccountAssigned' => '33334444']],
            ], 200),
            'https://pg-sandbox.e2pay.co.id/RMS/API/Direct/1.4.0/index.php' => Http::response([
                'TxnID' => 'TXN-OVR-1',
                'TxnData' => ['RequestData' => ['VirtualAccountAssigned' => '55556666']],
            ], 200),
        ]);

        $adapter = app(VendorService::class)->adapterFor($this->sandboxAccount);
        $vaChannel = $this->findVendorChannel('VA_BCA');
        $request = new VendorChargeRequest(
            vendorOrderId: 'ATT-HOST-1',
            amount: 100000,
            customerName: 'Budi',
            customerEmail: 'budi@example.com',
            customerPhone: '081298765432',
        );

        $sbResult = $adapter->charge($this->sandboxAccount, $vaChannel, $request);
        $this->assertSame('TXN-SB-1', $sbResult->vendorReferenceId);

        $prodAccount = VendorAccount::where('code', 'e2pay_production')->firstOrFail()->load('vendor');
        config([
            'vendor.accounts.e2pay_production' => [
                'merchant_id' => 'PROD_MID',
                'verify_key' => 'prod_verify_key',
                'secret_key' => 'prod_secret_key',
            ],
        ]);

        $prodResult = $adapter->charge($prodAccount, $vaChannel, $request);
        $this->assertSame('TXN-PROD-1', $prodResult->vendorReferenceId);

        $overrideAccount = VendorAccount::create([
            'vendor_id' => $this->e2payVendor->id,
            'code' => 'e2pay_override_test',
            'name' => 'E2Pay Override Account',
            'environment' => VendorEnvironment::SANDBOX,
            'credentials' => [],
            'is_active' => true,
        ])->load('vendor');
        config([
            'vendor.accounts.e2pay_override_test' => [
                'merchant_id' => 'SB_OVR_MID',
                'verify_key' => 'ovr_verify_key',
                'secret_key' => 'ovr_secret_key',
                'payment_base_url' => 'https://pg-sandbox.e2pay.co.id/',
            ],
        ]);

        $overrideResult = $adapter->charge($overrideAccount, $vaChannel, $request);
        $this->assertSame('TXN-OVR-1', $overrideResult->vendorReferenceId);
    }

    public function test_charge_rejects_missing_or_short_customer_phone_with_422_customer_phone_required(): void
    {
        Http::fake();

        $adapter = app(VendorService::class)->adapterFor($this->sandboxAccount);
        $vaChannel = $this->findVendorChannel('VA_BCA');

        foreach ([null, '', '0812345', 'abc-123'] as $invalidPhone) {
            $request = new VendorChargeRequest(
                vendorOrderId: 'ATT-PHONE-1',
                amount: 100000,
                customerName: 'Budi',
                customerEmail: 'budi@example.com',
                customerPhone: $invalidPhone,
            );

            try {
                $adapter->charge($this->sandboxAccount, $vaChannel, $request);
                $this->fail('Expected BusinessException for invalid customerPhone.');
            } catch (BusinessException $e) {
                $this->assertSame(422, $e->status);
                $this->assertSame('CUSTOMER_PHONE_REQUIRED', $e->errorCode);
            }
        }

        Http::assertNothingSent();
    }

    public function test_charge_hosted_credit_card_returns_form_post_with_null_ref_credit_channel_expiry_cancelurl_and_extended_vcode(): void
    {
        Http::fake();

        $adapter = app(VendorService::class)->adapterFor($this->sandboxAccount);
        $ccChannel = $this->findVendorChannel('CREDIT_CARD');
        $expiresAt = Carbon::parse('2026-02-01 10:30:00', 'UTC');

        $request = new VendorChargeRequest(
            vendorOrderId: 'ATT-CC-001',
            amount: 250000,
            currency: 'IDR',
            description: 'Order CC',
            customerName: 'Budi',
            customerEmail: 'budi@example.com',
            customerPhone: '081298765432',
            callbackUrl: 'https://sigpay.example/api/v1/callbacks/vendors/e2pay_fiuu',
            returnUrl: 'https://sigpay.example/api/v1/callbacks/vendors/e2pay_fiuu/return',
            expiresAt: $expiresAt,
            cancelUrl: 'https://merchant.example/cancel',
        );

        $standardResult = $adapter->charge($this->sandboxAccount, $ccChannel, $request);

        $this->assertNull($standardResult->vendorReferenceId);
        $this->assertSame('FORM_POST', $standardResult->instructionType);
        $this->assertSame('https://sandbox-payment.fiuu.com/RMS/pay/SB_TEST_MID/', $standardResult->instructionPayload['actionUrl']);
        $this->assertSame('POST', $standardResult->instructionPayload['method']);

        $fields = $standardResult->instructionPayload['fields'];
        $this->assertSame('credit', $fields['channel']);
        $this->assertSame('2026-02-01T10:30:00Z', $fields['PaymentExpirationTime']);
        $this->assertSame('https://merchant.example/cancel', $fields['cancelurl']);
        $this->assertSame(md5('250000.00SB_TEST_MIDATT-CC-001test_verify_key_123'), $fields['vcode']);

        $extendedAccount = VendorAccount::create([
            'vendor_id' => $this->e2payVendor->id,
            'code' => 'e2pay_extended_test',
            'name' => 'E2Pay Extended Vcode Account',
            'environment' => VendorEnvironment::SANDBOX,
            'credentials' => [],
            'is_active' => true,
        ])->load('vendor');
        config([
            'vendor.accounts.e2pay_extended_test' => [
                'merchant_id' => 'SB_EXT_MID',
                'verify_key' => 'ext_verify_key',
                'secret_key' => 'ext_secret_key',
                'extended_vcode' => true,
            ],
        ]);

        $extendedResult = $adapter->charge($extendedAccount, $ccChannel, $request);
        $this->assertSame(
            md5('250000.00SB_EXT_MIDATT-CC-001ext_verify_keyIDR'),
            $extendedResult->instructionPayload['fields']['vcode']
        );

        Http::assertNothingSent();
    }

    public function test_charge_direct_server_returns_form_post_for_non_card_post_channels_and_redirect_url_otherwise(): void
    {
        Http::fake([
            'https://sandbox-payment.fiuu.com/RMS/API/Direct/1.4.0/index.php' => Http::sequence()
                ->push([
                    'TxnID' => 'TXN-EWALLET-POST',
                    'TxnData' => [
                        'RequestURL' => 'https://ewallet.example/pay',
                        'RequestMethod' => 'POST',
                        'RequestType' => 'REDIRECT',
                        'RequestData' => [
                            'token' => 'abc-123',
                            'sig' => 'xyz-789',
                        ],
                    ],
                ], 200)
                ->push([
                    'TxnID' => 'TXN-EWALLET-GET',
                    'TxnData' => [
                        'RequestURL' => 'https://ewallet.example/redirect',
                        'RequestMethod' => 'GET',
                        'RequestType' => 'REDIRECT',
                        'RequestData' => [],
                    ],
                ], 200),
        ]);

        $adapter = app(VendorService::class)->adapterFor($this->sandboxAccount);
        $ewalletChannel = $this->findVendorChannel('EWALLET_OVO');
        $request = new VendorChargeRequest(
            vendorOrderId: 'ATT-EW-001',
            amount: 50000,
            customerName: 'Budi',
            customerEmail: 'budi@example.com',
            customerPhone: '081298765432',
        );

        $postResult = $adapter->charge($this->sandboxAccount, $ewalletChannel, $request);
        $this->assertSame('FORM_POST', $postResult->instructionType);
        $this->assertSame([
            'actionUrl' => 'https://ewallet.example/pay',
            'method' => 'POST',
            'fields' => ['token' => 'abc-123', 'sig' => 'xyz-789'],
        ], $postResult->instructionPayload);

        $getResult = $adapter->charge($this->sandboxAccount, $ewalletChannel, $request);
        $this->assertSame('REDIRECT_URL', $getResult->instructionType);
        $this->assertSame(['redirectUrl' => 'https://ewallet.example/redirect'], $getResult->instructionPayload);
    }

    public function test_charge_rejects_http_200_vendor_error_payloads_with_502_and_raw_context(): void
    {
        $errorPayloads = [
            ['error_code' => 'P04', 'error_desc' => 'Invalid phone'],
            ['ErrorCode' => 'P03', 'ErrorDesc' => 'Invalid signature'],
            ['status' => false, 'message' => 'Channel disabled'],
            ['MerchantID' => 'SB_TEST_MID', 'ReferenceNo' => 'ATT-ERR-1'],
        ];

        $sequence = Http::sequence();
        foreach ($errorPayloads as $payload) {
            $sequence->push($payload, 200);
        }

        Http::fake([
            'https://sandbox-payment.fiuu.com/RMS/API/Direct/1.4.0/index.php' => $sequence,
        ]);

        $adapter = app(VendorService::class)->adapterFor($this->sandboxAccount);
        $vaChannel = $this->findVendorChannel('VA_BCA');
        $request = new VendorChargeRequest(
            vendorOrderId: 'ATT-ERR-1',
            amount: 100000,
            customerName: 'Budi',
            customerEmail: 'budi@example.com',
            customerPhone: '081298765432',
        );

        foreach ($errorPayloads as $expectedPayload) {
            try {
                $adapter->charge($this->sandboxAccount, $vaChannel, $request);
                $this->fail('Expected BusinessException for HTTP 200 vendor error payload.');
            } catch (BusinessException $e) {
                $this->assertSame(502, $e->status);
                $this->assertSame('VENDOR_REQUEST_FAILED', $e->errorCode);
                $this->assertSame($expectedPayload, $e->context['rawResponse']);
            }
        }
    }

    private function findVendorChannel(string $paymentChannelCode): VendorChannel
    {
        $paymentChannel = PaymentChannel::where('code', $paymentChannelCode)->firstOrFail();

        return VendorChannel::with('paymentChannel.paymentMethod')
            ->where('vendor_id', $this->e2payVendor->id)
            ->where('payment_channel_id', $paymentChannel->id)
            ->firstOrFail();
    }

    private function makeApiAccount(): VendorAccount
    {
        $code = 'e2pay_fiuu_api_'.uniqid();
        config([
            "vendor.accounts.{$code}" => [
                'merchant_id' => 'SB_TEST_MID',
                'verify_key' => 'test_verify_key_123',
                'secret_key' => 'test_secret_key_456',
            ],
        ]);

        return VendorAccount::create([
            'vendor_id' => $this->e2payVendor->id,
            'code' => $code,
            'name' => 'E2Pay Fiuu API Test Account',
            'environment' => 'sandbox',
            'credentials' => [],
            'is_active' => true,
        ]);
    }
}
