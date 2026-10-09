<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use App\Support\Permissions\PermissionCatalog;
use App\Support\Permissions\RoleCeiling;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * Farmacias A y B. El prefijo evita colisiones de email entre dos escenarios (email único global). Olga (Titular, en A), Pablo (farmacéutico de A), Tomás (técnico de A) y Berta (técnica de B).
 * Centros: «Centro A» (A), «Centro B» (B) y «Centro AB» (A y B).
 *
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, owner: User, pharmacist: User, techA: User, techB: User, centerA: Center, centerB: Center, centerAB: Center}
 */
function techniciansScenario(string $emailPrefix = ''): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Titular']);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['name' => 'Pablo', 'last_name' => 'Farmacéutico']);
    $techA = makeTenantUser($tenant, role: BaseRole::TECHNICIAN, attributes: ['name' => 'Tomás', 'last_name' => 'Técnico', 'email' => $emailPrefix.'tomas@farmacia.es']);
    $techB = makeTenantUser($tenant, role: BaseRole::TECHNICIAN, attributes: ['name' => 'Berta', 'last_name' => 'Técnica', 'email' => $emailPrefix.'berta@farmacia.es']);
    $owner->pharmacies()->attach($a->id);
    $pharmacist->pharmacies()->attach($a->id);
    $techA->pharmacies()->attach($a->id);
    $techB->pharmacies()->attach($b->id);
    $centerA = makeCenter($tenant, [$a], ['nombre_centro' => 'Centro A']);
    $centerB = makeCenter($tenant, [$b], ['nombre_centro' => 'Centro B']);
    $centerAB = makeCenter($tenant, [$a, $b], ['nombre_centro' => 'Centro AB']);

    return compact('tenant', 'a', 'b', 'owner', 'pharmacist', 'techA', 'techB', 'centerA', 'centerB', 'centerAB');
}

/**
 * @return list<int>
 */
function technicianIdsOf(Tenant $tenant, Center $center): array
{
    return inTenant($tenant, fn () => $center->technicians()->orderBy('users.id')->pluck('users.id')->map(fn ($id): int => (int) $id)->all());
}

/**
 * @return list<int>
 */
function assignedCenterIdsOf(Tenant $tenant, User $user): array
{
    return inTenant($tenant, fn () => $user->centers()->orderBy('centers.id')->pluck('centers.id')->map(fn ($id): int => (int) $id)->all());
}

/**
 * Cuerpo de PUT /users/{id} para el técnico Tomás.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function technicianUserPayload(Pharmacy $pharmacy, array $overrides = []): array
{
    return array_replace([
        'name' => 'Tomás',
        'last_name' => 'Técnico',
        'email' => 'tomas@farmacia.es',
        'role' => BaseRole::TECHNICIAN,
        'pharmacy_ids' => [$pharmacy->id],
    ], $overrides);
}

it('el titular asigna técnicos y sustituye la lista', function () {
    $s = techniciansScenario();
    Sanctum::actingAs($s['owner']);
    $url = "/api/centers/{$s['centerA']->id}/technicians";

    $this->putJson($url, ['user_ids' => [$s['techA']->id]])->assertOk()
        ->assertJsonPath('data.technicians', [['id' => $s['techA']->id, 'name' => 'Tomás Técnico', 'email' => 'tomas@farmacia.es', 'removable' => true]]);
    $this->putJson($url, ['user_ids' => []])->assertOk()->assertJsonPath('data.technicians', []);
    $this->putJson($url, [])->assertStatus(422)->assertJsonValidationErrors('user_ids');
});

it('rechaza un técnico al que ninguna de sus farmacias le da acceso al centro', function () {
    $s = techniciansScenario();
    Sanctum::actingAs($s['owner']);

    $this->putJson("/api/centers/{$s['centerA']->id}/technicians", ['user_ids' => [$s['techA']->id, $s['techB']->id]])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['user_ids.1' => 'Ninguna farmacia de Berta Técnica atiende este centro.']);
    expect(technicianIdsOf($s['tenant'], $s['centerA']))->toBe([]);

    $this->putJson("/api/centers/{$s['centerAB']->id}/technicians", ['user_ids' => [$s['techA']->id, $s['techB']->id]])->assertOk();
});

it('quien asigna solo elige usuarios que ve', function () {
    $s = techniciansScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->putJson("/api/centers/{$s['centerA']->id}/technicians", ['user_ids' => [$s['techB']->id]])->assertStatus(422)
        ->assertJsonValidationErrors('user_ids.0');
});

it('techo de privilegios: el farmacéutico asigna técnicos, pero no a un Titular ni a quien tiene más permisos que él', function () {
    $s = techniciansScenario();
    $manager = makeTenantUser($s['tenant'], attributes: ['name' => 'Elena']);
    inTenant($s['tenant'], function () use ($s, $manager): void {
        $role = Role::query()->create(['name' => 'Encargado', 'guard_name' => 'web', 'team_id' => $s['tenant']->id]);
        $role->syncPermissions(['users.view', 'users.delete']);
        $manager->assignRole($role);
    });
    $manager->pharmacies()->attach($s['a']->id);
    Sanctum::actingAs($s['pharmacist']);
    $url = "/api/centers/{$s['centerA']->id}/technicians";

    $this->putJson($url, ['user_ids' => [$s['techA']->id]])->assertOk();
    $this->putJson($url, ['user_ids' => [$s['owner']->id]])->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN')
        ->assertJsonPath('message', 'Solo un Titular puede gestionar a otro Titular.');
    $this->putJson($url, ['user_ids' => [$manager->fresh()->id]])->assertForbidden()
        ->assertJsonPath('message', 'No puedes gestionar a un usuario con permisos que tú no tienes.');
});

it('conserva los técnicos que quien asigna no ve', function () {
    $s = techniciansScenario();
    $s['centerAB']->technicians()->attach($s['techB']->id);
    Sanctum::actingAs($s['pharmacist']);

    $this->putJson("/api/centers/{$s['centerAB']->id}/technicians", ['user_ids' => [$s['techA']->id]])->assertOk()
        ->assertJsonPath('data.technicians', [['id' => $s['techA']->id, 'name' => 'Tomás Técnico', 'email' => 'tomas@farmacia.es', 'removable' => true]]);
    expect(technicianIdsOf($s['tenant'], $s['centerAB']))->toBe([$s['techA']->id, $s['techB']->id]);
});

it('sin centers.update no se asignan técnicos', function () {
    $s = techniciansScenario();
    $s['centerA']->technicians()->attach($s['techA']->id);
    Sanctum::actingAs($s['techA']);

    $this->putJson("/api/centers/{$s['centerA']->id}/technicians", ['user_ids' => []])->assertForbidden();
});

it('desde usuarios, center_ids sustituye los centros asignados y se devuelve en la ficha', function () {
    $s = techniciansScenario();
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/users', [
        'name' => 'Lucía', 'last_name' => 'Gómez', 'email' => 'lucia@farmacia.es', 'role' => BaseRole::TECHNICIAN,
        'pharmacy_ids' => [$s['a']->id], 'center_ids' => [$s['centerA']->id],
    ])->assertCreated()->assertJsonPath('data.centers', [['id' => $s['centerA']->id, 'nombre_centro' => 'Centro A']]);

    $url = "/api/users/{$s['techA']->id}";
    $this->putJson($url, technicianUserPayload($s['a'], ['center_ids' => [$s['centerB']->id]]))->assertStatus(422)
        ->assertJsonValidationErrors(['center_ids.0' => 'Ninguna farmacia de Tomás Técnico atiende este centro.']);
    $this->putJson($url, technicianUserPayload($s['a'], ['center_ids' => [$s['centerAB']->id, $s['centerA']->id]]))->assertOk()
        ->assertJsonPath('data.centers', [
            ['id' => $s['centerA']->id, 'nombre_centro' => 'Centro A'],
            ['id' => $s['centerAB']->id, 'nombre_centro' => 'Centro AB'],
        ]);
    $this->putJson($url, technicianUserPayload($s['a']))->assertOk()->assertJsonCount(2, 'data.centers');
    // Las farmacias nuevas cuentan ya para los centros del mismo envío.
    $this->putJson($url, technicianUserPayload($s['b'], ['center_ids' => [$s['centerB']->id]]))->assertOk()
        ->assertJsonPath('data.centers', [['id' => $s['centerB']->id, 'nombre_centro' => 'Centro B']]);
    $this->putJson($url, technicianUserPayload($s['b'], ['center_ids' => []]))->assertOk()->assertJsonPath('data.centers', []);
});

it('center_ids solo admite centros visibles para quien asigna y conserva los que no ve', function () {
    $s = techniciansScenario();
    inTenant($s['tenant'], fn () => $s['pharmacist']->givePermissionTo('users.update'));
    // Asignación antigua a un centro que Pablo no ve.
    $s['centerB']->technicians()->attach($s['techA']->id);
    Sanctum::actingAs($s['pharmacist']->fresh());
    $url = "/api/users/{$s['techA']->id}";

    $this->putJson($url, technicianUserPayload($s['a'], ['center_ids' => [$s['centerB']->id]]))->assertStatus(422)
        ->assertJsonValidationErrors('center_ids.0');
    $this->putJson($url, technicianUserPayload($s['a'], ['center_ids' => [$s['centerA']->id]]))->assertOk()
        ->assertJsonPath('data.centers', [['id' => $s['centerA']->id, 'nombre_centro' => 'Centro A']]);
    expect(assignedCenterIdsOf($s['tenant'], $s['techA']))->toBe([$s['centerA']->id, $s['centerB']->id]);
});

it('borrar un usuario vacía sus centros asignados', function () {
    $s = techniciansScenario();
    $s['centerA']->technicians()->attach($s['techA']->id);
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/users/{$s['techA']->id}")->assertNoContent();

    expect(DB::table('center_user')->where('user_id', $s['techA']->id)->count())->toBe(0);
});

it('un farmacéutico con users.update asigna el rol Técnico y gestiona a un técnico: las restricciones no cuentan para el techo', function () {
    $s = techniciansScenario();
    inTenant($s['tenant'], fn () => $s['pharmacist']->givePermissionTo('users.update'));
    $pharmacist = $s['pharmacist']->fresh();
    $technicianRole = inTenant($s['tenant'], fn () => Role::query()->inCurrentTenant()->where('name', BaseRole::TECHNICIAN)->firstOrFail());

    expect(inTenant($s['tenant'], fn () => RoleCeiling::canAssign($pharmacist, $technicianRole)))->toBeTrue()
        ->and(inTenant($s['tenant'], fn () => RoleCeiling::manageDenial($pharmacist, $s['techA']->fresh())))->toBeNull();

    Sanctum::actingAs($pharmacist);
    $this->putJson("/api/users/{$s['techA']->id}", technicianUserPayload($s['a'], ['name' => 'Tomasito']))->assertOk()
        ->assertJsonPath('data.name', 'Tomasito');
});

it('GET /roles marca los roles limitados a centros asignados, también sin roles.manage', function () {
    $s = techniciansScenario();
    inTenant($s['tenant'], fn () => $s['pharmacist']->givePermissionTo('users.update'));
    Sanctum::actingAs($s['pharmacist']->fresh());

    $response = $this->getJson('/api/roles')->assertOk()->assertJsonMissingPath('data.0.permissions');
    $roles = collect($response->json('data'))->pluck('centers_assigned_only', 'name');

    expect($roles[BaseRole::TECHNICIAN])->toBeTrue()
        ->and($roles[BaseRole::PHARMACIST])->toBeFalse()
        ->and($roles[BaseRole::DRIVER])->toBeFalse()
        // El Titular tiene todos los permisos (también la restricción), pero ve todos los centros.
        ->and($roles[BaseRole::OWNER])->toBeFalse();
});

it('GET /users?filter[centers_assigned_only]=true lista solo los candidatos a técnico visibles', function () {
    $s = techniciansScenario();
    Sanctum::actingAs($s['owner']);

    $ids = $this->getJson('/api/users?filter[centers_assigned_only]=true&per_page=100')->assertOk()->json('data.*.id');
    expect($ids)->toEqualCanonicalizing([$s['techA']->id, $s['techB']->id]);

    Sanctum::actingAs($s['pharmacist']);
    $this->getJson('/api/users?filter[centers_assigned_only]=true')->assertOk()
        ->assertJsonPath('data.*.id', [$s['techA']->id]);
});

it('aísla los técnicos y los centros asignados entre clientes', function () {
    $victim = techniciansScenario('victima.');
    $intruder = techniciansScenario();

    assertTenantIsolation($this, $intruder['owner'], $victim['centerA']->id, [
        'update' => ['/api/centers/{id}/technicians', ['user_ids' => []]],
        'link' => [['PUT', "/api/centers/{$intruder['centerA']->id}/technicians", ['user_ids' => [$victim['techA']->id]], 'user_ids.0']],
    ]);
    $this->putJson("/api/users/{$intruder['techA']->id}", technicianUserPayload($intruder['a'], ['center_ids' => [$victim['centerA']->id]]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('center_ids.0');
});

it('sin centers.view, center_ids se ignora: no se valida y los centros asignados no cambian', function () {
    $s = techniciansScenario();
    $driver = makeTenantUser($s['tenant'], role: BaseRole::DRIVER, attributes: ['name' => 'Dario', 'email' => 'dario@farmacia.es']);
    $driver->pharmacies()->attach($s['a']->id);
    $s['centerA']->technicians()->attach($driver->id);
    // Gestor sin centers.view: users.update más todos los permisos del Conductor (pasa el techo).
    $permissions = inTenant($s['tenant'], fn () => Role::query()->inCurrentTenant()->where('name', BaseRole::DRIVER)->firstOrFail()
        ->permissions->pluck('name')->push('users.view', 'users.update')->all());
    $actor = makeTenantUser($s['tenant'], $permissions, attributes: ['name' => 'Gestor']);
    $actor->pharmacies()->attach($s['a']->id);
    Sanctum::actingAs($actor);
    $payload = ['name' => 'Dario', 'email' => 'dario@farmacia.es', 'role' => BaseRole::DRIVER, 'pharmacy_ids' => [$s['a']->id]];

    $this->putJson("/api/users/{$driver->id}", $payload + ['center_ids' => []])->assertOk()
        ->assertJsonPath('data.centers', []);
    $this->putJson("/api/users/{$driver->id}", $payload + ['center_ids' => 'basura'])->assertOk();
    expect(assignedCenterIdsOf($s['tenant'], $driver))->toBe([$s['centerA']->id]);
});

it('el techo gobierna los cambios, no mantener: un técnico que quien asigna no puede gestionar se conserva', function () {
    $s = techniciansScenario();
    $s['centerA']->technicians()->attach([$s['techA']->id, $s['owner']->id]);
    Sanctum::actingAs($s['pharmacist']);
    $url = "/api/centers/{$s['centerA']->id}/technicians";
    $both = [$s['techA']->id, $s['owner']->id];
    $expected = [$s['owner']->id, $s['techA']->id];
    sort($expected);

    $this->putJson($url, ['user_ids' => $both])->assertOk();
    expect(technicianIdsOf($s['tenant'], $s['centerA']))->toBe($expected);

    $this->putJson($url, ['user_ids' => [$s['techA']->id]])->assertOk();
    expect(technicianIdsOf($s['tenant'], $s['centerA']))->toBe($expected);

    // Omitirlos todos quita al técnico gestionable, pero el Titular se queda.
    $this->putJson($url, ['user_ids' => []])->assertOk();
    expect(technicianIdsOf($s['tenant'], $s['centerA']))->toBe([$s['owner']->id]);

    // Añadir a un Titular nuevo sigue prohibido.
    $s['centerA']->technicians()->detach($s['owner']->id);
    $this->putJson($url, ['user_ids' => [$s['techA']->id, $s['owner']->id]])->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
});

it('editar a un técnico conserva sus asignaciones a centros en la papelera', function () {
    $s = techniciansScenario();
    $s['centerA']->technicians()->attach($s['techA']->id);
    inTenant($s['tenant'], fn () => $s['centerA']->delete());
    Sanctum::actingAs($s['owner']);

    $this->putJson("/api/users/{$s['techA']->id}", technicianUserPayload($s['a'], ['center_ids' => [$s['centerAB']->id]]))->assertOk();
    expect(DB::table('center_user')->where('user_id', $s['techA']->id)->pluck('center_id')->map(fn ($id): int => (int) $id)->sort()->values()->all())
        ->toBe(collect([$s['centerA']->id, $s['centerAB']->id])->sort()->values()->all());

    $this->postJson("/api/centers/{$s['centerA']->id}/restore")->assertOk();
    expect(technicianIdsOf($s['tenant'], $s['centerA']))->toBe([$s['techA']->id]);
});

it('las restricciones del catálogo son exactamente centers y shipments view_assigned_only', function () {
    $restrictions = collect(app(PermissionCatalog::class)->all())
        ->filter(fn (string $name): bool => PermissionCatalog::isRestriction($name))
        ->sort()->values()->all();

    expect($restrictions)->toBe(['centers.view_assigned_only', 'shipments.view_assigned_only']);
});

it('reenviar un centro ya asignado que ninguna farmacia atiende ya no falla: quitar una farmacia no borra la asignación', function () {
    $s = techniciansScenario();
    $s['centerAB']->technicians()->attach($s['techA']->id);
    inTenant($s['tenant'], fn () => $s['centerAB']->pharmacies()->detach($s['a']->id));
    Sanctum::actingAs($s['owner']);
    $url = "/api/users/{$s['techA']->id}";

    $this->putJson($url, technicianUserPayload($s['a'], ['name' => 'Tomasito', 'center_ids' => [$s['centerAB']->id]]))->assertOk()
        ->assertJsonPath('data.name', 'Tomasito')
        ->assertJsonPath('data.centers', [['id' => $s['centerAB']->id, 'nombre_centro' => 'Centro AB']]);
    expect(assignedCenterIdsOf($s['tenant'], $s['techA']))->toBe([$s['centerAB']->id]);

    // Un centro nuevo que no atiende ninguna farmacia suya sigue rechazado.
    $this->putJson($url, technicianUserPayload($s['a'], ['center_ids' => [$s['centerAB']->id, $s['centerB']->id]]))->assertStatus(422)
        ->assertJsonValidationErrors(['center_ids.1' => 'Ninguna farmacia de Tomás Técnico atiende este centro.']);
});

it('quitar la farmacia al técnico en el mismo envío que reenvía su centro conserva la asignación', function () {
    $s = techniciansScenario();
    $s['centerA']->technicians()->attach($s['techA']->id);
    Sanctum::actingAs($s['owner']);

    $this->putJson("/api/users/{$s['techA']->id}", technicianUserPayload($s['b'], ['center_ids' => [$s['centerA']->id]]))->assertOk()
        ->assertJsonPath('data.centers', [['id' => $s['centerA']->id, 'nombre_centro' => 'Centro A']]);
    expect(assignedCenterIdsOf($s['tenant'], $s['techA']))->toBe([$s['centerA']->id]);
});

it('devuelve todos los errores de asignación de una vez, por posición', function () {
    $s = techniciansScenario();
    $techC = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['name' => 'Carla', 'last_name' => 'Técnica', 'email' => 'carla@farmacia.es']);
    $techC->pharmacies()->attach($s['b']->id);
    $centerB2 = makeCenter($s['tenant'], [$s['b']], ['nombre_centro' => 'Centro B2']);
    Sanctum::actingAs($s['owner']);

    $this->putJson("/api/centers/{$s['centerA']->id}/technicians", ['user_ids' => [$s['techB']->id, $s['techA']->id, $techC->id]])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['user_ids.0' => 'Ninguna farmacia de Berta Técnica atiende este centro.', 'user_ids.2' => 'Ninguna farmacia de Carla Técnica atiende este centro.'])
        ->assertJsonMissingValidationErrors('user_ids.1');

    $this->putJson("/api/users/{$s['techA']->id}", technicianUserPayload($s['a'], ['center_ids' => [$s['centerB']->id, $centerB2->id]]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['center_ids.0', 'center_ids.1']);
});

it('cada técnico de la ficha indica si quien la pide puede quitarlo', function () {
    $s = techniciansScenario();
    $s['centerA']->technicians()->attach([$s['techA']->id, $s['owner']->id]);
    Sanctum::actingAs($s['pharmacist']);

    $this->getJson("/api/centers/{$s['centerA']->id}")->assertOk()
        ->assertJsonPath('data.technicians.*.removable', [false, true]);
    Sanctum::actingAs($s['owner']);
    $this->getJson("/api/centers/{$s['centerA']->id}")->assertOk()
        ->assertJsonPath('data.technicians.*.removable', [true, true]);
});

it('sin users.view la ficha del centro no trae técnicos (sus emails son datos personales), pero sí las farmacias', function () {
    $s = techniciansScenario();
    $s['centerA']->technicians()->attach($s['techA']->id);
    Sanctum::actingAs($s['techA']);

    $this->getJson("/api/centers/{$s['centerA']->id}")->assertOk()
        ->assertJsonPath('data.technicians', [])
        ->assertJsonPath('data.pharmacies', [['id' => $s['a']->id, 'name' => 'Farmacia A']]);
});
