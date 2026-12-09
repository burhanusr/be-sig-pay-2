<?php

namespace Modules\Payment\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Modules\Gateway\Database\Seeders\GatewayDatabaseSeeder;
use Modules\Gateway\Enums\Environment;
use Modules\Gateway\Enums\GatewayDriver;
use Modules\Gateway\Models\PaymentChannel;
use Modules\Gateway\Models\PaymentGateway;
use Modules\Payment\Enums\PaymentAttemptStatus;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Events\PaymentStatusChanged;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentAttempt;
use Modules\Tenant\Models\Tenant;
use Tests\TestCase;

class PaymentS2SApiTest extends TestCase
{
    use RefreshDatabase;

    private PaymentGateway $gateway;

    private Tenant $tenant;

    private string $apiKey = 'sig_paymenttest12345678901234567890';

    private string $secretKey = 'sk_paymentsecret12345678901234567890123456789012';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'gateway.gateways.e2pay_default.sandbox' => [
                'merchant_id' => 'SB_test_merchant',
                'verify_key' => 'test_verify_key',
                'secret_key' => 'test_secret_key',
                'extended_vcode' => false,
                'payment_base_url' => 'https://sandbox-payment.fiuu.com',
                'api_base_url' => 'https://sandbox-api.fiuu.com',
            ],
            'gateway.gateways.e2pay_default.production' => [
                'merchant_id' => 'PROD_test_merchant',
                'verify_key' => 'prod_verify_key',
                'secret_key' => 'prod_secret_key',
                'extended_vcode' => false,
                'payment_base_url' => 'https://pay.fiuu.com',
                'api_base_url' => 'https://api.fiuu.com',
            ],
        ]);

        $this->seed(GatewayDatabaseSeeder::class);

        $this->gateway = PaymentGateway::query()->where('code', 'e2pay_default')->firstOrFail();

        $this->tenant = Tenant::create([
            'name' => 'SIG Connect',
            'app_id' => 'sig-connect',
            'environment' => Environment::SANDBOX,
            'payment_gateway_id' => $this->gateway->id,
            'api_key' => $this->apiKey,
            'secret_key' => $this->secretKey,
            'redirect_url' => 'https://connect.sig.co.id/payment/result',
            'is_active' => true,
        ]);
    }

    private function signRequest(string $method, string $path, string $rawBody, string $timestamp): string
    {
        $bodyHash = hash('sha256', $rawBody);
        $canonical = strtoupper($method)."\n".$path."\n".$timestamp."\n".$bodyHash;

        return hash_hmac('sha256', $canonical, $this->secretKey);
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
            'X-Api-Key' => $this->apiKey,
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
            'X-Api-Key' => $this->apiKey,
            'X-Timestamp' => $timestamp,
            'X-Signature' => $signature,
            'Accept' => 'application/json',
        ])->get($uri);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'externalOrderId' => 'ORD-2026-001',
            'amount' => 150000,
            'currency' => 'IDR',
            'description' => 'Lab test invoice',
            'redirectUrl' => 'https://connect.sig.co.id/orders/ORD-2026-001/return',
            'customer' => [
                'name' => 'Budi Santoso',
                'email' => 'budi@example.com',
                'phone' => '081299887766',
            ],
            'metadata' => ['source' => 'sig-connect'],
        ], $overrides);
    }

    public function test_create_hosted_checkout_payment_returns_201_with_snapshots(): void
    {
        Event::fake([PaymentStatusChanged::class]);

        $response = $this->signedPost('/api/v1/payments', $this->validPayload(), [
            'X-Idempotency-Key' => 'idem-hosted-001',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.externalOrderId', 'ORD-2026-001')
            ->assertJsonPath('data.environment', 'sandbox')
            ->assertJsonPath('data.amount', 150000)
            ->assertJsonPath('data.currency', 'IDR')
            ->assertJsonPath('data.status', 'PENDING')
            ->assertJsonPath('data.redirectUrl', 'https://connect.sig.co.id/orders/ORD-2026-001/return')
            ->assertJsonPath('data.activeAttempt', null);

        $data = $response->json('data');
        $this->assertStringStartsWith('PAY-', $data['referenceId']);
        $this->assertSame(64, strlen($data['checkoutToken']));
        $this->assertStringEndsWith('/'.$data['checkoutToken'], $data['checkoutUrl']);

        $payment = Payment::query()->where('reference_id', $data['referenceId'])->firstOrFail();
        $this->assertSame($this->gateway->id, $payment->payment_gateway_id);
        $this->assertSame(Environment::SANDBOX, $payment->environment);
    }

    public function test_create_payment_falls_back_to_tenant_default_redirect_url(): void
    {
        $payload = $this->validPayload();
        unset($payload['redirectUrl']);

        $this->signedPost('/api/v1/payments', $payload, [
            'X-Idempotency-Key' => 'idem-default-redirect',
        ])
            ->assertStatus(201)
            ->assertJsonPath('data.redirectUrl', 'https://connect.sig.co.id/payment/result');
    }

    public function test_create_payment_rejects_missing_effective_redirect_url_with_422(): void
    {
        $this->tenant->update(['redirect_url' => null]);

        $payload = $this->validPayload();
        unset($payload['redirectUrl']);

        $this->signedPost('/api/v1/payments', $payload, [
            'X-Idempotency-Key' => 'idem-missing-redirect',
        ])
            ->assertStatus(422)
            ->assertJsonPath('errorCode', 'REDIRECT_URL_REQUIRED');
    }

    public function test_create_payment_rejects_missing_or_sequential_customer_phone_with_422(): void
    {
        $sequentialPayload = $this->validPayload([
            'customer' => [
                'name' => 'Budi Santoso',
                'email' => 'budi@example.com',
                'phone' => '081234567890',
            ],
        ]);

        $this->signedPost('/api/v1/payments', $sequentialPayload, [
            'X-Idempotency-Key' => 'idem-seq-phone',
        ])->assertStatus(422);

        $shortPayload = $this->validPayload([
            'customer' => [
                'name' => 'Budi Santoso',
                'email' => 'budi@example.com',
                'phone' => '08123',
            ],
        ]);

        $this->signedPost('/api/v1/payments', $shortPayload, [
            'X-Idempotency-Key' => 'idem-short-phone',
        ])->assertStatus(422);
    }

    public function test_create_payment_rejects_direct_api_payment_channel_with_422(): void
    {
        $payload = $this->validPayload(['paymentChannel' => 'E2PAY_BCA_VA']);

        $this->signedPost('/api/v1/payments', $payload, [
            'X-Idempotency-Key' => 'idem-direct-rejected',
        ])->assertStatus(422);
    }

    public function test_create_payment_idempotency_replay_returns_200_and_conflict_returns_409(): void
    {
        $payload = $this->validPayload();

        $first = $this->signedPost('/api/v1/payments', $payload, [
            'X-Idempotency-Key' => 'idem-replay-001',
        ])->assertStatus(201);

        $second = $this->signedPost('/api/v1/payments', $payload, [
            'X-Idempotency-Key' => 'idem-replay-001',
        ])->assertStatus(200);

        $this->assertSame($first->json('data.referenceId'), $second->json('data.referenceId'));

        $differentPayload = $this->validPayload(['amount' => 250000]);

        $this->signedPost('/api/v1/payments', $differentPayload, [
            'X-Idempotency-Key' => 'idem-replay-001',
        ])
            ->assertStatus(409)
            ->assertJsonPath('errorCode', 'IDEMPOTENCY_CONFLICT');
    }

    public function test_create_payment_rejects_unconfigured_gateway_environment_with_422(): void
    {
        config(['gateway.gateways.e2pay_default.sandbox.merchant_id' => '']);

        $this->signedPost('/api/v1/payments', $this->validPayload(), [
            'X-Idempotency-Key' => 'idem-unconfigured-env',
        ])
            ->assertStatus(422)
            ->assertJsonPath('errorCode', 'GATEWAY_ENVIRONMENT_NOT_CONFIGURED');
    }

    public function test_payment_snapshots_isolate_in_flight_payment_from_tenant_mutations(): void
    {
        $created = $this->signedPost('/api/v1/payments', $this->validPayload(), [
            'X-Idempotency-Key' => 'idem-snapshot-001',
        ])->assertStatus(201);

        $referenceId = $created->json('data.referenceId');

        $secondGateway = PaymentGateway::create([
            'code' => 'e2pay_alt',
            'driver' => GatewayDriver::E2PAY,
            'name' => 'E2Pay Secondary',
            'is_active' => true,
        ]);

        // Mutate tenant environment & payment_gateway_id after payment creation.
        $this->tenant->update([
            'environment' => Environment::PRODUCTION,
            'payment_gateway_id' => $secondGateway->id,
        ]);

        // Tenant can still query the payment, and its snapshot remains sandbox + original gateway.
        $this->signedGet("/api/v1/payments/{$referenceId}")
            ->assertStatus(200)
            ->assertJsonPath('data.referenceId', $referenceId)
            ->assertJsonPath('data.environment', 'sandbox');

        $payment = Payment::query()->where('reference_id', $referenceId)->firstOrFail();
        $this->assertSame(Environment::SANDBOX, $payment->environment);
        $this->assertSame($this->gateway->id, $payment->payment_gateway_id);
    }

    public function test_cancel_pending_payment_cancels_active_attempt_best_effort_and_dispatches_event(): void
    {
        Event::fake([PaymentStatusChanged::class]);
        Http::fake([
            'https://sandbox-api.fiuu.com/RMS/API/VoidPendingNonCash/index.php' => Http::response([
                'StatCode' => '00',
                'StatName' => 'voided',
            ], 200),
        ]);

        $created = $this->signedPost('/api/v1/payments', $this->validPayload(), [
            'X-Idempotency-Key' => 'idem-cancel-001',
        ])->assertStatus(201);

        $referenceId = $created->json('data.referenceId');
        $payment = Payment::query()->where('reference_id', $referenceId)->firstOrFail();
        $vaChannel = PaymentChannel::query()
            ->where('payment_gateway_id', $this->gateway->id)
            ->where('code', 'E2PAY_BCA_VA')
            ->firstOrFail();

        $attempt = PaymentAttempt::create([
            'payment_id' => $payment->id,
            'payment_gateway_id' => $this->gateway->id,
            'payment_channel_id' => $vaChannel->id,
            'gateway_order_id' => 'ATT-01J000000000000000000001',
            'gateway_reference_id' => '99887766',
            'channel_code' => $vaChannel->code,
            'amount' => $payment->amount,
            'currency' => 'IDR',
            'status' => PaymentAttemptStatus::PENDING,
            'instruction_type' => 'VA_NUMBER',
            'instruction_payload' => ['vaNumber' => '1234567890'],
            'expires_at' => now()->addHour(),
        ]);

        $this->signedPost("/api/v1/payments/{$referenceId}/cancel")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'CANCELLED')
            ->assertJsonPath('data.activeAttempt.status', 'CANCELLED');

        $this->assertSame(PaymentAttemptStatus::CANCELLED, $attempt->fresh()->status);

        Event::assertDispatched(PaymentStatusChanged::class, function (PaymentStatusChanged $event) use ($payment): bool {
            return $event->payment->id === $payment->id
                && $event->previousStatus === PaymentStatus::PENDING
                && $event->newStatus === PaymentStatus::CANCELLED;
        });
    }

    public function test_cancel_terminal_payment_returns_409(): void
    {
        $created = $this->signedPost('/api/v1/payments', $this->validPayload(), [
            'X-Idempotency-Key' => 'idem-cancel-terminal',
        ])->assertStatus(201);

        $referenceId = $created->json('data.referenceId');
        Payment::query()->where('reference_id', $referenceId)->update([
            'status' => PaymentStatus::PAID,
            'paid_at' => now(),
        ]);

        $this->signedPost("/api/v1/payments/{$referenceId}/cancel")
            ->assertStatus(409)
            ->assertJsonPath('errorCode', 'PAYMENT_NOT_CANCELLABLE');
    }
}
