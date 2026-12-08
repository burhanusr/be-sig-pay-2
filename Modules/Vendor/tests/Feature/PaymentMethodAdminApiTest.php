<?php

namespace Modules\Vendor\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Enums\UserRole;
use Modules\Auth\Models\User;
use Modules\Vendor\Database\Seeders\VendorDatabaseSeeder;
use Modules\Vendor\Models\PaymentMethod;
use Tests\TestCase;

class PaymentMethodAdminApiTest extends TestCase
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

    public function test_unauthenticated_and_inactive_users_cannot_list_payment_methods(): void
    {
        $this->getJson('/api/v1/admin/payment-methods')
            ->assertStatus(401)
            ->assertJsonPath('errorCode', 'UNAUTHENTICATED');

        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN, false));

        $this->getJson('/api/v1/admin/payment-methods')
            ->assertStatus(403)
            ->assertJsonPath('errorCode', 'FORBIDDEN');
    }

    public function test_admins_with_vendors_view_can_list_payment_methods_default_sorted_by_sort_order_with_channel_counts(): void
    {
        foreach ([UserRole::SUPER_ADMIN, UserRole::OPERATOR, UserRole::VIEWER] as $role) {
            Sanctum::actingAs($this->createUser($role));

            $response = $this->getJson('/api/v1/admin/payment-methods?perPage=10');

            $response->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('data.total', 7)
                ->assertJsonPath('data.data.0.code', 'VA')
                ->assertJsonPath('data.data.0.sortOrder', 1)
                ->assertJsonPath('data.data.0.paymentChannelsCount', 7)
                ->assertJsonPath('data.data.1.code', 'QRIS')
                ->assertJsonPath('data.data.1.paymentChannelsCount', 1)
                ->assertJsonPath('data.data.6.code', 'BNPL')
                ->assertJsonPath('data.data.6.paymentChannelsCount', 2)
                ->assertJsonStructure([
                    'success',
                    'message',
                    'data' => [
                        'data' => [
                            ['id', 'code', 'name', 'sortOrder', 'isActive', 'paymentChannelsCount', 'createdAt', 'updatedAt'],
                        ],
                    ],
                ]);
        }
    }

    public function test_list_payment_methods_supports_search_is_active_filter_and_sorting(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $bnpl = PaymentMethod::where('code', 'BNPL')->firstOrFail();
        $bnpl->update(['is_active' => false]);

        $this->getJson('/api/v1/admin/payment-methods?search=Wallet')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.code', 'EWALLET');

        $this->getJson('/api/v1/admin/payment-methods?isActive=0')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.code', 'BNPL')
            ->assertJsonPath('data.data.0.isActive', false);

        $this->getJson('/api/v1/admin/payment-methods?sortField=sortOrder&sortDirection=desc')
            ->assertOk()
            ->assertJsonPath('data.data.0.code', 'BNPL')
            ->assertJsonPath('data.data.6.code', 'VA');
    }

    public function test_list_payment_methods_validates_query_parameters(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $this->getJson('/api/v1/admin/payment-methods?perPage=999&sortField=invalid&sortDirection=up')
            ->assertStatus(422)
            ->assertJsonPath('errorCode', 'VALIDATION_ERROR');
    }

    public function test_payment_methods_are_read_only(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $va = PaymentMethod::where('code', 'VA')->firstOrFail();

        $this->putJson("/api/v1/admin/payment-methods/{$va->id}", [
            'name' => 'Bank Transfer (VA)',
            'sortOrder' => 10,
        ])->assertStatus(404);

        $this->putJson("/api/v1/admin/payment-methods/{$va->id}/status", [
            'isActive' => false,
        ])->assertStatus(404);

        $this->postJson('/api/v1/admin/payment-methods', [
            'code' => 'CRYPTO',
            'name' => 'Crypto',
        ])->assertStatus(405)
            ->assertJsonPath('errorCode', 'METHOD_NOT_ALLOWED');

        $this->deleteJson("/api/v1/admin/payment-methods/{$va->id}")
            ->assertStatus(404);
    }
}
