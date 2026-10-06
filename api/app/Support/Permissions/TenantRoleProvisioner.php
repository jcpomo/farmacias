<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Models\Role;
use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use LogicException;
use Spatie\Permission\Models\Permission;

final class TenantRoleProvisioner
{
    public function __construct(
        private readonly PermissionCatalog $catalog,
        private readonly TenantContext $context,
    ) {}

    public function provision(Tenant $tenant): void
    {
        $this->assertCatalogSynced();

        $this->context->runAs($tenant, function () use ($tenant): void {
            /** @var array<string, array{protected: bool, permissions: '*'|list<string>}> $roles */
            $roles = config('gesfar.default_roles');

            foreach ($roles as $name => $definition) {
                $role = Role::query()->firstOrCreate(
                    ['name' => $name, 'guard_name' => PermissionCatalog::GUARD, 'team_id' => $tenant->id],
                    ['is_protected' => $definition['protected'], 'is_base' => true],
                );

                $role->syncPermissions($definition['permissions'] === '*' ? $this->catalog->all() : $definition['permissions']);
            }
        });
    }

    private function assertCatalogSynced(): void
    {
        $expected = $this->catalog->all();
        $present = Permission::query()
            ->where('guard_name', PermissionCatalog::GUARD)
            ->whereIn('name', $expected)
            ->count();

        if ($present !== count($expected)) {
            throw new LogicException('El catálogo de permisos no está sincronizado: ejecuta php artisan gesfar:sync-permissions.');
        }
    }
}
