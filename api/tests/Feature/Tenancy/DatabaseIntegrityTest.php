<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * @param  array<string, mixed>  $attributes
 */
function integrityUserRow(array $attributes): void
{
    DB::table('users')->insert([
        'name' => 'Prueba',
        'password' => 'x',
        'created_at' => now(),
        'updated_at' => now(),
        ...$attributes,
    ]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function integrityRoleRow(array $attributes): void
{
    DB::table('roles')->insert(['name' => 'Rol suelto', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now(), ...$attributes]);
}

it('la base rechaza un rol sin cliente o de un cliente que no existe', function () {
    expect(fn () => integrityRoleRow(['team_id' => null]))->toThrow(QueryException::class)
        ->and(fn () => integrityRoleRow(['team_id' => 999999]))->toThrow(QueryException::class);
});

it('no se puede borrar un cliente que aún tiene roles', function () {
    $tenant = makeTenant();

    expect(fn () => DB::table('tenants')->where('id', $tenant->id)->delete())->toThrow(QueryException::class);
});

it('la base exige que el super-administrador no tenga cliente y que el resto de usuarios sí', function () {
    $tenant = makeTenant();

    expect(fn () => integrityUserRow(['email' => 'huerfano@x.es', 'is_superadmin' => false, 'tenant_id' => null]))
        ->toThrow(QueryException::class)
        ->and(fn () => integrityUserRow(['email' => 'admin-con-cliente@x.es', 'is_superadmin' => true, 'tenant_id' => $tenant->id]))
        ->toThrow(QueryException::class);

    integrityUserRow(['email' => 'admin@x.es', 'is_superadmin' => true, 'tenant_id' => null]);
    integrityUserRow(['email' => 'ana@x.es', 'is_superadmin' => false, 'tenant_id' => $tenant->id]);

    expect(DB::table('users')->whereIn('email', ['admin@x.es', 'ana@x.es'])->count())->toBe(2);
});

it('la factoría crea por defecto usuarios con cliente y no crea clientes de más con for() ni superadmin()', function () {
    $tenant = makeTenant();
    $withTenant = User::factory()->for($tenant)->create();
    $admin = User::factory()->superadmin()->create();

    expect($withTenant->tenant_id)->toBe($tenant->id)
        ->and($admin->tenant_id)->toBeNull()
        ->and(Tenant::query()->count())->toBe(1)
        ->and(User::factory()->create()->tenant_id)->not->toBeNull()
        ->and(Tenant::query()->count())->toBe(2);
});
