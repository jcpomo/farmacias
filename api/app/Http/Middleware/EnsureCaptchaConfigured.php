<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Api\ErrorCode;
use Closure;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hito 7, §4.2: fuera de local y pruebas, un formulario público con CAPTCHA no se acepta sin TURNSTILE_SECRET_KEY
 * (como el webhook de Stripe sin su secreto): 500 y aviso, antes de validar nada.
 */
final class EnsureCaptchaConfigured
{
    public function handle(Request $request, Closure $next): Response
    {
        if ((string) config('services.turnstile.secret_key') === '' && ! app()->environment(['local', 'testing'])) {
            report(new RuntimeException('TURNSTILE_SECRET_KEY no configurada: formulario público rechazado.'));

            return response()->json(['message' => 'Error interno del servidor.', 'code' => ErrorCode::ServerError->value], 500);
        }

        return $next($request);
    }
}
