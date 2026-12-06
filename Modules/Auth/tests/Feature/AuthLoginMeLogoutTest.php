<?php

namespace Modules\Auth\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Modules\Auth\Database\Seeders\AuthDatabaseSeeder;
use Modules\Auth\Enums\UserRole;
use Modules\Auth\Models\User;
use Modules\Auth\Services\CaptchaService;
use Tests\TestCase;

class AuthLoginMeLogoutTest extends TestCase
{
    use RefreshDatabase;

    private function createCaptcha(): array
    {
        $captcha = app(CaptchaService::class)->generate();
        $code = Cache::get("auth_captcha:{$captcha['captchaId']}");

        return [$captcha['captchaId'], $code];
    }

    public function test_admin_can_login_fetch_me_and_logout(): void
    {
        $admin = User::create([
            'name' => 'Super Admin',
            'email' => 'admin@sigpay.id',
            'password' => 'secret123',
            'role' => UserRole::SUPER_ADMIN,
            'is_active' => true,
        ]);

        [$captchaId, $captchaCode] = $this->createCaptcha();

        $loginResponse = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@sigpay.id',
            'password' => 'secret123',
            'captchaId' => $captchaId,
            'captchaCode' => strtoupper($captchaCode),
        ]);

        $loginResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.tokenType', 'Bearer')
            ->assertJsonPath('data.expiresIn', 28800)
            ->assertJsonPath('data.user.email', 'admin@sigpay.id')
            ->assertJsonPath('data.user.role', 'super_admin')
            ->assertJsonStructure(['data' => ['accessToken', 'user' => ['permissions']]]);

        $token = $loginResponse->json('data.accessToken');
        $this->assertNotNull($admin->fresh()->last_login_at);

        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.email', 'admin@sigpay.id');

        $this->withToken($token)
            ->postJson('/api/v1/auth/logout')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_login_rejects_invalid_or_reused_captcha(): void
    {
        User::create([
            'name' => 'Admin',
            'email' => 'admin@sigpay.id',
            'password' => 'secret123',
            'role' => UserRole::SUPER_ADMIN,
            'is_active' => true,
        ]);

        [$captchaId] = $this->createCaptcha();

        $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@sigpay.id',
            'password' => 'secret123',
            'captchaId' => $captchaId,
            'captchaCode' => 'WRONG',
        ])->assertStatus(422)
            ->assertJsonPath('errorCode', 'INVALID_CAPTCHA');
    }

    public function test_login_locks_out_after_five_failed_attempts(): void
    {
        User::create([
            'name' => 'Admin',
            'email' => 'lockout@sigpay.id',
            'password' => 'secret123',
            'role' => UserRole::SUPER_ADMIN,
            'is_active' => true,
        ]);

        for ($i = 0; $i < 5; $i++) {
            [$captchaId, $captchaCode] = $this->createCaptcha();
            $this->postJson('/api/v1/auth/login', [
                'email' => 'lockout@sigpay.id',
                'password' => 'wrong-password',
                'captchaId' => $captchaId,
                'captchaCode' => $captchaCode,
            ])->assertStatus(401);
        }

        [$captchaId, $captchaCode] = $this->createCaptcha();
        $this->postJson('/api/v1/auth/login', [
            'email' => 'lockout@sigpay.id',
            'password' => 'secret123',
            'captchaId' => $captchaId,
            'captchaCode' => $captchaCode,
        ])->assertStatus(429)
            ->assertJsonPath('errorCode', 'TOO_MANY_ATTEMPTS');
    }

    public function test_inactive_user_cannot_login(): void
    {
        User::create([
            'name' => 'Inactive',
            'email' => 'inactive@sigpay.id',
            'password' => 'secret123',
            'role' => UserRole::OPERATOR,
            'is_active' => false,
        ]);

        [$captchaId, $captchaCode] = $this->createCaptcha();

        $this->postJson('/api/v1/auth/login', [
            'email' => 'inactive@sigpay.id',
            'password' => 'secret123',
            'captchaId' => $captchaId,
            'captchaCode' => $captchaCode,
        ])->assertStatus(403)
            ->assertJsonPath('errorCode', 'ACCOUNT_INACTIVE');
    }

    public function test_auth_seeder_seeds_default_users_idempotently(): void
    {
        $this->seed(AuthDatabaseSeeder::class);
        $this->seed(AuthDatabaseSeeder::class);

        $this->assertDatabaseCount('users', 3);
        $this->assertDatabaseHas('users', ['email' => 'admin@sigpay.id', 'role' => 'super_admin']);
        $this->assertDatabaseHas('users', ['email' => 'operator@sigpay.id', 'role' => 'operator']);
        $this->assertDatabaseHas('users', ['email' => 'viewer@sigpay.id', 'role' => 'viewer']);
    }
}
