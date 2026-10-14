<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\TwoFactorChallengeRequest;
use App\Services\Audit\Audit;
use App\Services\Auth\ChallengeAttempt;
use App\Services\Auth\SessionIssuer;
use App\Services\Auth\TwoFactorChallenges;
use App\Support\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * Segundo paso del login (hito 7, §4.1): canjea el reto con el código de la app o uno de recuperación y emite la sesión,
 * con la misma forma que POST /auth/login.
 */
final class TwoFactorChallengeController extends Controller
{
    public function __construct(
        private readonly TwoFactorChallenges $challenges,
        private readonly SessionIssuer $sessions,
    ) {}

    public function store(TwoFactorChallengeRequest $request): JsonResponse
    {
        $code = $request->validated('code');
        $recovery = $request->validated('recovery_code');
        $code = is_string($code) && $code !== '' ? $code : null;
        $recovery = $code === null && is_string($recovery) ? $recovery : null;

        $attempt = $this->challenges->attempt((string) $request->validated('challenge'), $code, $recovery);
        $user = $attempt->user;

        if ($attempt->status === ChallengeAttempt::EXPIRED || $user === null) {
            throw new ApiException(ErrorCode::TwoFactorChallengeExpired, 'La verificación ha caducado. Vuelve a iniciar sesión.', 401);
        }

        if ($attempt->status === ChallengeAttempt::LOCKED) {
            // Para que soporte vea por qué no entra (cuenta bloqueada por intentos fallidos, no un código mal escrito).
            Audit::recordForUserTenant('auth.two_factor_failed', $user, null, Audit::UNKNOWN_ACTOR);

            throw new ApiException(ErrorCode::TooManyRequests, 'Demasiados intentos fallidos. Inténtalo de nuevo en unos minutos.', 429);
        }

        if ($attempt->status === ChallengeAttempt::INVALID) {
            // Como el login fallido: en su cliente, sin autor (quien tiene la contraseña puede no ser el usuario).
            Audit::recordForUserTenant('auth.two_factor_failed', $user, null, Audit::UNKNOWN_ACTOR);

            throw ValidationException::withMessages($code !== null
                ? ['code' => ['El código no es correcto.']]
                : ['recovery_code' => ['El código de recuperación no es correcto o ya se ha usado.']]);
        }

        return response()->json(['data' => $this->sessions->issue($user, (string) $attempt->deviceName)]);
    }
}
