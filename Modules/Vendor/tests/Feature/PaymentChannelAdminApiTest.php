<?php

namespace Modules\Vendor\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Enums\UserRole;
use Modules\Auth\Models\User;
use Modules\Vendor\Database\Seeders\VendorDatabaseSeeder;
use Modules\Vendor\Models\PaymentChannel;
use Modules\Vendor\Models\PaymentMethod;
use Tests\TestCase;

class PaymentChannelAdminApiTest extends TestCase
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

    public function test_unauthenticated_and_inactive_users_cannot_list_payment_channels(): void
    {
        $this->getJson('/api/v1/admin/payment-channels')
            ->assertStatus(401)
            ->assertJsonPath('errorCode', 'UNAUTHENTICATED');

        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN, false));

        $this->getJson('/api/v1/admin/payment-channels')
            ->assertStatus(403)
            ->assertJsonPath('errorCode', 'FORBIDDEN');
    }

    public function test_admins_with_vendors_view_can_list_payment_channels_with_parent_payment_method(): void
    {
        foreach ([UserRole::SUPER_ADMIN, UserRole::OPERATOR, UserRole::VIEWER] as $role) {
            Sanctum::actingAs($this->createUser($role));

            $response = $this->getJson('/api/v1/admin/payment-channels?perPage=25');

            $response->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('data.total', 20)
                ->assertJsonStructure([
                    'success',
                    'message',
                    'data' => [
                        'data' => [
                            [
                                'id',
                                'paymentMethodId',
                                'code',
                                'name',
                                'sortOrder',
                                'isActive',
                                'paymentMethod' => ['id', 'code', 'name', 'sortOrder', 'isActive'],
                                'createdAt',
                                'updatedAt',
                            ],
                        ],
                    ],
                ]);
        }
    }

    public function test_list_payment_channels_supports_payment_method_id_is_active_search_and_sorting(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $ewallet = PaymentMethod::where('code', 'EWALLET')->firstOrFail();
        $ovo = PaymentChannel::where('code', 'EWALLET_OVO')->firstOrFail();
        $ovo->update(['is_active' => false]);

        $this->getJson("/api/v1/admin/payment-channels?paymentMethodId={$ewallet->id}")
            ->assertOk()
            ->assertJsonPath('data.total', 5)
            ->assertJsonPath('data.data.0.code', 'EWALLET_OVO')
            ->assertJsonPath('data.data.0.paymentMethod.code', 'EWALLET');

        $this->getJson('/api/v1/admin/payment-channels?isActive=0')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.code', 'EWALLET_OVO')
            ->assertJsonPath('data.data.0.isActive', false);

        $this->getJson('/api/v1/admin/payment-channels?search=Alfamart')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.code', 'OTC_ALFAMART');

        $this->getJson("/api/v1/admin/payment-channels?paymentMethodId={$ewallet->id}&sortField=sortOrder&sortDirection=desc")
            ->assertOk()
            ->assertJsonPath('data.data.0.code', 'EWALLET_LINKAJA')
            ->assertJsonPath('data.data.4.code', 'EWALLET_OVO');
    }

    public function test_list_payment_channels_validates_query_parameters(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $this->getJson('/api/v1/admin/payment-channels?paymentMethodId=not-a-uuid&perPage=999&sortField=invalid&sortDirection=sideways')
            ->assertStatus(422)
            ->assertJsonPath('errorCode', 'VALIDATION_ERROR');
    }

    public function test_payment_channels_are_read_only(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $vaBca = PaymentChannel::where('code', 'VA_BCA')->firstOrFail();

        $this->putJson("/api/v1/admin/payment-channels/{$vaBca->id}", [
            'name' => 'Bank Central Asia VA',
            'sortOrder' => 15,
        ])->assertStatus(404);

        $this->putJson("/api/v1/admin/payment-channels/{$vaBca->id}/status", [
            'isActive' => false,
        ])->assertStatus(404);

        $this->postJson('/api/v1/admin/payment-channels', [
            'code' => 'VA_NEW',
            'name' => 'New VA',
        ])->assertStatus(405)
            ->assertJsonPath('errorCode', 'METHOD_NOT_ALLOWED');

        $this->deleteJson("/api/v1/admin/payment-channels/{$vaBca->id}")
            ->assertStatus(404);
    }
}
