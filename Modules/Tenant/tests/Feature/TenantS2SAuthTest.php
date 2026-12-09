<?php

namespace Modules\Tenant\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Modules\Gateway\Database\Seeders\GatewayDatabaseSeeder;
use Modules\Gateway\Enums\Environment;
use Modules\Gateway\Models\PaymentGateway;
use Modules\Tenant\Models\Tenant;
use Tests\TestCase;

class TenantS2SAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(GatewayDatabaseSeeder::class);

        Route::middleware('tenant.signature')->group(function (): void {
            Route::get('/api/v1/test-s2s-probe', function (Request $request): JsonResponse {
                /** @var Tenant $tenant */
                $tenant = $request->attributes->get('tenant');
                /** @var Environment $environment */
                $environment = $request->attributes->get('tenant_environment');

                return response()->json([
                    'success' => true,
                    'data' => [
                        'tenantId' => $tenant->id,
                        'environment' => $environment->value,
                    ],
                ]);
            });

            Route::post('/api/v1/test-s2s-probe', function (Request $request): JsonResponse {
                /** @var Tenant $tenant */
                $tenant = $request->attributes->get('tenant');
                /** @var Environment $environment */
                $environment = $request->attributes->get('tenant_environment');

                return response()->json([
                    'success' => true,
                    'data' => [
                        'tenantId' => $tenant->id,
                        'environment' => $environment->value,
                    ],
                ]);
            });
        });
    }

    private function createTenant(
        Environment $environment = Environment::SANDBOX,
        bool $isActive = true,
        ?string $apiKeyOverride = null,
    ): Tenant {
        $gateway = PaymentGateway::query()->firstOrFail();

        return Tenant::create([
            'name' => 'SIG Connect',
            'app_id' => 'sig-connect',
            'environment' => $environment,
            'payment_gateway_id' => $gateway->id,
            'api_key' => $apiKeyOverride ?? 'sig_test1234567890123456789012345678',
            'secret_key' => 'sk_'.str_repeat('a', 48),
            'is_active' => $isActive,
        ]);
    }

    private function signRequest(
        string $method,
        string $path,
        string $rawBody,
        string $timestamp,
        string $secretKey,
    ): string {
        $bodyHash = hash('sha256', $rawBody);
        $canonical = strtoupper($method)."\n".$path."\n".$timestamp."\n".$bodyHash;

        return hash_hmac('sha256', $canonical, $secretKey);
    }

    public function test_valid_signed_get_request_in_sandbox_mode_with_query_string_succeeds(): void
    {
        $tenant = $this->createTenant(Environment::SANDBOX);
        $timestamp = (string) time();
        $signature = $this->signRequest(
            'GET',
            '/api/v1/test-s2s-probe',
            '',
            $timestamp,
            $tenant->secret_key,
        );

        $response = $this->withHeaders([
            'X-Api-Key' => $tenant->api_key,
            'X-Timestamp' => $timestamp,
            'X-Signature' => $signature,
        ])->get('/api/v1/test-s2s-probe?foo=bar&baz=1');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.tenantId', $tenant->id)
            ->assertJsonPath('data.environment', 'sandbox');
    }

    public function test_valid_signed_post_request_in_production_mode_succeeds(): void
    {
        $tenant = $this->createTenant(Environment::PRODUCTION);
        $timestamp = (string) time();
        $payload = ['amount' => 50000, 'currency' => 'IDR'];
        $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = $this->signRequest(
            'POST',
            '/api/v1/test-s2s-probe',
            $rawBody,
            $timestamp,
            $tenant->secret_key,
        );

        $response = $this->withHeaders([
            'X-Api-Key' => $tenant->api_key,
            'X-Timestamp' => $timestamp,
            'X-Signature' => $signature,
        ])->postJson('/api/v1/test-s2s-probe', $payload);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.tenantId', $tenant->id)
            ->assertJsonPath('data.environment', 'production');
    }

    public function test_missing_or_empty_auth_headers_returns_401_missing_auth_headers(): void
    {
        $response = $this->get('/api/v1/test-s2s-probe');

        $response->assertStatus(401)
            ->assertJsonPath('errorCode', 'MISSING_AUTH_HEADERS');
    }

    public function test_non_integer_timestamp_returns_401_invalid_timestamp(): void
    {
        $tenant = $this->createTenant();

        $response = $this->withHeaders([
            'X-Api-Key' => $tenant->api_key,
            'X-Timestamp' => 'not-an-int',
            'X-Signature' => 'deadbeef',
        ])->get('/api/v1/test-s2s-probe');

        $response->assertStatus(401)
            ->assertJsonPath('errorCode', 'INVALID_TIMESTAMP');
    }

    public function test_expired_timestamp_returns_401_timestamp_expired(): void
    {
        $tenant = $this->createTenant();
        $expiredTimestamp = (string) (time() - 301);
        $signature = $this->signRequest(
            'GET',
            '/api/v1/test-s2s-probe',
            '',
            $expiredTimestamp,
            $tenant->secret_key,
        );

        $response = $this->withHeaders([
            'X-Api-Key' => $tenant->api_key,
            'X-Timestamp' => $expiredTimestamp,
            'X-Signature' => $signature,
        ])->get('/api/v1/test-s2s-probe');

        $response->assertStatus(401)
            ->assertJsonPath('errorCode', 'TIMESTAMP_EXPIRED');
    }

    public function test_unrecognized_api_key_prefix_returns_401_invalid_tenant_credentials(): void
    {
        $response = $this->withHeaders([
            'X-Api-Key' => 'pk_sbx_12345678901234567890123456789012',
            'X-Timestamp' => (string) time(),
            'X-Signature' => 'deadbeef',
        ])->get('/api/v1/test-s2s-probe');

        $response->assertStatus(401)
            ->assertJsonPath('errorCode', 'INVALID_TENANT_CREDENTIALS');
    }

    public function test_unknown_api_key_returns_401_invalid_tenant_credentials(): void
    {
        $response = $this->withHeaders([
            'X-Api-Key' => 'sig_nonexistentkey1234567890123456',
            'X-Timestamp' => (string) time(),
            'X-Signature' => 'deadbeef',
        ])->get('/api/v1/test-s2s-probe');

        $response->assertStatus(401)
            ->assertJsonPath('errorCode', 'INVALID_TENANT_CREDENTIALS');
    }

    public function test_invalid_signature_returns_401_invalid_tenant_credentials(): void
    {
        $tenant = $this->createTenant();

        $response = $this->withHeaders([
            'X-Api-Key' => $tenant->api_key,
            'X-Timestamp' => (string) time(),
            'X-Signature' => str_repeat('a', 64),
        ])->get('/api/v1/test-s2s-probe');

        $response->assertStatus(401)
            ->assertJsonPath('errorCode', 'INVALID_TENANT_CREDENTIALS');
    }

    public function test_tampered_body_returns_401_invalid_tenant_credentials(): void
    {
        $tenant = $this->createTenant();
        $timestamp = (string) time();
        $originalBody = json_encode(['amount' => 50000], JSON_THROW_ON_ERROR);
        $signature = $this->signRequest(
            'POST',
            '/api/v1/test-s2s-probe',
            $originalBody,
            $timestamp,
            $tenant->secret_key,
        );

        $response = $this->withHeaders([
            'X-Api-Key' => $tenant->api_key,
            'X-Timestamp' => $timestamp,
            'X-Signature' => $signature,
        ])->postJson('/api/v1/test-s2s-probe', ['amount' => 999999]);

        $response->assertStatus(401)
            ->assertJsonPath('errorCode', 'INVALID_TENANT_CREDENTIALS');
    }

    public function test_inactive_tenant_with_wrong_signature_returns_401_anti_enumeration(): void
    {
        $tenant = $this->createTenant(isActive: false);

        $response = $this->withHeaders([
            'X-Api-Key' => $tenant->api_key,
            'X-Timestamp' => (string) time(),
            'X-Signature' => str_repeat('b', 64),
        ])->get('/api/v1/test-s2s-probe');

        $response->assertStatus(401)
            ->assertJsonPath('errorCode', 'INVALID_TENANT_CREDENTIALS');
    }

    public function test_inactive_tenant_with_valid_signature_returns_403_tenant_inactive(): void
    {
        $tenant = $this->createTenant(isActive: false);
        $timestamp = (string) time();
        $signature = $this->signRequest(
            'GET',
            '/api/v1/test-s2s-probe',
            '',
            $timestamp,
            $tenant->secret_key,
        );

        $response = $this->withHeaders([
            'X-Api-Key' => $tenant->api_key,
            'X-Timestamp' => $timestamp,
            'X-Signature' => $signature,
        ])->get('/api/v1/test-s2s-probe');

        $response->assertStatus(403)
            ->assertJsonPath('errorCode', 'TENANT_INACTIVE');
    }
}
