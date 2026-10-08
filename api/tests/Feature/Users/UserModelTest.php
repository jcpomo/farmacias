<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Billing\PlanUsage;
use App\Support\Permissions\BaseRole;

/**
 * Farmacias A y B: titular (sin asignar), farmacéutico de A, técnico de A y B, conductor de B.
 *
 * @return array{tenant: Tenant, owner: User, pharmacistA: User, technicianAB: User, driverB: User}
 */
function userModelScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacistA = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $technicianAB = makeTenantUser($tenant, role: BaseRole::TECHNICIAN);
    $driverB = makeTenantUser($tenant, role: BaseRole::DRIVER);
    $pharmacistA->pharmacies()->attach($a->id);
    $technicianAB->pharmacies()->attach([$a->id, $b->id]);
    $driverB->pharmacies()->attach($b->id);

    return compact('tenant', 'owner', 'pharmacistA', 'technicianAB', 'driverB');
}

/**
 * @param  list<User>  $users
 * @return list<int>
 */
function sortedIds(array $users): array
{
    return collect($users)->pluck('id')->sort()->values()->all();
}

it('con pharmacies.access_all se ven todos los usuarios del cliente y ninguno de otro', function () {
    $s = userModelScenario();
    makeTenantUser(makeTenant());

    $ids = inTenant($s['tenant'], fn () => User::query()->visibleTo($s['owner'])->pluck('id')->sort()->values()->all());

    expect($ids)->toBe(sortedIds([$s['owner'], $s['pharmacistA'], $s['technicianAB'], $s['driverB']]));
});

it('sin pharmacies.access_all se ve a uno mismo y a quien comparte alguna farmacia', function () {
    $s = userModelScenario();

    $ids = inTenant($s['tenant'], fn () => User::query()->visibleTo($s['pharmacistA'])->pluck('id')->sort()->values()->all());

    expect($ids)->toBe(sortedIds([$s['pharmacistA'], $s['technicianAB']]));
});

it('el route binding solo encuentra usuarios no borrados del cliente actual', function () {
    $tenant = makeTenant();
    $foreign = makeTenantUser(makeTenant());
    $deleted = makeTenantUser($tenant);
    $deleted->delete();
    $own = makeTenantUser($tenant);

    inTenant($tenant, function () use ($foreign, $deleted, $own): void {
        expect((new User)->resolveRouteBinding($foreign->id))->toBeNull()
            ->and((new User)->resolveRouteBinding($deleted->id))->toBeNull()
            ->and((new User)->resolveRouteBinding($own->id)?->getKey())->toBe($own->id);
    });
});

it('las plazas del plan cuentan solo los usuarios activos', function () {
    $tenant = makeTenant();
    makeTenantUser($tenant, role: BaseRole::OWNER);
    makeTenantUser($tenant, attributes: ['active' => false]);
    makeTenantUser($tenant)->delete();

    expect(app(PlanUsage::class)->for($tenant)->users)->toBe(1);
});

it('sabe si el usuario ya creó su contraseña', function () {
    expect(User::factory()->create()->hasPassword())->toBeTrue()
        ->and(User::factory()->invited()->create()->hasPassword())->toBeFalse();
});

it('active no se puede asignar en bloque', function () {
    expect((new User(['name' => 'Ana', 'active' => false]))->getAttribute('active'))->toBeNull();
});
