<?php

namespace Modules\Auth\Services;

use App\Exceptions\BusinessException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class CaptchaService
{
    private const CHARSET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * @return array{captchaId: string, imageDataUri: string, expiresInSeconds: int}
     */
    public function generate(): array
    {
        $captchaId = (string) Str::uuid();
        $code = $this->randomCode(5);
        $ttlSeconds = (int) config('sigpay.auth.captcha_ttl_seconds', 180);

        Cache::put($this->cacheKey($captchaId), strtolower($code), $ttlSeconds);

        return [
            'captchaId' => $captchaId,
            'imageDataUri' => $this->renderSvgDataUri($code),
            'expiresInSeconds' => $ttlSeconds,
        ];
    }

    public function verifyOrFail(string $captchaId, string $captchaCode): void
    {
        $storedCode = Cache::pull($this->cacheKey($captchaId));

        if (!is_string($storedCode) || !hash_equals($storedCode, strtolower(trim($captchaCode)))) {
            throw new BusinessException('Invalid or expired CAPTCHA code.', 422, 'INVALID_CAPTCHA');
        }
    }

    private function cacheKey(string $captchaId): string
    {
        return "auth_captcha:{$captchaId}";
    }

    private function randomCode(int $length): string
    {
        $maxIndex = strlen(self::CHARSET) - 1;
        $code = '';

        for ($i = 0; $i < $length; $i++) {
            $code .= self::CHARSET[random_int(0, $maxIndex)];
        }

        return $code;
    }

    private function renderSvgDataUri(string $code): string
    {
        $chars = str_split($code);
        $letters = '';

        foreach ($chars as $index => $char) {
            $x = 18 + ($index * 26) + random_int(-2, 2);
            $y = 33 + random_int(-4, 4);
            $rotate = random_int(-14, 14);
            $letters .= "<text x=\"{$x}\" y=\"{$y}\" font-family=\"monospace\" font-size=\"24\" font-weight=\"bold\" fill=\"#1e293b\" transform=\"rotate({$rotate} {$x} {$y})\">{$char}</text>";
        }

        $line1Y1 = random_int(8, 42);
        $line1Y2 = random_int(8, 42);
        $line2Y1 = random_int(8, 42);
        $line2Y2 = random_int(8, 42);

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="160" height="48" viewBox="0 0 160 48">'
            .'<rect width="160" height="48" rx="6" fill="#f1f5f9"/>'
            ."<line x1=\"0\" y1=\"{$line1Y1}\" x2=\"160\" y2=\"{$line1Y2}\" stroke=\"#94a3b8\" stroke-width=\"1.5\"/>"
            ."<line x1=\"0\" y1=\"{$line2Y1}\" x2=\"160\" y2=\"{$line2Y2}\" stroke=\"#cbd5e1\" stroke-width=\"1.2\"/>"
            .$letters
            .'</svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
