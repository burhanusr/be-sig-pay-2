<?php

namespace Modules\Webhook\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Auth\Enums\UserRole;
use Modules\Auth\Models\User;
use Modules\Gateway\Database\Seeders\GatewayDatabaseSeeder;
use Modules\Gateway\Enums\Environment;
use Modules\Gateway\Models\PaymentGateway;
use Modules\Payment\Models\Payment;
use Modules\Tenant\Models\Tenant;
use Modules\Webhook\Enums\WebhookDeliveryStatus;
use Modules\Webhook\Enums\WebhookEvent;
use Tests\TestCase;

class WebhookPaymentEndToEndTest extends TestCase
{
    use RefreshDatabase;

    private string $sandboxApiKey = 'sig_e2etest12345678901234567890123456';

    private string $sandboxSecretKey = 'sk_e2esecret1234567890123456789012345';

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'sigpay.frontend_checkout_url' => 'https://pay.sig.co.id/checkout',
            'gateway.gateways.e2pay_default.sandbox' => [
                'merchant_id' => 'SB_test_merchant',
                'verify_key' => 'test_verify_key',
                'secret_key' => 'test_secret_key',
                'extended_vcode' => false,
                'payment_base_url' => 'https://sandbox-payment.fiuu.com',
                'api_base_url' => 'https://sandbox-api.fiuu.com',
            ],
        ]);

        $this->seed(GatewayDatabaseSeeder::class);

        $e2payGateway = PaymentGateway::query()
            ->where('code', 'e2pay_default')
            ->firstOrFail();

        $this->tenant = Tenant::create([
            'name' => 'SIG Connect Sandbox',
            'app_id' => 'sig-connect-e2e',
            'environment' => Environment::SANDBOX,
            'payment_gateway_id' => $e2payGateway->id,
            'api_key' => $this->sandboxApiKey,
            'secret_key' => $this->sandboxSecretKey,
            'webhook_url' => 'https://example.com/webhooks/sigpay',
            'redirect_url' => 'https://e2e-tenant.test/return',
            'is_active' => true,
        ]);
    }

    private function signS2SRequest(string $method, string $path, string $rawBody, string $timestamp): string
    {
        $bodyHash = hash('sha256', $rawBody);
        $canonical = strtoupper($method)."\n".$path."\n".$timestamp."\n".$bodyHash;

        return hash_hmac('sha256', $canonical, $this->sandboxSecretKey);
    }

    public function test_e2pay_sandbox_payment_completion_triggers_signed_webhook_and_appears_in_admin_payment_detail(): void
    {
        Http::fake([
            'https://sandbox-payment.fiuu.com/RMS/API/Direct/1.4.0/index.php' => Http::response([
                'MerchantID' => 'SB_test_merchant',
                'ReferenceNo' => 'ATT-E2E',
                'TxnType' => 'SALS',
                'TxnID' => '900001',
                'TxnChannel' => 'E2PAY_BCA_VA',
                'TxnCurrency' => 'IDR',
                'TxnAmount' => '150000.00',
                'TxnData' => [
                    'RequestType' => 'RESPONSE',
                    'RequestMethod' => 'GET',
                    'RequestURL' => '',
                    'RequestData' => [
                        'VirtualAccountAssigned' => '3901081299887766',
                        'ExpireDate' => now()->addHours(2)->format('YmdHis'),
                    ],
                ],
            ], 200),
            'https://example.com/webhooks/sigpay' => Http::response(['received' => true], 200),
        ]);

        // 1. SIG Connect creates a Sandbox payment via S2S API
        $payload = [
            'externalOrderId' => 'ORD-E2E-001',
            'amount' => 150000,
            'currency' => 'IDR',
            'description' => 'E2E Webhook Test Payment',
            'redirectUrl' => 'https://e2e-tenant.test/return',
            'customer' => [
                'name' => 'Jane Doe',
                'email' => 'jane@example.com',
                'phone' => '081299887766',
            ],
        ];
        $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);
        $timestamp = (string) now()->timestamp;
        $path = '/api/v1/payments';
        $signature = $this->signS2SRequest('POST', $path, $rawBody, $timestamp);

        $createResponse = $this->postJson($path, $payload, [
            'X-Api-Key' => $this->sandboxApiKey,
            'X-Timestamp' => $timestamp,
            'X-Signature' => $signature,
            'X-Idempotency-Key' => Str::uuid()->toString(),
        ]);

        $createResponse->assertStatus(201);
        $referenceId = $createResponse->json('data.referenceId');
        $payment = Payment::query()->where('reference_id', $referenceId)->firstOrFail();
        $paymentId = $payment->id;
        $checkoutToken = $payment->checkout_token;

        // 2. Customer selects E2PAY_BCA_VA on Hosted Checkout (E2Pay Sandbox Direct Server)
        $selectResponse = $this->postJson("/api/v1/checkout/{$checkoutToken}/attempts", [
            'channelCode' => 'E2PAY_BCA_VA',
        ]);
        $selectResponse->assertOk()
            ->assertJsonPath('data.activeAttempt.channelCode', 'E2PAY_BCA_VA');

        $gatewayOrderId = (string) $selectResponse->json('data.activeAttempt.gatewayOrderId');

        // 3. E2Pay sends inbound webhook (status 00 = PAID) -> triggers PaymentStatusChanged -> WebhookDelivery
        $e2payWebhook = [
            'tranID' => '900001',
            'orderid' => $gatewayOrderId,
            'status' => '00',
            'domain' => 'SB_test_merchant',
            'amount' => '150000.00',
            'currency' => 'IDR',
            'paydate' => '2026-04-01 12:00:00',
            'appcode' => 'AP1234',
            'nbcb' => '1',
        ];
        $key0 = md5(
            $e2payWebhook['tranID']
            .$e2payWebhook['orderid']
            .$e2payWebhook['status']
            .$e2payWebhook['domain']
            .$e2payWebhook['amount']
            .$e2payWebhook['currency']
        );
        $e2payWebhook['skey'] = md5(
            $e2payWebhook['paydate']
            .$e2payWebhook['domain']
            .$key0
            .$e2payWebhook['appcode']
            .'test_secret_key'
        );

        $inboundResponse = $this->post('/api/v1/gateways/e2pay_default/webhook', $e2payWebhook);
        $inboundResponse->assertOk();
        $this->assertSame('CBTOKEN:MPSTATOK', $inboundResponse->getContent());

        // 4. Verify Http::fake() received 200 OK with valid HMAC signature and canonical gatewayCode/channelCode
        Http::assertSent(function (Request $request) use ($referenceId): bool {
            if ($request->url() !== 'https://example.com/webhooks/sigpay') {
                return false;
            }

            $timestamp = $request->header('X-Webhook-Timestamp')[0] ?? '';
            $expectedSignature = hash_hmac('sha256', "{$timestamp}.".$request->body(), $this->sandboxSecretKey);
            $decoded = json_decode($request->body(), true);

            return ($request->header('X-Webhook-Signature')[0] ?? null) === $expectedSignature
                && ($request->header('X-Webhook-Event')[0] ?? null) === WebhookEvent::PAYMENT_PAID->value
                && is_array($decoded)
                && ($decoded['referenceId'] ?? null) === $referenceId
                && ($decoded['gatewayCode'] ?? null) === 'e2pay_default'
                && ($decoded['channelCode'] ?? null) === 'E2PAY_BCA_VA'
                && ($decoded['status'] ?? null) === 'PAID';
        });

        // 5. Admin fetches GET /api/v1/admin/payments/{id} and sees both attempts and SUCCESS webhookDeliveries summary
        $admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin-e2e@sigpay.test',
            'password' => bcrypt('password'),
            'role' => UserRole::SUPER_ADMIN,
            'is_active' => true,
        ]);

        $detailResponse = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/payments/{$paymentId}");

        $detailResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data.attempts')
            ->assertJsonCount(1, 'data.webhookDeliveries')
            ->assertJsonPath('data.webhookDeliveries.0.event', WebhookEvent::PAYMENT_PAID->value)
            ->assertJsonPath('data.webhookDeliveries.0.targetUrl', 'https://example.com/webhooks/sigpay')
            ->assertJsonPath('data.webhookDeliveries.0.status', WebhookDeliveryStatus::SUCCESS->value)
            ->assertJsonPath('data.webhookDeliveries.0.httpStatus', 200)
            ->assertJsonPath('data.webhookDeliveries.0.attemptCount', 1)
            ->assertJsonStructure([
                'data' => [
                    'attempts',
                    'webhookDeliveries' => [
                        '*' => [
                            'id',
                            'event',
                            'targetUrl',
                            'status',
                            'httpStatus',
                            'attemptCount',
                            'nextRetryAt',
                            'updatedAt',
                        ],
                    ],
                ],
            ]);
    }
}
