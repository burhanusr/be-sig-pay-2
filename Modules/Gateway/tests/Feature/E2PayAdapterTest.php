<?php

namespace Modules\Gateway\Tests\Feature;

use App\Exceptions\BusinessException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Modules\Gateway\Adapters\E2PayAdapter;
use Modules\Gateway\Data\GatewayCancelRequest;
use Modules\Gateway\Data\GatewayChargeRequest;
use Modules\Gateway\Data\GatewayStatusRequest;
use Modules\Gateway\Data\GatewayWebhookInput;
use Modules\Gateway\Database\Seeders\GatewayDatabaseSeeder;
use Modules\Gateway\Enums\Environment;
use Modules\Gateway\Enums\PaymentChannelCategory;
use Modules\Gateway\Models\PaymentChannel;
use Modules\Gateway\Models\PaymentGateway;
use Modules\Gateway\Services\GatewayService;
use Tests\TestCase;

class E2PayAdapterTest extends TestCase
{
    use RefreshDatabase;

    private GatewayService $gatewayService;

    private PaymentGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(GatewayDatabaseSeeder::class);
        $this->gatewayService = app(GatewayService::class);
        $this->gateway = PaymentGateway::where('code', 'e2pay')->firstOrFail();

        config()->set('app.url', 'https://sigpay.example.com');
        config()->set('gateway.gateways.e2pay.sandbox', [
            'merchant_id' => 'SB_SIGPAY',
            'verify_key' => 'sb_verify_key',
            'secret_key' => 'sb_secret_key',
            'extended_vcode' => false,
            'payment_base_url' => null,
            'api_base_url' => null,
        ]);
        config()->set('gateway.gateways.e2pay.production', [
            'merchant_id' => 'PROD_SIGPAY',
            'verify_key' => 'prod_verify_key',
            'secret_key' => 'prod_secret_key',
            'extended_vcode' => true,
            'payment_base_url' => null,
            'api_base_url' => null,
        ]);
    }

    public function test_gateway_service_resolves_e2pay_adapter_by_driver(): void
    {
        $adapter = $this->gatewayService->adapterFor($this->gateway);

        $this->assertInstanceOf(E2PayAdapter::class, $adapter);
    }

    public function test_missing_credentials_fail_closed_with_503(): void
    {
        config()->set('gateway.gateways.e2pay.sandbox.verify_key', null);

        $adapter = $this->gatewayService->adapterFor($this->gateway);
        $channel = PaymentChannel::where('payment_gateway_id', $this->gateway->id)
            ->where('code', 'E2PAY_BCA_VA')
            ->firstOrFail();

        try {
            $adapter->charge(
                $this->gateway,
                $channel,
                new GatewayChargeRequest(
                    gatewayOrderId: 'ATT-01J00000000000000000000001',
                    amount: 150000,
                    customerName: 'Budi Santoso',
                    customerEmail: 'budi@example.com',
                    customerPhone: '081388887777',
                ),
                Environment::SANDBOX,
            );
            $this->fail('Expected GATEWAY_CREDENTIALS_NOT_CONFIGURED exception.');
        } catch (BusinessException $e) {
            $this->assertSame(503, $e->status);
            $this->assertSame('GATEWAY_CREDENTIALS_NOT_CONFIGURED', $e->errorCode);
        }
    }

    public function test_direct_server_charge_va_in_sandbox_and_production(): void
    {
        Http::fake([
            'https://sandbox-payment.fiuu.com/RMS/API/Direct/1.4.0/index.php' => Http::response([
                'MerchantID' => 'SB_SIGPAY',
                'ReferenceNo' => 'ATT-01J00000000000000000000001',
                'TxnID' => '99001122',
                'TxnData' => [
                    'RequestType' => 'RESPONSE',
                    'RequestMethod' => 'GET',
                    'RequestURL' => '',
                    'RequestData' => [
                        'VirtualAccountAssigned' => '70001234567890',
                        'ExpireDate' => '20261209153000',
                    ],
                ],
            ], 200),
            'https://pay.fiuu.com/RMS/API/Direct/1.4.0/index.php' => Http::response([
                'MerchantID' => 'PROD_SIGPAY',
                'ReferenceNo' => 'ATT-01J00000000000000000000002',
                'TxnID' => '88001122',
                'TxnData' => [
                    'RequestType' => 'RESPONSE',
                    'RequestMethod' => 'GET',
                    'RequestURL' => '',
                    'RequestData' => [
                        'QRCode' => '00020101021226670016COM.NOBUBANK.WWW',
                    ],
                ],
            ], 200),
        ]);

        $adapter = $this->gatewayService->adapterFor($this->gateway);
        $vaChannel = PaymentChannel::where('payment_gateway_id', $this->gateway->id)
            ->where('code', 'E2PAY_BCA_VA')
            ->firstOrFail();

        $sandboxResponse = $adapter->charge(
            $this->gateway,
            $vaChannel,
            new GatewayChargeRequest(
                gatewayOrderId: 'ATT-01J00000000000000000000001',
                amount: 150000,
                customerName: 'Budi Santoso',
                customerEmail: 'budi@example.com',
                customerPhone: '+62 813-8888-7777',
                description: 'Invoice 1001',
            ),
            Environment::SANDBOX,
        );

        $this->assertSame('99001122', $sandboxResponse->gatewayReferenceId);
        $this->assertSame('VA_NUMBER', $sandboxResponse->instructionType);
        $this->assertSame('BCA', $sandboxResponse->instructionPayload['bankCode']);
        $this->assertSame('70001234567890', $sandboxResponse->instructionPayload['vaNumber']);
        $this->assertSame('2026-12-09 15:30:00', $sandboxResponse->expiresAt->utc()->format('Y-m-d H:i:s'));

        $qrisChannel = PaymentChannel::where('payment_gateway_id', $this->gateway->id)
            ->where('code', 'E2PAY_CIMB_QRIS')
            ->firstOrFail();

        $prodResponse = $adapter->charge(
            $this->gateway,
            $qrisChannel,
            new GatewayChargeRequest(
                gatewayOrderId: 'ATT-01J00000000000000000000002',
                amount: 25000,
                customerName: 'Siti Aminah',
                customerEmail: 'siti@example.com',
                customerPhone: '081299990000',
            ),
            Environment::PRODUCTION,
        );

        $this->assertSame('88001122', $prodResponse->gatewayReferenceId);
        $this->assertSame('QR_STRING', $prodResponse->instructionType);
        $this->assertSame('00020101021226670016COM.NOBUBANK.WWW', $prodResponse->instructionPayload['qrString']);

        Http::assertSent(function (Request $request): bool {
            if ($request->url() !== 'https://sandbox-payment.fiuu.com/RMS/API/Direct/1.4.0/index.php') {
                return false;
            }

            $expectedSig = md5('150000.00SB_SIGPAYATT-01J00000000000000000000001sb_verify_key');

            return $request['MerchantID'] === 'SB_SIGPAY'
                && $request['ReferenceNo'] === 'ATT-01J00000000000000000000001'
                && $request['TxnChannel'] === 'E2PAY_BCA_VA'
                && $request['TxnAmount'] === '150000.00'
                && $request['Signature'] === $expectedSig
                && $request['ReturnURL'] === 'https://sigpay.example.com/api/v1/gateways/e2pay/redirect'
                && $request['NotificationURL'] === 'https://sigpay.example.com/api/v1/gateways/e2pay/webhook'
                && $request['CallbackURL'] === 'https://sigpay.example.com/api/v1/gateways/e2pay/webhook'
                && $request->header('User-Agent') === ['curl'];
        });
    }

    public function test_direct_server_maps_payment_code_form_post_redirect_and_rejects_app_error(): void
    {
        Http::fakeSequence()
            ->push([
                'TxnID' => '1001',
                'TxnData' => [
                    'RequestType' => 'RESPONSE',
                    'RequestData' => ['PaymentCode' => 'ALFA998877'],
                ],
            ], 200)
            ->push([
                'TxnID' => '1002',
                'TxnData' => [
                    'RequestType' => 'REDIRECT',
                    'RequestMethod' => 'POST',
                    'RequestURL' => 'https://ewallet.example.com/pay',
                    'RequestData' => ['token' => 'abc123'],
                ],
            ], 200)
            ->push([
                'TxnID' => '1003',
                'TxnData' => [
                    'RequestType' => 'REDIRECT',
                    'RequestMethod' => 'GET',
                    'RequestURL' => 'https://gopay.example.com/deeplink',
                    'RequestData' => [],
                ],
            ], 200)
            ->push([
                'error_code' => 'P04',
                'error_desc' => 'Invalid phone number',
            ], 200);

        $adapter = $this->gatewayService->adapterFor($this->gateway);
        $otcChannel = PaymentChannel::where('payment_gateway_id', $this->gateway->id)
            ->where('code', 'E2PAY_ALFAMART')
            ->firstOrFail();
        $ewalletChannel = PaymentChannel::where('payment_gateway_id', $this->gateway->id)
            ->where('code', 'E2PAY_GOPAY')
            ->firstOrFail();

        $req = new GatewayChargeRequest(
            gatewayOrderId: 'ATT-01J00000000000000000000003',
            amount: 50000,
            customerPhone: '081377776666',
        );

        $otcRes = $adapter->charge($this->gateway, $otcChannel, $req, Environment::SANDBOX);
        $this->assertSame('PAYMENT_CODE', $otcRes->instructionType);
        $this->assertSame('ALFA998877', $otcRes->instructionPayload['paymentCode']);
        $this->assertSame('ALFAMART', $otcRes->instructionPayload['retailer']);

        $formPostRes = $adapter->charge($this->gateway, $ewalletChannel, $req, Environment::SANDBOX);
        $this->assertSame('FORM_POST', $formPostRes->instructionType);
        $this->assertSame('https://ewallet.example.com/pay', $formPostRes->instructionPayload['actionUrl']);
        $this->assertSame(['token' => 'abc123'], $formPostRes->instructionPayload['fields']);

        $redirectRes = $adapter->charge($this->gateway, $ewalletChannel, $req, Environment::SANDBOX);
        $this->assertSame('REDIRECT_URL', $redirectRes->instructionType);
        $this->assertSame('https://gopay.example.com/deeplink', $redirectRes->instructionPayload['redirectUrl']);

        try {
            $adapter->charge($this->gateway, $ewalletChannel, $req, Environment::SANDBOX);
            $this->fail('Expected GATEWAY_REQUEST_FAILED on HTTP 200 error_code.');
        } catch (BusinessException $e) {
            $this->assertSame(502, $e->status);
            $this->assertSame('GATEWAY_REQUEST_FAILED', $e->errorCode);
        }
    }

    public function test_hosted_credit_card_builds_form_post_without_s2s_call_with_standard_and_extended_vcode(): void
    {
        Http::fake();

        $adapter = $this->gatewayService->adapterFor($this->gateway);
        $cardChannel = PaymentChannel::where('payment_gateway_id', $this->gateway->id)
            ->where('code', 'credit')
            ->firstOrFail();

        $expiresAt = Carbon::parse('2026-12-10T10:00:00Z');
        $request = new GatewayChargeRequest(
            gatewayOrderId: 'ATT-01J00000000000000000000009',
            amount: 250000,
            currency: 'IDR',
            customerName: 'Budi Santoso',
            customerEmail: 'budi@example.com',
            customerPhone: '081388887777',
            description: 'Card Order',
            expiresAt: $expiresAt,
        );

        // Sandbox: extended_vcode = false
        $sandboxRes = $adapter->charge($this->gateway, $cardChannel, $request, Environment::SANDBOX);
        $this->assertNull($sandboxRes->gatewayReferenceId);
        $this->assertSame('FORM_POST', $sandboxRes->instructionType);
        $this->assertSame('https://sandbox-payment.fiuu.com/RMS/pay/SB_SIGPAY/', $sandboxRes->instructionPayload['actionUrl']);
        $this->assertSame(
            md5('250000.00SB_SIGPAYATT-01J00000000000000000000009sb_verify_key'),
            $sandboxRes->instructionPayload['fields']['vcode'],
        );
        $this->assertSame('https://sigpay.example.com/api/v1/gateways/e2pay/redirect', $sandboxRes->instructionPayload['fields']['returnurl']);
        $this->assertSame('https://sigpay.example.com/api/v1/gateways/e2pay/webhook', $sandboxRes->instructionPayload['fields']['callbackurl']);
        $this->assertSame(
            'https://sigpay.example.com/api/v1/gateways/e2pay/redirect?cancelled=1&orderid=ATT-01J00000000000000000000009',
            $sandboxRes->instructionPayload['fields']['cancelurl'],
        );
        $this->assertSame('2026-12-10T10:00:00Z', $sandboxRes->instructionPayload['fields']['PaymentExpirationTime']);

        // Production: extended_vcode = true (appends currency)
        $prodRes = $adapter->charge($this->gateway, $cardChannel, $request, Environment::PRODUCTION);
        $this->assertSame('https://pay.fiuu.com/RMS/pay/PROD_SIGPAY/', $prodRes->instructionPayload['actionUrl']);
        $this->assertSame(
            md5('250000.00PROD_SIGPAYATT-01J00000000000000000000009prod_verify_keyIDR'),
            $prodRes->instructionPayload['fields']['vcode'],
        );

        Http::assertNothingSent();
    }

    public function test_verify_and_parse_webhook_and_acknowledge_for_nbcb1_nbcb2_and_return(): void
    {
        Http::fake([
            'https://sandbox-payment.fiuu.com/RMS/API/chkstat/returnipn.php' => Http::response('OK', 200),
        ]);

        $adapter = $this->gatewayService->adapterFor($this->gateway);

        $buildPayload = function (string $status, string $errorCode = '', ?string $nbcb = '1', string $domain = 'SB_SIGPAY'): array {
            $tranId = '55667788';
            $orderId = 'ATT-01J00000000000000000000010';
            $amount = '150000.00';
            $currency = 'IDR';
            $payDate = '2026-12-08 18:00:00';
            $appCode = 'APP01';
            $key0 = md5($tranId.$orderId.$status.$domain.$amount.$currency);
            $skey = md5($payDate.$domain.$key0.$appCode.'sb_secret_key');

            $payload = [
                'tranID' => $tranId,
                'orderid' => $orderId,
                'status' => $status,
                'domain' => $domain,
                'amount' => $amount,
                'currency' => $currency,
                'paydate' => $payDate,
                'appcode' => $appCode,
                'skey' => $skey,
                'error_code' => $errorCode,
            ];

            if ($nbcb !== null) {
                $payload['nbcb'] = $nbcb;
            }

            return $payload;
        };

        // nbcb=1 PAID -> CBTOKEN:MPSTATOK, no outbound returnipn.php call
        $paidInput = new GatewayWebhookInput(payload: $buildPayload('00', '', '1'));
        $parsedPaid = $adapter->verifyAndParseWebhook($this->gateway, $paidInput, Environment::SANDBOX);
        $this->assertTrue($parsedPaid->signatureValid);
        $this->assertSame('PAID', $parsedPaid->status);
        $this->assertSame('CBTOKEN:MPSTATOK', $parsedPaid->ackBody);
        $this->assertSame(150000, $parsedPaid->amount);
        $adapter->acknowledgeWebhook($this->gateway, $paidInput, Environment::SANDBOX);
        Http::assertNothingSent();

        // nbcb=2 EXPIRED (status 11, error_code 33) -> OK + treq=1 POST
        $expiredInput = new GatewayWebhookInput(payload: $buildPayload('11', '33', '2'));
        $parsedExpired = $adapter->verifyAndParseWebhook($this->gateway, $expiredInput, Environment::SANDBOX);
        $this->assertTrue($parsedExpired->signatureValid);
        $this->assertSame('EXPIRED', $parsedExpired->status);
        $this->assertSame('OK', $parsedExpired->ackBody);
        $adapter->acknowledgeWebhook($this->gateway, $expiredInput, Environment::SANDBOX);

        // Browser return (no nbcb, has skey) CANCELLED (11 / 36) -> treq=1 POST
        $cancelledInput = new GatewayWebhookInput(payload: $buildPayload('11', '36', null));
        $parsedCancelled = $adapter->verifyAndParseWebhook($this->gateway, $cancelledInput, Environment::SANDBOX);
        $this->assertSame('CANCELLED', $parsedCancelled->status);
        $adapter->acknowledgeWebhook($this->gateway, $cancelledInput, Environment::SANDBOX);

        // Failed (11 / other) & domain mismatch
        $failedInput = new GatewayWebhookInput(payload: $buildPayload('11', '99', '1'));
        $this->assertSame('FAILED', $adapter->verifyAndParseWebhook($this->gateway, $failedInput, Environment::SANDBOX)->status);

        $wrongDomainInput = new GatewayWebhookInput(payload: $buildPayload('00', '', '1', 'OTHER_MERCHANT'));
        $this->assertFalse($adapter->verifyAndParseWebhook($this->gateway, $wrongDomainInput, Environment::SANDBOX)->signatureValid);

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://sandbox-payment.fiuu.com/RMS/API/chkstat/returnipn.php' && (int) $r['treq'] === 1);
    }

    public function test_check_status_supports_tid_oid_plain_text_not_found_and_vrfkey_verification(): void
    {
        $tidVrfKey = md5('150000.00sb_secret_keySB_SIGPAY9900112200');
        $oidVrfKey = md5('150000.00prod_secret_keyPROD_SIGPAYATT-01J0000000000000000000002011');

        Http::fake([
            'https://sandbox-api.fiuu.com/RMS/q_by_tid.php' => Http::response([
                'StatCode' => '00',
                'StatName' => 'captured',
                'TranID' => '99001122',
                'Amount' => '150000.00',
                'Domain' => 'SB_SIGPAY',
                'VrfKey' => $tidVrfKey,
            ], 200),
            'https://api.fiuu.com/RMS/query/q_by_oid.php' => Http::sequence()
                ->push("StatCode: 11\nStatName: expired\nOrderID: ATT-01J00000000000000000000020\nAmount: 150000.00\nDomain: PROD_SIGPAY\nVrfKey: {$oidVrfKey}", 200)
                ->push(['ErrorCode' => 'Q203', 'ErrorDesc' => 'Record not found'], 200)
                ->push([
                    'StatCode' => '00',
                    'OrderID' => 'ATT-01J00000000000000000000020',
                    'Amount' => '150000.00',
                    'Domain' => 'PROD_SIGPAY',
                    'VrfKey' => 'invalid_vrf_key',
                ], 200),
        ]);

        $adapter = $this->gatewayService->adapterFor($this->gateway);

        // q_by_tid JSON -> PAID
        $tidRes = $adapter->checkStatus(
            $this->gateway,
            new GatewayStatusRequest(
                gatewayOrderId: 'ATT-01J00000000000000000000019',
                gatewayReferenceId: '99001122',
                amount: 150000,
            ),
            Environment::SANDBOX,
        );
        $this->assertSame('PAID', $tidRes->status);
        $this->assertSame('99001122', $tidRes->gatewayReferenceId);

        // q_by_oid plain-text fallback -> EXPIRED
        $oidRes = $adapter->checkStatus(
            $this->gateway,
            new GatewayStatusRequest(
                gatewayOrderId: 'ATT-01J00000000000000000000020',
                gatewayReferenceId: null,
                amount: 150000,
            ),
            Environment::PRODUCTION,
        );
        $this->assertSame('EXPIRED', $oidRes->status);

        // q_by_oid Q203 -> PENDING
        $notFoundRes = $adapter->checkStatus(
            $this->gateway,
            new GatewayStatusRequest(
                gatewayOrderId: 'ATT-01J00000000000000000000020',
                gatewayReferenceId: null,
                amount: 150000,
            ),
            Environment::PRODUCTION,
        );
        $this->assertSame('PENDING', $notFoundRes->status);

        // Invalid VrfKey -> 502 GATEWAY_REQUEST_FAILED
        try {
            $adapter->checkStatus(
                $this->gateway,
                new GatewayStatusRequest(
                    gatewayOrderId: 'ATT-01J00000000000000000000020',
                    gatewayReferenceId: null,
                    amount: 150000,
                ),
                Environment::PRODUCTION,
            );
            $this->fail('Expected GATEWAY_REQUEST_FAILED on invalid VrfKey.');
        } catch (BusinessException $e) {
            $this->assertSame(502, $e->status);
            $this->assertSame('GATEWAY_REQUEST_FAILED', $e->errorCode);
        }
    }

    public function test_cancel_uses_void_pending_cash_non_cash_and_skips_credit_card(): void
    {
        Http::fake([
            'https://sandbox-api.fiuu.com/RMS/API/VoidPendingCash/index.php' => Http::response(['StatCode' => '00', 'StatName' => 'voided'], 200),
            'https://sandbox-api.fiuu.com/RMS/API/VoidPendingNonCash/index.php' => Http::sequence()
                ->push(['StatCode' => '00', 'StatName' => 'voided'], 200)
                ->push('Server Error', 500),
        ]);

        $adapter = $this->gatewayService->adapterFor($this->gateway);

        // CREDIT_CARD -> unsupported, no HTTP call
        $cardRes = $adapter->cancel(
            $this->gateway,
            new GatewayCancelRequest(
                gatewayOrderId: 'ATT-01J00000000000000000000030',
                channelCode: 'credit',
                channelCategory: PaymentChannelCategory::CARD,
                amount: 100000,
            ),
            Environment::SANDBOX,
        );
        $this->assertFalse($cardRes->cancelled);
        $this->assertFalse($cardRes->supported);
        Http::assertNothingSent();

        // OTC -> VoidPendingCash
        $otcRes = $adapter->cancel(
            $this->gateway,
            new GatewayCancelRequest(
                gatewayOrderId: 'ATT-01J00000000000000000000031',
                gatewayReferenceId: '77889900',
                channelCode: 'E2PAY_ALFAMART',
                channelCategory: PaymentChannelCategory::OTC,
                amount: 50000,
            ),
            Environment::SANDBOX,
        );
        $this->assertTrue($otcRes->cancelled);
        $this->assertTrue($otcRes->supported);

        // Non-cash VA -> VoidPendingNonCash
        $vaRes = $adapter->cancel(
            $this->gateway,
            new GatewayCancelRequest(
                gatewayOrderId: 'ATT-01J00000000000000000000032',
                gatewayReferenceId: '77889901',
                channelCode: 'E2PAY_BCA_VA',
                channelCategory: PaymentChannelCategory::VA,
                amount: 150000,
            ),
            Environment::SANDBOX,
        );
        $this->assertTrue($vaRes->cancelled);

        // Best-effort on HTTP 500 -> does not throw
        $failedRes = $adapter->cancel(
            $this->gateway,
            new GatewayCancelRequest(
                gatewayOrderId: 'ATT-01J00000000000000000000033',
                channelCode: 'E2PAY_BCA_VA',
                channelCategory: PaymentChannelCategory::VA,
                amount: 150000,
            ),
            Environment::SANDBOX,
        );
        $this->assertFalse($failedRes->cancelled);
        $this->assertTrue($failedRes->supported);

        Http::assertSent(function (Request $r): bool {
            if ($r->url() !== 'https://sandbox-api.fiuu.com/RMS/API/VoidPendingCash/index.php') {
                return false;
            }

            return $r['tranID'] === '77889900'
                && $r['amount'] === '50000.00'
                && $r['merchantID'] === 'SB_SIGPAY'
                && $r['checksum'] === md5('7788990050000.00SB_SIGPAYsb_verify_key');
        });

        Http::assertSent(function (Request $r): bool {
            if ($r->url() !== 'https://sandbox-api.fiuu.com/RMS/API/VoidPendingNonCash/index.php') {
                return false;
            }

            if ($r['ReferenceNo'] !== 'ATT-01J00000000000000000000032') {
                return false;
            }

            return $r['TxnChannel'] === 'E2PAY_BCA_VA'
                && $r['TxnAmount'] === '150000.00'
                && $r['MerchantID'] === 'SB_SIGPAY'
                && $r['Signature'] === hash_hmac('sha256', 'ATT-01J00000000000000000000032150000.00SB_SIGPAY', 'sb_verify_key');
        });
    }
}
