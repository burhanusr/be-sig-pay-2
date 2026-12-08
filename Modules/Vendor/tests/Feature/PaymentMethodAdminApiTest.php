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

    public function test_super_admin_can_update_payment_method_name_and_sort_order_while_code_remains_immutable(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $va = PaymentMethod::where('code', 'VA')->firstOrFail();

        $this->putJson("/api/v1/admin/payment-methods/{$va->id}", [
            'code' => 'HACKED_CODE',
            'name' => 'Bank Transfer (VA)',
            'sortOrder' => 10,
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $va->id)
            ->assertJsonPath('data.code', 'VA')
            ->assertJsonPath('data.name', 'Bank Transfer (VA)')
            ->assertJsonPath('data.sortOrder', 10);

        $va->refresh();
        $this->assertSame('VA', $va->code);
        $this->assertSame('Bank Transfer (VA)', $va->name);
        $this->assertSame(10, $va->sort_order);
    }

    public function test_super_admin_can_toggle_payment_method_status(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $card = PaymentMethod::where('code', 'CARD')->firstOrFail();

        $this->putJson("/api/v1/admin/payment-methods/{$card->id}/status", ['isActive' => false])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $card->id)
            ->assertJsonPath('data.isActive', false);

        $this->assertFalse($card->fresh()->is_active);
    }

    public function test_operator_viewer_and_inactive_user_cannot_update_payment_method_or_status(): void
    {
        $va = PaymentMethod::where('code', 'VA')->firstOrFail();

        foreach ([
            $this->createUser(UserRole::OPERATOR),
            $this->createUser(UserRole::VIEWER),
            $this->createUser(UserRole::SUPER_ADMIN, false),
        ] as $user) {
            Sanctum::actingAs($user);

            $this->putJson("/api/v1/admin/payment-methods/{$va->id}", [
                'name' => 'Unauthorized',
                'sortOrder' => 99,
            ])->assertStatus(403)
                ->assertJsonPath('errorCode', 'FORBIDDEN');

            $this->putJson("/api/v1/admin/payment-methods/{$va->id}/status", [
                'isActive' => false,
            ])->assertStatus(403)
                ->assertJsonPath('errorCode', 'FORBIDDEN');
        }

        $va->refresh();
        $this->assertSame('Virtual Account', $va->name);
        $this->assertTrue($va->is_active);
    }

    public function test_update_payment_method_validates_payload_and_returns_404_for_unknown_id(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $va = PaymentMethod::where('code', 'VA')->firstOrFail();

        $this->putJson("/api/v1/admin/payment-methods/{$va->id}", [
            'name' => '',
            'sortOrder' => -1,
        ])->assertStatus(422)
            ->assertJsonPath('errorCode', 'VALIDATION_ERROR');

        $this->putJson('/api/v1/admin/payment-methods/00000000-0000-0000-0000-000000000000', [
            'name' => 'Missing',
            'sortOrder' => 1,
        ])->assertStatus(404)
            ->assertJsonPath('errorCode', 'NOT_FOUND');

        $this->putJson('/api/v1/admin/payment-methods/00000000-0000-0000-0000-000000000000/status', [
            'isActive' => false,
        ])->assertStatus(404)
            ->assertJsonPath('errorCode', 'NOT_FOUND');
    }

    public function test_payment_methods_do_not_expose_post_or_delete_endpoints(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $va = PaymentMethod::where('code', 'VA')->firstOrFail();

        $this->postJson('/api/v1/admin/payment-methods', [
            'code' => 'CRYPTO',
            'name' => 'Crypto',
        ])->assertStatus(405)
            ->assertJsonPath('errorCode', 'METHOD_NOT_ALLOWED');

        $this->deleteJson("/api/v1/admin/payment-methods/{$va->id}")
            ->assertStatus(405)
            ->assertJsonPath('errorCode', 'METHOD_NOT_ALLOWED');
    }
}
