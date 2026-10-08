<?php

declare(strict_types=1);

namespace App\Services\Roles;

use App\Exceptions\ApiException;
use App\Models\Role;
use App\Support\Api\ErrorCode;
use App\Support\Permissions\PermissionCatalog;
use App\Support\Tenancy\TenantContext;
use Spatie\Permission\PermissionRegistrar;

final class RoleService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly PermissionRegistrar $registrar,
    ) {}

    /**
     * @param  list<string>  $permissions
     */
    public function create(string $name, array $permissions): Role
    {
        $role = Role::query()->create([
            'name' => $name,
            'guard_name' => PermissionCatalog::GUARD,
            'team_id' => $this->context->id(),
            'is_protected' => false,
            'is_base' => false,
        ]);
        $role->syncPermissions($permissions);
        $this->registrar->forgetCachedPermissions();

        return $role;
    }

    /**
     * Los usuarios del rol reciben los permisos nuevos en su siguiente petición o refresco de sesión.
     *
     * @param  list<string>  $permissions
     */
    public function update(Role $role, string $name, array $permissions): Role
    {
        self::assertNotProtected($role);

        $role->update(['name' => $name]);
        $role->syncPermissions($permissions);
        $this->registrar->forgetCachedPermissions();

        return $role;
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

        $role->delete();
        $this->registrar->forgetCachedPermissions();
    }

    public static function assertNotProtected(Role $role): void
    {
        if ($role->is_protected) {
            throw new ApiException(ErrorCode::RoleProtected, 'El rol Titular está protegido: no se puede modificar ni eliminar.', 403);
        }
    }
}
