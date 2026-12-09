<?php

namespace Modules\Auth\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Modules\Auth\Enums\UserRole;
use Modules\Auth\Models\User;
use Tests\TestCase;

class UserRbacGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_uses_uuid_and_can_issue_sanctum_token(): void
    {
        $admin = User::create([
            'name' => 'Super Admin',
            'email' => 'admin@sigpay.id',
            'password' => 'secret123',
            'role' => UserRole::SUPER_ADMIN,
            'is_active' => true,
        ]);

        $this->assertTrue(Str::isUuid($admin->id));

        $token = $admin->createToken('test-session');
        $this->assertNotEmpty($token->plainTextToken);
    }

    public function test_gate_enforces_role_permission_matrix(): void
    {
        $superAdmin = User::create([
            'name' => 'Super Admin',
            'email' => 'super@sigpay.id',
            'password' => 'secret123',
            'role' => UserRole::SUPER_ADMIN,
            'is_active' => true,
        ]);

        $operator = User::create([
            'name' => 'Operator',
            'email' => 'operator@sigpay.id',
            'password' => 'secret123',
            'role' => UserRole::OPERATOR,
            'is_active' => true,
        ]);

        $viewer = User::create([
            'name' => 'Viewer',
            'email' => 'viewer@sigpay.id',
            'password' => 'secret123',
            'role' => UserRole::VIEWER,
            'is_active' => true,
        ]);

        $this->assertTrue(Gate::forUser($superAdmin)->allows('gateways.view'));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('gateways.manage'));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('tenants.manage'));
        $this->assertFalse(Gate::forUser($superAdmin)->allows('vendors.manage'));

        $this->assertTrue(Gate::forUser($operator)->allows('gateways.view'));
        $this->assertFalse(Gate::forUser($operator)->allows('gateways.manage'));
        $this->assertTrue(Gate::forUser($operator)->allows('payments.reconcile'));
        $this->assertTrue(Gate::forUser($operator)->allows('webhooks.retry'));
        $this->assertFalse(Gate::forUser($operator)->allows('tenants.manage'));

        $this->assertTrue(Gate::forUser($viewer)->allows('gateways.view'));
        $this->assertFalse(Gate::forUser($viewer)->allows('gateways.manage'));
        $this->assertTrue(Gate::forUser($viewer)->allows('payments.view'));
        $this->assertFalse(Gate::forUser($viewer)->allows('payments.create_demo'));
        $this->assertFalse(Gate::forUser($viewer)->allows('webhooks.retry'));
    }

    public function test_inactive_user_is_denied_all_permissions(): void
    {
        $inactiveAdmin = User::create([
            'name' => 'Disabled Admin',
            'email' => 'disabled@sigpay.id',
            'password' => 'secret123',
            'role' => UserRole::SUPER_ADMIN,
            'is_active' => false,
        ]);

        foreach (UserRole::allPermissions() as $permission) {
            $this->assertFalse(Gate::forUser($inactiveAdmin)->allows($permission));
        }
    }
}
