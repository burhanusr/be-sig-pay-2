<?php

namespace Modules\Auth\Services;

use App\Exceptions\BusinessException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;

class AuthService
{
    public function __construct(
        private readonly CaptchaService $captchaService,
    ) {}

    /**
     * @param  array{email: string, password: string, captchaId: string, captchaCode: string, ipAddress: string}  $dto
     * @return array{accessToken: string, tokenType: string, expiresIn: int, user: User}
     */
    public function login(array $dto): array
    {
        $this->captchaService->verifyOrFail($dto['captchaId'], $dto['captchaCode']);

        $email = Str::lower(trim($dto['email']));
        $throttleKey = "auth_login:{$email}|{$dto['ipAddress']}";
        $maxAttempts = (int) config('sigpay.auth.max_login_attempts', 5);
        $lockoutSeconds = (int) config('sigpay.auth.lockout_seconds', 300);

        if (RateLimiter::tooManyAttempts($throttleKey, $maxAttempts)) {
            throw new BusinessException('Too many login attempts. Please try again later.', 429, 'TOO_MANY_ATTEMPTS');
        }

        $user = User::where('email', $email)->first();

        if (!$user || !Hash::check($dto['password'], (string) $user->password)) {
            RateLimiter::hit($throttleKey, $lockoutSeconds);

            throw new BusinessException('Invalid email or password.', 401, 'INVALID_CREDENTIALS');
        }

        if (!$user->is_active) {
            throw new BusinessException('Your account is inactive.', 403, 'ACCOUNT_INACTIVE');
        }

        RateLimiter::clear($throttleKey);

        $user->forceFill([
            'last_login_at' => now(),
            'last_login_ip' => $dto['ipAddress'],
        ])->save();

        $ttlMinutes = (int) config('sigpay.auth.token_ttl_minutes', 480);
        $token = $user->createToken('admin-portal', ['*'], now()->addMinutes($ttlMinutes));

        return [
            'accessToken' => $token->plainTextToken,
            'tokenType' => 'Bearer',
            'expiresIn' => $ttlMinutes * 60,
            'user' => $user,
        ];
    }

    public function logout(User $user): void
    {
        $user->currentAccessToken()?->delete();
    }
}
