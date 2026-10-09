<?php

declare(strict_types=1);

namespace App\Services\Centers;

use App\Exceptions\ApiException;
use App\Models\Center;
use App\Models\User;
use App\Support\Permissions\RoleCeiling;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Técnicos de un centro (center_user), desde el centro o desde el usuario (§3.4 del hito 4).
 */
final class TechnicianAssignments
{
    /**
     * Sustituye los técnicos del centro. Por cada uno: quien asigna puede gestionarlo (techo de privilegios, 403) y alguna
     * farmacia del técnico atiende el centro (422). Los técnicos que quien asigna no ve se conservan.
     *
     * @param  list<int>  $userIds  ya validados: del cliente y visibles para quien asigna
     */
    public function syncForCenter(Center $center, array $userIds, User $actor): void
    {
        DB::transaction(function () use ($center, $userIds, $actor): void {
            $technicians = User::query()->inCurrentTenant()->whereKey($userIds)->get()->keyBy('id');

            foreach ($userIds as $index => $id) {
                $technician = $technicians->get($id);
                assert($technician instanceof User);
                $denial = RoleCeiling::manageDenial($actor, $technician);

                if ($denial !== null) {
                    throw ApiException::forbidden($denial);
                }

                $this->assertServes($center, $technician, "user_ids.{$index}");
            }

            $hidden = $center->technicians()
                ->whereNotIn('users.id', User::query()->visibleTo($actor)->select('users.id'))
                ->pluck('users.id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            $center->technicians()->sync(array_values(array_unique([...$userIds, ...$hidden])));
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

        foreach ($centerIds as $index => $id) {
            $center = $centers->get($id);
            assert($center instanceof Center);
            $this->assertServes($center, $technician, "center_ids.{$index}");
        }

        $hidden = $technician->centers()
            ->whereNotIn('centers.id', Center::query()->visibleTo($actor)->select('centers.id'))
            ->pluck('centers.id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $technician->centers()->sync(array_values(array_unique([...$centerIds, ...$hidden])));
    }

    /**
     * El técnico tiene que poder ver el centro por sus farmacias (sin contar la asignación que se está escribiendo).
     */
    private function assertServes(Center $center, User $technician, string $key): void
    {
        if ($center->isVisibleTo($technician, ignoreAssignment: true)) {
            return;
        }

        $name = trim($technician->name.' '.$technician->last_name);

        throw ValidationException::withMessages([$key => ["Ninguna farmacia de {$name} atiende este centro."]]);
    }
}
