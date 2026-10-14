<?php

declare(strict_types=1);

namespace App\Services\Centers;

use App\Exceptions\ApiException;
use App\Models\Center;
use App\Models\User;
use App\Services\Audit\Audit;
use App\Support\Audit\AuditDiff;
use App\Support\Permissions\RoleCeiling;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Técnicos de un centro (center_user), desde el centro o desde el usuario (§3.4 del hito 4).
 */
final class TechnicianAssignments
{
    /**
     * Sustituye los técnicos del centro. Por cada nuevo: quien asigna puede gestionarlo (techo de privilegios, 403) y alguna
     * farmacia del técnico atiende el centro (422). Los técnicos que quien asigna no ve o no puede gestionar se conservan.
     *
     * @param  list<int>  $userIds  ya validados: del cliente y visibles para quien asigna
     */
    public function syncForCenter(Center $center, array $userIds, User $actor): void
    {
        DB::transaction(function () use ($center, $userIds, $actor): void {
            $current = $center->technicians()->with('roles')->get()->keyBy('id');
            $technicians = User::query()->inCurrentTenant()->whereKey($userIds)->get()->keyBy('id');
            $added = [];

            // El techo y el acceso por farmacias gobiernan los cambios, no lo que ya estaba asignado.
            foreach ($userIds as $index => $id) {
                if ($current->has($id)) {
                    continue;
                }

                $technician = $technicians->get($id);
                assert($technician instanceof User);
                $denial = RoleCeiling::manageDenial($actor, $technician);

                if ($denial !== null) {
                    throw ApiException::forbidden($denial);
                }

                $added[$index] = $technician;
            }

            $errors = [];

            foreach ($added as $index => $technician) {
                $errors = [...$errors, ...$this->servesError($center, $technician, "user_ids.{$index}")];
            }

            $this->throwIfAny($errors);

            // Se conservan los técnicos que quien asigna no ve o no puede gestionar: no puede quitarlos.
            $visible = User::query()->visibleTo($actor)->whereIn('users.id', $current->keys())->pluck('users.id')->map(fn ($id): int => (int) $id)->all();
            $kept = $current
                ->filter(fn (User $u): bool => ! in_array($u->id, $visible, true) || RoleCeiling::manageDenial($actor, $u) !== null)
                ->keys()
                ->map(fn ($id): int => (int) $id)
                ->all();

            $center->technicians()->sync(array_values(array_unique([...$userIds, ...$kept])));

            $changes = AuditDiff::lists(
                $current->map(fn (User $user): string => Audit::personName($user))->all(),
                $center->technicians()->get()->mapWithKeys(fn (User $user): array => [$user->id => Audit::personName($user)])->all(),
            );

            if ($changes !== null) {
                Audit::record('center.technicians_changed', $center, ['technicians' => $changes], $actor);
            }
        });
    }

    /**
     * Sustituye los centros asignados a un usuario (center_ids de POST/PUT /users). Se llama dentro de la transacción de
     * UserService, después de guardar su rol y sus farmacias. Los centros que quien asigna no ve se conservan.
     *
     * @param  list<int>  $centerIds  ya validados: del cliente y visibles para quien asigna
     */
    public function syncForUser(User $technician, array $centerIds, User $actor): void
    {
        // El rol y las farmacias del técnico pueden haber cambiado en esta misma transacción.
        $technician->unsetRelation('roles')->unsetRelation('permissions');
        $centers = Center::query()->whereKey($centerIds)->get()->keyBy('id');
        // Quitar una farmacia no borra center_user (§3.4): solo se exige atender los centros nuevos.
        $assigned = $technician->centers()->withTrashed()->pluck('centers.id')->map(fn ($id): int => (int) $id)->all();
        $errors = [];

        foreach ($centerIds as $index => $id) {
            if (in_array($id, $assigned, true)) {
                continue;
            }

            $center = $centers->get($id);
            assert($center instanceof Center);
            $errors = [...$errors, ...$this->servesError($center, $technician, "center_ids.{$index}")];
        }

        $this->throwIfAny($errors);

        // withTrashed: las asignaciones a centros en la papelera se conservan (reaparecen al restaurar).
        $hidden = $technician->centers()->withTrashed()
            ->whereNotIn('centers.id', Center::query()->visibleTo($actor)->select('centers.id'))
            ->pluck('centers.id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $technician->centers()->sync(array_values(array_unique([...$centerIds, ...$hidden])));
    }

    /**
     * El técnico tiene que poder ver el centro por sus farmacias (sin contar la asignación que se está escribiendo).
     *
     * @return array<string, list<string>>
     */
    private function servesError(Center $center, User $technician, string $key): array
    {
        if ($center->isVisibleTo($technician, ignoreAssignment: true)) {
            return [];
        }

        $name = trim($technician->name.' '.$technician->last_name);

        return [$key => ["Ninguna farmacia de {$name} atiende este centro."]];
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    private function throwIfAny(array $errors): void
    {
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
