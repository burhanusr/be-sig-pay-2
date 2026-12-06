<?php

namespace Modules\Auth\Tests\Feature;

use App\Exceptions\BusinessException;
use Illuminate\Support\Facades\Cache;
use Modules\Auth\Services\CaptchaService;
use Tests\TestCase;

class CaptchaAndSsoStatusTest extends TestCase
{
    public function test_captcha_endpoint_returns_svg_data_uri_and_caches_code(): void
    {
        $response = $this->getJson('/api/v1/auth/captcha');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'success',
                'data' => ['captchaId', 'imageDataUri', 'expiresInSeconds'],
            ]);

        $captchaId = $response->json('data.captchaId');
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $response->json('data.imageDataUri'));
        $this->assertSame(180, $response->json('data.expiresInSeconds'));
        $this->assertNotNull(Cache::get("auth_captcha:{$captchaId}"));
    }

    public function test_captcha_verification_is_case_insensitive_and_single_use(): void
    {
        $service = app(CaptchaService::class);
        $captcha = $service->generate();
        $storedCode = Cache::get("auth_captcha:{$captcha['captchaId']}");

        $service->verifyOrFail($captcha['captchaId'], strtoupper($storedCode));

        $this->assertNull(Cache::get("auth_captcha:{$captcha['captchaId']}"));

        $this->expectException(BusinessException::class);
        $service->verifyOrFail($captcha['captchaId'], $storedCode);
    }

    public function test_sso_status_endpoint_returns_config_values(): void
    {
        config([
            'sigpay.auth.sso.active_provider' => 'local_rbac',
            'sigpay.auth.sso.enabled' => false,
            'sigpay.auth.sso.login_url' => null,
        ]);

        $this->getJson('/api/v1/auth/sso-status')
            ->assertOk()
            ->assertJson([
                'success' => true,
                'data' => [
                    'activeProvider' => 'local_rbac',
                    'ssoEnabled' => false,
                    'ssoLoginUrl' => null,
                ],
            ]);
    }
}
