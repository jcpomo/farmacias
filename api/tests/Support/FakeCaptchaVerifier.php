<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\CaptchaVerifier;
use App\Services\Captcha\CaptchaUnavailable;

/**
 * CAPTCHA de las pruebas (enlazado en TestCase): nunca sale a Internet. Acepta cualquier token salvo INVALID_TOKEN.
 */
final class FakeCaptchaVerifier implements CaptchaVerifier
{
    public const INVALID_TOKEN = 'captcha-invalido';

    /** Si es true, simula que Cloudflare no responde. */
    public bool $unavailable = false;

    /** @var list<array{token: string, ip: string|null}> comprobaciones recibidas */
    public array $checks = [];

    public function verify(string $token, ?string $ip): bool
    {
        $this->checks[] = ['token' => $token, 'ip' => $ip];

        if ($this->unavailable) {
            throw new CaptchaUnavailable('Fallo simulado de Turnstile.');
        }

        return $token !== self::INVALID_TOKEN;
    }
}
