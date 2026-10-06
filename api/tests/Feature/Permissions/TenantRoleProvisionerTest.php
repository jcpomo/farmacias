<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\Tenant;
use App\Support\Permissions\BaseRole;
use App\Support\Permissions\PermissionCatalog;
use App\Support\Permissions\TenantRoleProvisioner;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

it('crea los cuatro roles base del cliente', function () {
    $tenant = makeTenant();

    $roles = Role::query()->where('team_id', $tenant->id)->pluck('name')->sort()->values()->all();

    expect($roles)->toBe(['Conductor', 'Farmacéutico', 'Titular', 'Técnico']);
});

it('el Titular está protegido y tiene todos los permisos', function () {
    $tenant = makeTenant();
    $owner = Role::query()->where('team_id', $tenant->id)->where('name', BaseRole::OWNER)->firstOrFail();

    expect($owner->is_protected)->toBeTrue()
        ->and($owner->is_base)->toBeTrue()
        ->and($owner->permissions->pluck('name')->sort()->values()->all())
        ->toBe(collect(app(PermissionCatalog::class)->all())->sort()->values()->all());
});

it('el Conductor solo ve sus albaranes asignados', function () {
    $tenant = makeTenant();
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER);

    inTenant($tenant, function () use ($driver) {
        expect($driver->hasPermissionTo('shipments.view_assigned_only'))->toBeTrue()
            ->and($driver->hasPermissionTo('pharmacies.access_all'))->toBeFalse();
    });
});

it('los roles de un cliente no dan permisos en otro cliente', function () {
    $a = makeTenant();
    $b = makeTenant();
    $user = makeTenantUser($a, role: BaseRole::OWNER);

    expect(inTenant($a, fn () => $user->fresh()->hasPermissionTo('users.create')))->toBeTrue()
        ->and(inTenant($b, fn () => $user->fresh()->getAllPermissions()->count()))->toBe(0);
});

it('provisionar dos veces no duplica roles', function () {
    $tenant = makeTenant();
    app(TenantRoleProvisioner::class)->provision($tenant);

    expect(Role::query()->where('team_id', $tenant->id)->count())->toBe(4);
});

it('falla con un error claro si el catálogo de permisos no está sincronizado', function () {
    Permission::query()->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $tenant = Tenant::factory()->create();

    expect(fn () => app(TenantRoleProvisioner::class)->provision($tenant))
        ->toThrow(LogicException::class, 'El catálogo de permisos no está sincronizado: ejecuta php artisan gesfar:sync-permissions.');
    expect(Role::query()->where('team_id', $tenant->id)->count())->toBe(0);
});

it('falla con un error claro si falta un permiso del catálogo', function () {
    Permission::query()->where('name', 'users.create')->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $tenant = Tenant::factory()->create();

    expect(fn () => app(TenantRoleProvisioner::class)->provision($tenant))
        ->toThrow(LogicException::class, 'El catálogo de permisos no está sincronizado: ejecuta php artisan gesfar:sync-permissions.');
});
