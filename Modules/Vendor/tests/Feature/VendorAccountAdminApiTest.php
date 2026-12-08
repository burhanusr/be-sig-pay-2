<?php

namespace Modules\Vendor\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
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

    public function test_super_admin_can_create_multiple_e2pay_accounts_with_encrypted_credentials_and_secret_free_response(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $e2payVendor = Vendor::where('code', VendorCode::E2PAY_FIUU->value)->firstOrFail();

        $firstResponse = $this->postJson('/api/v1/admin/vendor-accounts', [
            'vendorId' => $e2payVendor->id,
            'name' => 'E2Pay Lab Sandbox A',
            'environment' => VendorEnvironment::SANDBOX->value,
            'credentials' => [
                'merchantId' => 'MID-LAB-001',
                'verifyKey' => 'verify-secret-key-001',
                'secretKey' => 'super-secret-key-001',
                'paymentBaseUrl' => 'https://sandbox-payment.fiuu.com',
                'apiBaseUrl' => 'https://sandbox-api.fiuu.com',
                'extendedVcode' => true,
            ],
            'isActive' => true,
        ]);

        $firstResponse->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.vendorId', $e2payVendor->id)
            ->assertJsonPath('data.name', 'E2Pay Lab Sandbox A')
            ->assertJsonPath('data.environment', 'sandbox')
            ->assertJsonPath('data.isActive', true)
            ->assertJsonPath('data.vendor.code', 'e2pay_fiuu')
            ->assertJsonPath('data.configuredCredentialKeys', ['apiBaseUrl', 'extendedVcode', 'merchantId', 'paymentBaseUrl', 'secretKey', 'verifyKey'])
            ->assertJsonMissingPath('data.credentials');

        $this->assertStringNotContainsString('super-secret-key-001', $firstResponse->getContent());
        $this->assertStringNotContainsString('verify-secret-key-001', $firstResponse->getContent());

        $accountId = $firstResponse->json('data.id');
        $rawCredentials = DB::table('vendor_accounts')->where('id', $accountId)->value('credentials');

        $this->assertIsString($rawCredentials);
        $this->assertStringNotContainsString('super-secret-key-001', $rawCredentials);
        $this->assertStringNotContainsString('MID-LAB-001', $rawCredentials);

        $storedAccount = VendorAccount::findOrFail($accountId);
        $this->assertSame('MID-LAB-001', $storedAccount->credentials['merchantId']);
        $this->assertSame('verify-secret-key-001', $storedAccount->credentials['verifyKey']);
        $this->assertSame('super-secret-key-001', $storedAccount->credentials['secretKey']);

        // Second account under the same vendor and environment is allowed
        $secondResponse = $this->postJson('/api/v1/admin/vendor-accounts', [
            'vendorId' => $e2payVendor->id,
            'name' => 'E2Pay Lab Sandbox B',
            'environment' => VendorEnvironment::SANDBOX->value,
            'credentials' => [
                'merchantId' => 'MID-LAB-002',
                'verifyKey' => 'verify-secret-key-002',
                'secretKey' => 'super-secret-key-002',
            ],
        ]);

        $secondResponse->assertStatus(201)
            ->assertJsonPath('data.name', 'E2Pay Lab Sandbox B')
            ->assertJsonPath('data.configuredCredentialKeys', ['merchantId', 'secretKey', 'verifyKey']);
    }

    public function test_super_admin_can_create_simulator_sandbox_account_with_optional_webhook_secret(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $simulatorVendor = Vendor::where('code', VendorCode::SIMULATOR->value)->firstOrFail();

        $response = $this->postJson('/api/v1/admin/vendor-accounts', [
            'vendorId' => $simulatorVendor->id,
            'name' => 'Simulator QA Account',
            'environment' => VendorEnvironment::SANDBOX->value,
            'credentials' => [
                'webhookSecret' => 'sim-webhook-secret-123',
            ],
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.name', 'Simulator QA Account')
            ->assertJsonPath('data.configuredCredentialKeys', ['webhookSecret'])
            ->assertJsonMissingPath('data.credentials');

        $this->assertStringNotContainsString('sim-webhook-secret-123', $response->getContent());
    }

    public function test_creating_e2pay_account_validates_required_credentials_and_base_url(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $e2payVendor = Vendor::where('code', VendorCode::E2PAY_FIUU->value)->firstOrFail();

        $missingResponse = $this->postJson('/api/v1/admin/vendor-accounts', [
            'vendorId' => $e2payVendor->id,
            'name' => 'E2Pay Incomplete',
            'environment' => VendorEnvironment::SANDBOX->value,
            'credentials' => [
                'merchantId' => 'MID-ONLY',
                'paymentBaseUrl' => 'not-a-valid-url',
                'apiBaseUrl' => 'also-not-a-url',
                'extendedVcode' => 'not-a-boolean',
            ],
        ]);

        $missingResponse->assertStatus(422)
            ->assertJsonPath('errorCode', 'VALIDATION_ERROR');

        $errorFields = array_column($missingResponse->json('validationErrors'), 'field');
        $this->assertContains('credentials.verifyKey', $errorFields);
        $this->assertContains('credentials.secretKey', $errorFields);
        $this->assertContains('credentials.paymentBaseUrl', $errorFields);
        $this->assertContains('credentials.apiBaseUrl', $errorFields);
        $this->assertContains('credentials.extendedVcode', $errorFields);
    }

    public function test_creating_simulator_account_in_production_is_rejected(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $simulatorVendor = Vendor::where('code', VendorCode::SIMULATOR->value)->firstOrFail();

        $response = $this->postJson('/api/v1/admin/vendor-accounts', [
            'vendorId' => $simulatorVendor->id,
            'name' => 'Simulator Production Attempt',
            'environment' => VendorEnvironment::PRODUCTION->value,
            'credentials' => [],
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('errorCode', 'SIMULATOR_PRODUCTION_FORBIDDEN');
    }

    public function test_non_super_admin_cannot_create_vendor_account(): void
    {
        $simulatorVendor = Vendor::where('code', VendorCode::SIMULATOR->value)->firstOrFail();

        foreach ([UserRole::OPERATOR, UserRole::VIEWER] as $role) {
            Sanctum::actingAs($this->createUser($role));

            $response = $this->postJson('/api/v1/admin/vendor-accounts', [
                'vendorId' => $simulatorVendor->id,
                'name' => 'Unauthorized Account',
                'environment' => VendorEnvironment::SANDBOX->value,
                'credentials' => [],
            ]);

            $response->assertStatus(403)
                ->assertJsonPath('errorCode', 'FORBIDDEN');
        }
    }

    public function test_users_with_vendors_view_can_list_and_filter_vendor_accounts_without_secret_leakage(): void
    {
        $e2payVendor = Vendor::where('code', VendorCode::E2PAY_FIUU->value)->firstOrFail();

        $e2payProdAccount = VendorAccount::create([
            'vendor_id' => $e2payVendor->id,
            'name' => 'E2Pay Prod Main',
            'environment' => VendorEnvironment::PRODUCTION,
            'credentials' => [
                'merchantId' => 'MID-PROD-1',
                'verifyKey' => 'prod-verify-secret',
                'secretKey' => 'prod-secret-value',
            ],
            'is_active' => false,
        ]);

        foreach ([UserRole::SUPER_ADMIN, UserRole::OPERATOR, UserRole::VIEWER] as $role) {
            Sanctum::actingAs($this->createUser($role));

            $listResponse = $this->getJson('/api/v1/admin/vendor-accounts?vendorId='.$e2payVendor->id.'&environment=production&isActive=0&search=Prod&sortField=name&sortDirection=asc&perPage=10&page=1');

            $listResponse->assertStatus(200)
                ->assertJsonPath('success', true)
                ->assertJsonCount(1, 'data.data')
                ->assertJsonPath('data.data.0.id', $e2payProdAccount->id)
                ->assertJsonPath('data.data.0.vendor.code', 'e2pay_fiuu')
                ->assertJsonPath('data.data.0.configuredCredentialKeys', ['merchantId', 'secretKey', 'verifyKey'])
                ->assertJsonMissingPath('data.data.0.credentials');

            $this->assertStringNotContainsString('prod-secret-value', $listResponse->getContent());
            $this->assertStringNotContainsString('prod-verify-secret', $listResponse->getContent());

            $showResponse = $this->getJson("/api/v1/admin/vendor-accounts/{$e2payProdAccount->id}");

            $showResponse->assertStatus(200)
                ->assertJsonPath('data.id', $e2payProdAccount->id)
                ->assertJsonPath('data.vendor.code', 'e2pay_fiuu')
                ->assertJsonPath('data.configuredCredentialKeys', ['merchantId', 'secretKey', 'verifyKey'])
                ->assertJsonMissingPath('data.credentials');

            $this->assertStringNotContainsString('prod-secret-value', $showResponse->getContent());
        }
    }

    public function test_updating_vendor_account_partially_merges_credentials_and_rejects_empty_required_keys_or_immutable_fields(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $e2payVendor = Vendor::where('code', VendorCode::E2PAY_FIUU->value)->firstOrFail();
        $simulatorVendor = Vendor::where('code', VendorCode::SIMULATOR->value)->firstOrFail();

        $account = VendorAccount::create([
            'vendor_id' => $e2payVendor->id,
            'name' => 'E2Pay Original',
            'environment' => VendorEnvironment::SANDBOX,
            'credentials' => [
                'merchantId' => 'MID-ORIG',
                'verifyKey' => 'verify-orig',
                'secretKey' => 'secret-orig',
            ],
            'is_active' => true,
        ]);

        // Reject attempts to change vendorId or environment
        $immutableResponse = $this->putJson("/api/v1/admin/vendor-accounts/{$account->id}", [
            'vendorId' => $simulatorVendor->id,
            'environment' => VendorEnvironment::PRODUCTION->value,
            'name' => 'Attempt Change',
        ]);

        $immutableResponse->assertStatus(422)
            ->assertJsonPath('errorCode', 'VALIDATION_ERROR');

        $immutableFields = array_column($immutableResponse->json('validationErrors'), 'field');
        $this->assertContains('vendorId', $immutableFields);
        $this->assertContains('environment', $immutableFields);

        // Reject empty/null overwrite of required vendor keys
        $emptyRequiredResponse = $this->putJson("/api/v1/admin/vendor-accounts/{$account->id}", [
            'name' => 'E2Pay Empty Key',
            'credentials' => [
                'secretKey' => '',
                'verifyKey' => null,
            ],
        ]);

        $emptyRequiredResponse->assertStatus(422)
            ->assertJsonPath('errorCode', 'VALIDATION_ERROR');

        $emptyFields = array_column($emptyRequiredResponse->json('validationErrors'), 'field');
        $this->assertContains('credentials.secretKey', $emptyFields);
        $this->assertContains('credentials.verifyKey', $emptyFields);

        // Partial merge preserves omitted secrets and updates provided keys
        $mergeResponse = $this->putJson("/api/v1/admin/vendor-accounts/{$account->id}", [
            'name' => 'E2Pay Renamed',
            'credentials' => [
                'merchantId' => 'MID-UPDATED',
                'paymentBaseUrl' => 'https://sandbox-payment-alt.fiuu.com',
                'apiBaseUrl' => 'https://sandbox-api-alt.fiuu.com',
                'extendedVcode' => true,
            ],
        ]);

        $mergeResponse->assertStatus(200)
            ->assertJsonPath('data.name', 'E2Pay Renamed')
            ->assertJsonPath('data.configuredCredentialKeys', ['apiBaseUrl', 'extendedVcode', 'merchantId', 'paymentBaseUrl', 'secretKey', 'verifyKey'])
            ->assertJsonMissingPath('data.credentials');

        $account->refresh();
        $this->assertSame('MID-UPDATED', $account->credentials['merchantId']);
        $this->assertSame('verify-orig', $account->credentials['verifyKey']);
        $this->assertSame('secret-orig', $account->credentials['secretKey']);
        $this->assertSame('https://sandbox-payment-alt.fiuu.com', $account->credentials['paymentBaseUrl']);
        $this->assertSame('https://sandbox-api-alt.fiuu.com', $account->credentials['apiBaseUrl']);
        $this->assertTrue($account->credentials['extendedVcode']);
        $this->assertSame($e2payVendor->id, $account->vendor_id);
        $this->assertSame(VendorEnvironment::SANDBOX, $account->environment);
    }

    public function test_non_super_admin_cannot_update_vendor_account(): void
    {
        $account = VendorAccount::firstOrFail();

        foreach ([UserRole::OPERATOR, UserRole::VIEWER] as $role) {
            Sanctum::actingAs($this->createUser($role));

            $this->putJson("/api/v1/admin/vendor-accounts/{$account->id}", [
                'name' => 'Blocked Rename',
            ])->assertStatus(403)
                ->assertJsonPath('errorCode', 'FORBIDDEN');
        }
    }

    public function test_super_admin_can_toggle_vendor_account_status_and_non_super_admin_receives_403(): void
    {
        $account = VendorAccount::firstOrFail();
        $this->assertTrue($account->is_active);

        foreach ([UserRole::OPERATOR, UserRole::VIEWER] as $role) {
            Sanctum::actingAs($this->createUser($role));

            $this->putJson("/api/v1/admin/vendor-accounts/{$account->id}/status", [
                'isActive' => false,
            ])->assertStatus(403)
                ->assertJsonPath('errorCode', 'FORBIDDEN');
        }

        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $deactivateResponse = $this->putJson("/api/v1/admin/vendor-accounts/{$account->id}/status", [
            'isActive' => false,
        ]);

        $deactivateResponse->assertStatus(200)
            ->assertJsonPath('data.id', $account->id)
            ->assertJsonPath('data.isActive', false);

        $this->assertFalse($account->fresh()->is_active);

        $reactivateResponse = $this->putJson("/api/v1/admin/vendor-accounts/{$account->id}/status", [
            'isActive' => true,
        ]);

        $reactivateResponse->assertStatus(200)
            ->assertJsonPath('data.isActive', true);

        $this->assertTrue($account->fresh()->is_active);
    }
}
