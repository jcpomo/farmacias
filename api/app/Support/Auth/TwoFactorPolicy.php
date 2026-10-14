<?php

declare(strict_types=1);

namespace App\Support\Auth;

use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

/**
 * Quién debe tener la verificación en dos pasos (hito 7, §4.1). Hoy nadie: es opcional para todos
 * (`gesfar.app.two_factor_enforced` = false). Con la opción activa, el Super-administrador, el rol Titular y quien tiene
 * `roles.manage` (equivale a administrador); al resto le es opcional. Sin ella, el login de quien la necesita emite un
 * token con la sola habilidad SETUP_ABILITY, que EnsureTwoFactor bloquea fuera de /auth/me, /auth/logout y /me/two-factor*.
 */
final class TwoFactorPolicy
{
    public const SETUP_ABILITY = 'two-factor-setup';

    public static function required(User $user): bool
    {
        if (! config('gesfar.app.two_factor_enforced')) {
            return false;
        }

        if ($user->is_superadmin) {
            return true;
        }

        $tenant = $user->tenant;

        if ($tenant === null) {
            return false;
        }

        // Los permisos son por equipo (team_id = cliente): se consultan en el cliente del usuario, sin relaciones de otro.
        return app(TenantContext::class)->runAs($tenant, function () use ($user): bool {
            $user->unsetRelation('roles')->unsetRelation('permissions');

            return $user->isOwner() || self::canManageRoles($user);
        });
    }

    /**
     * Sin `roles.manage` sincronizado (instalación nueva, antes de gesfar:sync-permissions) no lo tiene nadie: no se lanza.
     */
    private static function canManageRoles(User $user): bool
    {
        try {
            return $user->hasPermissionTo('roles.manage');
        } catch (PermissionDoesNotExist) {
            return false;
        }
    }

    /**
     * ¿La petición viene con el token que solo sirve para configurar la verificación? Un token normal tiene `*`; sin
     * token (pruebas con Sanctum::actingAs sin habilidades) tokenCan devuelve false y no cuenta como de configuración.
     */
    public static function hasSetupOnlyToken(User $user): bool
    {
        return $user->tokenCan(self::SETUP_ABILITY) && ! $user->tokenCan('*');
    }
}
