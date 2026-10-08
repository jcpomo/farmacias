<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * Cliente con dos farmacias (A en Valencia y B en Alicante), su Titular y un farmacéutico asignado solo a A.
 *
 * @param  array<string, mixed>  $tenantAttributes
 * @return array{tenant: Tenant, owner: User, pharmacist: User, a: Pharmacy, b: Pharmacy}
 */
function pharmacyScenario(array $tenantAttributes = []): array
{
    $tenant = makeTenant($tenantAttributes);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A', 'city' => 'Valencia']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B', 'city' => 'Alicante']));
    $pharmacist->pharmacies()->attach($a->id);

    return compact('tenant', 'owner', 'pharmacist', 'a', 'b');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function pharmacyPayload(array $overrides = []): array
{
    return array_replace([
        'name' => 'Farmacia Ruzafa',
        'nif' => 'B12345678',
        'city' => 'Valencia',
        'province' => 'Valencia',
        'owner_email' => 'titular@ruzafa.es',
        'has_robot' => true,
        'robot_space_area' => 12.5,
        'num_technicians' => 2,
        'pharmacy_systems' => ['Nixfarma', 'Farmatic'],
    ], $overrides);
}

it('el titular lista todas las farmacias con su número de usuarios', function () {
    $s = pharmacyScenario();
    Sanctum::actingAs($s['owner']);

    $this->getJson('/api/pharmacies?sort=name')->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.name', 'Farmacia A')
        ->assertJsonPath('data.0.users_count', 1)
        ->assertJsonPath('data.1.name', 'Farmacia B')
        ->assertJsonPath('data.1.users_count', 0);
});

it('busca por nombre o ciudad y ordena por ciudad', function () {
    $s = pharmacyScenario();
    Sanctum::actingAs($s['owner']);

    $this->getJson('/api/pharmacies?search=alicante')->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.name', 'Farmacia B');
    $this->getJson('/api/pharmacies?sort=-city')->assertOk()->assertJsonPath('data.0.city', 'Valencia');
});

it('un farmacéutico sin acceso a todas solo ve sus farmacias y las demás responden 404', function () {
    $s = pharmacyScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->getJson('/api/pharmacies')->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $s['a']->id);
    $this->getJson("/api/pharmacies/{$s['a']->id}")->assertOk()->assertJsonPath('data.name', 'Farmacia A');
    $this->getJson("/api/pharmacies/{$s['b']->id}")->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
});

it('sin pharmacies.view no se puede listar', function () {
    $s = pharmacyScenario();
    Sanctum::actingAs(makeTenantUser($s['tenant'], role: BaseRole::DRIVER));

    $this->getJson('/api/pharmacies')->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
});

it('el titular crea una farmacia con todos sus campos', function () {
    $s = pharmacyScenario();
    Sanctum::actingAs($s['owner']);

    $response = $this->postJson('/api/pharmacies', pharmacyPayload())->assertCreated()
        ->assertJsonPath('data.name', 'Farmacia Ruzafa')
        ->assertJsonPath('data.owner_email', 'titular@ruzafa.es')
        ->assertJsonPath('data.has_robot', true)
        ->assertJsonPath('data.has_robot_space', false)
        ->assertJsonPath('data.robot_space_area', 12.5)
        ->assertJsonPath('data.num_technicians', 2)
        ->assertJsonPath('data.pharmacy_systems', ['Nixfarma', 'Farmatic'])
        ->assertJsonPath('data.country', 'España')
        ->assertJsonPath('data.users_count', 0);

    $pharmacy = inTenant($s['tenant'], fn () => Pharmacy::query()->findOrFail($response->json('data.id')));
    expect($pharmacy->tenant_id)->toBe($s['tenant']->id);
});

it('quien no ve todas las farmacias queda asignado a la que crea', function () {
    $s = pharmacyScenario();
    Sanctum::actingAs(makeTenantUser($s['tenant'], ['pharmacies.view', 'pharmacies.create']));

    $id = $this->postJson('/api/pharmacies', pharmacyPayload())->assertCreated()
        ->assertJsonPath('data.users_count', 1)
        ->json('data.id');

    $this->getJson('/api/pharmacies')->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $id);
});

it('no permite superar las farmacias del plan', function () {
    $s = pharmacyScenario(['max_pharmacies' => 2]);
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/pharmacies', pharmacyPayload())->assertStatus(422)->assertJsonPath('code', 'PLAN_LIMIT_REACHED');
});

it('valida los campos', function () {
    $s = pharmacyScenario();
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/pharmacies', pharmacyPayload([
        'name' => '',
        'owner_email' => 'no-es-email',
        'pharmacy_systems' => 'Nixfarma',
        'num_technicians' => -1,
    ]))->assertStatus(422)->assertJsonValidationErrors(['name', 'owner_email', 'pharmacy_systems', 'num_technicians']);
});

it('edita una farmacia visible y responde 403 sin permiso o 404 si no es visible', function () {
    $s = pharmacyScenario();
    Sanctum::actingAs($s['owner']);
    $this->putJson("/api/pharmacies/{$s['a']->id}", pharmacyPayload(['name' => 'Farmacia A Centro', 'pharmacy_systems' => []]))->assertOk()
        ->assertJsonPath('data.name', 'Farmacia A Centro')
        ->assertJsonPath('data.pharmacy_systems', []);

    Sanctum::actingAs($s['pharmacist']);
    $this->putJson("/api/pharmacies/{$s['a']->id}", pharmacyPayload())->assertForbidden();
    $this->deleteJson("/api/pharmacies/{$s['a']->id}")->assertForbidden();
    $this->putJson("/api/pharmacies/{$s['b']->id}", pharmacyPayload())->assertNotFound();
});

it('borra con borrado lógico, quita las asignaciones y no deja borrar la última farmacia', function () {
    $s = pharmacyScenario();
    $s['pharmacist']->pharmacies()->attach($s['b']->id);
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/pharmacies/{$s['b']->id}")->assertNoContent();

    expect(Pharmacy::query()->withoutGlobalScopes()->find($s['b']->id)?->trashed())->toBeTrue()
        ->and(DB::table('pharmacy_user')->where('pharmacy_id', $s['b']->id)->count())->toBe(0);

    $this->deleteJson("/api/pharmacies/{$s['a']->id}")->assertStatus(422)
        ->assertJsonPath('code', 'LAST_PHARMACY')
        ->assertJsonPath('message', 'No se puede eliminar la única farmacia de la cuenta.');
});

it('aísla las farmacias entre clientes', function () {
    $victim = pharmacyScenario()['a'];
    $intruder = pharmacyScenario()['owner'];

    assertTenantIsolation($this, $intruder, $victim->id, [
        'list' => '/api/pharmacies',
        'show' => '/api/pharmacies/{id}',
        'update' => ['/api/pharmacies/{id}', pharmacyPayload()],
        'delete' => '/api/pharmacies/{id}',
    ]);

    $stored = Pharmacy::query()->withoutGlobalScopes()->findOrFail($victim->id);
    expect($stored->trashed())->toBeFalse()->and($stored->name)->toBe('Farmacia A');
});
