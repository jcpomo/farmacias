<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Gate;

/**
 * Farmacias A y B. Farmacéutico y técnico en A. Centros: «Asignado A» y «Sin asignar A» (atendidos por A) y «Solo B».
 * El técnico está asignado a «Asignado A» y a «Solo B» (pero no ve B).
 *
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, owner: User, pharmacist: User, technician: User, driver: User, assigned: Center, unassigned: Center, onlyB: Center}
 */
function centerVisibilityScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $technician = makeTenantUser($tenant, role: BaseRole::TECHNICIAN);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER);
    $pharmacist->pharmacies()->attach($a->id);
    $technician->pharmacies()->attach($a->id);
    $assigned = makeCenter($tenant, [$a], ['nombre_centro' => 'Asignado A']);
    $unassigned = makeCenter($tenant, [$a], ['nombre_centro' => 'Sin asignar A']);
    $onlyB = makeCenter($tenant, [$b], ['nombre_centro' => 'Solo B']);
    $assigned->technicians()->attach($technician->id);
    $onlyB->technicians()->attach($technician->id);

    return compact('tenant', 'a', 'b', 'owner', 'pharmacist', 'technician', 'driver', 'assigned', 'unassigned', 'onlyB');
}

/**
 * @return list<string>
 */
function visibleCenterNames(Tenant $tenant, User $user): array
{
    return inTenant($tenant, fn () => Center::query()->visibleTo($user)->orderBy('nombre_centro')->pluck('nombre_centro')->all());
}

it('el titular ve todos los centros aunque su rol incluya centers.view_assigned_only', function () {
    $s = centerVisibilityScenario();

    expect(inTenant($s['tenant'], fn () => $s['owner']->checkPermissionTo('centers.view_assigned_only')))->toBeTrue()
        ->and(visibleCenterNames($s['tenant'], $s['owner']))->toBe(['Asignado A', 'Sin asignar A', 'Solo B']);
});

it('el farmacéutico ve los centros que atienden sus farmacias', function () {
    $s = centerVisibilityScenario();

    expect(visibleCenterNames($s['tenant'], $s['pharmacist']))->toBe(['Asignado A', 'Sin asignar A']);
});

it('el técnico ve solo sus centros asignados que atiende alguna de sus farmacias', function () {
    $s = centerVisibilityScenario();

    expect(visibleCenterNames($s['tenant'], $s['technician']))->toBe(['Asignado A']);
});

it('un técnico con acceso a todas las farmacias ve todos sus centros asignados', function () {
    $s = centerVisibilityScenario();
    inTenant($s['tenant'], fn () => $s['technician']->givePermissionTo('pharmacies.access_all'));

    expect(visibleCenterNames($s['tenant'], $s['technician']->fresh()))->toBe(['Asignado A', 'Solo B']);
});

it('un centro cuya única farmacia se borró solo lo ve quien tiene acceso a todas', function () {
    $s = centerVisibilityScenario();
    $s['pharmacist']->pharmacies()->attach($s['b']->id);
    inTenant($s['tenant'], fn () => $s['b']->delete());

    expect(visibleCenterNames($s['tenant'], $s['pharmacist']))->toBe(['Asignado A', 'Sin asignar A'])
        ->and(visibleCenterNames($s['tenant'], $s['owner']))->toContain('Solo B');
});

it('isVisibleTo puede ignorar la asignación (para comprobar si un técnico podría ver el centro)', function () {
    $s = centerVisibilityScenario();

    inTenant($s['tenant'], function () use ($s): void {
        expect($s['unassigned']->isVisibleTo($s['technician']))->toBeFalse()
            ->and($s['unassigned']->isVisibleTo($s['technician'], ignoreAssignment: true))->toBeTrue()
            ->and($s['onlyB']->isVisibleTo($s['technician'], ignoreAssignment: true))->toBeFalse();

        $s['assigned']->delete();
        expect($s['assigned']->isVisibleTo($s['technician']))->toBeTrue();
    });
});

it('la Policy responde 404 si no ve el centro y 403 si lo ve sin permiso', function () {
    $s = centerVisibilityScenario();
    $inspect = fn (User $user, string $ability, Center $center) => inTenant($s['tenant'], fn () => Gate::forUser($user)->inspect($ability, $center));

    expect($inspect($s['pharmacist'], 'view', $s['onlyB'])->status())->toBe(404)
        ->and($inspect($s['pharmacist'], 'update', $s['assigned'])->allowed())->toBeTrue()
        ->and($inspect($s['pharmacist'], 'manageDocuments', $s['assigned'])->allowed())->toBeTrue()
        ->and($inspect($s['pharmacist'], 'delete', $s['assigned'])->denied())->toBeTrue()
        ->and($inspect($s['pharmacist'], 'delete', $s['assigned'])->status())->toBeNull()
        ->and($inspect($s['pharmacist'], 'restore', $s['assigned'])->status())->toBeNull()
        ->and($inspect($s['technician'], 'view', $s['unassigned'])->status())->toBe(404)
        ->and($inspect($s['technician'], 'downloadReport', $s['assigned'])->allowed())->toBeTrue()
        ->and($inspect($s['technician'], 'update', $s['assigned'])->denied())->toBeTrue()
        ->and($inspect($s['technician'], 'update', $s['assigned'])->status())->toBeNull()
        ->and($inspect($s['owner'], 'delete', $s['onlyB'])->allowed())->toBeTrue();

    inTenant($s['tenant'], fn () => $s['onlyB']->delete());
    expect($inspect($s['owner'], 'restore', $s['onlyB'])->allowed())->toBeTrue();

    inTenant($s['tenant'], function () use ($s): void {
        expect(Gate::forUser($s['driver'])->allows('viewAny', Center::class))->toBeFalse()
            ->and(Gate::forUser($s['technician'])->allows('viewAny', Center::class))->toBeTrue()
            ->and(Gate::forUser($s['technician'])->allows('create', Center::class))->toBeFalse()
            ->and(Gate::forUser($s['pharmacist'])->allows('create', Center::class))->toBeTrue();
    });
});
