<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Services\Captcha\CaptchaUnavailable;

/**
 * CAPTCHA de los formularios públicos (hito 7, §4.2). Real: TurnstileVerifier; pruebas: Tests\Support\FakeCaptchaVerifier.
 */
interface CaptchaVerifier
{
    /**
     * @throws CaptchaUnavailable si el proveedor no responde o falla
     */
    public function verify(string $token, ?string $ip): bool;
}
