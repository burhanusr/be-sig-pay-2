<?php

namespace Modules\Gateway\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Enums\UserRole;
use Modules\Auth\Models\User;
use Modules\Gateway\Database\Seeders\GatewayDatabaseSeeder;
use Modules\Gateway\Models\PaymentChannel;
use Modules\Gateway\Models\PaymentGateway;
use Tests\TestCase;

class PaymentChannelAdminApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(GatewayDatabaseSeeder::class);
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

    public function test_admins_with_gateways_view_can_list_and_filter_payment_channels(): void
    {
        $gateway = PaymentGateway::where('code', 'e2pay')->firstOrFail();

        foreach ([UserRole::SUPER_ADMIN, UserRole::OPERATOR, UserRole::VIEWER] as $role) {
            Sanctum::actingAs($this->createUser($role));

            $this->getJson('/api/v1/admin/payment-channels?perPage=25')
                ->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('data.meta.total', 20);
        }

        Sanctum::actingAs(User::where('email', 'super_admin@sigpay.id')->firstOrFail());

        $this->getJson("/api/v1/admin/payment-channels?paymentGatewayId={$gateway->id}&category=VA")
            ->assertOk()
            ->assertJsonPath('data.meta.total', 7)
            ->assertJsonPath('data.data.0.code', 'E2PAY_BCA_VA');

        $this->getJson('/api/v1/admin/payment-channels?isActive=0')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.data.0.code', 'credit');

        $this->getJson('/api/v1/admin/payment-channels?search=Alfamart')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.data.0.code', 'E2PAY_ALFAMART');
    }

    public function test_only_super_admin_can_toggle_payment_channel_status(): void
    {
        $credit = PaymentChannel::where('code', 'credit')->firstOrFail();

        foreach ([UserRole::OPERATOR, UserRole::VIEWER] as $role) {
            Sanctum::actingAs($this->createUser($role));

            $this->putJson("/api/v1/admin/payment-channels/{$credit->id}/status", [
                'isActive' => true,
            ])->assertStatus(403)
                ->assertJsonPath('errorCode', 'FORBIDDEN');
        }

        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $this->putJson("/api/v1/admin/payment-channels/{$credit->id}/status", [
            'isActive' => true,
        ])->assertOk()
            ->assertJsonPath('data.isActive', true);

        $this->assertTrue($credit->refresh()->is_active);
    }

    public function test_list_payment_channels_validates_query_parameters(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $this->getJson('/api/v1/admin/payment-channels?paymentGatewayId=not-a-uuid&category=INVALID&perPage=999')
            ->assertStatus(422)
            ->assertJsonPath('errorCode', 'VALIDATION_ERROR');
    }
}
