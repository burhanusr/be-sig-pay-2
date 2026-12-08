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

    public function test_super_admin_can_update_payment_channel_name_and_sort_order_while_code_and_payment_method_id_remain_immutable(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $vaBca = PaymentChannel::where('code', 'VA_BCA')->firstOrFail();
        $ewallet = PaymentMethod::where('code', 'EWALLET')->firstOrFail();
        $originalMethodId = $vaBca->payment_method_id;

        $this->putJson("/api/v1/admin/payment-channels/{$vaBca->id}", [
            'code' => 'HACKED_CHANNEL',
            'paymentMethodId' => $ewallet->id,
            'name' => 'Bank Central Asia VA',
            'sortOrder' => 15,
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $vaBca->id)
            ->assertJsonPath('data.code', 'VA_BCA')
            ->assertJsonPath('data.paymentMethodId', $originalMethodId)
            ->assertJsonPath('data.name', 'Bank Central Asia VA')
            ->assertJsonPath('data.sortOrder', 15);

        $vaBca->refresh();
        $this->assertSame('VA_BCA', $vaBca->code);
        $this->assertSame($originalMethodId, $vaBca->payment_method_id);
        $this->assertSame('Bank Central Asia VA', $vaBca->name);
        $this->assertSame(15, $vaBca->sort_order);
    }

    public function test_super_admin_can_toggle_payment_channel_status(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $vaBca = PaymentChannel::where('code', 'VA_BCA')->firstOrFail();

        $this->putJson("/api/v1/admin/payment-channels/{$vaBca->id}/status", ['isActive' => false])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $vaBca->id)
            ->assertJsonPath('data.isActive', false);

        $this->assertFalse($vaBca->fresh()->is_active);
    }

    public function test_operator_viewer_and_inactive_user_cannot_update_payment_channel_or_status(): void
    {
        $vaBca = PaymentChannel::where('code', 'VA_BCA')->firstOrFail();

        foreach ([
            $this->createUser(UserRole::OPERATOR),
            $this->createUser(UserRole::VIEWER),
            $this->createUser(UserRole::SUPER_ADMIN, false),
        ] as $user) {
            Sanctum::actingAs($user);

            $this->putJson("/api/v1/admin/payment-channels/{$vaBca->id}", [
                'name' => 'Unauthorized',
                'sortOrder' => 99,
            ])->assertStatus(403)
                ->assertJsonPath('errorCode', 'FORBIDDEN');

            $this->putJson("/api/v1/admin/payment-channels/{$vaBca->id}/status", [
                'isActive' => false,
            ])->assertStatus(403)
                ->assertJsonPath('errorCode', 'FORBIDDEN');
        }

        $vaBca->refresh();
        $this->assertSame('BCA Virtual Account', $vaBca->name);
        $this->assertTrue($vaBca->is_active);
    }

    public function test_update_payment_channel_validates_payload_and_returns_404_for_unknown_id(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $vaBca = PaymentChannel::where('code', 'VA_BCA')->firstOrFail();

        $this->putJson("/api/v1/admin/payment-channels/{$vaBca->id}", [
            'name' => '',
            'sortOrder' => -5,
        ])->assertStatus(422)
            ->assertJsonPath('errorCode', 'VALIDATION_ERROR');

        $this->putJson('/api/v1/admin/payment-channels/00000000-0000-0000-0000-000000000000', [
            'name' => 'Missing',
            'sortOrder' => 1,
        ])->assertStatus(404)
            ->assertJsonPath('errorCode', 'NOT_FOUND');

        $this->putJson('/api/v1/admin/payment-channels/00000000-0000-0000-0000-000000000000/status', [
            'isActive' => false,
        ])->assertStatus(404)
            ->assertJsonPath('errorCode', 'NOT_FOUND');
    }

    public function test_payment_channels_do_not_expose_post_or_delete_endpoints(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $vaBca = PaymentChannel::where('code', 'VA_BCA')->firstOrFail();

        $this->postJson('/api/v1/admin/payment-channels', [
            'code' => 'VA_NEW',
            'name' => 'New VA',
        ])->assertStatus(405)
            ->assertJsonPath('errorCode', 'METHOD_NOT_ALLOWED');

        $this->deleteJson("/api/v1/admin/payment-channels/{$vaBca->id}")
            ->assertStatus(405)
            ->assertJsonPath('errorCode', 'METHOD_NOT_ALLOWED');
    }
}
