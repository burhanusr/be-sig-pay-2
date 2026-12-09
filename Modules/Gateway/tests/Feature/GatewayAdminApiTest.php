<?php

namespace Modules\Gateway\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Auth\Enums\UserRole;
use Modules\Auth\Models\User;
use Modules\Gateway\Database\Seeders\GatewayDatabaseSeeder;
use Modules\Gateway\Models\PaymentGateway;
use Tests\TestCase;

class GatewayAdminApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('gateway.gateways.e2pay_default.sandbox', [
            'merchant_id' => 'SB_SECRET_MERCHANT',
            'verify_key' => 'super_secret_verify_key',
            'secret_key' => 'super_secret_key',
        ]);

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

    public function test_unauthenticated_and_inactive_users_cannot_access_gateways(): void
    {
        $this->getJson('/api/v1/admin/gateways')
            ->assertStatus(401)
            ->assertJsonPath('errorCode', 'UNAUTHENTICATED');

        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN, false));

        $this->getJson('/api/v1/admin/gateways')
            ->assertStatus(403)
            ->assertJsonPath('errorCode', 'FORBIDDEN');
    }

    public function test_all_roles_with_gateways_view_can_list_and_show_gateways_without_leaking_secrets(): void
    {
        $gateway = PaymentGateway::where('code', 'e2pay_default')->firstOrFail();

        foreach ([UserRole::SUPER_ADMIN, UserRole::OPERATOR, UserRole::VIEWER] as $role) {
            Sanctum::actingAs($this->createUser($role));

            $listResponse = $this->getJson('/api/v1/admin/gateways');
            $listResponse->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('data.data.0.code', 'e2pay_default')
                ->assertJsonPath('data.data.0.driver', 'e2pay')
                ->assertJsonPath('data.data.0.channelsCount', 20)
                ->assertJsonPath('data.data.0.configuredEnvironments', ['sandbox']);

            $rawList = $listResponse->getContent();
            $this->assertStringNotContainsString('super_secret_verify_key', (string) $rawList);
            $this->assertStringNotContainsString('super_secret_key', (string) $rawList);
            $this->assertStringNotContainsString('E2PAY_SANDBOX_SECRET_KEY', (string) $rawList);

            $showResponse = $this->getJson("/api/v1/admin/gateways/{$gateway->id}");
            $showResponse->assertOk()
                ->assertJsonPath('data.id', $gateway->id)
                ->assertJsonPath('data.configuredEnvironments', ['sandbox'])
                ->assertJsonCount(20, 'data.channels');
        }
    }

    public function test_only_super_admin_can_toggle_gateway_status(): void
    {
        $gateway = PaymentGateway::where('code', 'e2pay_default')->firstOrFail();

        foreach ([UserRole::OPERATOR, UserRole::VIEWER] as $role) {
            Sanctum::actingAs($this->createUser($role));

            $this->putJson("/api/v1/admin/gateways/{$gateway->id}/status", [
                'isActive' => false,
            ])->assertStatus(403)
                ->assertJsonPath('errorCode', 'FORBIDDEN');
        }

        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $this->putJson("/api/v1/admin/gateways/{$gateway->id}/status", [
            'isActive' => false,
        ])->assertOk()
            ->assertJsonPath('data.isActive', false);

        $this->assertFalse($gateway->refresh()->is_active);
    }

    public function test_list_gateways_supports_filtering_and_validation(): void
    {
        Sanctum::actingAs($this->createUser(UserRole::SUPER_ADMIN));

        $this->getJson('/api/v1/admin/gateways?driver=e2pay&isActive=1&search=E2Pay')
            ->assertOk()
            ->assertJsonCount(1, 'data.data');

        $this->getJson('/api/v1/admin/gateways?isActive=0')
            ->assertOk()
            ->assertJsonCount(0, 'data.data');

        $this->getJson('/api/v1/admin/gateways?driver=invalid&perPage=999')
            ->assertStatus(422)
            ->assertJsonPath('errorCode', 'VALIDATION_ERROR');
    }
}
