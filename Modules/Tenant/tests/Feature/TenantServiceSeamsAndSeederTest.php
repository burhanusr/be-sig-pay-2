<?php

namespace Modules\Tenant\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Enums\UserRole;
use Modules\Auth\Models\User;
use Modules\Gateway\Database\Seeders\GatewayDatabaseSeeder;
use Modules\Gateway\Enums\Environment;
use Modules\Gateway\Models\PaymentGateway;
use Modules\Tenant\Database\Seeders\TenantDatabaseSeeder;
use Modules\Tenant\Models\Tenant;
use Modules\Tenant\Services\TenantService;
use Tests\TestCase;

class TenantServiceSeamsAndSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(GatewayDatabaseSeeder::class);

        Route::middleware(['tenant.signature'])
            ->post('/api/v1/test-tenant-rotation-ping', function () {
                return response()->json(['ok' => true]);
            });
    }

    private function createTenant(array $overrides = []): Tenant
    {
        $e2pay = PaymentGateway::query()
            ->where('code', 'e2pay_default')
            ->firstOrFail();

        return Tenant::create(array_merge([
            'name' => 'Acme App',
            'app_id' => 'acme-app',
            'environment' => Environment::SANDBOX,
            'payment_gateway_id' => $e2pay->id,
            'api_key' => 'sig_'.str_repeat('a', 32),
            'secret_key' => 'sk_'.str_repeat('b', 48),
            'webhook_url' => 'https://sandbox.acme.test/webhook',
            'result_url' => 'https://sandbox.acme.test/redirect',
            'is_active' => true,
        ], $overrides));
    }

    private function signedHeaders(string $apiKey, string $secretKey, string $method, string $path, string $rawBody): array
    {
        $timestamp = (string) now()->timestamp;
        $canonical = strtoupper($method)."\n".$path."\n".$timestamp."\n".hash('sha256', $rawBody);
        $signature = hash_hmac('sha256', $canonical, $secretKey);

        return [
            'X-API-Key' => $apiKey,
            'X-Timestamp' => $timestamp,
            'X-Signature' => $signature,
        ];
    }

    public function test_sign_outbound_webhook_uses_tenant_secret_key(): void
    {
        $firstTenant = $this->createTenant([
            'app_id' => 'first-app',
            'api_key' => 'sig_'.str_repeat('a', 32),
            'secret_key' => 'sk_'.str_repeat('b', 48),
        ]);

        $secondTenant = $this->createTenant([
            'app_id' => 'second-app',
            'environment' => Environment::PRODUCTION,
            'api_key' => 'sig_'.str_repeat('c', 32),
            'secret_key' => 'sk_'.str_repeat('d', 48),
        ]);

        $service = app(TenantService::class);

        $timestamp = 1735689600;
        $rawBody = '{"event":"payment.paid","amount":10000}';

        $firstSig = $service->signOutboundWebhook($firstTenant, $timestamp, $rawBody);
        $secondSig = $service->signOutboundWebhook($secondTenant, $timestamp, $rawBody);

        $this->assertSame(
            hash_hmac('sha256', "{$timestamp}.{$rawBody}", $firstTenant->secret_key),
            $firstSig
        );
        $this->assertSame(
            hash_hmac('sha256', "{$timestamp}.{$rawBody}", $secondTenant->secret_key),
            $secondSig
        );
        $this->assertNotSame($firstSig, $secondSig);
    }

    public function test_resolve_webhook_and_redirect_urls(): void
    {
        $tenant = $this->createTenant();
        $service = app(TenantService::class);

        $this->assertSame('https://sandbox.acme.test/webhook', $service->resolveWebhookUrl($tenant));
        $this->assertSame('https://sandbox.acme.test/redirect', $service->resolveResultUrl($tenant));
        $this->assertSame('https://sandbox.acme.test/redirect', $service->resolveCancelUrl($tenant));

        $emptyTenant = $this->createTenant([
            'app_id' => 'empty-app',
            'api_key' => 'sig_'.str_repeat('e', 32),
            'webhook_url' => null,
            'result_url' => null,
            'cancel_url' => null,
        ]);

        $this->assertNull($service->resolveWebhookUrl($emptyTenant));
        $this->assertNull($service->resolveResultUrl($emptyTenant));
        $this->assertNull($service->resolveCancelUrl($emptyTenant));
    }

    public function test_rotating_keys_immediately_invalidates_old_keys_on_tenant_signature_and_accepts_new_keys(): void
    {
        $admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@example.com',
            'password' => 'password123',
            'role' => UserRole::SUPER_ADMIN,
            'is_active' => true,
        ]);

        $tenant = $this->createTenant();
        $oldApiKey = $tenant->api_key;
        $oldSecretKey = $tenant->secret_key;

        $body = json_encode(['ping' => true]);

        // Old keys work before rotation
        $this->postJson(
            '/api/v1/test-tenant-rotation-ping',
            ['ping' => true],
            $this->signedHeaders($oldApiKey, $oldSecretKey, 'POST', '/api/v1/test-tenant-rotation-ping', $body)
        )->assertOk();

        // Rotate keys (no body)
        Sanctum::actingAs($admin);
        $rotateResponse = $this->postJson("/api/v1/admin/tenants/{$tenant->id}/rotate-keys");
        $rotateResponse->assertOk();

        $newApiKey = $rotateResponse->json('data.apiKey');
        $newSecretKey = $rotateResponse->json('data.secretKey');

        // Old keys immediately fail with 401
        $this->postJson(
            '/api/v1/test-tenant-rotation-ping',
            ['ping' => true],
            $this->signedHeaders($oldApiKey, $oldSecretKey, 'POST', '/api/v1/test-tenant-rotation-ping', $body)
        )->assertStatus(401);

        // New keys succeed
        $this->postJson(
            '/api/v1/test-tenant-rotation-ping',
            ['ping' => true],
            $this->signedHeaders($newApiKey, $newSecretKey, 'POST', '/api/v1/test-tenant-rotation-ping', $body)
        )->assertOk();
    }

    public function test_tenant_database_seeder_is_idempotent_and_links_e2pay_gateway(): void
    {
        $this->seed(TenantDatabaseSeeder::class);

        $sigConnect = Tenant::query()
            ->where('app_id', 'sig-connect')
            ->first();
        $this->assertNotNull($sigConnect);
        $this->assertSame(Environment::SANDBOX, $sigConnect->environment);

        $e2payGateway = PaymentGateway::query()
            ->where('code', 'e2pay_default')
            ->first();

        $this->assertNotNull($e2payGateway);
        $this->assertSame($e2payGateway->id, $sigConnect->payment_gateway_id);
        $this->assertStringStartsWith('sig_', $sigConnect->api_key);

        $originalApiKey = $sigConnect->api_key;
        $originalSecretKey = $sigConnect->secret_key;

        // Run again — must not duplicate or overwrite credentials
        $this->seed(TenantDatabaseSeeder::class);

        $this->assertSame(1, Tenant::query()->where('app_id', 'sig-connect')->count());
        $sigConnect->refresh();
        $this->assertSame($originalApiKey, $sigConnect->api_key);
        $this->assertSame($originalSecretKey, $sigConnect->secret_key);
    }

    public function test_tenant_database_seeder_is_noop_in_production(): void
    {
        $originalEnv = app()->environment();
        app()->detectEnvironment(fn () => 'production');

        try {
            app(TenantDatabaseSeeder::class)->run();
            $this->assertNull(Tenant::query()->where('app_id', 'sig-connect')->first());
        } finally {
            app()->detectEnvironment(fn () => $originalEnv);
        }
    }
}
