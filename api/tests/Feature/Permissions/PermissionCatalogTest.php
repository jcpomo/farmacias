<?php

declare(strict_types=1);

use App\Models\Role;
use App\Support\Permissions\BaseRole;
use App\Support\Permissions\PermissionCatalog;
use Spatie\Permission\Models\Permission;

it('crea todos los permisos del catálogo y es idempotente', function () {
    $catalog = app(PermissionCatalog::class);
    $catalog->sync();
    $catalog->sync();

    expect(Permission::query()->count())->toBe(count($catalog->all()))
        ->and($catalog->all())->toContain('shipments.deliver', 'pharmacies.access_all', 'centers.view_assigned_only');
});

it('los roles por defecto solo usan permisos que existen en el catálogo', function () {
    $all = app(PermissionCatalog::class)->all();

    foreach (config('gesfar.default_roles') as $name => $definition) {
        if ($definition['permissions'] === '*') {
            continue;
        }
        expect(array_diff($definition['permissions'], $all))->toBe([], "El rol {$name} usa permisos inexistentes");
    }
});

it('al sincronizar, el Titular recibe los permisos nuevos del catálogo', function () {
    $tenant = makeTenant();
    config(['gesfar.permissions.extra' => ['label' => 'Extra', 'permissions' => ['extra.do' => 'Hacer']]]);

    app(PermissionCatalog::class)->sync();

    $owner = inTenant($tenant, fn () => Role::findByName(BaseRole::OWNER, 'web'));
    expect($owner->hasPermissionTo('extra.do'))->toBeTrue();
});
