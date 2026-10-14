<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Exceptions\ApiException;
use App\Models\TwoFactorChallenge;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;

/**
 * Verificación en dos pasos (hito 7, §4.1): TOTP RFC 6238 con ventana de ±1 intervalo y 10 códigos de recuperación de
 * 10 caracteres guardados con Hash::make (cada uno sirve una vez). Es el único sitio que escribe las columnas
 * `two_factor_*` (con forceFill). Las llamadas que deben ir juntas con la auditoría se hacen dentro de una transacción.
 */
final class TwoFactorAuthenticator
{
    public const RECOVERY_CODES = 10;

    public const RECOVERY_CODE_LENGTH = 10;

    /** Sin I, O, 0 ni 1: se confunden al copiarlos a mano. */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const WINDOW = 1;

    public function __construct(private readonly Google2FA $google2fa) {}

    public function generateSecret(): string
    {
        return $this->google2fa->generateSecretKey(32);
    }

    /**
     * URI otpauth:// del QR (la web genera la imagen en el navegador). Emisor: APP_NAME; cuenta: el email.
     */
    public function otpauthUrl(User $user, string $secret): string
    {
        return $this->google2fa->getQRCodeUrl((string) config('app.name'), $user->email, $secret);
    }

    /**
     * Genera un secreto nuevo sin confirmar (sustituye a uno anterior sin confirmar).
     */
    public function startSetup(User $user): string
    {
        if ($user->hasTwoFactorEnabled()) {
            throw ApiException::invalidTransition('La verificación en dos pasos ya está activada.');
        }

        $secret = $this->generateSecret();

        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_timestep' => null,
        ])->save();

        return $secret;
    }

    /**
     * Confirma el secreto con un código de la app y devuelve los códigos de recuperación en claro (única vez que salen).
     * null si el código no vale. 422 INVALID_TRANSITION si ya estaba activada o no hay secreto.
     *
     * @return list<string>|null
     */
    public function confirm(User $user, #[\SensitiveParameter] string $code): ?array
    {
        if ($user->hasTwoFactorEnabled()) {
            throw ApiException::invalidTransition('La verificación en dos pasos ya está activada.');
        }

        if ($user->two_factor_secret === null) {
            throw ApiException::invalidTransition('Primero genera el código QR de la verificación en dos pasos.');
        }

        if (! $this->verifyCode($user, $code)) {
            return null;
        }

        $codes = $this->generateRecoveryCodes();
        $user->forceFill([
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => $this->hashCodes($codes),
        ])->save();

        return $codes;
    }

    /**
     * Comprueba un código TOTP de 6 cifras y guarda su intervalo: el mismo código (o uno anterior) no vuelve a valer.
     */
    public function verifyCode(User $user, #[\SensitiveParameter] string $code): bool
    {
        $secret = $user->two_factor_secret;
        $code = (string) preg_replace('/\s+/', '', $code);

        if ($secret === null || preg_match('/^\d{6}$/', $code) !== 1) {
            return false;
        }

        $step = $this->google2fa->verifyKeyNewer($secret, $code, $user->two_factor_last_timestep ?? 0, self::WINDOW);

        if (! is_int($step)) {
            return false;
        }

        $user->forceFill(['two_factor_last_timestep' => $step])->save();

        return true;
    }

    /**
     * Gasta un código de recuperación (sin distinguir mayúsculas, espacios ni guiones). false si no existe o ya se usó.
     */
    public function useRecoveryCode(User $user, #[\SensitiveParameter] string $code): bool
    {
        $normalized = self::normalizeRecoveryCode($code);

        if (strlen($normalized) !== self::RECOVERY_CODE_LENGTH) {
            return false;
        }

        $hashes = $user->two_factor_recovery_codes ?? [];

        foreach ($hashes as $index => $hash) {
            if (Hash::check($normalized, $hash)) {
                unset($hashes[$index]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($hashes)])->save();

                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function regenerateRecoveryCodes(User $user): array
    {
        $codes = $this->generateRecoveryCodes();
        $user->forceFill(['two_factor_recovery_codes' => $this->hashCodes($codes)])->save();

        return $codes;
    }

    public function disable(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_timestep' => null,
        ])->save();
    }

    /**
     * Restablecimiento por un Titular o por soporte: además de desactivarla, cierra todas sus sesiones y retos.
     */
    public function reset(User $user): void
    {
        $this->disable($user);
        $user->tokens()->delete();
        TwoFactorChallenge::query()->where('user_id', $user->id)->delete();
    }

    /**
     * @return list<string>
     */
    public function generateRecoveryCodes(): array
    {
        $codes = [];

        while (count($codes) < self::RECOVERY_CODES) {
            $code = '';

            for ($i = 0; $i < self::RECOVERY_CODE_LENGTH; $i++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }

            if (! in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    public static function normalizeRecoveryCode(string $code): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
    }

    /**
     * @param  list<string>  $codes
     * @return list<string>
     */
    private function hashCodes(array $codes): array
    {
        return array_map(fn (string $code): string => Hash::make($code), $codes);
    }
}
