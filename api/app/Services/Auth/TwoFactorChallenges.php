<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\TwoFactorChallenge;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Reto del login en dos pasos (hito 7, §4.1): token opaco aleatorio, guardado como hash SHA-256, 5 minutos, un solo uso
 * y ligado al usuario. Un reto vivo por usuario. Tras MAX_ATTEMPTS códigos incorrectos deja de valer. Canjearlo bloquea
 * el reto y el usuario (lockForUpdate): dos peticiones a la vez no gastan dos veces el mismo código de recuperación.
 *
 * ORDEN DE BLOQUEO (todo el código que toque usuario y retos): primero la fila del usuario, después sus retos. Lo siguen
 * attempt(), TwoFactorController, UserTwoFactorController y gesfar:reset-two-factor; así no hay interbloqueos entre
 * canjear un reto y desactivar o restablecer la verificación.
 *
 * Además de los 5 fallos por reto, cada usuario admite USER_MAX_FAILURES códigos incorrectos cada USER_DECAY_SECONDS
 * entre todos sus retos e IP: quien conoce la contraseña no puede pedir retos nuevos sin fin para adivinar el código.
 */
final class TwoFactorChallenges
{
    public const LIFETIME_MINUTES = 5;

    public const MAX_ATTEMPTS = 5;

    public const USER_MAX_FAILURES = 10;

    public const USER_DECAY_SECONDS = 900;

    public function __construct(
        private readonly TwoFactorAuthenticator $twoFactor,
        private readonly AccountAccess $access,
    ) {}

    /**
     * @return string token en claro (64 caracteres): solo sale en la respuesta del login
     */
    public function create(User $user, string $deviceName): string
    {
        $plain = Str::random(64);

        DB::transaction(function () use ($user, $deviceName, $plain): void {
            // Orden de bloqueo: primero el usuario (como attempt()); si no, borrar e insertar retos (la FK toma un bloqueo
            // compartido sobre users) puede cruzarse con un canje en curso y provocar un interbloqueo.
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            TwoFactorChallenge::query()->where('user_id', $user->id)->delete();

            (new TwoFactorChallenge)->forceFill([
                'user_id' => $user->id,
                'token_hash' => hash('sha256', $plain),
                'device_name' => $deviceName,
                'attempts' => 0,
                'expires_at' => now()->addMinutes(self::LIFETIME_MINUTES),
            ])->save();
        });

        return $plain;
    }

    /**
     * Con $code se comprueba el TOTP; si no, $recoveryCode. Los intentos fallidos se guardan (la transacción se confirma).
     */
    public function attempt(string $plain, ?string $code, ?string $recoveryCode): ChallengeAttempt
    {
        return DB::transaction(function () use ($plain, $code, $recoveryCode): ChallengeAttempt {
            $hash = hash('sha256', $plain);
            $userId = TwoFactorChallenge::query()->where('token_hash', $hash)->value('user_id');

            if ($userId === null) {
                return ChallengeAttempt::expired();
            }

            // Orden de bloqueo: usuario y después reto; el reto se relee ya con el usuario bloqueado.
            $user = User::query()->whereKey($userId)->lockForUpdate()->first();
            $challenge = TwoFactorChallenge::query()->where('token_hash', $hash)->lockForUpdate()->first();

            if ($challenge === null) {
                return ChallengeAttempt::expired();
            }

            if ($user === null || ! $user->hasTwoFactorEnabled() || $challenge->expires_at->isPast() || $challenge->attempts >= self::MAX_ATTEMPTS) {
                $challenge->delete();

                return ChallengeAttempt::expired();
            }

            // Antes de gastar un código de recuperación o un intervalo TOTP: un usuario desactivado o de un cliente
            // suspendido no debe perderlos.
            $this->access->assertCanAccess($user);

            $limiterKey = 'two-factor-user|'.$user->id;

            if (RateLimiter::tooManyAttempts($limiterKey, self::USER_MAX_FAILURES)) {
                // No se lanza aquí: la transacción se desharía y con ella la auditoría que hace el controlador.
                return ChallengeAttempt::locked($user);
            }

            $valid = $code !== null
                ? $this->twoFactor->verifyCode($user, $code)
                : $this->twoFactor->useRecoveryCode($user, (string) $recoveryCode);

            if (! $valid) {
                // Con la caché en base de datos este hit va dentro de la transacción: es intencionado, el fallo y su
                // contador se confirman o deshacen juntos (con otro almacén no hay diferencia).
                RateLimiter::hit($limiterKey, self::USER_DECAY_SECONDS);
                $challenge->forceFill(['attempts' => $challenge->attempts + 1])->save();

                return ChallengeAttempt::invalid($user);
            }

            RateLimiter::clear($limiterKey);
            $challenge->delete();

            return ChallengeAttempt::ok($user, $challenge->device_name);
        });
    }
}
