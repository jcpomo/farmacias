<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Shipments\DriverEligibility;
use App\Support\Permissions\BaseRole;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Farmacias A y B. En A: farmacéutico (Pablo), conductora (Ana), conductor desactivado (Iván), técnico (Teo) y un
 * administrativo con solo shipments.create (Cleo, sin users.view). En B: conductor (Bruno). El Titular (Olga) no tiene
 * farmacias asignadas pero sí acceso a todas.
 *
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, owner: User, pharmacist: User, driver: User, inactive: User, technician: User, clerk: User, driverB: User}
 */
function driverCandidatesScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Titular']);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['name' => 'Pablo', 'last_name' => 'Farmacéutico']);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $inactive = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Iván', 'last_name' => 'Inactivo', 'active' => false]);
    $technician = makeTenantUser($tenant, role: BaseRole::TECHNICIAN, attributes: ['name' => 'Teo', 'last_name' => 'Técnico']);
    $clerk = makeTenantUser($tenant, ['shipments.view', 'shipments.create'], attributes: ['name' => 'Cleo', 'last_name' => 'Oficina']);
    $driverB = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Bruno', 'last_name' => 'Bajo']);
    foreach ([$pharmacist, $driver, $inactive, $technician, $clerk] as $user) {
        $user->pharmacies()->attach($a->id);
    }
    $driverB->pharmacies()->attach($b->id);

    return compact('tenant', 'a', 'b', 'owner', 'pharmacist', 'driver', 'inactive', 'technician', 'clerk', 'driverB');
}

/**
 * @return list<string>
 */
function candidateNames(TestCase $test, User $actor, int $pharmacyId): array
{
    Sanctum::actingAs($actor);

    return (array) $test->getJson("/api/shipments/driver-candidates?pharmacy_id={$pharmacyId}")->assertOk()->json('data.*.name');
}

it('lista los conductores asignables de la farmacia, ordenados por nombre', function () {
    $s = driverCandidatesScenario();

    expect(candidateNames($this, $s['owner'], $s['a']->id))->toBe(['Ana Ruiz', 'Olga Titular', 'Pablo Farmacéutico'])
        ->and(candidateNames($this, $s['owner'], $s['b']->id))->toBe(['Bruno Bajo', 'Olga Titular']);

    Sanctum::actingAs($s['owner']);
    $this->getJson("/api/shipments/driver-candidates?pharmacy_id={$s['a']->id}")->assertOk()
        ->assertJsonPath('data.0', ['id' => $s['driver']->id, 'name' => 'Ana Ruiz']);
});

it('quien asigna solo ve candidatos que puede ver (el Titular sin farmacias no es visible para el farmacéutico)', function () {
    $s = driverCandidatesScenario();

    expect(candidateNames($this, $s['pharmacist'], $s['a']->id))->toBe(['Ana Ruiz', 'Pablo Farmacéutico']);
});

it('sin users.view, quien asigna solo puede asignarse a sí mismo', function () {
    $s = driverCandidatesScenario();

    expect(candidateNames($this, $s['clerk'], $s['a']->id))->toBe([]);

    inTenant($s['tenant'], fn () => $s['clerk']->givePermissionTo('shipments.deliver'));

    expect(candidateNames($this, $s['clerk']->fresh(), $s['a']->id))->toBe(['Cleo Oficina']);
});

it('pharmacy_id es obligatorio y debe ser una farmacia visible; sin crear ni editar albaranes, 403', function () {
    $s = driverCandidatesScenario();

    Sanctum::actingAs($s['pharmacist']);
    $this->getJson('/api/shipments/driver-candidates')->assertStatus(422)->assertJsonValidationErrors('pharmacy_id');
    $this->getJson("/api/shipments/driver-candidates?pharmacy_id={$s['b']->id}")->assertStatus(422)->assertJsonValidationErrors('pharmacy_id');

    Sanctum::actingAs($s['driver']);
    $this->getJson("/api/shipments/driver-candidates?pharmacy_id={$s['a']->id}")->assertForbidden();
});

it('canDeliver no mira quién asigna; canAssign, sí', function () {
    $s = driverCandidatesScenario();

    inTenant($s['tenant'], function () use ($s): void {
        $drivers = app(DriverEligibility::class);

        expect($drivers->canDeliver($s['owner']->id, $s['a']->id))->toBeTrue()
            ->and($drivers->canAssign($s['owner']->id, $s['a']->id, $s['pharmacist']))->toBeFalse()
            ->and($drivers->canDeliver($s['inactive']->id, $s['a']->id))->toBeFalse()
            ->and($drivers->canDeliver($s['technician']->id, $s['a']->id))->toBeFalse()
            ->and($drivers->canDeliver($s['driverB']->id, $s['a']->id))->toBeFalse()
            ->and($drivers->canAssign($s['driver']->id, $s['a']->id, $s['pharmacist']))->toBeTrue();
    });
});

it('no revela farmacias ni conductores de otro cliente', function () {
    $s = driverCandidatesScenario();

    assertTenantIsolation($this, driverCandidatesScenario()['owner'], $s['a']->id, [
        'link' => [['GET', '/api/shipments/driver-candidates?pharmacy_id={id}', [], 'pharmacy_id']],
    ]);
});
