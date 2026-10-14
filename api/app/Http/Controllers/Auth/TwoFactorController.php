<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ConfirmTwoFactorRequest;
use App\Http\Requests\Auth\TwoFactorPasswordRequest;
use App\Models\User;
use App\Services\Audit\Audit;
use App\Services\Auth\TwoFactorAuthenticator;
use App\Support\Auth\TwoFactorPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Verificación en dos pasos de la propia cuenta (hito 7, §4.1). Va fuera de los grupos tenant y platform para que
 * funcione con el token de configuración y para el Super-administrador (las rutas exigen cuenta activa).
 */
final class TwoFactorController extends Controller
{
    public function __construct(private readonly TwoFactorAuthenticator $twoFactor) {}

    public function store(Request $request): JsonResponse
    {
        $secret = null;
        $user = $this->user($request);

        DB::transaction(function () use ($user, &$secret): void {
            $locked = $this->lockedUser($user);
            $secret = $this->twoFactor->startSetup($locked);
            $user->setRawAttributes($locked->getAttributes(), true);
        });

        /** @var string $secret */
        return response()->json(['data' => [
            'secret' => $secret,
            'otpauth_url' => $this->twoFactor->otpauthUrl($user, $secret),
        ]]);
    }

    public function confirm(ConfirmTwoFactorRequest $request): JsonResponse
    {
        $user = $this->user($request);

        // Se relee al usuario con bloqueo: dos peticiones simultáneas no pueden dejar códigos devueltos y no guardados.
        $data = DB::transaction(
            /** @return array{recovery_codes: list<string>, token: string|null}|null */
            function () use ($user, $request): ?array {
                $locked = $this->lockedUser($user);
                $codes = $this->twoFactor->confirm($locked, (string) $request->validated('code'));

                if ($codes === null) {
                    return null;
                }

                Audit::recordForUserTenant('user.two_factor_enabled', $locked, $locked);

                return ['recovery_codes' => $codes, 'token' => $this->replaceSetupToken($user)];
            },
        );

        if ($data === null) {
            throw ValidationException::withMessages([
                'code' => ['El código no es correcto. Comprueba que la hora del móvil es correcta y vuelve a intentarlo.'],
            ]);
        }

        return response()->json(['data' => $data]);
    }

    public function recoveryCodes(TwoFactorPasswordRequest $request): JsonResponse
    {
        $user = $this->user($request);

        $codes = DB::transaction(function () use ($user): array {
            $locked = $this->lockedUser($user);

            if (! $locked->hasTwoFactorEnabled()) {
                throw ApiException::invalidTransition('No tienes activada la verificación en dos pasos.');
            }

            return $this->twoFactor->regenerateRecoveryCodes($locked);
        });

        return response()->json(['data' => ['recovery_codes' => $codes]]);
    }

    public function destroy(TwoFactorPasswordRequest $request): Response
    {
        $user = $this->user($request);

        DB::transaction(function () use ($user): void {
            $locked = $this->lockedUser($user);

            if (! $locked->hasTwoFactorEnabled()) {
                throw ApiException::invalidTransition('No tienes activada la verificación en dos pasos.');
            }

            if (TwoFactorPolicy::required($locked)) {
                throw ApiException::forbidden('La verificación en dos pasos es obligatoria para tu rol.');
            }

            $this->twoFactor->disable($locked);
            Audit::recordForUserTenant('user.two_factor_disabled', $locked, $locked);
        });

        return response()->noContent();
    }

    /**
     * Orden de bloqueo (ver TwoFactorChallenges): siempre el usuario primero; los retos solo se tocan con él bloqueado.
     */
    private function lockedUser(User $user): User
    {
        return User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Con el token de configuración, al confirmar se cambia por uno completo con el mismo nombre (el viejo se borra).
     */
    private function replaceSetupToken(User $user): ?string
    {
        if (! TwoFactorPolicy::hasSetupOnlyToken($user)) {
            return null;
        }

        $current = $user->currentAccessToken();
        $token = $user->createToken((string) $current->getAttribute('name'))->plainTextToken;
        $current->delete();

        return $token;
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
