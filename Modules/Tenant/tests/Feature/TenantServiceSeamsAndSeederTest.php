<?php

namespace Modules\Tenant\Tests\Feature;

use App\Exceptions\BusinessException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Enums\UserRole;
use Modules\Auth\Models\User;
use Modules\Tenant\Database\Seeders\TenantDatabaseSeeder;
use Modules\Tenant\Models\Tenant;
use Modules\Tenant\Services\TenantService;
use Modules\Vendor\Database\Seeders\VendorDatabaseSeeder;
use Modules\Vendor\Enums\VendorEnvironment;
use Modules\Vendor\Models\VendorAccount;
use Tests\TestCase;

class TenantServiceSeamsAndSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(VendorDatabaseSeeder::class);

        Route::middleware(['tenant.signature'])
            ->post('/api/v1/test-tenant-rotation-ping', function () {
                return response()->json(['ok' => true]);
            });
    }

    private function createTenant(array $overrides = []): Tenant
    {
        return Tenant::create(array_merge([
            'name' => 'Acme App',
            'app_id' => 'acme-app',
            'sandbox_api_key' => 'pk_sbx_'.str_repeat('a', 32),
            'sandbox_secret_key' => 'sk_sbx_'.str_repeat('b', 48),
            'prod_api_key' => 'pk_live_'.str_repeat('c', 32),
            'prod_secret_key' => 'sk_live_'.str_repeat('d', 48),
            'sandbox_webhook_url' => 'https://sandbox.acme.test/webhook',
            'prod_webhook_url' => 'https://prod.acme.test/webhook',
            'sandbox_default_redirect_url' => 'https://sandbox.acme.test/redirect',
            'prod_default_redirect_url' => 'https://prod.acme.test/redirect',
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

    public function test_resolve_default_vendor_account_returns_active_account_for_environment(): void
    {
        $sandboxAccount = VendorAccount::query()
            ->where('environment', VendorEnvironment::SANDBOX->value)
            ->firstOrFail();

        $prodAccount = VendorAccount::create([
            'vendor_id' => $sandboxAccount->vendor_id,
            'name' => 'Midtrans Prod',
            'environment' => VendorEnvironment::PRODUCTION,
            'credentials' => ['server_key' => 'SB-Mid-server-test'],
            'is_active' => true,
        ]);

        $tenant = $this->createTenant([
            'sandbox_vendor_account_id' => $sandboxAccount->id,
            'prod_vendor_account_id' => $prodAccount->id,
        ]);

        $service = app(TenantService::class);

        $resolvedSandbox = $service->resolveDefaultVendorAccount($tenant, VendorEnvironment::SANDBOX);
        $resolvedProd = $service->resolveDefaultVendorAccount($tenant, VendorEnvironment::PRODUCTION);

        $this->assertSame($sandboxAccount->id, $resolvedSandbox->id);
        $this->assertSame($prodAccount->id, $resolvedProd->id);
    }

    public function test_resolve_default_vendor_account_throws_when_unset(): void
    {
        $tenant = $this->createTenant([
            'sandbox_vendor_account_id' => null,
            'prod_vendor_account_id' => null,
        ]);

        $service = app(TenantService::class);

        try {
            $service->resolveDefaultVendorAccount($tenant, VendorEnvironment::SANDBOX);
            $this->fail('Expected BusinessException was not thrown.');
        } catch (BusinessException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('TENANT_VENDOR_ACCOUNT_NOT_CONFIGURED', $e->errorCode);
        }
    }

    public function test_resolve_default_vendor_account_throws_when_account_or_parent_vendor_inactive(): void
    {
        $sandboxAccount = VendorAccount::query()
            ->where('environment', VendorEnvironment::SANDBOX->value)
            ->firstOrFail();

        $tenant = $this->createTenant([
            'sandbox_vendor_account_id' => $sandboxAccount->id,
        ]);

        $service = app(TenantService::class);

        // Inactive account
        $sandboxAccount->update(['is_active' => false]);
        try {
            $service->resolveDefaultVendorAccount($tenant, VendorEnvironment::SANDBOX);
            $this->fail('Expected BusinessException for inactive account.');
        } catch (BusinessException $e) {
            $this->assertSame(422, $e->status);
        }

        // Reactivate account, deactivate parent vendor
        $sandboxAccount->update(['is_active' => true]);
        $sandboxAccount->vendor->update(['is_active' => false]);

        try {
            $service->resolveDefaultVendorAccount($tenant, VendorEnvironment::SANDBOX);
            $this->fail('Expected BusinessException for inactive parent vendor.');
        } catch (BusinessException $e) {
            $this->assertSame(422, $e->status);
        }
    }

    public function test_sign_outbound_webhook_uses_environment_isolated_secret_keys(): void
    {
        $tenant = $this->createTenant();
        $service = app(TenantService::class);

        $timestamp = 1735689600;
        $rawBody = '{"event":"payment.paid","amount":10000}';

        $sandboxSig = $service->signOutboundWebhook($tenant, VendorEnvironment::SANDBOX, $timestamp, $rawBody);
        $prodSig = $service->signOutboundWebhook($tenant, VendorEnvironment::PRODUCTION, $timestamp, $rawBody);

        $this->assertSame(
            hash_hmac('sha256', "{$timestamp}.{$rawBody}", $tenant->sandbox_secret_key),
            $sandboxSig
        );
        $this->assertSame(
            hash_hmac('sha256', "{$timestamp}.{$rawBody}", $tenant->prod_secret_key),
            $prodSig
        );
        $this->assertNotSame($sandboxSig, $prodSig);
    }

    public function test_resolve_webhook_and_default_redirect_urls_are_environment_isolated(): void
    {
        $tenant = $this->createTenant();
        $service = app(TenantService::class);

        $this->assertSame('https://sandbox.acme.test/webhook', $service->resolveWebhookUrl($tenant, VendorEnvironment::SANDBOX));
        $this->assertSame('https://prod.acme.test/webhook', $service->resolveWebhookUrl($tenant, VendorEnvironment::PRODUCTION));
        $this->assertSame('https://sandbox.acme.test/redirect', $service->resolveDefaultRedirectUrl($tenant, VendorEnvironment::SANDBOX));
        $this->assertSame('https://prod.acme.test/redirect', $service->resolveDefaultRedirectUrl($tenant, VendorEnvironment::PRODUCTION));

        $emptyTenant = $this->createTenant([
            'app_id' => 'empty-app',
            'sandbox_api_key' => 'pk_sbx_'.str_repeat('e', 32),
            'prod_api_key' => 'pk_live_'.str_repeat('f', 32),
            'sandbox_webhook_url' => null,
            'prod_webhook_url' => null,
            'sandbox_default_redirect_url' => null,
            'prod_default_redirect_url' => null,
        ]);

        $this->assertNull($service->resolveWebhookUrl($emptyTenant, VendorEnvironment::SANDBOX));
        $this->assertNull($service->resolveDefaultRedirectUrl($emptyTenant, VendorEnvironment::PRODUCTION));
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
        $oldApiKey = $tenant->sandbox_api_key;
        $oldSecretKey = $tenant->sandbox_secret_key;

        $body = json_encode(['ping' => true]);

        // Old keys work before rotation
        $this->postJson(
            '/api/v1/test-tenant-rotation-ping',
            ['ping' => true],
            $this->signedHeaders($oldApiKey, $oldSecretKey, 'POST', '/api/v1/test-tenant-rotation-ping', $body)
        )->assertOk();

        // Rotate sandbox keys
        Sanctum::actingAs($admin);
        $rotateResponse = $this->postJson("/api/v1/admin/tenants/{$tenant->id}/rotate-keys", [
            'environment' => 'sandbox',
        ]);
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

    public function test_tenant_database_seeder_is_idempotent_and_links_simulator_account(): void
    {
        $this->seed(TenantDatabaseSeeder::class);

        $demo = Tenant::query()->where('app_id', 'sig-demo')->first();
        $this->assertNotNull($demo);

        $simulatorAccount = VendorAccount::query()
            ->where('name', 'SIG Pay Simulator Default')
            ->where('environment', VendorEnvironment::SANDBOX->value)
            ->first();

        $this->assertNotNull($simulatorAccount);
        $this->assertSame($simulatorAccount->id, $demo->sandbox_vendor_account_id);

        $originalApiKey = $demo->sandbox_api_key;
        $originalSecretKey = $demo->sandbox_secret_key;

        // Run again — must not duplicate or overwrite credentials
        $this->seed(TenantDatabaseSeeder::class);

        $this->assertSame(1, Tenant::query()->where('app_id', 'sig-demo')->count());
        $demo->refresh();
        $this->assertSame($originalApiKey, $demo->sandbox_api_key);
        $this->assertSame($originalSecretKey, $demo->sandbox_secret_key);
    }

    public function test_tenant_database_seeder_is_noop_in_production(): void
    {
        $originalEnv = app()->environment();
        app()->detectEnvironment(fn () => 'production');

        try {
            app(TenantDatabaseSeeder::class)->run();
            $this->assertNull(Tenant::query()->where('app_id', 'sig-demo')->first());
        } finally {
            app()->detectEnvironment(fn () => $originalEnv);
        }
    }
}
