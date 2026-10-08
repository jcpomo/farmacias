<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Exceptions\ApiException;
use App\Models\Role;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use App\Support\Permissions\RoleCeiling;

/**
 * Reglas de asignación de rol y farmacias en el alta y la edición de usuarios (§3.2 del hito 3). Todas responden 403.
 */
final class UserAssignmentRules
{
    public function assertRole(User $actor, Role $role, ?User $target): void
    {
        $current = $target?->getRoleNames()->first();

        if ($target !== null && $current === $role->name) {
            return;
        }

        if ($target !== null && $target->is($actor)) {
            throw ApiException::forbidden('No puedes cambiar tu propio rol.');
        }

        if (($role->name === BaseRole::OWNER || $current === BaseRole::OWNER) && ! $actor->isOwner()) {
            throw ApiException::forbidden('Solo un Titular puede asignar o quitar el rol Titular.');
        }

        if (! RoleCeiling::canAssign($actor, $role)) {
            throw ApiException::forbidden('No puedes asignar un rol con permisos que tú no tienes.');
        }
    }

    /**
     * Devuelve las farmacias finales del usuario. Sin pharmacies.access_all, quien edita solo asigna o quita farmacias
     * propias (y al menos una); las que el usuario ya tenía fuera de su alcance se conservan sin cambios.
     *
     * @param  list<int>  $requested
     * @return list<int>
     */
    public function resolvePharmacies(User $actor, array $requested, ?User $target): array
    {
        $requested = array_values(array_unique($requested));

        if ($actor->hasAllPharmacies()) {
            return $requested;
        }

        $own = self::ids($actor);
        $outOfScope = $target === null ? [] : array_values(array_diff(self::ids($target), $own));

        if (array_diff($requested, $own, $outOfScope) !== []) {
            throw ApiException::forbidden('Solo puedes asignar farmacias a las que tienes acceso.');
        }

        $mine = array_values(array_intersect($requested, $own));

        if ($mine === []) {
            throw ApiException::forbidden('Asigna al menos una de tus farmacias.');
        }

        return array_values(array_unique([...$mine, ...$outOfScope]));
    }

    /**
     * @return list<int>
     */
    private static function ids(User $user): array
    {
        return $user->pharmacies()->pluck('pharmacies.id')->map(fn ($id): int => (int) $id)->values()->all();
    }
}
