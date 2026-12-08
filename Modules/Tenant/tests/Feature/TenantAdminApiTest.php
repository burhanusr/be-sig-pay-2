<?php

namespace Modules\Tenant\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Enums\UserRole;
use Modules\Auth\Models\User;
use Modules\Tenant\Models\Tenant;
use Modules\Vendor\Database\Seeders\VendorDatabaseSeeder;
use Modules\Vendor\Enums\VendorCode;
use Modules\Vendor\Enums\VendorEnvironment;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorAccount;
use Tests\TestCase;

class TenantAdminApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(VendorDatabaseSeeder::class);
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

    public function test_super_admin_can_create_tenant_with_nullable_vendor_accounts_and_receive_secrets_once(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $response = $this->postJson('/api/v1/admin/tenants', [
            'name' => 'LIMS Application',
            'appId' => 'lims-app',
            'sandboxWebhookUrl' => 'https://sandbox.lims.sigpay.id/webhooks',
            'prodWebhookUrl' => 'https://lims.sigpay.id/webhooks',
            'sandboxDefaultRedirectUrl' => 'https://sandbox.lims.sigpay.id/return',
            'prodDefaultRedirectUrl' => 'https://lims.sigpay.id/return',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'LIMS Application')
            ->assertJsonPath('data.appId', 'lims-app')
            ->assertJsonPath('data.isActive', true)
            ->assertJsonPath('data.sandboxVendorAccountId', null)
            ->assertJsonPath('data.prodVendorAccountId', null)
            ->assertJsonPath('data.sandboxWebhookUrl', 'https://sandbox.lims.sigpay.id/webhooks')
            ->assertJsonPath('data.prodWebhookUrl', 'https://lims.sigpay.id/webhooks')
            ->assertJsonPath('data.sandboxDefaultRedirectUrl', 'https://sandbox.lims.sigpay.id/return')
            ->assertJsonPath('data.prodDefaultRedirectUrl', 'https://lims.sigpay.id/return');

        $data = $response->json('data');
        $this->assertMatchesRegularExpression('/^pk_sbx_[A-Za-z0-9]{32}$/', $data['sandboxApiKey']);
        $this->assertMatchesRegularExpression('/^sk_sbx_[A-Za-z0-9]{48}$/', $data['sandboxSecretKey']);
        $this->assertMatchesRegularExpression('/^pk_live_[A-Za-z0-9]{32}$/', $data['prodApiKey']);
        $this->assertMatchesRegularExpression('/^sk_live_[A-Za-z0-9]{48}$/', $data['prodSecretKey']);

        // Verify encrypted at rest in DB
        $rawRow = DB::table('tenants')->where('id', $data['id'])->first();
        $this->assertNotNull($rawRow);
        $this->assertNotSame($data['sandboxSecretKey'], $rawRow->sandbox_secret_key);
        $this->assertNotSame($data['prodSecretKey'], $rawRow->prod_secret_key);

        // Verify GET list never exposes secret keys
        $listResponse = $this->getJson('/api/v1/admin/tenants');
        $listResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data.data');

        $listItem = $listResponse->json('data.data.0');
        $this->assertArrayNotHasKey('sandboxSecretKey', $listItem);
        $this->assertArrayNotHasKey('prodSecretKey', $listItem);
        $this->assertSame($data['sandboxApiKey'], $listItem['sandboxApiKey']);
        $this->assertSame($data['prodApiKey'], $listItem['prodApiKey']);
    }

    public function test_super_admin_can_create_tenant_with_active_vendor_accounts_and_inspect_detail(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $vendor = Vendor::where('code', VendorCode::SIMULATOR->value)->firstOrFail();
        $sandboxAccount = VendorAccount::where('vendor_id', $vendor->id)
            ->where('environment', VendorEnvironment::SANDBOX->value)
            ->firstOrFail();
        $prodAccount = VendorAccount::create([
            'vendor_id' => $vendor->id,
            'name' => 'Simulator Prod Account',
            'environment' => VendorEnvironment::PRODUCTION,
            'credentials' => ['webhookSecret' => 'prod-secret'],
            'is_active' => true,
        ]);

        $createResponse = $this->postJson('/api/v1/admin/tenants', [
            'name' => 'ERP Finance',
            'appId' => 'erp-finance',
            'sandboxVendorAccountId' => $sandboxAccount->id,
            'prodVendorAccountId' => $prodAccount->id,
        ]);

        $createResponse->assertCreated()
            ->assertJsonPath('data.sandboxVendorAccountId', $sandboxAccount->id)
            ->assertJsonPath('data.prodVendorAccountId', $prodAccount->id)
            ->assertJsonPath('data.sandboxVendorAccount.id', $sandboxAccount->id)
            ->assertJsonPath('data.sandboxVendorAccount.vendor.id', $vendor->id)
            ->assertJsonPath('data.prodVendorAccount.id', $prodAccount->id)
            ->assertJsonPath('data.prodVendorAccount.vendor.id', $vendor->id);

        $tenantId = $createResponse->json('data.id');

        $showResponse = $this->getJson("/api/v1/admin/tenants/{$tenantId}");
        $showResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $tenantId)
            ->assertJsonPath('data.appId', 'erp-finance')
            ->assertJsonPath('data.sandboxVendorAccount.id', $sandboxAccount->id)
            ->assertJsonPath('data.prodVendorAccount.id', $prodAccount->id);

        $showData = $showResponse->json('data');
        $this->assertArrayNotHasKey('sandboxSecretKey', $showData);
        $this->assertArrayNotHasKey('prodSecretKey', $showData);
        $this->assertArrayNotHasKey('credentials', $showData['sandboxVendorAccount']);
        $this->assertArrayNotHasKey('credentials', $showData['prodVendorAccount']);
    }

    public function test_show_returns_404_for_unknown_uuid(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::VIEWER));

        $this->getJson('/api/v1/admin/tenants/00000000-0000-0000-0000-000000000000')
            ->assertStatus(404)
            ->assertJsonPath('errorCode', 'NOT_FOUND');
    }

    public function test_create_rejects_missing_inactive_parent_inactive_or_wrong_env_vendor_accounts(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $vendor = Vendor::where('code', VendorCode::SIMULATOR->value)->firstOrFail();
        $sandboxAccount = VendorAccount::where('vendor_id', $vendor->id)
            ->where('environment', VendorEnvironment::SANDBOX->value)
            ->firstOrFail();

        // Missing UUID
        $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Test App',
            'appId' => 'test-missing',
            'sandboxVendorAccountId' => '00000000-0000-0000-0000-000000000000',
        ])->assertStatus(404);

        // Wrong environment (sandbox account passed as prodVendorAccountId)
        $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Test App',
            'appId' => 'test-wrong-env',
            'prodVendorAccountId' => $sandboxAccount->id,
        ])->assertStatus(422);

        // Inactive account
        $inactiveAccount = VendorAccount::create([
            'vendor_id' => $vendor->id,
            'name' => 'Inactive Sandbox',
            'environment' => VendorEnvironment::SANDBOX,
            'credentials' => [],
            'is_active' => false,
        ]);

        $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Test App',
            'appId' => 'test-inactive-acc',
            'sandboxVendorAccountId' => $inactiveAccount->id,
        ])->assertStatus(422);

        // Parent vendor inactive
        $vendor->update(['is_active' => false]);

        $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Test App',
            'appId' => 'test-inactive-vendor',
            'sandboxVendorAccountId' => $sandboxAccount->id,
        ])->assertStatus(422);
    }

    public function test_create_validates_duplicate_app_id_slug_format_and_url_schemes(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $this->postJson('/api/v1/admin/tenants', [
            'name' => 'First App',
            'appId' => 'first-app',
        ])->assertCreated();

        // Duplicate appId
        $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Duplicate App',
            'appId' => 'first-app',
        ])->assertStatus(422);

        // Invalid slug format
        $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Bad Slug',
            'appId' => 'Bad_Slug!',
        ])->assertStatus(422);

        // Invalid URL schemes
        $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Bad URLs',
            'appId' => 'bad-urls',
            'sandboxWebhookUrl' => 'javascript:alert(1)',
            'prodDefaultRedirectUrl' => 'file:///etc/passwd',
        ])->assertStatus(422)
            ->assertJsonPath('errorCode', 'VALIDATION_ERROR');
    }

    public function test_index_supports_search_filter_sorting_and_pagination(): void
    {
        // Create two tenants as super_admin first
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));
        $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Alpha App',
            'appId' => 'alpha-app',
            'isActive' => true,
        ])->assertCreated();

        $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Beta App',
            'appId' => 'beta-app',
            'isActive' => false,
        ])->assertCreated();

        // Switch to viewer for GET
        Sanctum::actingAs($this->createUser(UserRole::VIEWER));

        // Search by appId
        $this->getJson('/api/v1/admin/tenants?search=beta-app')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.appId', 'beta-app');

        // Filter by isActive
        $this->getJson('/api/v1/admin/tenants?isActive=1')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.appId', 'alpha-app');

        // Sort descending by name with perPage=1
        $this->getJson('/api/v1/admin/tenants?sortField=name&sortDirection=desc&perPage=1&page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.appId', 'beta-app');
    }

    public function test_rbac_enforcement_for_operator_viewer_and_inactive_users(): void
    {
        $operator = $this->createUser(UserRole::OPERATOR);
        $viewer = $this->createUser(UserRole::VIEWER);
        $inactiveSuperAdmin = $this->createUser(UserRole::SUPER_ADMIN, false);

        foreach ([$operator, $viewer, $inactiveSuperAdmin] as $user) {
            Sanctum::actingAs($user);
            $this->postJson('/api/v1/admin/tenants', [
                'name' => 'Unauthorized App',
                'appId' => 'unauthorized-app',
            ])->assertStatus(403);
        }

        foreach ([$operator, $viewer] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/v1/admin/tenants')->assertOk();
        }
    }

    public function test_super_admin_can_partially_update_tenant_and_clear_nullable_fields_with_null(): void
    {
        $superAdmin = $this->createUser(UserRole::SUPER_ADMIN);
        Sanctum::actingAs($superAdmin);

        $sandboxAccount = $this->createVendorAccount(VendorEnvironment::SANDBOX);
        $prodAccount = $this->createVendorAccount(VendorEnvironment::PRODUCTION);

        $createResponse = $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Initial Tenant',
            'appId' => 'initial-tenant',
            'sandboxVendorAccountId' => $sandboxAccount->id,
            'prodVendorAccountId' => $prodAccount->id,
            'sandboxWebhookUrl' => 'https://sbx.example.com/webhook',
            'prodWebhookUrl' => 'https://prod.example.com/webhook',
            'sandboxDefaultRedirectUrl' => 'https://sbx.example.com/redirect',
            'prodDefaultRedirectUrl' => 'https://prod.example.com/redirect',
        ])->assertStatus(201);

        $tenantId = $createResponse->json('data.id');

        // Partial update: only name and explicit null for sandboxWebhookUrl & sandboxVendorAccountId
        // Omitting prodWebhookUrl, prodVendorAccountId, etc. leaves them unchanged.
        $updateResponse = $this->putJson("/api/v1/admin/tenants/{$tenantId}", [
            'name' => 'Updated Tenant',
            'appId' => 'attempted-change',
            'isActive' => false,
            'sandboxVendorAccountId' => null,
            'sandboxWebhookUrl' => null,
        ]);

        $updateResponse->assertOk()
            ->assertJsonPath('data.name', 'Updated Tenant')
            ->assertJsonPath('data.appId', 'initial-tenant')
            ->assertJsonPath('data.isActive', true)
            ->assertJsonPath('data.sandboxVendorAccountId', null)
            ->assertJsonPath('data.sandboxWebhookUrl', null)
            ->assertJsonPath('data.prodVendorAccountId', $prodAccount->id)
            ->assertJsonPath('data.prodWebhookUrl', 'https://prod.example.com/webhook')
            ->assertJsonMissingPath('data.sandboxSecretKey')
            ->assertJsonMissingPath('data.prodSecretKey');

        $this->assertDatabaseHas('tenants', [
            'id' => $tenantId,
            'name' => 'Updated Tenant',
            'app_id' => 'initial-tenant',
            'is_active' => true,
            'sandbox_vendor_account_id' => null,
            'sandbox_webhook_url' => null,
            'prod_vendor_account_id' => $prodAccount->id,
        ]);
    }

    public function test_update_rejects_invalid_url_schemes_and_name_over_150_chars(): void
    {
        $superAdmin = $this->createUser(UserRole::SUPER_ADMIN);
        Sanctum::actingAs($superAdmin);

        $tenant = $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Valid Tenant',
            'appId' => 'valid-tenant-validation',
        ])->assertCreated()->json('data');

        $this->putJson("/api/v1/admin/tenants/{$tenant['id']}", [
            'name' => str_repeat('a', 151),
            'sandboxWebhookUrl' => 'javascript:alert(1)',
            'prodWebhookUrl' => 'ftp://example.com/hook',
            'sandboxDefaultRedirectUrl' => 'javascript:void(0)',
            'prodDefaultRedirectUrl' => 'ftp://example.com/redirect',
        ])
            ->assertStatus(422)
            ->assertJsonPath('errorCode', 'VALIDATION_ERROR');
    }

    public function test_update_is_resilient_to_vendor_kill_switch_when_account_binding_unchanged(): void
    {
        $superAdmin = $this->createUser(UserRole::SUPER_ADMIN);
        Sanctum::actingAs($superAdmin);

        $sandboxAccount = $this->createVendorAccount(VendorEnvironment::SANDBOX);
        $prodAccount = $this->createVendorAccount(VendorEnvironment::PRODUCTION);

        $createResponse = $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Kill Switch Tenant',
            'appId' => 'kill-switch-tenant',
            'sandboxVendorAccountId' => $sandboxAccount->id,
            'prodVendorAccountId' => $prodAccount->id,
        ])->assertStatus(201);

        $tenantId = $createResponse->json('data.id');

        // Deactivate both the VendorAccount and parent Vendor
        $sandboxAccount->update(['is_active' => false]);
        $prodAccount->vendor->update(['is_active' => false]);

        // Editing name/URLs or re-sending the same vendorAccountId still succeeds
        $this->putJson("/api/v1/admin/tenants/{$tenantId}", [
            'name' => 'Kill Switch Tenant Edited',
            'sandboxVendorAccountId' => $sandboxAccount->id,
            'sandboxWebhookUrl' => 'https://sbx.example.com/new-hook',
        ])->assertOk()
            ->assertJsonPath('data.name', 'Kill Switch Tenant Edited')
            ->assertJsonPath('data.sandboxWebhookUrl', 'https://sbx.example.com/new-hook');

        // Changing to a DIFFERENT inactive account fails with 422
        $otherInactiveAccount = $this->createVendorAccount(VendorEnvironment::SANDBOX, false);

        $this->putJson("/api/v1/admin/tenants/{$tenantId}", [
            'sandboxVendorAccountId' => $otherInactiveAccount->id,
        ])->assertStatus(422);
    }

    public function test_super_admin_can_toggle_tenant_status_and_delete_is_not_allowed(): void
    {
        $superAdmin = $this->createUser(UserRole::SUPER_ADMIN);
        Sanctum::actingAs($superAdmin);

        $createResponse = $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Status Tenant',
            'appId' => 'status-tenant',
        ])->assertStatus(201);

        $tenantId = $createResponse->json('data.id');

        $this->putJson("/api/v1/admin/tenants/{$tenantId}/status", [
            'isActive' => false,
        ])->assertOk()
            ->assertJsonPath('data.isActive', false)
            ->assertJsonMissingPath('data.sandboxSecretKey')
            ->assertJsonMissingPath('data.prodSecretKey');

        $this->assertDatabaseHas('tenants', [
            'id' => $tenantId,
            'is_active' => false,
        ]);

        $this->deleteJson("/api/v1/admin/tenants/{$tenantId}")
            ->assertStatus(405);
    }

    public function test_super_admin_can_rotate_sandbox_and_production_keys_independently(): void
    {
        $superAdmin = $this->createUser(UserRole::SUPER_ADMIN);
        Sanctum::actingAs($superAdmin);

        $createResponse = $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Rotate Tenant',
            'appId' => 'rotate-tenant',
        ])->assertStatus(201);

        $tenantId = $createResponse->json('data.id');
        $oldSbxApiKey = $createResponse->json('data.sandboxApiKey');
        $oldSbxSecretKey = $createResponse->json('data.sandboxSecretKey');
        $oldProdApiKey = $createResponse->json('data.prodApiKey');
        $oldProdSecretKey = $createResponse->json('data.prodSecretKey');

        // Rotate sandbox keys
        $sbxRotate = $this->postJson("/api/v1/admin/tenants/{$tenantId}/rotate-keys", [
            'environment' => 'sandbox',
        ]);

        $sbxRotate->assertOk()
            ->assertJsonPath('data.id', $tenantId)
            ->assertJsonPath('data.appId', 'rotate-tenant')
            ->assertJsonPath('data.environment', 'sandbox')
            ->assertJsonStructure([
                'data' => ['id', 'appId', 'environment', 'apiKey', 'secretKey', 'rotatedAt'],
            ])
            ->assertJsonMissingPath('data.prodSecretKey');

        $newSbxApiKey = $sbxRotate->json('data.apiKey');
        $newSbxSecretKey = $sbxRotate->json('data.secretKey');

        $this->assertStringStartsWith('pk_sbx_', $newSbxApiKey);
        $this->assertStringStartsWith('sk_sbx_', $newSbxSecretKey);
        $this->assertNotSame($oldSbxApiKey, $newSbxApiKey);
        $this->assertNotSame($oldSbxSecretKey, $newSbxSecretKey);

        $tenant = Tenant::findOrFail($tenantId);
        $this->assertSame($oldProdApiKey, $tenant->prod_api_key);
        $this->assertSame($oldProdSecretKey, $tenant->prod_secret_key);

        // Rotate production keys
        $prodRotate = $this->postJson("/api/v1/admin/tenants/{$tenantId}/rotate-keys", [
            'environment' => 'production',
        ]);

        $prodRotate->assertOk()
            ->assertJsonPath('data.environment', 'production')
            ->assertJsonMissingPath('data.sandboxSecretKey');

        $newProdApiKey = $prodRotate->json('data.apiKey');
        $newProdSecretKey = $prodRotate->json('data.secretKey');

        $this->assertStringStartsWith('pk_live_', $newProdApiKey);
        $this->assertStringStartsWith('sk_live_', $newProdSecretKey);
        $this->assertNotSame($oldProdApiKey, $newProdApiKey);
        $this->assertNotSame($oldProdSecretKey, $newProdSecretKey);

        $tenant->refresh();
        $this->assertSame($newSbxApiKey, $tenant->sandbox_api_key);
        $this->assertSame($newSbxSecretKey, $tenant->sandbox_secret_key);
    }

    public function test_rbac_enforcement_for_ticket_11_mutations(): void
    {
        $superAdmin = $this->createUser(UserRole::SUPER_ADMIN);
        Sanctum::actingAs($superAdmin);

        $tenantId = $this->postJson('/api/v1/admin/tenants', [
            'name' => 'RBAC Mutation Tenant',
            'appId' => 'rbac-mutation-tenant',
        ])->assertStatus(201)->json('data.id');

        $operator = $this->createUser(UserRole::OPERATOR);
        $viewer = $this->createUser(UserRole::VIEWER);

        foreach ([$operator, $viewer] as $user) {
            Sanctum::actingAs($user);

            $this->putJson("/api/v1/admin/tenants/{$tenantId}", ['name' => 'Nope'])
                ->assertStatus(403);

            $this->putJson("/api/v1/admin/tenants/{$tenantId}/status", ['isActive' => false])
                ->assertStatus(403);

            $this->postJson("/api/v1/admin/tenants/{$tenantId}/rotate-keys", ['environment' => 'sandbox'])
                ->assertStatus(403);
        }
    }

    private function createVendorAccount(VendorEnvironment $environment, bool $isActive = true): VendorAccount
    {
        $vendor = Vendor::firstOrFail();

        return VendorAccount::create([
            'vendor_id' => $vendor->id,
            'name' => 'Account '.$environment->value.' '.uniqid(),
            'environment' => $environment,
            'credentials' => ['server_key' => 'test-key'],
            'is_active' => $isActive,
        ]);
    }
}
