<?php

namespace Modules\Vendor\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Modules\Auth\Enums\UserRole;
use Modules\Auth\Models\User;
use Modules\Vendor\Database\Seeders\VendorDatabaseSeeder;
use Modules\Vendor\Enums\VendorCode;
use Modules\Vendor\Enums\VendorEnvironment;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorAccount;
use Tests\TestCase;

class VendorAccountAdminApiTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $tenantOperator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(VendorDatabaseSeeder::class);

        $this->superAdmin = User::create([
            'name' => 'Super Admin',
            'email' => 'superadmin@sigpay.local',
            'password' => 'Password@123!',
            'role' => UserRole::SUPER_ADMIN,
            'is_active' => true,
            'auth_provider' => 'local_rbac',
        ]);

        $this->tenantOperator = User::create([
            'name' => 'Tenant Operator',
            'email' => 'operator@sigpay.local',
            'password' => 'Password@123!',
            'role' => UserRole::OPERATOR,
            'is_active' => true,
            'auth_provider' => 'local_rbac',
        ]);
    }

    public function test_users_with_vendors_view_can_list_and_filter_vendor_accounts_without_secret_leakage(): void
    {
        Config::set('vendor.accounts.simulator_sandbox', [
            'webhook_secret' => '',
        ]);
        Config::set('vendor.accounts.e2pay_sandbox', [
            'merchant_id' => 'MID-SANDBOX',
            'verify_key' => 'verify-secret-value',
            'secret_key' => 'secret-key-value',
            'extended_vcode' => '',
            'payment_base_url' => 'https://sandbox-payment.fiuu.com',
            'api_base_url' => 'https://sandbox-api.fiuu.com',
        ]);
        Config::set('vendor.accounts.e2pay_production', [
            'merchant_id' => '',
            'verify_key' => '',
            'secret_key' => '',
            'extended_vcode' => '',
            'payment_base_url' => 'https://pay.fiuu.com',
            'api_base_url' => 'https://api.fiuu.com',
        ]);

        $e2payVendor = Vendor::where('code', VendorCode::E2PAY_FIUU->value)->firstOrFail();

        $response = $this->actingAs($this->superAdmin, 'sanctum')
            ->getJson('/api/v1/admin/vendor-accounts?vendorId='.$e2payVendor->id.'&environment=sandbox');

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.code', 'e2pay_sandbox')
            ->assertJsonPath('data.data.0.environment', 'sandbox')
            ->assertJsonMissingPath('data.data.0.isActive')
            ->assertJsonMissingPath('data.data.0.credentialsConfigured')
            ->assertJsonMissingPath('data.data.0.configuredCredentialKeys')
            ->assertJsonMissingPath('data.data.0.credentials');

        $this->assertStringNotContainsString('verify-secret-value', $response->getContent());
        $this->assertStringNotContainsString('secret-key-value', $response->getContent());

        // Filter by search
        $searchResponse = $this->actingAs($this->superAdmin, 'sanctum')
            ->getJson('/api/v1/admin/vendor-accounts?search=Simulator');

        $searchResponse->assertStatus(200)
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.code', 'simulator_sandbox')
            ->assertJsonMissingPath('data.data.0.isActive')
            ->assertJsonMissingPath('data.data.0.credentialsConfigured')
            ->assertJsonMissingPath('data.data.0.configuredCredentialKeys');
    }

    public function test_show_vendor_account_returns_non_secret_metadata_and_readiness(): void
    {
        Config::set('vendor.accounts.e2pay_production', [
            'merchant_id' => '',
            'verify_key' => '',
            'secret_key' => '',
            'payment_base_url' => 'https://pay.fiuu.com',
            'api_base_url' => 'https://api.fiuu.com',
        ]);

        $e2payProd = VendorAccount::where('code', 'e2pay_production')->firstOrFail();

        $response = $this->actingAs($this->superAdmin, 'sanctum')
            ->getJson('/api/v1/admin/vendor-accounts/'.$e2payProd->id);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $e2payProd->id)
            ->assertJsonPath('data.code', 'e2pay_production')
            ->assertJsonPath('data.environment', VendorEnvironment::PRODUCTION->value)
            ->assertJsonMissingPath('data.isActive')
            ->assertJsonMissingPath('data.credentialsConfigured')
            ->assertJsonMissingPath('data.configuredCredentialKeys')
            ->assertJsonMissingPath('data.credentials');
    }

    public function test_unauthenticated_user_cannot_list_or_view_vendor_accounts(): void
    {
        $account = VendorAccount::firstOrFail();

        $this->getJson('/api/v1/admin/vendor-accounts')
            ->assertStatus(401);

        $this->getJson('/api/v1/admin/vendor-accounts/'.$account->id)
            ->assertStatus(401);
    }

    public function test_removed_vendor_account_mutation_routes_return_404_or_405(): void
    {
        $account = VendorAccount::firstOrFail();

        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/v1/admin/vendor-accounts', [
                'vendorId' => $account->vendor_id,
                'name' => 'Should Not Work',
                'environment' => 'sandbox',
            ])
            ->assertStatus(405);

        $this->actingAs($this->superAdmin, 'sanctum')
            ->putJson('/api/v1/admin/vendor-accounts/'.$account->id, [
                'name' => 'Should Not Work',
            ])
            ->assertStatus(405);

        $this->actingAs($this->superAdmin, 'sanctum')
            ->putJson('/api/v1/admin/vendor-accounts/'.$account->id.'/status', [
                'isActive' => false,
            ])
            ->assertStatus(404);
    }
}
