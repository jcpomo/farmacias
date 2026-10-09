<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * Farmacias A, B y C. «Solo A» (A), «A y B» (A y B) y «Solo B» (B). Farmacéutico de B.
 *
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, c: Pharmacy, owner: User, pharmacistB: User, onlyA: Center, ab: Center, onlyB: Center}
 */
function centerPharmaciesScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $c = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia C']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacistB = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $pharmacistB->pharmacies()->attach($b->id);
    $onlyA = makeCenter($tenant, [$a], ['nombre_centro' => 'Solo A']);
    $ab = makeCenter($tenant, [$a, $b], ['nombre_centro' => 'A y B']);
    $onlyB = makeCenter($tenant, [$b], ['nombre_centro' => 'Solo B']);

    return compact('tenant', 'a', 'b', 'c', 'owner', 'pharmacistB', 'onlyA', 'ab', 'onlyB');
}

it('no deja borrar la única farmacia de un centro', function () {
    $s = centerPharmaciesScenario();
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/pharmacies/{$s['a']->id}")->assertStatus(409)
        ->assertJsonPath('code', 'RESOURCE_IN_USE')
        ->assertJsonPath('message', 'Esta farmacia atiende en exclusiva a 1 centro. Asígnale otra farmacia o bórralo antes.');

    makeCenter($s['tenant'], [$s['a']]);
    $this->deleteJson("/api/pharmacies/{$s['a']->id}")->assertStatus(409)
        ->assertJsonPath('message', 'Esta farmacia atiende en exclusiva a 2 centros. Asígnales otra farmacia o bórralos antes.');

    expect(inTenant($s['tenant'], fn () => Pharmacy::query()->whereKey($s['a']->id)->exists()))->toBeTrue();
});

it('borra una farmacia que no es exclusiva y la quita de todos sus centros, también de la papelera', function () {
    $s = centerPharmaciesScenario();
    inTenant($s['tenant'], fn () => $s['onlyA']->delete());
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/pharmacies/{$s['a']->id}")->assertNoContent();

    expect(DB::table('center_pharmacy')->where('pharmacy_id', $s['a']->id)->count())->toBe(0)
        ->and(DB::table('center_pharmacy')->where('center_id', $s['ab']->id)->pluck('pharmacy_id')->map(fn ($id): int => (int) $id)->all())->toBe([$s['b']->id]);
});

it('solo cuentan las farmacias vivas: si la otra farmacia del centro está borrada, esta es exclusiva', function () {
    $s = centerPharmaciesScenario();
    // Borrado directo del modelo: la fila de center_pharmacy de B se queda, como un dato antiguo.
    inTenant($s['tenant'], fn () => $s['b']->delete());
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/pharmacies/{$s['a']->id}")->assertStatus(409)
        ->assertJsonPath('message', 'Esta farmacia atiende en exclusiva a 2 centros. Asígnales otra farmacia o bórralos antes.');
});

it('lista los centros visibles que atiende una farmacia', function () {
    $s = centerPharmaciesScenario();
    Sanctum::actingAs($s['owner']);

    $response = $this->getJson("/api/pharmacies/{$s['a']->id}/centers?sort=nombre_centro")->assertOk()->assertJsonPath('meta.total', 2);
    expect(array_column($response->json('data'), 'nombre_centro'))->toBe(['A y B', 'Solo A'])
        ->and($response->json('data.0.pharmacies'))->toBe([['id' => $s['a']->id, 'name' => 'Farmacia A'], ['id' => $s['b']->id, 'name' => 'Farmacia B']]);
    $this->getJson("/api/pharmacies/{$s['a']->id}/centers?search=solo")->assertOk()->assertJsonPath('meta.total', 1);
    $this->getJson("/api/pharmacies/{$s['c']->id}/centers")->assertOk()->assertJsonPath('meta.total', 0);

    Sanctum::actingAs($s['pharmacistB']);
    $this->getJson("/api/pharmacies/{$s['b']->id}/centers")->assertOk()->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.pharmacies', fn (array $pharmacies) => ! in_array('Farmacia A', array_column($pharmacies, 'name'), true));
    $this->getJson("/api/pharmacies/{$s['a']->id}/centers")->assertNotFound();
});

it('exige ver la farmacia y centers.view', function () {
    $s = centerPharmaciesScenario();
    $technician = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN);
    $technician->pharmacies()->attach($s['b']->id);
    $pharmaciesOnly = makeTenantUser($s['tenant'], ['pharmacies.view']);
    $pharmaciesOnly->pharmacies()->attach($s['b']->id);

    Sanctum::actingAs($technician);
    $this->getJson("/api/pharmacies/{$s['b']->id}/centers")->assertForbidden();
    Sanctum::actingAs($pharmaciesOnly);
    $this->getJson("/api/pharmacies/{$s['b']->id}/centers")->assertForbidden();
});

it('aísla los centros de una farmacia entre clientes', function () {
    $victim = centerPharmaciesScenario();
    $intruder = centerPharmaciesScenario();

    assertTenantIsolation($this, $intruder['owner'], $victim['a']->id, [
        'show' => '/api/pharmacies/{id}/centers',
        'delete' => '/api/pharmacies/{id}',
    ]);
});
