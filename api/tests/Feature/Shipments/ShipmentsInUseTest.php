<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * Farmacias A y B; «Residencia AB» atendida por las dos (borrar A no la deja sin farmacia). Conductora en A.
 *
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, owner: User, driver: User, center: Center}
 */
function inUseScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER);
    $driver->pharmacies()->attach($a->id);
    $center = makeCenter($tenant, [$a, $b], ['nombre_centro' => 'Residencia AB']);

    return compact('tenant', 'a', 'b', 'owner', 'driver', 'center');
}

/**
 * @param  array{tenant: Tenant, a: Pharmacy, driver: User, center: Center}  $s
 */
function inUseShipment(array $s, string $status, bool $trashed = false): Shipment
{
    $shipment = makeShipment($s['tenant'], $s['a'], $s['center'], ['status' => $status, 'driver_id' => $s['driver']->id]);

    if ($trashed) {
        inTenant($s['tenant'], fn () => $shipment->delete());
    }

    return $shipment;
}

it('no borra un centro con albaranes sin cerrar', function () {
    $s = inUseScenario();
    inUseShipment($s, Shipment::STATUS_DRAFT);
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/centers/{$s['center']->id}")->assertStatus(409)
        ->assertJsonPath('code', 'RESOURCE_IN_USE')
        ->assertJsonPath('message', 'Este centro tiene 1 albarán sin cerrar.');

    inUseShipment($s, Shipment::STATUS_IN_TRANSIT);
    $this->deleteJson("/api/centers/{$s['center']->id}")->assertStatus(409)
        ->assertJsonPath('message', 'Este centro tiene 2 albaranes sin cerrar.');
});

it('un centro con solo albaranes cerrados o borradores en la papelera sí se borra', function () {
    $s = inUseScenario();
    inUseShipment($s, Shipment::STATUS_DELIVERED);
    inUseShipment($s, Shipment::STATUS_CANCELLED);
    inUseShipment($s, Shipment::STATUS_DRAFT, trashed: true);
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/centers/{$s['center']->id}")->assertNoContent();
});

it('no borra una farmacia con albaranes sin cerrar; con los cerrados, sí', function () {
    $s = inUseScenario();
    $shipment = inUseShipment($s, Shipment::STATUS_PENDING);
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/pharmacies/{$s['a']->id}")->assertStatus(409)
        ->assertJsonPath('code', 'RESOURCE_IN_USE')
        ->assertJsonPath('message', 'Esta farmacia tiene 1 albarán sin cerrar.');

    inTenant($s['tenant'], fn () => $shipment->forceFill(['status' => Shipment::STATUS_DELIVERED])->save());
    $this->deleteJson("/api/pharmacies/{$s['a']->id}")->assertNoContent();
});

it('no borra ni desactiva al conductor de albaranes pendientes o en ruta', function () {
    $s = inUseScenario();
    inUseShipment($s, Shipment::STATUS_PENDING);
    Sanctum::actingAs($s['owner']);

    $this->postJson("/api/users/{$s['driver']->id}/deactivate")->assertStatus(409)
        ->assertJsonPath('code', 'RESOURCE_IN_USE')
        ->assertJsonPath('message', 'Es el conductor de 1 albarán pendiente o en ruta. Reasígnalo antes.');

    inUseShipment($s, Shipment::STATUS_IN_TRANSIT);
    $this->deleteJson("/api/users/{$s['driver']->id}")->assertStatus(409)
        ->assertJsonPath('message', 'Es el conductor de 2 albaranes pendientes o en ruta. Reasígnalos antes.');

    expect($s['driver']->fresh()?->active)->toBeTrue()
        ->and($s['driver']->fresh()?->trashed())->toBeFalse();
});

it('con solo borradores se desactiva; al borrarlo, sus borradores quedan sin conductor y los cerrados lo conservan', function () {
    $s = inUseScenario();
    $draft = inUseShipment($s, Shipment::STATUS_DRAFT);
    $trashedDraft = inUseShipment($s, Shipment::STATUS_DRAFT, trashed: true);
    $delivered = inUseShipment($s, Shipment::STATUS_DELIVERED);
    Sanctum::actingAs($s['owner']);

    $this->postJson("/api/users/{$s['driver']->id}/deactivate")->assertOk();
    $this->deleteJson("/api/users/{$s['driver']->id}")->assertNoContent();

    $driverOf = fn (Shipment $shipment) => inTenant($s['tenant'], fn () => Shipment::withTrashed()->findOrFail($shipment->id)->driver_id);

    expect($driverOf($draft))->toBeNull()
        ->and($driverOf($trashedDraft))->toBeNull()
        ->and($driverOf($delivered))->toBe($s['driver']->id);
});
