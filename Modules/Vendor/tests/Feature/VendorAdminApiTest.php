<?php

namespace Modules\Vendor\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Enums\UserRole;
use Modules\Auth\Models\User;
use Modules\Vendor\Database\Seeders\VendorDatabaseSeeder;
use Modules\Vendor\Enums\VendorCode;
use Modules\Vendor\Models\Vendor;
use Tests\TestCase;

class VendorAdminApiTest extends TestCase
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

    public function test_unauthenticated_user_cannot_list_vendors(): void
    {
        $response = $this->getJson('/api/v1/admin/vendors');

        $response->assertStatus(401)
            ->assertJsonPath('errorCode', 'UNAUTHENTICATED');
    }

    public function test_inactive_user_cannot_list_vendors(): void
    {
        $inactiveAdmin = $this->createUser(UserRole::SUPER_ADMIN, false);
        Sanctum::actingAs($inactiveAdmin);

        $response = $this->getJson('/api/v1/admin/vendors');

        $response->assertStatus(403)
            ->assertJsonPath('errorCode', 'FORBIDDEN');
    }

    public function test_super_admin_operator_and_viewer_can_list_vendors_with_camel_case_envelope(): void
    {
        foreach ([UserRole::SUPER_ADMIN, UserRole::OPERATOR, UserRole::VIEWER] as $role) {
            Sanctum::actingAs($this->createUser($role));

            $response = $this->getJson('/api/v1/admin/vendors?page=1&perPage=10&sortField=code&sortDirection=asc');

            $response->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('data.total', 2)
                ->assertJsonPath('data.current_page', 1)
                ->assertJsonPath('data.per_page', 10)
                ->assertJsonPath('data.data.0.code', VendorCode::E2PAY_FIUU->value)
                ->assertJsonPath('data.data.0.name', 'E2Pay / Fiuu')
                ->assertJsonPath('data.data.0.isActive', true)
                ->assertJsonPath('data.data.1.code', VendorCode::SIMULATOR->value)
                ->assertJsonPath('data.data.1.name', 'SIG Pay Simulator')
                ->assertJsonPath('data.data.1.isActive', true)
                ->assertJsonStructure([
                    'success',
                    'message',
                    'data' => [
                        'data' => [
                            ['id', 'code', 'name', 'isActive', 'createdAt', 'updatedAt'],
                        ],
                    ],
                ]);
        }
    }

    public function test_list_vendors_supports_search_is_active_filter_and_sorting(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $simulator = Vendor::where('code', VendorCode::SIMULATOR->value)->firstOrFail();
        $simulator->update(['is_active' => false]);

        $this->getJson('/api/v1/admin/vendors?search=Fiuu')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.code', VendorCode::E2PAY_FIUU->value);

        $this->getJson('/api/v1/admin/vendors?isActive=0')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.code', VendorCode::SIMULATOR->value)
            ->assertJsonPath('data.data.0.isActive', false);

        $this->getJson('/api/v1/admin/vendors?sortField=name&sortDirection=desc')
            ->assertOk()
            ->assertJsonPath('data.data.0.code', VendorCode::SIMULATOR->value)
            ->assertJsonPath('data.data.1.code', VendorCode::E2PAY_FIUU->value);
    }

    public function test_list_vendors_validates_query_parameters(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $this->getJson('/api/v1/admin/vendors?perPage=999&sortField=invalid&sortDirection=sideways')
            ->assertStatus(422)
            ->assertJsonPath('errorCode', 'VALIDATION_ERROR');
    }

    public function test_admin_can_view_single_vendor_detail(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::VIEWER));

        $simulator = Vendor::where('code', VendorCode::SIMULATOR->value)->firstOrFail();

        $this->getJson("/api/v1/admin/vendors/{$simulator->id}")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $simulator->id)
            ->assertJsonPath('data.code', VendorCode::SIMULATOR->value)
            ->assertJsonPath('data.name', 'SIG Pay Simulator')
            ->assertJsonPath('data.isActive', true)
            ->assertJsonPath('data.vendorAccountsCount', $simulator->vendorAccounts()->count())
            ->assertJsonPath('data.vendorChannelsCount', $simulator->vendorChannels()->count())
            ->assertJsonCount($simulator->vendorChannels()->count(), 'data.vendorChannels')
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'id',
                    'code',
                    'name',
                    'isActive',
                    'vendorAccountsCount',
                    'vendorChannelsCount',
                    'vendorChannels',
                    'createdAt',
                    'updatedAt',
                ],
            ]);
    }

    public function test_show_vendor_returns_404_not_found_for_unknown_id(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $this->getJson('/api/v1/admin/vendors/00000000-0000-0000-0000-000000000000')
            ->assertStatus(404)
            ->assertJsonPath('errorCode', 'NOT_FOUND');
    }

    public function test_super_admin_can_toggle_vendor_kill_switch_status(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $e2payFiuu = Vendor::where('code', VendorCode::E2PAY_FIUU->value)->firstOrFail();

        $this->putJson("/api/v1/admin/vendors/{$e2payFiuu->id}/status", ['isActive' => false])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $e2payFiuu->id)
            ->assertJsonPath('data.isActive', false);

        $this->assertFalse($e2payFiuu->fresh()->is_active);

        $this->putJson("/api/v1/admin/vendors/{$e2payFiuu->id}/status", ['isActive' => true])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.isActive', true);

        $this->assertTrue($e2payFiuu->fresh()->is_active);
    }

    public function test_operator_viewer_and_inactive_user_cannot_toggle_vendor_status(): void
    {
        $simulator = Vendor::where('code', VendorCode::SIMULATOR->value)->firstOrFail();

        foreach ([
            $this->createUser(UserRole::OPERATOR),
            $this->createUser(UserRole::VIEWER),
            $this->createUser(UserRole::SUPER_ADMIN, false),
        ] as $user) {
            Sanctum::actingAs($user);

            $this->putJson("/api/v1/admin/vendors/{$simulator->id}/status", ['isActive' => false])
                ->assertStatus(403)
                ->assertJsonPath('errorCode', 'FORBIDDEN');
        }

        $this->assertTrue($simulator->fresh()->is_active);
    }

    public function test_update_vendor_status_validates_payload_and_returns_404_for_unknown_id(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $simulator = Vendor::where('code', VendorCode::SIMULATOR->value)->firstOrFail();

        $this->putJson("/api/v1/admin/vendors/{$simulator->id}/status", [])
            ->assertStatus(422)
            ->assertJsonPath('errorCode', 'VALIDATION_ERROR');

        $this->putJson('/api/v1/admin/vendors/00000000-0000-0000-0000-000000000000/status', ['isActive' => false])
            ->assertStatus(404)
            ->assertJsonPath('errorCode', 'NOT_FOUND');
    }

    public function test_master_vendor_registry_does_not_expose_post_or_delete_endpoints(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $simulator = Vendor::where('code', VendorCode::SIMULATOR->value)->firstOrFail();

        $this->postJson('/api/v1/admin/vendors', [
            'code' => 'midtrans',
            'name' => 'Midtrans',
        ])->assertStatus(405)
            ->assertJsonPath('errorCode', 'METHOD_NOT_ALLOWED');

        $this->deleteJson("/api/v1/admin/vendors/{$simulator->id}")
            ->assertStatus(405)
            ->assertJsonPath('errorCode', 'METHOD_NOT_ALLOWED');
    }
}
