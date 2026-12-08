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

    public function test_vendor_channels_are_read_only(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $vendorChannel = VendorChannel::firstOrFail();

        $this->putJson("/api/v1/admin/vendor-channels/{$vendorChannel->id}", [
            'minAmount' => 25000,
            'maxAmount' => 50000000,
            'defaultExpiryMinutes' => 720,
            'supportsCancel' => true,
        ])->assertStatus(404);

        $this->putJson("/api/v1/admin/vendor-channels/{$vendorChannel->id}/status", [
            'isActive' => false,
        ])->assertStatus(404);

        $this->postJson('/api/v1/admin/vendor-channels', [
            'vendorChannelCode' => 'NEW_CHANNEL',
        ])->assertStatus(405)
            ->assertJsonPath('errorCode', 'METHOD_NOT_ALLOWED');

        $this->deleteJson("/api/v1/admin/vendor-channels/{$vendorChannel->id}")
            ->assertStatus(404);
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
