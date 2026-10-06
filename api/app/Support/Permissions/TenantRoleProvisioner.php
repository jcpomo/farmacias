<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Models\Role;
use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;

final class TenantRoleProvisioner
{
    public function __construct(
        private readonly PermissionCatalog $catalog,
        private readonly TenantContext $context,
    ) {}

    public function provision(Tenant $tenant): void
    {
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
}
