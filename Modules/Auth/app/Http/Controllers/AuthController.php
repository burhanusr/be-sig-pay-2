<?php

namespace Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Auth\Http\Requests\LoginRequest;
use Modules\Auth\Http\Resources\AuthUserResource;
use Modules\Auth\Http\Resources\CaptchaResource;
use Modules\Auth\Http\Resources\SsoStatusResource;
use Modules\Auth\Services\AuthService;
use Modules\Auth\Services\CaptchaService;

class AuthController extends Controller
{
    public function __construct(
        private readonly CaptchaService $captchaService,
        private readonly AuthService $authService,
    ) {}

    public function captcha(): JsonResponse
    {
        $captcha = $this->captchaService->generate();

        return response()->success(new CaptchaResource($captcha));
    }

    public function ssoStatus(): JsonResponse
    {
        $ssoStatus = [
            'activeProvider' => config('sigpay.auth.sso.active_provider', 'local_rbac'),
            'ssoEnabled' => (bool) config('sigpay.auth.sso.enabled', false),
            'ssoLoginUrl' => config('sigpay.auth.sso.login_url'),
        ];

        return response()->success(new SsoStatusResource($ssoStatus));
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $dto = [
            'email' => $request->validated('email'),
            'password' => $request->validated('password'),
            'captchaId' => $request->validated('captchaId'),
            'captchaCode' => $request->validated('captchaCode'),
            'ipAddress' => (string) $request->ip(),
        ];

        $authSession = $this->authService->login($dto);

        return response()->success([
            'accessToken' => $authSession['accessToken'],
            'tokenType' => $authSession['tokenType'],
            'expiresIn' => $authSession['expiresIn'],
            'user' => new AuthUserResource($authSession['user']),
        ], 'Login successful.');
    }

    public function me(Request $request): JsonResponse
    {
        return response()->success(new AuthUserResource($request->user()));
    }

    public function logout(Request $request): JsonResponse
    {
        $this->authService->logout($request->user());

        return response()->success(null, 'Logged out successfully.');
    }
}
