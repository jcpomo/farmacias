<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Models\Role;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

final class PermissionCatalog
{
    public const GUARD = 'web';

    /**
     * @return array<string, array{label: string, permissions: array<string, string>}>
     */
    public function groups(): array
    {
        return config('gesfar.permissions');
    }

    /**
     * @return list<string>
     */
    public function all(): array
    {
        return collect($this->groups())
            ->flatMap(fn (array $group) => array_keys($group['permissions']))
            ->values()
            ->all();
    }

    /**
     * Catálogo para la pantalla de roles. Los permisos `*_assigned_only` son restricciones («Solo asignados»).
     *
     * @return list<array{module: string, label: string, permissions: list<array{name: string, label: string, restriction: bool}>}>
     */
    public function forApi(): array
    {
        $modules = [];

        foreach ($this->groups() as $module => $group) {
            $permissions = [];

            foreach ($group['permissions'] as $name => $label) {
                $permissions[] = ['name' => $name, 'label' => $label, 'restriction' => str_ends_with($name, '_assigned_only')];
            }

            $modules[] = ['module' => $module, 'label' => $group['label'], 'permissions' => $permissions];
        }

        return $modules;
    }

    public function sync(): void
    {
        foreach ($this->all() as $name) {
            Permission::findOrCreate($name, self::GUARD);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Role::query()->where('is_protected', true)->each(function (Role $role): void {
            $role->syncPermissions($this->all());
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
