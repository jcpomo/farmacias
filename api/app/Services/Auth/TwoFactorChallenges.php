<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\TwoFactorChallenge;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reto del login en dos pasos (hito 7, §4.1): token opaco aleatorio, guardado como hash SHA-256, 5 minutos, un solo uso
 * y ligado al usuario. Un reto vivo por usuario. Tras MAX_ATTEMPTS códigos incorrectos deja de valer. Canjearlo bloquea
 * el reto y el usuario (lockForUpdate): dos peticiones a la vez no gastan dos veces el mismo código de recuperación.
 */
final class TwoFactorChallenges
{
    public const LIFETIME_MINUTES = 5;

    public const MAX_ATTEMPTS = 5;

    public function __construct(private readonly TwoFactorAuthenticator $twoFactor) {}

    /**
     * @return string token en claro (64 caracteres): solo sale en la respuesta del login
     */
    public function create(User $user, string $deviceName): string
    {
        $plain = Str::random(64);

        DB::transaction(function () use ($user, $deviceName, $plain): void {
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
            $challenge = TwoFactorChallenge::query()->where('token_hash', hash('sha256', $plain))->lockForUpdate()->first();

            if ($challenge === null) {
                return ChallengeAttempt::expired();
            }

            if ($challenge->expires_at->isPast() || $challenge->attempts >= self::MAX_ATTEMPTS) {
                $challenge->delete();

                return ChallengeAttempt::expired();
            }

            $user = User::query()->whereKey($challenge->user_id)->lockForUpdate()->first();

            if ($user === null || ! $user->hasTwoFactorEnabled()) {
                $challenge->delete();

                return ChallengeAttempt::expired();
            }

            $valid = $code !== null
                ? $this->twoFactor->verifyCode($user, $code)
                : $this->twoFactor->useRecoveryCode($user, (string) $recoveryCode);

            if (! $valid) {
                $challenge->forceFill(['attempts' => $challenge->attempts + 1])->save();

                return ChallengeAttempt::invalid($user);
            }

            $challenge->delete();

            return ChallengeAttempt::ok($user, $challenge->device_name);
        });
    }
}
