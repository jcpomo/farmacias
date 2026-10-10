<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Laravel\Sanctum\Sanctum;

/**
 * «Farmacia Norte» con el farmacéutico y la conductora Ana Ruiz. ALB-2026-0007 en ruta hacia «Residencia Los Olivos»,
 * con dos líneas (guardadas en desorden), una lectura de 27,5 °C y dos filas de historial.
 *
 * @return array{tenant: Tenant, a: Pharmacy, owner: User, pharmacist: User, driver: User, technician: User, center: Center, shipment: Shipment}
 */
function shipmentDetailScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Titular']);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz', 'email' => 'ana@farmacianorte.es']);
    $technician = makeTenantUser($tenant, role: BaseRole::TECHNICIAN);
    foreach ([$pharmacist, $driver, $technician] as $user) {
        $user->pharmacies()->attach($a->id);
    }
    $center = makeCenter($tenant, [$a], ['nombre_centro' => 'Residencia Los Olivos', 'direccion' => 'C/ Mayor 1', 'ciudad' => 'Sevilla']);
    $shipment = makeShipment($tenant, $a, $center, [
        'code' => 'ALB-2026-0007', 'status' => Shipment::STATUS_IN_TRANSIT, 'driver_id' => $driver->id,
        'has_room_cooler' => true, 'room_cooler_serial' => 'R-9', 'created_by' => $owner->id,
        'scheduled_at' => '2026-10-10 08:00:00', 'departed_at' => '2026-10-10 08:30:00',
    ]);

    inTenant($tenant, function () use ($shipment, $owner, $driver): void {
        $shipment->items()->create(['position' => 1, 'name' => 'Paracetamol 1g', 'quantity' => 1]);
        $shipment->items()->create(['position' => 0, 'name' => 'Omeprazol 20mg', 'national_code' => '123456', 'quantity' => 2, 'batch' => 'L1', 'expiry_date' => '2027-01-31']);
        $shipment->temperatureLogs()->create(['cooler_type' => 'room', 'temp_celsius' => 27.5, 'recorded_at' => '2026-10-10 08:30:00', 'is_out_of_range' => true, 'recorded_by' => $driver->id]);
        $shipment->statusHistory()->create(['from_status' => 'pending', 'to_status' => 'in_transit', 'changed_by' => $driver->id, 'changed_at' => '2026-10-10 08:30:00']);
        $shipment->statusHistory()->create(['from_status' => null, 'to_status' => 'draft', 'changed_by' => $owner->id, 'changed_at' => '2026-10-09 12:00:00']);
    });

    return compact('tenant', 'a', 'owner', 'pharmacist', 'driver', 'technician', 'center', 'shipment');
}

/**
 * @param  array<string, mixed>  $attributes
 */
function updateShipmentRow(Tenant $tenant, Shipment $shipment, array $attributes): void
{
    inTenant($tenant, fn () => $shipment->forceFill($attributes)->save());
}

it('la ficha trae destino, conductor, líneas, temperaturas, rangos, historial y abilities (contrato)', function () {
    $s = shipmentDetailScenario();
    Sanctum::actingAs($s['driver']);

    $this->getJson("/api/shipments/{$s['shipment']->id}")->assertOk()
        ->assertJsonPath('data.code', 'ALB-2026-0007')
        ->assertJsonPath('data.type', 'residencia')
        ->assertJsonPath('data.status', 'in_transit')
        ->assertJsonPath('data.pharmacy', ['id' => $s['a']->id, 'name' => 'Farmacia Norte'])
        ->assertJsonPath('data.center', ['id' => $s['center']->id, 'name' => 'Residencia Los Olivos', 'address' => 'C/ Mayor 1', 'city' => 'Sevilla'])
        ->assertJsonPath('data.driver', ['id' => $s['driver']->id, 'name' => 'Ana Ruiz'])
        ->assertJsonMissingPath('data.driver.email')
        ->assertJsonPath('data.scheduled_at', '2026-10-10T08:00:00+00:00')
        ->assertJsonPath('data.departed_at', '2026-10-10T08:30:00+00:00')
        ->assertJsonPath('data.arrived_at', null)
        ->assertJsonPath('data.room_cooler_serial', 'R-9')
        ->assertJsonPath('data.items.0.name', 'Omeprazol 20mg')
        ->assertJsonPath('data.items.0.expiry_date', '2027-01-31')
        ->assertJsonPath('data.items.0.is_returned', false)
        ->assertJsonPath('data.items.1.name', 'Paracetamol 1g')
        ->assertJsonPath('data.temperature_logs.0.cooler_type', 'room')
        ->assertJsonPath('data.temperature_logs.0.temp_celsius', 27.5)
        ->assertJsonPath('data.temperature_logs.0.is_out_of_range', true)
        ->assertJsonPath('data.temperature_logs.0.source', 'manual')
        ->assertJsonPath('data.temperature_logs.0.recorded_by', ['id' => $s['driver']->id, 'name' => 'Ana Ruiz'])
        ->assertJsonPath('data.temperature_ranges', ['room' => ['min' => 15, 'max' => 25], 'cold_chain' => ['min' => 2, 'max' => 8]])
        ->assertJsonPath('data.signature', null)
        ->assertJsonPath('data.photos', [])
        ->assertJsonPath('data.status_history.0.to_status', 'draft')
        ->assertJsonPath('data.status_history.0.from_status', null)
        ->assertJsonPath('data.status_history.0.changed_by', ['id' => $s['owner']->id, 'name' => 'Olga Titular'])
        ->assertJsonPath('data.status_history.1.to_status', 'in_transit')
        ->assertJsonPath('data.created_by', ['id' => $s['owner']->id, 'name' => 'Olga Titular'])
        ->assertJsonPath('data.deleted_at', null)
        ->assertJsonPath('data.abilities', [
            'update' => false, 'delete' => false, 'publish' => false, 'depart' => false, 'deliver' => true, 'fail' => true,
            'return' => true, 'cancel' => false, 'add_temperature' => true, 'add_photo' => true, 'download_pdf' => true,
        ]);
});

it('el email del conductor solo va a quien puede ver usuarios', function () {
    $s = shipmentDetailScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->getJson("/api/shipments/{$s['shipment']->id}")->assertOk()
        ->assertJsonPath('data.driver.email', 'ana@farmacianorte.es');
});

it('las abilities combinan permiso y estado', function () {
    $s = shipmentDetailScenario();
    Sanctum::actingAs($s['pharmacist']);
    $abilities = fn () => $this->getJson("/api/shipments/{$s['shipment']->id}")->assertOk()->json('data.abilities');

    updateShipmentRow($s['tenant'], $s['shipment'], ['status' => Shipment::STATUS_DRAFT]);
    expect($abilities())->toBe([
        'update' => true, 'delete' => true, 'publish' => true, 'depart' => false, 'deliver' => false, 'fail' => false,
        'return' => false, 'cancel' => true, 'add_temperature' => true, 'add_photo' => true, 'download_pdf' => true,
    ]);

    updateShipmentRow($s['tenant'], $s['shipment'], ['status' => Shipment::STATUS_PENDING]);
    expect($abilities())->toBe([
        'update' => true, 'delete' => false, 'publish' => false, 'depart' => true, 'deliver' => false, 'fail' => false,
        'return' => false, 'cancel' => true, 'add_temperature' => true, 'add_photo' => true, 'download_pdf' => true,
    ]);

    updateShipmentRow($s['tenant'], $s['shipment'], ['status' => Shipment::STATUS_DELIVERED]);
    expect($abilities())->toBe([
        'update' => false, 'delete' => true, 'publish' => false, 'depart' => false, 'deliver' => false, 'fail' => false,
        'return' => false, 'cancel' => false, 'add_temperature' => false, 'add_photo' => false, 'download_pdf' => true,
    ]);
});

it('un albarán de la papelera se puede ver, con todas las abilities a false salvo el PDF', function () {
    $s = shipmentDetailScenario();
    updateShipmentRow($s['tenant'], $s['shipment'], ['status' => Shipment::STATUS_DRAFT]);
    inTenant($s['tenant'], fn () => $s['shipment']->delete());
    Sanctum::actingAs($s['owner']);

    $response = $this->getJson("/api/shipments/{$s['shipment']->id}")->assertOk();

    expect($response->json('data.deleted_at'))->not->toBeNull()
        ->and(array_keys(array_filter((array) $response->json('data.abilities'))))->toBe(['download_pdf']);
});

it('404 si no se ve el albarán y 403 sin shipments.view; aislado entre clientes', function () {
    $s = shipmentDetailScenario();
    updateShipmentRow($s['tenant'], $s['shipment'], ['status' => Shipment::STATUS_DRAFT]);

    Sanctum::actingAs($s['driver']);
    $this->getJson("/api/shipments/{$s['shipment']->id}")->assertNotFound();
    Sanctum::actingAs($s['technician']);
    $this->getJson("/api/shipments/{$s['shipment']->id}")->assertForbidden();

    $intruder = makeTenantUser(makeTenant(), role: BaseRole::OWNER);
    assertTenantIsolation($this, $intruder, $s['shipment']->id, ['show' => '/api/shipments/{id}']);
});
