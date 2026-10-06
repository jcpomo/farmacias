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
