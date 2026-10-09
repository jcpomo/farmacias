<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Models\Role;
use App\Models\User;

/**
 * Techo de privilegios: quien no es Titular solo asigna un rol, o gestiona a un usuario con ese rol, si tiene
 * todos sus permisos. Así, users.create/users.update no sirven para conceder (ni secuestrar) más de lo que uno tiene.
 * Las restricciones (`*_assigned_only`) no cuentan: tenerlas resta alcance, no lo suma.
 */
final class RoleCeiling
{
    public static function allows(User $actor, ?Role $role): bool
    {
        if ($role === null || $actor->isOwner()) {
            return true;
        }

        // Permisos efectivos (directos y por rol) del cliente actual: Spatie filtra los roles por team_id.
        $held = $actor->getAllPermissions()->pluck('name');

        return $role->permissions->pluck('name')
            ->reject(fn (string $name): bool => PermissionCatalog::isRestriction($name))
            ->diff($held)
            ->isEmpty();
    }

    /**
     * ¿Puede el actor asignar este rol? El rol Titular solo lo asigna un Titular; el resto, con el techo.
     * La usan las reglas de asignación (alta/edición) y el campo `assignable` de GET /roles.
     */
    public static function canAssign(User $actor, Role $role): bool
    {
        if ($role->name === BaseRole::OWNER) {
            return $actor->isOwner();
        }

        return self::allows($actor, $role);
    }

    /**
     * Motivo por el que el actor NO puede gestionar a ese usuario (editarlo, asignarlo como técnico…), o null si puede.
     * Solo un Titular gestiona a otro Titular. La usan UserPolicy y la asignación de técnicos a centros.
     */
    public static function manageDenial(User $actor, User $target): ?string
    {
        if ($target->isOwner() && ! $actor->isOwner()) {
            return 'Solo un Titular puede gestionar a otro Titular.';
        }

        if (! self::allows($actor, self::roleOf($target))) {
            return 'No puedes gestionar a un usuario con permisos que tú no tienes.';
        }

        return null;
    }

    /**
     * Rol actual del usuario en el cliente actual (cada usuario tiene uno).
     */
    public static function roleOf(User $user): ?Role
    {
        $role = $user->roles->first();

        return $role instanceof Role ? $role : null;
    }
}
