<?php

namespace Modules\Tenant\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Enums\UserRole;
use Modules\Auth\Models\User;
use Modules\Gateway\Database\Seeders\GatewayDatabaseSeeder;
use Modules\Gateway\Enums\Environment;
use Modules\Gateway\Enums\GatewayDriver;
use Modules\Gateway\Models\PaymentGateway;
use Modules\Tenant\Models\Tenant;
use Tests\TestCase;

class TenantAdminApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(GatewayDatabaseSeeder::class);
    }

    private function createUser(UserRole $role, bool $isActive = true): User
    {
        return User::create([
            'name' => 'Test '.$role->value,
            'email' => $role->value.($isActive ? '' : '.inactive').'@sigpay.id',
            'password' => 'Password@123!',
            'role' => $role,
            'is_active' => $isActive,
            'auth_provider' => 'local_rbac',
        ]);
    }

    private function e2payGateway(): PaymentGateway
    {
        return PaymentGateway::query()
            ->where('code', 'e2pay_default')
            ->firstOrFail();
    }

    private function configureGatewayCredentials(string $code, Environment $environment): void
    {
        config()->set("gateway.gateways.{$code}.{$environment->value}", [
            'merchant_id' => 'test_merchant',
            'verify_key' => 'test_verify',
            'secret_key' => 'test_secret',
            'extended_vcode' => 'test_vcode',
        ]);
    }

    private function clearGatewayCredentials(string $code, Environment $environment): void
    {
        config()->set("gateway.gateways.{$code}.{$environment->value}", [
            'merchant_id' => '',
            'verify_key' => '',
            'secret_key' => '',
            'extended_vcode' => '',
        ]);
    }

    private function createGateway(bool $isActive = true, ?Environment $configuredEnv = null): PaymentGateway
    {
        $code = 'gw_'.uniqid();

        if ($configuredEnv !== null) {
            $this->configureGatewayCredentials($code, $configuredEnv);
        }

        return PaymentGateway::create([
            'code' => $code,
            'driver' => GatewayDriver::E2PAY,
            'name' => 'Gateway '.$code,
            'is_active' => $isActive,
        ]);
    }

    public function test_super_admin_can_create_sandbox_tenant_and_receive_secret_once(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $e2pay = $this->e2payGateway();
        $this->configureGatewayCredentials($e2pay->code, Environment::SANDBOX);

        $response = $this->postJson('/api/v1/admin/tenants', [
            'name' => 'SIG Connect',
            'appId' => 'sig-connect',
            'environment' => 'sandbox',
            'paymentGatewayId' => $e2pay->id,
            'webhookUrl' => 'https://sandbox.sigconnect.id/webhooks',
            'resultUrl' => 'https://sandbox.sigconnect.id/return',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'SIG Connect')
            ->assertJsonPath('data.appId', 'sig-connect')
            ->assertJsonPath('data.environment', 'sandbox')
            ->assertJsonPath('data.isActive', true)
            ->assertJsonPath('data.paymentGatewayId', $e2pay->id)
            ->assertJsonPath('data.paymentGateway.id', $e2pay->id)
            ->assertJsonPath('data.paymentGateway.code', 'e2pay_default')
            ->assertJsonPath('data.webhookUrl', 'https://sandbox.sigconnect.id/webhooks')
            ->assertJsonPath('data.resultUrl', 'https://sandbox.sigconnect.id/return')
            ->assertJsonPath('data.cancelUrl', 'https://sandbox.sigconnect.id/return');

        $data = $response->json('data');
        $this->assertMatchesRegularExpression('/^sig_[A-Za-z0-9]{32}$/', $data['apiKey']);
        $this->assertMatchesRegularExpression('/^sk_[A-Za-z0-9]{48}$/', $data['secretKey']);

        // Verify encrypted at rest in DB
        $rawRow = DB::table('tenants')->where('id', $data['id'])->first();
        $this->assertNotNull($rawRow);
        $this->assertNotSame($data['secretKey'], $rawRow->secret_key);

        // Verify GET list exposes secretKey and apiKey for admin view
        $listResponse = $this->getJson('/api/v1/admin/tenants');
        $listResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data.data');

        $listItem = $listResponse->json('data.data.0');
        $this->assertSame($data['secretKey'], $listItem['secretKey']);
        $this->assertSame($data['apiKey'], $listItem['apiKey']);
    }

    public function test_create_tenant_auto_generates_unique_app_id_when_omitted(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $e2pay = $this->e2payGateway();

        $first = $this->postJson('/api/v1/admin/tenants', [
            'name' => 'SIG Storefront',
            'environment' => 'sandbox',
            'paymentGatewayId' => $e2pay->id,
        ])->assertCreated();

        $this->assertSame('sig-storefront', $first->json('data.appId'));

        $second = $this->postJson('/api/v1/admin/tenants', [
            'name' => 'SIG Storefront',
            'environment' => 'sandbox',
            'paymentGatewayId' => $e2pay->id,
        ])->assertCreated();

        $this->assertMatchesRegularExpression('/^sig-storefront-[a-z0-9]{5}$/', $second->json('data.appId'));
        $this->assertNotSame($first->json('data.appId'), $second->json('data.appId'));
    }

    public function test_super_admin_can_create_production_tenant_and_inspect_detail(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $e2pay = $this->e2payGateway();
        $this->configureGatewayCredentials($e2pay->code, Environment::PRODUCTION);

        $createResponse = $this->postJson('/api/v1/admin/tenants', [
            'name' => 'ERP Finance',
            'appId' => 'erp-finance',
            'environment' => 'production',
            'paymentGatewayId' => $e2pay->id,
        ]);

        $createResponse->assertCreated()
            ->assertJsonPath('data.environment', 'production')
            ->assertJsonPath('data.paymentGatewayId', $e2pay->id)
            ->assertJsonPath('data.paymentGateway.id', $e2pay->id);

        $data = $createResponse->json('data');
        $this->assertMatchesRegularExpression('/^sig_[A-Za-z0-9]{32}$/', $data['apiKey']);
        $this->assertMatchesRegularExpression('/^sk_[A-Za-z0-9]{48}$/', $data['secretKey']);

        $showResponse = $this->getJson("/api/v1/admin/tenants/{$data['id']}");
        $showResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $data['id'])
            ->assertJsonPath('data.appId', 'erp-finance')
            ->assertJsonPath('data.environment', 'production')
            ->assertJsonPath('data.paymentGateway.id', $e2pay->id);

        $showData = $showResponse->json('data');
        $this->assertSame($data['secretKey'], $showData['secretKey']);
        $this->assertArrayNotHasKey('credentials', $showData['paymentGateway']);
    }

    public function test_show_returns_404_for_unknown_uuid(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::VIEWER));

        $this->getJson('/api/v1/admin/tenants/00000000-0000-0000-0000-000000000000')
            ->assertStatus(404)
            ->assertJsonPath('errorCode', 'NOT_FOUND');
    }

    public function test_create_rejects_missing_inactive_or_unconfigured_payment_gateways(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $e2pay = $this->e2payGateway();
        $this->clearGatewayCredentials($e2pay->code, Environment::PRODUCTION);

        // Missing paymentGatewayId field
        $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Test App',
            'appId' => 'test-no-gateway',
            'environment' => 'sandbox',
        ])->assertStatus(422)
            ->assertJsonPath('errorCode', 'VALIDATION_ERROR');

        // Unknown gateway UUID
        $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Test App',
            'appId' => 'test-missing',
            'environment' => 'sandbox',
            'paymentGatewayId' => '00000000-0000-0000-0000-000000000000',
        ])->assertStatus(404)
            ->assertJsonPath('errorCode', 'PAYMENT_GATEWAY_NOT_FOUND');

        // Unconfigured environment credentials
        $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Test App',
            'appId' => 'test-unconfigured-env',
            'environment' => 'production',
            'paymentGatewayId' => $e2pay->id,
        ])->assertStatus(422)
            ->assertJsonPath('errorCode', 'GATEWAY_ENVIRONMENT_NOT_CONFIGURED');

        // Inactive gateway
        $inactiveGateway = $this->createGateway(isActive: false, configuredEnv: Environment::SANDBOX);

        $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Test App',
            'appId' => 'test-inactive-gateway',
            'environment' => 'sandbox',
            'paymentGatewayId' => $inactiveGateway->id,
        ])->assertStatus(422)
            ->assertJsonPath('errorCode', 'GATEWAY_INACTIVE');
    }

    public function test_create_enforces_global_app_id_uniqueness_and_url_schemes(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $e2pay = $this->e2payGateway();
        $this->configureGatewayCredentials($e2pay->code, Environment::SANDBOX);
        $this->configureGatewayCredentials($e2pay->code, Environment::PRODUCTION);

        $this->postJson('/api/v1/admin/tenants', [
            'name' => 'First App',
            'appId' => 'first-app',
            'environment' => 'sandbox',
            'paymentGatewayId' => $e2pay->id,
        ])->assertCreated();

        // Duplicate appId even in a different environment is rejected
        $this->postJson('/api/v1/admin/tenants', [
            'name' => 'First App Prod',
            'appId' => 'first-app',
            'environment' => 'production',
            'paymentGatewayId' => $e2pay->id,
        ])->assertStatus(422)
            ->assertJsonPath('errorCode', 'VALIDATION_ERROR');

        // Invalid slug format
        $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Bad Slug',
            'appId' => 'Bad_Slug!',
            'environment' => 'sandbox',
            'paymentGatewayId' => $e2pay->id,
        ])->assertStatus(422);

        // Invalid URL schemes
        $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Bad URLs',
            'appId' => 'bad-urls',
            'environment' => 'sandbox',
            'paymentGatewayId' => $e2pay->id,
            'webhookUrl' => 'javascript:alert(1)',
            'resultUrl' => 'file:///etc/passwd',
        ])->assertStatus(422)
            ->assertJsonPath('errorCode', 'VALIDATION_ERROR');
    }

    public function test_index_supports_search_environment_gateway_is_active_sorting_and_pagination(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $e2pay = $this->e2payGateway();
        $this->configureGatewayCredentials($e2pay->code, Environment::SANDBOX);

        $secondGateway = $this->createGateway(isActive: true, configuredEnv: Environment::PRODUCTION);

        $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Alpha App',
            'appId' => 'alpha-app',
            'environment' => 'sandbox',
            'paymentGatewayId' => $e2pay->id,
            'isActive' => true,
        ])->assertCreated();

        $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Beta App',
            'appId' => 'beta-app',
            'environment' => 'production',
            'paymentGatewayId' => $secondGateway->id,
            'isActive' => false,
        ])->assertCreated();

        Sanctum::actingAs($this->createUser(UserRole::VIEWER));

        // Search by appId
        $this->getJson('/api/v1/admin/tenants?search=beta-app')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.appId', 'beta-app');

        // Filter by environment
        $this->getJson('/api/v1/admin/tenants?environment=production')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.appId', 'beta-app');

        // Filter by paymentGatewayId
        $this->getJson("/api/v1/admin/tenants?paymentGatewayId={$secondGateway->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.appId', 'beta-app');

        // Filter by isActive
        $this->getJson('/api/v1/admin/tenants?isActive=1')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.appId', 'alpha-app');

        // Sort descending by environment with perPage=1
        $this->getJson('/api/v1/admin/tenants?sortField=environment&sortDirection=desc&perPage=1&page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.environment', 'sandbox');

        // Sort by updatedAt
        $this->getJson('/api/v1/admin/tenants?sortField=updatedAt&sortDirection=asc')
            ->assertOk()
            ->assertJsonCount(2, 'data.data');
    }

    public function test_rbac_enforcement_for_operator_viewer_and_inactive_users(): void
    {
        $operator = $this->createUser(UserRole::OPERATOR);
        $viewer = $this->createUser(UserRole::VIEWER);
        $inactiveSuperAdmin = $this->createUser(UserRole::SUPER_ADMIN, false);
        $e2pay = $this->e2payGateway();
        $this->configureGatewayCredentials($e2pay->code, Environment::SANDBOX);

        foreach ([$operator, $viewer, $inactiveSuperAdmin] as $user) {
            Sanctum::actingAs($user);
            $this->postJson('/api/v1/admin/tenants', [
                'name' => 'Unauthorized App',
                'appId' => 'unauthorized-app',
                'environment' => 'sandbox',
                'paymentGatewayId' => $e2pay->id,
            ])->assertStatus(403);
        }

        foreach ([$operator, $viewer] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/v1/admin/tenants')->assertOk();
        }
    }

    public function test_super_admin_can_switch_environment_and_gateway_while_keeping_app_id_and_keys(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $e2pay = $this->e2payGateway();
        $this->configureGatewayCredentials($e2pay->code, Environment::SANDBOX);
        $this->clearGatewayCredentials($e2pay->code, Environment::PRODUCTION);

        $createResponse = $this->postJson('/api/v1/admin/tenants', [
            'name' => 'SIG Connect',
            'appId' => 'sig-connect',
            'environment' => 'sandbox',
            'paymentGatewayId' => $e2pay->id,
            'webhookUrl' => 'https://sbx.example.com/webhook',
            'resultUrl' => 'https://sbx.example.com/redirect',
        ])->assertCreated();

        $tenantId = $createResponse->json('data.id');
        $originalApiKey = $createResponse->json('data.apiKey');

        // Switching to unconfigured production fails with 422
        $this->putJson("/api/v1/admin/tenants/{$tenantId}", [
            'environment' => 'production',
        ])->assertStatus(422)
            ->assertJsonPath('errorCode', 'GATEWAY_ENVIRONMENT_NOT_CONFIGURED');

        // Configure production credentials, then switch environment + clear webhookUrl
        $this->configureGatewayCredentials($e2pay->code, Environment::PRODUCTION);

        $updateResponse = $this->putJson("/api/v1/admin/tenants/{$tenantId}", [
            'name' => 'SIG Connect Prod',
            'appId' => 'attempted-change',
            'environment' => 'production',
            'isActive' => false,
            'webhookUrl' => null,
        ]);

        $updateResponse->assertOk()
            ->assertJsonPath('data.name', 'SIG Connect Prod')
            ->assertJsonPath('data.appId', 'sig-connect')
            ->assertJsonPath('data.environment', 'production')
            ->assertJsonPath('data.isActive', true)
            ->assertJsonPath('data.apiKey', $originalApiKey)
            ->assertJsonPath('data.paymentGatewayId', $e2pay->id)
            ->assertJsonPath('data.webhookUrl', null)
            ->assertJsonPath('data.resultUrl', 'https://sbx.example.com/redirect')
            ->assertJsonPath('data.cancelUrl', 'https://sbx.example.com/redirect')
            ->assertJsonPath('data.secretKey', $createResponse->json('data.secretKey'));

        // Switch to another configured active gateway
        $secondGateway = $this->createGateway(isActive: true, configuredEnv: Environment::PRODUCTION);

        $this->putJson("/api/v1/admin/tenants/{$tenantId}", [
            'paymentGatewayId' => $secondGateway->id,
        ])->assertOk()
            ->assertJsonPath('data.paymentGatewayId', $secondGateway->id)
            ->assertJsonPath('data.paymentGateway.id', $secondGateway->id);
    }

    public function test_update_rejects_invalid_url_schemes_and_name_over_150_chars(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $e2pay = $this->e2payGateway();
        $this->configureGatewayCredentials($e2pay->code, Environment::SANDBOX);

        $tenant = $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Valid Tenant',
            'appId' => 'valid-tenant-validation',
            'environment' => 'sandbox',
            'paymentGatewayId' => $e2pay->id,
        ])->assertCreated()->json('data');

        $this->putJson("/api/v1/admin/tenants/{$tenant['id']}", [
            'name' => str_repeat('a', 151),
            'webhookUrl' => 'javascript:alert(1)',
            'resultUrl' => 'ftp://example.com/redirect',
        ])
            ->assertStatus(422)
            ->assertJsonPath('errorCode', 'VALIDATION_ERROR');
    }

    public function test_update_is_resilient_to_gateway_kill_switch_when_binding_unchanged(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $e2pay = $this->e2payGateway();
        $this->configureGatewayCredentials($e2pay->code, Environment::SANDBOX);

        $createResponse = $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Kill Switch Tenant',
            'appId' => 'kill-switch-tenant',
            'environment' => 'sandbox',
            'paymentGatewayId' => $e2pay->id,
        ])->assertCreated();

        $tenantId = $createResponse->json('data.id');

        // Deactivate the bound PaymentGateway
        $e2pay->update(['is_active' => false]);

        // Editing name/URLs or re-sending the same paymentGatewayId & environment still succeeds
        $this->putJson("/api/v1/admin/tenants/{$tenantId}", [
            'name' => 'Kill Switch Tenant Edited',
            'environment' => 'sandbox',
            'paymentGatewayId' => $e2pay->id,
            'webhookUrl' => 'https://sbx.example.com/new-hook',
        ])->assertOk()
            ->assertJsonPath('data.name', 'Kill Switch Tenant Edited')
            ->assertJsonPath('data.webhookUrl', 'https://sbx.example.com/new-hook');

        // Changing to a DIFFERENT inactive gateway fails with 422
        $otherInactiveGateway = $this->createGateway(isActive: false, configuredEnv: Environment::SANDBOX);

        $this->putJson("/api/v1/admin/tenants/{$tenantId}", [
            'paymentGatewayId' => $otherInactiveGateway->id,
        ])->assertStatus(422)
            ->assertJsonPath('errorCode', 'GATEWAY_INACTIVE');
    }

    public function test_super_admin_can_toggle_tenant_status_and_delete_is_not_allowed(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $e2pay = $this->e2payGateway();
        $this->configureGatewayCredentials($e2pay->code, Environment::SANDBOX);

        $createResponse = $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Status Tenant',
            'appId' => 'status-tenant',
            'environment' => 'sandbox',
            'paymentGatewayId' => $e2pay->id,
        ])->assertCreated();

        $tenantId = $createResponse->json('data.id');

        $this->putJson("/api/v1/admin/tenants/{$tenantId}/status", [
            'isActive' => false,
        ])->assertOk()
            ->assertJsonPath('data.isActive', false)
            ->assertJsonPath('data.secretKey', $createResponse->json('data.secretKey'));

        $this->assertDatabaseHas('tenants', [
            'id' => $tenantId,
            'is_active' => false,
        ]);

        $this->deleteJson("/api/v1/admin/tenants/{$tenantId}")
            ->assertStatus(405);
    }

    public function test_super_admin_can_rotate_keys_atomically(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $e2pay = $this->e2payGateway();
        $this->configureGatewayCredentials($e2pay->code, Environment::SANDBOX);

        $createResponse = $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Rotate Tenant',
            'appId' => 'rotate-tenant',
            'environment' => 'sandbox',
            'paymentGatewayId' => $e2pay->id,
        ])->assertCreated();

        $tenantId = $createResponse->json('data.id');
        $oldApiKey = $createResponse->json('data.apiKey');
        $oldSecretKey = $createResponse->json('data.secretKey');

        $rotateResponse = $this->postJson("/api/v1/admin/tenants/{$tenantId}/rotate-keys");

        $rotateResponse->assertOk()
            ->assertJsonPath('data.id', $tenantId)
            ->assertJsonPath('data.appId', 'rotate-tenant')
            ->assertJsonPath('data.environment', 'sandbox')
            ->assertJsonStructure([
                'data' => ['id', 'appId', 'environment', 'apiKey', 'secretKey', 'rotatedAt'],
            ]);

        $newApiKey = $rotateResponse->json('data.apiKey');
        $newSecretKey = $rotateResponse->json('data.secretKey');

        $this->assertMatchesRegularExpression('/^sig_[A-Za-z0-9]{32}$/', $newApiKey);
        $this->assertMatchesRegularExpression('/^sk_[A-Za-z0-9]{48}$/', $newSecretKey);
        $this->assertNotSame($oldApiKey, $newApiKey);
        $this->assertNotSame($oldSecretKey, $newSecretKey);

        $tenant = Tenant::findOrFail($tenantId);
        $this->assertSame($newApiKey, $tenant->api_key);
        $this->assertSame($newSecretKey, $tenant->secret_key);
    }

    public function test_rbac_enforcement_for_tenant_mutations(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $e2pay = $this->e2payGateway();
        $this->configureGatewayCredentials($e2pay->code, Environment::SANDBOX);

        $tenantId = $this->postJson('/api/v1/admin/tenants', [
            'name' => 'RBAC Mutation Tenant',
            'appId' => 'rbac-mutation-tenant',
            'environment' => 'sandbox',
            'paymentGatewayId' => $e2pay->id,
        ])->assertCreated()->json('data.id');

        $operator = $this->createUser(UserRole::OPERATOR);
        $viewer = $this->createUser(UserRole::VIEWER);

        foreach ([$operator, $viewer] as $user) {
            Sanctum::actingAs($user);

            $this->putJson("/api/v1/admin/tenants/{$tenantId}", ['name' => 'Nope'])
                ->assertStatus(403);

            $this->putJson("/api/v1/admin/tenants/{$tenantId}/status", ['isActive' => false])
                ->assertStatus(403);

            $this->postJson("/api/v1/admin/tenants/{$tenantId}/rotate-keys")
                ->assertStatus(403);
        }
    }
}
