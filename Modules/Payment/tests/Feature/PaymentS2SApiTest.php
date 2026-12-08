<?php

namespace Modules\Payment\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Modules\Payment\Events\PaymentStatusChanged;
use Modules\Tenant\Models\Tenant;
use Modules\Vendor\Database\Seeders\VendorDatabaseSeeder;
use Modules\Vendor\Enums\VendorEnvironment;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorAccount;
use Tests\TestCase;

class PaymentS2SApiTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private string $sandboxApiKey = 'pk_sbx_paymenttest123456789012345678';

    private string $sandboxSecretKey = 'sk_sbx_paymentsecret12345678901234567890123456';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(VendorDatabaseSeeder::class);

        $simAccount = VendorAccount::query()
            ->where('environment', VendorEnvironment::SANDBOX->value)
            ->whereHas('vendor', fn ($q) => $q->where('code', 'simulator'))
            ->firstOrFail();

        $this->tenant = Tenant::create([
            'name' => 'LIMS App',
            'app_id' => 'lims-app',
            'sandbox_api_key' => $this->sandboxApiKey,
            'sandbox_secret_key' => $this->sandboxSecretKey,
            'sandbox_vendor_account_id' => $simAccount->id,
            'prod_api_key' => 'pk_live_paymenttest12345678901234567',
            'prod_secret_key' => 'sk_live_'.str_repeat('p', 48),
            'is_active' => true,
        ]);
    }

    private function signRequest(string $method, string $path, string $rawBody, string $timestamp, ?string $secretKey = null): string
    {
        $bodyHash = hash('sha256', $rawBody);
        $canonical = strtoupper($method)."\n".$path."\n".$timestamp."\n".$bodyHash;

        return hash_hmac('sha256', $canonical, $secretKey ?? $this->sandboxSecretKey);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $extraHeaders
     */
    private function signedPost(string $uri, array $body = [], array $extraHeaders = []): TestResponse
    {
        $rawBody = $body === [] ? '' : json_encode($body, JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $signature = $this->signRequest('POST', $uri, $rawBody, $timestamp);

        $client = $this->withHeaders(array_merge([
            'X-Api-Key' => $this->sandboxApiKey,
            'X-Timestamp' => $timestamp,
            'X-Signature' => $signature,
            'Accept' => 'application/json',
        ], $extraHeaders));

        return $body === [] ? $client->post($uri) : $client->postJson($uri, $body);
    }

    private function signedGet(string $uri): TestResponse
    {
        $timestamp = (string) time();
        $signature = $this->signRequest('GET', $uri, '', $timestamp);

        return $this->withHeaders([
            'X-Api-Key' => $this->sandboxApiKey,
            'X-Timestamp' => $timestamp,
            'X-Signature' => $signature,
            'Accept' => 'application/json',
        ])->get($uri);
    }

    public function test_create_hosted_checkout_payment_returns_201(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        $response = $this->signedPost('/api/v1/payments', [
            'externalOrderId' => 'ORD-2026-001',
            'amount' => 150000,
            'currency' => 'IDR',
            'description' => 'Lab test invoice',
            'redirectUrl' => 'https://lims.example.com/return',
            'customer' => [
                'name' => 'Budi Santoso',
                'email' => 'budi@example.com',
                'phone' => '081234567890',
            ],
            'metadata' => ['source' => 'lims'],
        ], ['X-Idempotency-Key' => 'idem-hosted-001']);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.externalOrderId', 'ORD-2026-001')
            ->assertJsonPath('data.amount', 150000)
            ->assertJsonPath('data.currency', 'IDR')
            ->assertJsonPath('data.status', 'PENDING')
            ->assertJsonPath('data.activeAttempt', null);

        $data = $response->json('data');
        $this->assertStringStartsWith('PAY-', $data['referenceId']);
        $this->assertSame(64, strlen($data['checkoutToken']));
        $this->assertStringEndsWith('/'.$data['checkoutToken'], $data['checkoutUrl']);
        $this->assertNotEmpty($data['expiresAt']);
    }

    public function test_idempotency_replay_returns_200_and_conflict_returns_409(): void
    {
        $payload = [
            'externalOrderId' => 'ORD-2026-002',
            'amount' => 200000,
            'currency' => 'IDR',
            'customer' => [
                'name' => 'Siti Aminah',
                'email' => 'siti@example.com',
            ],
        ];

        $first = $this->signedPost('/api/v1/payments', $payload, ['X-Idempotency-Key' => 'idem-replay-001']);
        $first->assertStatus(201);

        $replay = $this->signedPost('/api/v1/payments', $payload, ['X-Idempotency-Key' => 'idem-replay-001']);
        $replay->assertStatus(200)
            ->assertJsonPath('data.referenceId', $first->json('data.referenceId'))
            ->assertJsonPath('data.checkoutToken', $first->json('data.checkoutToken'));

        $conflictPayload = $payload;
        $conflictPayload['amount'] = 250000;

        $conflict = $this->signedPost('/api/v1/payments', $conflictPayload, ['X-Idempotency-Key' => 'idem-replay-001']);
        $conflict->assertStatus(409);
    }

    public function test_create_direct_api_payment_with_simulator_populates_active_attempt_and_aligns_expiry(): void
    {
        $response = $this->signedPost('/api/v1/payments', [
            'externalOrderId' => 'ORD-2026-003',
            'amount' => 100000,
            'currency' => 'IDR',
            'paymentChannel' => 'VA_BCA',
            'customer' => [
                'name' => 'Andi Wijaya',
                'email' => 'andi@example.com',
            ],
        ], ['X-Idempotency-Key' => 'idem-direct-sim-001']);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.paymentChannel', 'VA_BCA')
            ->assertJsonPath('data.activeAttempt.paymentChannel', 'VA_BCA')
            ->assertJsonPath('data.activeAttempt.status', 'PENDING');

        $attempt = $response->json('data.activeAttempt');
        $this->assertStringStartsWith('ATT-', $attempt['vendorOrderId']);
        $this->assertLessThanOrEqual(32, strlen($attempt['vendorOrderId']));
        $this->assertNotNull($attempt['instruction']);
        $this->assertSame($attempt['expiresAt'], $response->json('data.expiresAt'));
    }

    public function test_create_direct_api_payment_with_e2pay_fiuu_and_fail_fast_rollback(): void
    {
        $fiuuVendor = Vendor::query()->where('code', 'e2pay_fiuu')->firstOrFail();
        $fiuuAccount = VendorAccount::updateOrCreate(
            ['code' => 'e2pay_sandbox'],
            [
                'vendor_id' => $fiuuVendor->id,
                'environment' => VendorEnvironment::SANDBOX,
                'name' => 'Fiuu Sandbox Test',
                'credentials' => [],
                'is_active' => true,
            ],
        );

        config([
            'vendor.accounts.e2pay_sandbox' => [
                'merchant_id' => 'SB_test_merchant',
                'verify_key' => 'test_verify_key',
                'secret_key' => 'test_secret_key',
            ],
        ]);

        $this->tenant->update(['sandbox_vendor_account_id' => $fiuuAccount->id]);

        // Missing phone for OVO should fail fast without persisting Payment
        $failResponse = $this->signedPost('/api/v1/payments', [
            'externalOrderId' => 'ORD-2026-004',
            'amount' => 75000,
            'currency' => 'IDR',
            'paymentChannel' => 'EWALLET_OVO',
            'customer' => [
                'name' => 'Dewi Lestari',
                'email' => 'dewi@example.com',
            ],
        ], ['X-Idempotency-Key' => 'idem-fiuu-fail-001']);

        $failResponse->assertStatus(422);

        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('payment_attempts', 0);

        // Retry with the same X-Idempotency-Key and valid phone succeeds
        Http::fake([
            '*' => Http::response([
                'status' => true,
                'TxnID' => 'FIUU-TXN-999',
                'Amount' => '75000.00',
                'Currency' => 'IDR',
                'TxnData' => [
                    'RequestURL' => 'https://sandbox.fiuu.example/pay/999',
                ],
            ], 200),
        ]);

        $retryResponse = $this->signedPost('/api/v1/payments', [
            'externalOrderId' => 'ORD-2026-004',
            'amount' => 75000,
            'currency' => 'IDR',
            'paymentChannel' => 'EWALLET_OVO',
            'customer' => [
                'name' => 'Dewi Lestari',
                'email' => 'dewi@example.com',
                'phone' => '081234567890',
            ],
        ], ['X-Idempotency-Key' => 'idem-fiuu-fail-001']);

        $retryResponse->assertStatus(201)
            ->assertJsonPath('data.activeAttempt.vendorReferenceId', 'FIUU-TXN-999');
    }

    public function test_show_payment_is_scoped_to_tenant_and_environment(): void
    {
        $created = $this->signedPost('/api/v1/payments', [
            'externalOrderId' => 'ORD-2026-005',
            'amount' => 50000,
            'paymentChannel' => 'QRIS',
            'customer' => [
                'name' => 'Rudi Hartono',
                'email' => 'rudi@example.com',
            ],
        ], ['X-Idempotency-Key' => 'idem-show-001']);

        $created->assertStatus(201);
        $referenceId = $created->json('data.referenceId');

        $show = $this->signedGet("/api/v1/payments/{$referenceId}");
        $show->assertOk()
            ->assertJsonPath('data.referenceId', $referenceId)
            ->assertJsonPath('data.activeAttempt.paymentChannel', 'QRIS');

        // Using prod key on the same tenant should return 404
        $timestamp = (string) time();
        $prodSignature = $this->signRequest('GET', "/api/v1/payments/{$referenceId}", '', $timestamp, $this->tenant->prod_secret_key);
        $prodShow = $this->withHeaders([
            'X-Api-Key' => $this->tenant->prod_api_key,
            'X-Timestamp' => $timestamp,
            'X-Signature' => $prodSignature,
            'Accept' => 'application/json',
        ])->get("/api/v1/payments/{$referenceId}");
        $prodShow->assertStatus(404);
    }

    public function test_cancel_payment_updates_attempt_dispatches_event_and_rejects_terminal_status(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        $created = $this->signedPost('/api/v1/payments', [
            'externalOrderId' => 'ORD-2026-006',
            'amount' => 120000,
            'paymentChannel' => 'VA_BCA',
            'customer' => [
                'name' => 'Tono',
                'email' => 'tono@example.com',
            ],
        ], ['X-Idempotency-Key' => 'idem-cancel-001']);

        $created->assertStatus(201);
        $referenceId = $created->json('data.referenceId');

        $cancel = $this->signedPost("/api/v1/payments/{$referenceId}/cancel");
        $cancel->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED')
            ->assertJsonPath('data.activeAttempt.status', 'CANCELLED');

        Event::assertDispatched(PaymentStatusChanged::class, function (PaymentStatusChanged $event) use ($referenceId): bool {
            return $event->payment->reference_id === $referenceId
                && $event->previousStatus->value === 'PENDING'
                && $event->newStatus->value === 'CANCELLED';
        });

        // Second cancel on terminal status returns 409
        $secondCancel = $this->signedPost("/api/v1/payments/{$referenceId}/cancel");
        $secondCancel->assertStatus(409);
    }

    public function test_validation_errors_for_missing_idempotency_key_and_invalid_fields(): void
    {
        $missingKey = $this->signedPost('/api/v1/payments', [
            'externalOrderId' => 'ORD-2026-007',
            'amount' => 10000,
            'customer' => [
                'name' => 'A',
                'email' => 'a@example.com',
            ],
        ]);
        $missingKey->assertStatus(422);

        $badFields = $this->signedPost('/api/v1/payments', [
            'externalOrderId' => 'ORD-2026-007',
            'amount' => 0,
            'currency' => 'USD',
            'redirectUrl' => 'ftp://example.com/return',
            'customer' => [
                'name' => 'A',
                'email' => 'not-an-email',
            ],
        ], ['X-Idempotency-Key' => 'idem-val-001']);
        $badFields->assertStatus(422);
    }
}
