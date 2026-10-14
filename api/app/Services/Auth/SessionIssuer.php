<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Audit\Audit;
use App\Support\Auth\TwoFactorPolicy;

/**
 * Cierra un login correcto (contraseña y, si está activa, el código): token de Sanctum, último acceso, `auth.login` y
 * la sesión. Si la verificación es obligatoria y aún no está activa, el token solo sirve para configurarla (hito 7, §4.1).
 */
final class SessionIssuer
{
    public function __construct(private readonly SessionPayload $payload) {}

    /**
     * @return array<string, mixed>
     */
    public function issue(User $user, string $deviceName): array
    {
        $abilities = ! $user->hasTwoFactorEnabled() && TwoFactorPolicy::required($user)
            ? [TwoFactorPolicy::SETUP_ABILITY]
            : ['*'];

        $token = $user->createToken($deviceName, $abilities)->plainTextToken;
        $user->forceFill(['last_login_at' => now()])->save();
        Audit::recordForUserTenant('auth.login', $user, $user);

        return ['token' => $token] + $this->payload->for($user);
    }
}
