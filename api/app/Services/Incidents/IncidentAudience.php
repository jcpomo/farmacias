<?php

declare(strict_types=1);

namespace App\Services\Incidents;

use App\Models\Center;
use App\Models\Incident;
use App\Models\User;
use App\Support\Api\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A quién afecta una incidencia (hito 6B, §4.1, §4.2 y §5): quién puede ser mencionado, los candidatos del editor,
 * quiénes la resuelven y quién puede recibir un aviso. La visibilidad exacta del centro sigue siendo la de
 * Center::isVisibleTo (única fuente); en SQL solo se aplica una condición necesaria (couldSeeCenter) que deja una lista
 * corta, y los candidatos se recorren por lotes (lazy) cortando en CANDIDATES_LIMIT.
 */
final class IncidentAudience
{
    public const CANDIDATES_LIMIT = 20;

    /**
     * Usuario activo del cliente, con incidents.view y que ve el centro.
     */
    public function canBeMentioned(User $user, Center $center): bool
    {
        return $user->active
            && ! $user->trashed()
            && $user->tenant_id === $center->tenant_id
            && $user->checkPermissionTo('incidents.view')
            && $center->isVisibleTo($user);
    }

    /**
     * Destinatario posible de un aviso: activo, no borrado y que ve la incidencia (incidents.view incluido).
     */
    public function canSee(User $user, Incident $incident): bool
    {
        return $user->active && ! $user->trashed() && $incident->isVisibleTo($user);
    }

    /**
     * Hasta CANDIDATES_LIMIT mencionables del centro, por nombre y apellidos; $search busca en el nombre completo.
     *
     * @return Collection<int, User>
     */
    public function mentionCandidates(Center $center, ?string $search): Collection
    {
        $candidates = new Collection;

        $query = $this->activeWith('incidents.view')
            ->where(fn (Builder $query) => $this->couldSeeCenter($query, $center))
            ->when($search !== null, fn (Builder $query) => $query->whereRaw(
                "CONCAT(users.name, ' ', COALESCE(users.last_name, '')) LIKE ?",
                [ListQuery::like((string) $search)],
            ))
            ->orderBy('users.name')->orderBy('users.last_name')->orderBy('users.id');

        foreach ($query->lazy(50) as $user) {
            if (! $center->isVisibleTo($user)) {
                continue;
            }

            $candidates->push($user);

            if ($candidates->count() === self::CANDIDATES_LIMIT) {
                break;
            }
        }

        return $candidates;
    }

    /**
     * Quienes ven la incidencia y pueden resolverla (avisos de alta y de reapertura).
     *
     * @return Collection<int, User>
     */
    public function resolvers(Incident $incident): Collection
    {
        $center = Center::withTrashed()->findOrFail($incident->center_id);

        return $this->activeWith('incidents.resolve')
            ->where(fn (Builder $query) => $this->couldSeeCenter($query, $center))
            ->get()
            ->filter(fn (User $user): bool => $incident->isVisibleTo($user))
            ->values();
    }

    /**
     * Usuarios activos del cliente actual con el permiso, por rol o directo (como DriverEligibility). Las relaciones de
     * Spatie filtran por el equipo del cliente actual.
     *
     * @return Builder<User>
     */
    private function activeWith(string $permission): Builder
    {
        return User::query()->inCurrentTenant()
            ->where('users.active', true)
            ->where(fn (Builder $query) => $this->withPermission($query, $permission));
    }

    /**
     * @param  Builder<User>  $query
     */
    private function withPermission(Builder $query, string $permission): void
    {
        $query->whereHas('roles', fn (Builder $roles) => $roles
            ->whereHas('permissions', fn (Builder $p) => $p->where('permissions.name', $permission)))
            ->orWhereHas('permissions', fn (Builder $p) => $p->where('permissions.name', $permission));
    }

    /**
     * Condición necesaria (no suficiente) para ver el centro: pharmacies.access_all o tener asignada una farmacia viva
     * que lo atiende. centers.view_assigned_only y la excepción del Titular los decide después Center::isVisibleTo.
     *
     * @param  Builder<User>  $query
     */
    private function couldSeeCenter(Builder $query, Center $center): void
    {
        $query->where(fn (Builder $all) => $this->withPermission($all, 'pharmacies.access_all'))
            ->orWhereIn('users.id', DB::table('pharmacy_user')
                ->join('center_pharmacy', 'center_pharmacy.pharmacy_id', '=', 'pharmacy_user.pharmacy_id')
                ->join('pharmacies', 'pharmacies.id', '=', 'pharmacy_user.pharmacy_id')
                ->where('center_pharmacy.center_id', $center->id)
                ->whereNull('pharmacies.deleted_at')
                ->select('pharmacy_user.user_id'));
    }
}
