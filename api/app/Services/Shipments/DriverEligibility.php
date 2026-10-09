<?php

declare(strict_types=1);

namespace App\Services\Shipments;

use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Conductor asignable (hito 5, §2): usuario activo del cliente con shipments.deliver que ve la farmacia del albarán.
 * Para asignarlo, además, debe ser visible para quien asigna; sin users.view, solo puede asignarse a sí mismo.
 * El permiso cuenta por rol o directo (como checkPermissionTo); las consultas van con el equipo del cliente actual.
 */
final class DriverEligibility
{
    public const NOT_ASSIGNABLE = 'Este conductor no se puede asignar: debe estar activo, poder confirmar entregas y tener acceso a la farmacia del albarán.';

    public const MISSING = 'Asigna un conductor antes de publicar el albarán.';

    /**
     * @return Builder<User>
     */
    public function eligible(int $pharmacyId): Builder
    {
        return User::query()->inCurrentTenant()
            ->where('users.active', true)
            ->where(self::havingPermission('shipments.deliver'))
            ->where(fn (Builder $q) => $q
                ->whereIn('users.id', DB::table('pharmacy_user')->where('pharmacy_id', $pharmacyId)->select('user_id'))
                ->orWhere(self::havingPermission('pharmacies.access_all')));
    }

    /**
     * @return Builder<User>
     */
    public function candidates(int $pharmacyId, User $actor): Builder
    {
        $query = $this->eligible($pharmacyId);

        return $actor->checkPermissionTo('users.view')
            ? $query->whereIn('users.id', User::query()->visibleTo($actor)->select('users.id'))
            : $query->whereKey($actor->id);
    }

    /**
     * El conductor puede hacer el reparto (publicar, cambiar la farmacia sin cambiar de conductor).
     */
    public function canDeliver(int $driverId, int $pharmacyId): bool
    {
        return $this->eligible($pharmacyId)->whereKey($driverId)->exists();
    }

    /**
     * Quien asigna puede elegir a este conductor (alta y cambio de conductor).
     */
    public function canAssign(int $driverId, int $pharmacyId, User $actor): bool
    {
        return $this->candidates($pharmacyId, $actor)->whereKey($driverId)->exists();
    }

    /**
     * Grupo «(su rol tiene el permiso OR lo tiene directo)». Las relaciones de Spatie filtran por el equipo actual.
     */
    private static function havingPermission(string $permission): Closure
    {
        return fn (Builder $query) => $query
            ->whereHas('roles', fn (Builder $roles) => $roles
                ->whereHas('permissions', fn (Builder $p) => $p->where('permissions.name', $permission)))
            ->orWhereHas('permissions', fn (Builder $p) => $p->where('permissions.name', $permission));
    }
}
