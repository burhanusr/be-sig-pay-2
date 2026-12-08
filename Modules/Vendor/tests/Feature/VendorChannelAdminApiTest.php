<?php

namespace Modules\Vendor\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Enums\UserRole;
use Modules\Auth\Models\User;
use Modules\Vendor\Database\Seeders\VendorDatabaseSeeder;
use Modules\Vendor\Enums\VendorCode;
use Modules\Vendor\Models\PaymentChannel;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorChannel;
use Tests\TestCase;

class VendorChannelAdminApiTest extends TestCase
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

    public function test_unauthenticated_and_inactive_users_cannot_list_vendor_channels(): void
    {
        $this->getJson('/api/v1/admin/vendor-channels')
            ->assertStatus(401)
            ->assertJsonPath('errorCode', 'UNAUTHENTICATED');

        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN, false));

        $this->getJson('/api/v1/admin/vendor-channels')
            ->assertStatus(403)
            ->assertJsonPath('errorCode', 'FORBIDDEN');
    }

    public function test_admins_with_vendors_view_can_list_vendor_channels_with_parent_context(): void
    {
        foreach ([UserRole::SUPER_ADMIN, UserRole::OPERATOR, UserRole::VIEWER] as $role) {
            Sanctum::actingAs($this->createUser($role));

            $response = $this->getJson('/api/v1/admin/vendor-channels?perPage=50');

            $response->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('data.total', 40)
                ->assertJsonStructure([
                    'success',
                    'message',
                    'data' => [
                        'data' => [
                            [
                                'id',
                                'vendorId',
                                'paymentChannelId',
                                'vendorChannelCode',
                                'minAmount',
                                'maxAmount',
                                'defaultExpiryMinutes',
                                'supportsCancel',
                                'isActive',
                                'vendor' => ['id', 'code', 'name', 'isActive'],
                                'paymentChannel' => ['id', 'paymentMethodId', 'code', 'name', 'sortOrder', 'isActive'],
                                'createdAt',
                                'updatedAt',
                            ],
                        ],
                    ],
                ]);
        }
    }

    public function test_list_vendor_channels_supports_filtering_searching_and_sorting(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::VIEWER));

        $e2pay = Vendor::where('code', VendorCode::E2PAY_FIUU->value)->firstOrFail();
        $vaBca = PaymentChannel::where('code', 'VA_BCA')->firstOrFail();

        $this->getJson("/api/v1/admin/vendor-channels?vendorId={$e2pay->id}&perPage=50")
            ->assertOk()
            ->assertJsonPath('data.total', 20);

        $this->getJson("/api/v1/admin/vendor-channels?paymentChannelId={$vaBca->id}")
            ->assertOk()
            ->assertJsonPath('data.total', 2);

        $this->getJson("/api/v1/admin/vendor-channels?vendorId={$e2pay->id}&isActive=0")
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.vendorChannelCode', 'credit');

        $this->getJson('/api/v1/admin/vendor-channels?search=E2PAY_BCA_VA')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.vendorChannelCode', 'E2PAY_BCA_VA');

        $this->getJson("/api/v1/admin/vendor-channels?vendorId={$e2pay->id}&sortField=vendorChannelCode&sortDirection=asc")
            ->assertOk()
            ->assertJsonPath('data.data.0.vendorChannelCode', 'E2PAY_ALFAMART');
    }

    public function test_super_admin_can_update_operational_fields_while_identifiers_remain_immutable(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $e2pay = Vendor::where('code', VendorCode::E2PAY_FIUU->value)->firstOrFail();
        $simulator = Vendor::where('code', VendorCode::SIMULATOR->value)->firstOrFail();
        $vaBca = PaymentChannel::where('code', 'VA_BCA')->firstOrFail();
        $qris = PaymentChannel::where('code', 'QRIS')->firstOrFail();

        $vendorChannel = VendorChannel::where('vendor_id', $e2pay->id)
            ->where('payment_channel_id', $vaBca->id)
            ->firstOrFail();

        $this->putJson("/api/v1/admin/vendor-channels/{$vendorChannel->id}", [
            'vendorId' => $simulator->id,
            'paymentChannelId' => $qris->id,
            'vendorChannelCode' => 'HACKED_CODE',
            'minAmount' => 25000,
            'maxAmount' => 50000000,
            'defaultExpiryMinutes' => 720,
            'supportsCancel' => true,
        ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.vendorId', $e2pay->id)
            ->assertJsonPath('data.paymentChannelId', $vaBca->id)
            ->assertJsonPath('data.vendorChannelCode', 'E2PAY_BCA_VA')
            ->assertJsonPath('data.minAmount', 25000)
            ->assertJsonPath('data.maxAmount', 50000000)
            ->assertJsonPath('data.defaultExpiryMinutes', 720)
            ->assertJsonPath('data.supportsCancel', true);
    }

    public function test_update_vendor_channel_validates_max_amount_gte_min_amount(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $vendorChannel = VendorChannel::firstOrFail();

        $this->putJson("/api/v1/admin/vendor-channels/{$vendorChannel->id}", [
            'minAmount' => 50000,
            'maxAmount' => 10000,
            'defaultExpiryMinutes' => 60,
            'supportsCancel' => false,
        ])
            ->assertStatus(422)
            ->assertJsonPath('errorCode', 'VALIDATION_ERROR');

        $this->putJson("/api/v1/admin/vendor-channels/{$vendorChannel->id}", [
            'minAmount' => 50000,
            'maxAmount' => null,
            'defaultExpiryMinutes' => 60,
            'supportsCancel' => false,
        ])
            ->assertOk()
            ->assertJsonPath('data.minAmount', 50000)
            ->assertJsonPath('data.maxAmount', null);
    }

    public function test_super_admin_can_toggle_vendor_channel_status(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $vendorChannel = VendorChannel::where('is_active', true)->firstOrFail();

        $this->putJson("/api/v1/admin/vendor-channels/{$vendorChannel->id}/status", [
            'isActive' => false,
        ])
            ->assertOk()
            ->assertJsonPath('data.isActive', false);

        $this->assertFalse($vendorChannel->fresh()->is_active);
    }

    public function test_operator_and_viewer_cannot_mutate_vendor_channels(): void
    {
        $vendorChannel = VendorChannel::firstOrFail();

        foreach ([UserRole::OPERATOR, UserRole::VIEWER] as $role) {
            Sanctum::actingAs($this->createUser($role));

            $this->putJson("/api/v1/admin/vendor-channels/{$vendorChannel->id}", [
                'minAmount' => 10000,
                'maxAmount' => 100000,
                'defaultExpiryMinutes' => 60,
                'supportsCancel' => false,
            ])
                ->assertStatus(403)
                ->assertJsonPath('errorCode', 'FORBIDDEN');

            $this->putJson("/api/v1/admin/vendor-channels/{$vendorChannel->id}/status", [
                'isActive' => false,
            ])
                ->assertStatus(403)
                ->assertJsonPath('errorCode', 'FORBIDDEN');
        }
    }

    public function test_payment_channels_index_includes_vendor_channel_summaries(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::VIEWER));

        $this->getJson('/api/v1/admin/payment-channels?search=VA_BCA')
            ->assertOk()
            ->assertJsonCount(2, 'data.data.0.vendorChannels')
            ->assertJsonStructure([
                'data' => [
                    'data' => [
                        [
                            'vendorChannels' => [
                                [
                                    'id',
                                    'vendorId',
                                    'vendorChannelCode',
                                    'isActive',
                                ],
                            ],
                        ],
                    ],
                ],
            ]);
    }
}
