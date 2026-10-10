<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Gate;

/**
 * Farmacias A y B. Farmacéutico y dos conductores en A. Albaranes: 0001 borrador del conductor (A), 0002 pendiente del
 * conductor (A), 0003 en ruta del otro conductor (A) y 0004 entregado del conductor en B (que el conductor no ve).
 *
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, owner: User, pharmacist: User, driver: User, otherDriver: User, technician: User, draft: Shipment, mine: Shipment, others: Shipment, mineInB: Shipment}
 */
function shipmentVisibilityScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER);
    $otherDriver = makeTenantUser($tenant, role: BaseRole::DRIVER);
    $technician = makeTenantUser($tenant, role: BaseRole::TECHNICIAN);
    foreach ([$pharmacist, $driver, $otherDriver, $technician] as $user) {
        $user->pharmacies()->attach($a->id);
    }
    $centerA = makeCenter($tenant, [$a]);
    $centerB = makeCenter($tenant, [$b]);
    $draft = makeShipment($tenant, $a, $centerA, ['code' => 'ALB-2026-0001', 'driver_id' => $driver->id]);
    $mine = makeShipment($tenant, $a, $centerA, ['code' => 'ALB-2026-0002', 'driver_id' => $driver->id, 'status' => Shipment::STATUS_PENDING]);
    $others = makeShipment($tenant, $a, $centerA, ['code' => 'ALB-2026-0003', 'driver_id' => $otherDriver->id, 'status' => Shipment::STATUS_IN_TRANSIT]);
    $mineInB = makeShipment($tenant, $b, $centerB, ['code' => 'ALB-2026-0004', 'driver_id' => $driver->id, 'status' => Shipment::STATUS_DELIVERED]);

    return compact('tenant', 'a', 'b', 'owner', 'pharmacist', 'driver', 'otherDriver', 'technician', 'draft', 'mine', 'others', 'mineInB');
}

/**
 * @return list<string>
 */
function visibleShipmentCodes(Tenant $tenant, User $user): array
{
    return inTenant($tenant, fn () => Shipment::query()->visibleTo($user)->orderBy('code')->pluck('code')->map(fn ($code): string => (string) $code)->all());
}

it('el titular ve todos los albaranes aunque su rol incluya shipments.view_assigned_only', function () {
    $s = shipmentVisibilityScenario();

    expect(inTenant($s['tenant'], fn () => $s['owner']->checkPermissionTo('shipments.view_assigned_only')))->toBeTrue()
        ->and(visibleShipmentCodes($s['tenant'], $s['owner']))->toBe(['ALB-2026-0001', 'ALB-2026-0002', 'ALB-2026-0003', 'ALB-2026-0004']);
});

it('el farmacéutico ve los albaranes de sus farmacias, también los borradores', function () {
    $s = shipmentVisibilityScenario();

    expect(visibleShipmentCodes($s['tenant'], $s['pharmacist']))->toBe(['ALB-2026-0001', 'ALB-2026-0002', 'ALB-2026-0003']);
});

it('el conductor ve solo los suyos de sus farmacias y nunca los borradores', function () {
    $s = shipmentVisibilityScenario();

    expect(visibleShipmentCodes($s['tenant'], $s['driver']))->toBe(['ALB-2026-0002'])
        ->and(visibleShipmentCodes($s['tenant'], $s['otherDriver']))->toBe(['ALB-2026-0003']);
});

it('un conductor con acceso a todas las farmacias ve los suyos de cualquier farmacia, salvo los borradores', function () {
    $s = shipmentVisibilityScenario();
    inTenant($s['tenant'], fn () => $s['driver']->givePermissionTo('pharmacies.access_all'));

    expect(visibleShipmentCodes($s['tenant'], $s['driver']->fresh()))->toBe(['ALB-2026-0002', 'ALB-2026-0004']);
});

it('al quitarle la farmacia, el conductor deja de ver sus albaranes de esa farmacia', function () {
    $s = shipmentVisibilityScenario();
    $s['driver']->pharmacies()->detach($s['a']->id);

    expect(visibleShipmentCodes($s['tenant'], $s['driver']))->toBe([]);
});

it('isVisibleTo incluye la papelera; el scope, solo con onlyTrashed', function () {
    $s = shipmentVisibilityScenario();

    inTenant($s['tenant'], function () use ($s): void {
        $s['mine']->delete();

        expect($s['mine']->isVisibleTo($s['driver']))->toBeTrue()
            ->and($s['draft']->isVisibleTo($s['driver']))->toBeFalse()
            ->and(Shipment::query()->visibleTo($s['driver'])->count())->toBe(0)
            ->and(Shipment::onlyTrashed()->visibleTo($s['driver'])->count())->toBe(1);
    });
});

it('la Policy responde 404 si no ve el albarán y 403 si lo ve sin permiso', function () {
    $s = shipmentVisibilityScenario();
    $inspect = fn (User $user, string $ability, Shipment $shipment) => inTenant($s['tenant'], fn () => Gate::forUser($user)->inspect($ability, $shipment));

    expect($inspect($s['driver'], 'view', $s['draft'])->status())->toBe(404)
        ->and($inspect($s['driver'], 'view', $s['others'])->status())->toBe(404)
        ->and($inspect($s['driver'], 'view', $s['mine'])->allowed())->toBeTrue()
        ->and($inspect($s['driver'], 'depart', $s['mine'])->allowed())->toBeTrue()
        ->and($inspect($s['driver'], 'update', $s['mine'])->denied())->toBeTrue()
        ->and($inspect($s['driver'], 'update', $s['mine'])->status())->toBeNull()
        ->and($inspect($s['driver'], 'cancel', $s['mine'])->status())->toBeNull()
        ->and($inspect($s['pharmacist'], 'view', $s['mineInB'])->status())->toBe(404)
        ->and($inspect($s['pharmacist'], 'registerReturn', $s['others'])->allowed())->toBeTrue()
        ->and($inspect($s['pharmacist'], 'forceDelete', $s['draft'])->denied())->toBeTrue()
        ->and($inspect($s['pharmacist'], 'forceDelete', $s['draft'])->status())->toBeNull()
        ->and($inspect($s['owner'], 'forceDelete', $s['mineInB'])->allowed())->toBeTrue()
        ->and($inspect($s['technician'], 'view', $s['draft'])->status())->toBeNull();

    inTenant($s['tenant'], function () use ($s): void {
        expect(Gate::forUser($s['technician'])->allows('viewAny', Shipment::class))->toBeFalse()
            ->and(Gate::forUser($s['driver'])->allows('viewAny', Shipment::class))->toBeTrue()
            ->and(Gate::forUser($s['driver'])->allows('create', Shipment::class))->toBeFalse()
            ->and(Gate::forUser($s['driver'])->allows('assignDriver', Shipment::class))->toBeFalse()
            ->and(Gate::forUser($s['pharmacist'])->allows('assignDriver', Shipment::class))->toBeTrue();
    });
});
