<?php

declare(strict_types=1);

namespace App\Services\Roles;

use App\Exceptions\ApiException;
use App\Models\Role;
use App\Services\Audit\Audit;
use App\Support\Api\ErrorCode;
use App\Support\Audit\AuditDiff;
use App\Support\Permissions\PermissionCatalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

final class RoleService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly PermissionRegistrar $registrar,
        private readonly PermissionCatalog $catalog,
    ) {}

    /**
     * @param  list<string>  $permissions
     */
    public function create(string $name, array $permissions): Role
    {
        return DB::transaction(function () use ($name, $permissions): Role {
            $role = Role::query()->create([
                'name' => $name,
                'guard_name' => PermissionCatalog::GUARD,
                'team_id' => $this->context->id(),
                'is_protected' => false,
                'is_base' => false,
            ]);
            $role->syncPermissions($permissions);
            $this->forgetCachedPermissions();
            Audit::record('role.created', $role);

            return $role;
        });
    }

    /**
     * Los usuarios del rol reciben los permisos nuevos en su siguiente petición o refresco de sesión. Registra el cambio
     * de nombre (role.updated) y el de permisos (role.permissions_changed, con etiquetas), cada uno solo si lo hay.
     *
     * @param  list<string>  $permissions
     */
    public function update(Role $role, string $name, array $permissions): Role
    {
        self::assertNotProtected($role);

        return DB::transaction(function () use ($role, $name, $permissions): Role {
            $before = ['name' => $role->name];
            $beforePermissions = $this->permissionLabels($role);

            $role->update(['name' => $name]);
            $role->syncPermissions($permissions);
            $this->forgetCachedPermissions();

            $renamed = AuditDiff::between($before, ['name' => $role->name], ['name']);

            if ($renamed !== []) {
                Audit::record('role.updated', $role, $renamed);
            }

            $permissionChanges = AuditDiff::lists($beforePermissions, $this->permissionLabels($role));

            if ($permissionChanges !== null) {
                Audit::record('role.permissions_changed', $role, ['permissions' => $permissionChanges]);
            }

            return $role;
        });
    }

    public function delete(Role $role): void
    {
        self::assertNotProtected($role);

        // Los usuarios borrados ya no tienen rol; los desactivados sí cuentan.
        if ($role->users()->exists()) {
            throw new ApiException(
                ErrorCode::ResourceInUse,
                'No se puede eliminar un rol con usuarios asignados, aunque estén desactivados. Cámbiales el rol antes.',
                409,
            );
        }

        DB::transaction(function () use ($role): void {
            $role->delete();
            $this->forgetCachedPermissions();
            Audit::record('role.deleted', $role);
        });
    }

    /**
     * Vacía la caché de permisos ahora y otra vez tras el commit: entre medias, otra petición podría reconstruirla con
     * las filas antiguas (aún sin confirmar los cambios) y los permisos quitados seguirían valiendo hasta 24 horas.
     */
    private function forgetCachedPermissions(): void
    {
        $this->registrar->forgetCachedPermissions();
        DB::afterCommit(fn () => $this->registrar->forgetCachedPermissions());
    }

    public static function assertNotProtected(Role $role): void
    {
        if ($role->is_protected) {
            throw new ApiException(ErrorCode::RoleProtected, 'El rol Titular está protegido: no se puede modificar ni eliminar.', 403);
        }
    }

    /**
     * Permisos actuales del rol (consulta nueva, no la relación cargada) con su etiqueta.
     *
     * @return array<string, string>
     */
    private function permissionLabels(Role $role): array
    {
        $labels = $this->catalog->labels();

        return $role->permissions()->pluck('name')
            ->mapWithKeys(fn ($name): array => [(string) $name => $labels[(string) $name] ?? (string) $name])
            ->all();
    }
}
