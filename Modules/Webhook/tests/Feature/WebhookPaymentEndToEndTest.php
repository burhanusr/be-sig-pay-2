<?php

namespace Modules\Webhook\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Auth\Enums\UserRole;
use Modules\Auth\Models\User;
use Modules\Payment\Models\Payment;
use Modules\Tenant\Models\Tenant;
use Modules\Vendor\Database\Seeders\VendorDatabaseSeeder;
use Modules\Vendor\Enums\VendorEnvironment;
use Modules\Vendor\Models\VendorAccount;
use Modules\Webhook\Enums\WebhookDeliveryStatus;
use Modules\Webhook\Enums\WebhookEvent;
use Tests\TestCase;

class WebhookPaymentEndToEndTest extends TestCase
{
    use RefreshDatabase;

    private string $sandboxApiKey = 'pk_sbx_e2etest123456789012345678901';

    private string $sandboxSecretKey = 'sk_sbx_e2esecret1234567890123456789012345';

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(VendorDatabaseSeeder::class);

        $simAccount = VendorAccount::query()
            ->where('environment', VendorEnvironment::SANDBOX->value)
            ->whereHas('vendor', fn ($q) => $q->where('code', 'simulator'))
            ->firstOrFail();

        $this->tenant = Tenant::create([
            'name' => 'E2E Sandbox Tenant',
            'app_id' => 'e2e-sandbox-app',
            'sandbox_api_key' => $this->sandboxApiKey,
            'sandbox_secret_key' => $this->sandboxSecretKey,
            'sandbox_vendor_account_id' => $simAccount->id,
            'sandbox_webhook_url' => 'https://example.com/webhooks/sigpay',
            'prod_api_key' => 'pk_live_e2etest12345678901234567890',
            'prod_secret_key' => 'sk_live_'.str_repeat('e', 48),
            'is_active' => true,
        ]);
    }

    private function signS2SRequest(string $method, string $path, string $rawBody, string $timestamp): string
    {
        $bodyHash = hash('sha256', $rawBody);
        $canonical = strtoupper($method)."\n".$path."\n".$timestamp."\n".$bodyHash;

        return hash_hmac('sha256', $canonical, $this->sandboxSecretKey);
    }

    public function test_sandbox_payment_completion_triggers_webhook_and_appears_in_admin_payment_detail(): void
    {
        Http::fake([
            'https://example.com/webhooks/sigpay' => Http::response(['received' => true], 200),
        ]);

        // 1. Tenant creates a Sandbox payment via S2S API
        $payload = [
            'externalOrderId' => 'ORD-E2E-001',
            'amount' => 150000,
            'currency' => 'IDR',
            'description' => 'E2E Webhook Test Payment',
            'redirectUrl' => 'https://e2e-tenant.test/return',
            'customer' => [
                'name' => 'Jane Doe',
                'email' => 'jane@example.com',
            ],
        ];
        $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);
        $timestamp = (string) now()->timestamp;
        $path = '/api/v1/payments';
        $signature = $this->signS2SRequest('POST', $path, $rawBody, $timestamp);

        $createResponse = $this->postJson($path, $payload, [
            'X-API-Key' => $this->sandboxApiKey,
            'X-Timestamp' => $timestamp,
            'X-Signature' => $signature,
            'X-Idempotency-Key' => Str::uuid()->toString(),
        ]);

        $createResponse->assertStatus(201);
        $referenceId = $createResponse->json('data.referenceId');
        $payment = Payment::query()->where('reference_id', $referenceId)->firstOrFail();
        $paymentId = $payment->id;
        $checkoutToken = $payment->checkout_token;

        // 2. Customer selects a channel on Hosted Checkout
        $selectResponse = $this->postJson("/api/v1/checkout/{$checkoutToken}/attempts", [
            'paymentChannel' => 'QRIS',
        ]);
        $selectResponse->assertOk();

        // 3. Customer completes payment via /simulate (PAID) -> triggers PaymentStatusChanged -> WebhookDelivery
        $simulateResponse = $this->postJson("/api/v1/checkout/{$checkoutToken}/simulate", [
            'status' => 'PAID',
        ]);
        $simulateResponse->assertOk()
            ->assertJsonPath('data.status', 'PAID');

        // 4. Verify Http::fake() received 200 OK with valid HMAC signature
        Http::assertSent(function (Request $request): bool {
            if ($request->url() !== 'https://example.com/webhooks/sigpay') {
                return false;
            }

            $timestamp = $request->header('X-Webhook-Timestamp')[0] ?? '';
            $expectedSignature = hash_hmac('sha256', "{$timestamp}.".$request->body(), $this->sandboxSecretKey);

            return ($request->header('X-Webhook-Signature')[0] ?? null) === $expectedSignature
                && ($request->header('X-Webhook-Event')[0] ?? null) === WebhookEvent::PAYMENT_PAID->value;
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
