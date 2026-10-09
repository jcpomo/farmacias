<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use App\Support\Permissions\PermissionCatalog;
use Laravel\Sanctum\Sanctum;

/**
 * Cliente con sus 4 roles base, un rol propio «Repartidor» (solo shipments.view), su Titular y un farmacéutico.
 *
 * @return array{tenant: Tenant, owner: User, pharmacist: User, custom: Role}
 */
function rolesScenario(): array
{
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $custom = inTenant($tenant, function () use ($tenant): Role {
        $role = Role::query()->create(['name' => 'Repartidor', 'guard_name' => 'web', 'team_id' => $tenant->id]);
        $role->syncPermissions(['shipments.view']);

        return $role;
    });

    return compact('tenant', 'owner', 'pharmacist', 'custom');
}

function baseRole(Tenant $tenant, string $name): Role
{
    return Role::query()->where('team_id', $tenant->id)->where('name', $name)->firstOrFail();
}

it('lista los roles con el Titular primero, sus usuarios y sus permisos', function () {
    $s = rolesScenario();
    Sanctum::actingAs($s['owner']);

    $response = $this->getJson('/api/roles')->assertOk()
        ->assertJsonCount(5, 'data')
        ->assertJsonPath('data.0.name', BaseRole::OWNER)
        ->assertJsonPath('data.0.protected', true)
        ->assertJsonPath('data.0.users_count', 1);

    expect($response->json('data.0.permissions'))->toHaveCount(count(app(PermissionCatalog::class)->all()))
        ->and(collect($response->json('data'))->firstWhere('name', 'Repartidor'))->toBe([
            'id' => $s['custom']->id,
            'name' => 'Repartidor',
            'protected' => false,
            'users_count' => 0,
            'assignable' => true,
            'centers_assigned_only' => false,
            'permissions' => ['shipments.view'],
        ]);
});

it('con users.create o users.update se listan los roles sin la matriz de permisos', function () {
    $s = rolesScenario();
    Sanctum::actingAs(makeTenantUser($s['tenant'], ['users.create']));

    $first = $this->getJson('/api/roles')->assertOk()->json('data.0');

    expect($first)->toHaveKeys(['id', 'name', 'protected', 'users_count', 'assignable'])
        ->and($first)->not->toHaveKey('permissions');
    $this->getJson("/api/roles/{$s['custom']->id}")->assertForbidden();
});

it('sin roles.manage ni permisos de usuarios no se ven los roles ni el catálogo', function () {
    $s = rolesScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->getJson('/api/roles')->assertForbidden();
    $this->getJson('/api/permissions')->assertForbidden();
});

it('devuelve el catálogo de permisos agrupado por módulo y marca las restricciones', function () {
    $s = rolesScenario();
    Sanctum::actingAs($s['owner']);

    $modules = collect($this->getJson('/api/permissions')->assertOk()->json('data'));
    $centers = collect($modules->firstWhere('module', 'centers')['permissions']);

    expect($modules->first())->toMatchArray(['module' => 'pharmacies', 'label' => 'Farmacias'])
        ->and($centers->firstWhere('name', 'centers.view_assigned_only'))
        ->toBe(['name' => 'centers.view_assigned_only', 'label' => 'Solo centros asignados', 'restriction' => true])
        ->and($centers->firstWhere('name', 'centers.view')['restriction'])->toBeFalse();
});

it('crea un rol con permisos del catálogo', function () {
    $s = rolesScenario();
    Sanctum::actingAs($s['owner']);

    $id = $this->postJson('/api/roles', ['name' => ' Auxiliar ', 'permissions' => ['users.view', 'pharmacies.view']])->assertCreated()
        ->assertJsonPath('data.name', 'Auxiliar')
        ->assertJsonPath('data.protected', false)
        ->assertJsonPath('data.users_count', 0)
        ->assertJsonPath('data.permissions', ['pharmacies.view', 'users.view'])
        ->json('data.id');

    expect(Role::query()->findOrFail($id)->team_id)->toBe($s['tenant']->id);
});

it('valida el nombre (único en la cuenta y distinto de Titular) y que los permisos sean del catálogo', function () {
    $s = rolesScenario();
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/roles', ['name' => 'titular', 'permissions' => []])->assertStatus(422)
        ->assertJsonPath('errors.name.0', 'El nombre Titular está reservado.');
    $this->postJson('/api/roles', ['name' => BaseRole::DRIVER, 'permissions' => []])->assertStatus(422)
        ->assertJsonPath('errors.name.0', 'Ya existe un rol con ese nombre.');
    $this->postJson('/api/roles', ['name' => 'Volador', 'permissions' => ['pharmacies.fly']])->assertStatus(422)
        ->assertJsonValidationErrors('permissions.0');
});

it('el mismo nombre de rol puede existir en otra cuenta', function () {
    Sanctum::actingAs(rolesScenario()['owner']);
    $this->postJson('/api/roles', ['name' => 'Auxiliar', 'permissions' => []])->assertCreated();

    Sanctum::actingAs(rolesScenario()['owner']);
    $this->postJson('/api/roles', ['name' => 'Auxiliar', 'permissions' => []])->assertCreated();
});

it('los nuevos permisos de un rol llegan a sus usuarios en la siguiente petición', function () {
    $s = rolesScenario();
    $pharmacistRole = baseRole($s['tenant'], BaseRole::PHARMACIST);
    Sanctum::actingAs($s['owner']);

    $this->putJson("/api/roles/{$pharmacistRole->id}", ['name' => BaseRole::PHARMACIST, 'permissions' => ['pharmacies.view', 'pharmacies.update']])
        ->assertOk()
        ->assertJsonPath('data.permissions', ['pharmacies.update', 'pharmacies.view']);

    Sanctum::actingAs($s['pharmacist']);
    expect($this->getJson('/api/auth/me')->assertOk()->json('data.permissions'))->toBe(['pharmacies.update', 'pharmacies.view']);
});

it('el rol Titular no se puede editar ni borrar', function () {
    $s = rolesScenario();
    $ownerRole = baseRole($s['tenant'], BaseRole::OWNER);
    Sanctum::actingAs($s['owner']);

    $this->putJson("/api/roles/{$ownerRole->id}", ['name' => BaseRole::OWNER, 'permissions' => []])->assertForbidden()
        ->assertJsonPath('code', 'ROLE_PROTECTED')
        ->assertJsonPath('message', 'El rol Titular está protegido: no se puede modificar ni eliminar.');
    $this->deleteJson("/api/roles/{$ownerRole->id}")->assertForbidden()->assertJsonPath('code', 'ROLE_PROTECTED');

    expect($ownerRole->permissions()->count())->toBe(count(app(PermissionCatalog::class)->all()));
});

it('no se borra un rol con usuarios, aunque estén desactivados', function () {
    $s = rolesScenario();
    $inactive = makeTenantUser($s['tenant'], role: 'Repartidor', attributes: ['active' => false]);
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/roles/{$s['custom']->id}")->assertStatus(409)->assertJsonPath('code', 'RESOURCE_IN_USE');

    inTenant($s['tenant'], fn () => $inactive->syncRoles([]));
    $this->deleteJson("/api/roles/{$s['custom']->id}")->assertNoContent();
    expect(Role::query()->find($s['custom']->id))->toBeNull();
});

it('sin roles.manage no se crean, editan ni borran roles', function () {
    $s = rolesScenario();
    Sanctum::actingAs(makeTenantUser($s['tenant'], ['users.create', 'users.update']));

    $this->postJson('/api/roles', ['name' => 'X', 'permissions' => []])->assertForbidden();
    $this->putJson("/api/roles/{$s['custom']->id}", ['name' => 'X', 'permissions' => []])->assertForbidden();
    $this->deleteJson("/api/roles/{$s['custom']->id}")->assertForbidden();
});

it('aísla los roles entre clientes', function () {
    $victim = rolesScenario();
    $intruder = rolesScenario();
    inTenant($victim['tenant'], fn () => Role::query()->create(['name' => 'Solo de la víctima', 'guard_name' => 'web', 'team_id' => $victim['tenant']->id]));

    assertTenantIsolation($this, $intruder['owner'], $victim['custom']->id, [
        'list' => '/api/roles',
        'show' => '/api/roles/{id}',
        'update' => ['/api/roles/{id}', ['name' => 'Robado', 'permissions' => []]],
        'delete' => '/api/roles/{id}',
        'link' => [['POST', '/api/users', ['name' => 'X', 'email' => 'x@intruso.es', 'role' => 'Solo de la víctima', 'pharmacy_ids' => []], 'role']],
    ]);

    expect(Role::query()->findOrFail($victim['custom']->id)->name)->toBe('Repartidor');
});
