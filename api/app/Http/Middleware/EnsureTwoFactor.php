<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Support\Api\ErrorCode;
use App\Support\Auth\TwoFactorPolicy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hito 7, §4.1: el token emitido a quien debe tener la verificación en dos pasos y aún no la tiene solo sirve para
 * configurarla. Va en los grupos tenant, tenant.billing y platform; /auth/me, /auth/logout y /me/two-factor* quedan fuera.
 */
final class EnsureTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && TwoFactorPolicy::hasSetupOnlyToken($user)) {
            throw new ApiException(ErrorCode::TwoFactorRequired, 'Activa la verificación en dos pasos para continuar.', 403);
        }

        return $next($request);
    }
}
