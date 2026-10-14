<?php

declare(strict_types=1);

namespace App\Services\Captcha;

use App\Contracts\CaptchaVerifier;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Cloudflare Turnstile (hito 7, §4.2): valida el token del widget contra siteverify. Sin TURNSTILE_SECRET_KEY solo se
 * llega aquí en local o en pruebas (el middleware `captcha` responde 500 en el resto): entonces acepta sin llamar.
 */
final class TurnstileVerifier implements CaptchaVerifier
{
    public function verify(string $token, ?string $ip): bool
    {
        $secret = (string) config('services.turnstile.secret_key');

        if ($secret === '') {
            // Solo local y pruebas aceptan sin secreto; en cualquier otro entorno se falla cerrado.
            if (app()->environment(['local', 'testing'])) {
                return true;
            }

            throw new CaptchaUnavailable('TURNSTILE_SECRET_KEY no configurada.');
        }

        try {
            $response = Http::asForm()
                ->timeout((int) config('services.turnstile.timeout', 5))
                ->post((string) config('services.turnstile.url'), array_filter([
                    'secret' => $secret,
                    'response' => $token,
                    'remoteip' => $ip,
                ], fn (?string $value): bool => $value !== null && $value !== ''));
        } catch (ConnectionException $e) {
            throw new CaptchaUnavailable($e->getMessage(), 0, $e);
        }

        if (! $response->successful()) {
            throw new CaptchaUnavailable('Turnstile ha respondido '.$response->status().'.');
        }

        return $response->json('success') === true;
    }
}
