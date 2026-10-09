<?php

declare(strict_types=1);

use App\Http\Requests\Shipments\SaveShipmentRequest;
use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Shipments\DriverEligibility;
use App\Services\Shipments\ShipmentService;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * Farmacias A y B con su residencia cada una. Farmacéutico y conductora (Ana) en A; conductor en B.
 *
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, owner: User, pharmacist: User, driver: User, driverB: User, centerA: Center, centerB: Center}
 */
function shipmentFormScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $driverB = makeTenantUser($tenant, role: BaseRole::DRIVER);
    $pharmacist->pharmacies()->attach($a->id);
    $driver->pharmacies()->attach($a->id);
    $driverB->pharmacies()->attach($b->id);
    $centerA = makeCenter($tenant, [$a], ['nombre_centro' => 'Residencia A']);
    $centerB = makeCenter($tenant, [$b], ['nombre_centro' => 'Residencia B']);

    return compact('tenant', 'a', 'b', 'owner', 'pharmacist', 'driver', 'driverB', 'centerA', 'centerB');
}

/**
 * @param  array{a: Pharmacy, centerA: Center}  $s
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function formPayload(array $s, array $overrides = []): array
{
    return shipmentPayload($s['a']->id, $s['centerA']->id, $overrides);
}

it('crea un borrador con sus líneas, su código y su historial', function () {
    $this->travelTo(Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    $s = shipmentFormScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson('/api/shipments', formPayload($s, [
        'driver_id' => $s['driver']->id,
        'items' => [
            ['name' => 'Omeprazol 20mg', 'national_code' => '123456', 'quantity' => 2, 'batch' => 'L1', 'expiry_date' => '2027-01-31'],
            ['name' => 'Paracetamol 1g', 'quantity' => 1, 'requires_cold_chain' => true],
        ],
    ]))->assertCreated()
        ->assertJsonPath('data.code', 'ALB-2026-0001')
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.type', 'residencia')
        ->assertJsonPath('data.driver.id', $s['driver']->id)
        ->assertJsonPath('data.center.name', 'Residencia A')
        ->assertJsonPath('data.room_cooler_serial', 'R-9')
        ->assertJsonPath('data.items.0.position', 0)
        ->assertJsonPath('data.items.0.expiry_date', '2027-01-31')
        ->assertJsonPath('data.items.1.position', 1)
        ->assertJsonPath('data.items.1.requires_cold_chain', true)
        ->assertJsonPath('data.status_history.0.from_status', null)
        ->assertJsonPath('data.status_history.0.to_status', 'draft')
        ->assertJsonPath('data.created_by.id', $s['pharmacist']->id);

    $this->postJson('/api/shipments', formPayload($s))->assertCreated()->assertJsonPath('data.code', 'ALB-2026-0002');

    // La secuencia es por cliente: otro cliente empieza en 0001.
    $other = shipmentFormScenario();
    Sanctum::actingAs($other['owner']);
    $this->postJson('/api/shipments', formPayload($other))->assertCreated()->assertJsonPath('data.code', 'ALB-2026-0001');
});

it('guarda en UTC una fecha programada con desfase horario', function () {
    $s = shipmentFormScenario();
    Sanctum::actingAs($s['pharmacist']);

    $id = $this->postJson('/api/shipments', formPayload($s, ['scheduled_at' => '2026-10-20T10:00:00+02:00']))->assertCreated()
        ->assertJsonPath('data.scheduled_at', '2026-10-20T08:00:00+00:00')
        ->json('data.id');

    expect(DB::table('shipments')->where('id', $id)->value('scheduled_at'))->toBe('2026-10-20 08:00:00');
});

it('con publish: true publica en la misma transacción; si no puede, no crea nada ni consume número', function () {
    $this->travelTo(Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    $s = shipmentFormScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson('/api/shipments', formPayload($s, ['publish' => true]))->assertStatus(422)
        ->assertJsonPath('errors.driver_id.0', DriverEligibility::MISSING);
    expect(inTenant($s['tenant'], fn () => Shipment::withTrashed()->count()))->toBe(0);

    $this->postJson('/api/shipments', formPayload($s, ['driver_id' => $s['driver']->id, 'publish' => true]))->assertCreated()
        ->assertJsonPath('data.code', 'ALB-2026-0001')
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.status_history.0.to_status', 'draft')
        ->assertJsonPath('data.status_history.1.to_status', 'pending');
});

it('valida tipo, farmacia, centro, contadores y líneas por índice', function () {
    $s = shipmentFormScenario();
    Sanctum::actingAs($s['pharmacist']);
    $cases = [
        'type' => ['type' => 'domicilio'],
        'pharmacy_id' => ['pharmacy_id' => $s['b']->id],
        'center_id' => ['center_id' => $s['centerB']->id],
        'num_packages' => ['num_packages' => 1000],
        'items.0.name' => ['items' => [['name' => '', 'quantity' => 1]]],
        'items.1.quantity' => ['items' => [['name' => 'Omeprazol', 'quantity' => 1], ['name' => 'Paracetamol', 'quantity' => 0]]],
        'items.0.expiry_date' => ['items' => [['name' => 'Omeprazol', 'quantity' => 1, 'expiry_date' => '31/01/2027']]],
        'items.0.id' => ['items' => [['id' => 1, 'name' => 'Omeprazol', 'quantity' => 1]]],
        'items' => ['items' => array_fill(0, 201, ['name' => 'Omeprazol', 'quantity' => 1])],
    ];

    foreach ($cases as $field => $overrides) {
        $this->postJson('/api/shipments', formPayload($s, $overrides))->assertStatus(422)->assertJsonValidationErrors($field);
    }

    expect(inTenant($s['tenant'], fn () => Shipment::query()->count()))->toBe(0);
});

it('el centro debe estar atendido por la farmacia del albarán', function () {
    $s = shipmentFormScenario();
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/shipments', shipmentPayload($s['a']->id, $s['centerB']->id))->assertStatus(422)
        ->assertJsonPath('errors.center_id.0', SaveShipmentRequest::CENTER_NOT_SERVED);
});

it('el conductor debe ser asignable por quien crea el albarán', function () {
    $s = shipmentFormScenario();
    $inactive = makeTenantUser($s['tenant'], role: BaseRole::DRIVER, attributes: ['active' => false]);
    $technician = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN);
    $inactive->pharmacies()->attach($s['a']->id);
    $technician->pharmacies()->attach($s['a']->id);
    Sanctum::actingAs($s['pharmacist']);

    // Otra farmacia, desactivado, sin shipments.deliver y no visible para el farmacéutico (el Titular no tiene farmacias).
    foreach ([$s['driverB'], $inactive, $technician, $s['owner']] as $driver) {
        $this->postJson('/api/shipments', formPayload($s, ['driver_id' => $driver->id]))->assertStatus(422)
            ->assertJsonPath('errors.driver_id.0', DriverEligibility::NOT_ASSIGNABLE);
    }

    $this->postJson('/api/shipments', formPayload($s, ['driver_id' => $s['driver']->id]))->assertCreated();
});

it('sin users.view, quien crea solo puede asignarse a sí mismo', function () {
    $s = shipmentFormScenario();
    $clerk = makeTenantUser($s['tenant'], ['shipments.view', 'shipments.create', 'shipments.deliver']);
    $clerk->pharmacies()->attach($s['a']->id);
    Sanctum::actingAs($clerk);

    $this->postJson('/api/shipments', formPayload($s, ['driver_id' => $s['driver']->id]))->assertStatus(422)
        ->assertJsonValidationErrors('driver_id');
    $this->postJson('/api/shipments', formPayload($s, ['driver_id' => $clerk->id]))->assertCreated();
});

it('guarda null en el número de serie de una nevera no marcada y 0/false en lo que no llega', function () {
    $s = shipmentFormScenario();
    Sanctum::actingAs($s['pharmacist']);
    $payload = formPayload($s, ['has_room_cooler' => false, 'room_cooler_serial' => 'R-9', 'cold_chain_cooler_serial' => 'F-1']);
    unset($payload['num_packages'], $payload['has_diapers']);

    $this->postJson('/api/shipments', $payload)->assertCreated()
        ->assertJsonPath('data.room_cooler_serial', null)
        ->assertJsonPath('data.cold_chain_cooler_serial', null)
        ->assertJsonPath('data.num_packages', 0)
        ->assertJsonPath('data.has_diapers', false);
});

it('edita un borrador y sustituye la lista de líneas', function () {
    $s = shipmentFormScenario();
    Sanctum::actingAs($s['pharmacist']);
    $created = $this->postJson('/api/shipments', formPayload($s, ['items' => [
        ['name' => 'Omeprazol', 'quantity' => 1],
        ['name' => 'Paracetamol', 'quantity' => 1],
    ]]))->assertCreated();
    $id = $created->json('data.id');
    $keptId = $created->json('data.items.0.id');

    $this->putJson("/api/shipments/{$id}", formPayload($s, ['notes' => 'Llamar al llegar', 'items' => [
        ['name' => 'Ibuprofeno', 'quantity' => 3],
        ['id' => $keptId, 'name' => 'Omeprazol 40mg', 'quantity' => 5],
    ]]))->assertOk()
        ->assertJsonPath('data.notes', 'Llamar al llegar')
        ->assertJsonPath('data.items.0.name', 'Ibuprofeno')
        ->assertJsonPath('data.items.1.id', $keptId)
        ->assertJsonPath('data.items.1.name', 'Omeprazol 40mg')
        ->assertJsonPath('data.items.1.quantity', 5)
        ->assertJsonCount(2, 'data.items');
});

it('solo se editan borradores y pendientes', function () {
    $s = shipmentFormScenario();
    Sanctum::actingAs($s['pharmacist']);

    foreach ([Shipment::STATUS_IN_TRANSIT, Shipment::STATUS_DELIVERED, Shipment::STATUS_CANCELLED] as $status) {
        $shipment = makeShipment($s['tenant'], $s['a'], $s['centerA'], ['status' => $status, 'driver_id' => $s['driver']->id]);

        $this->putJson("/api/shipments/{$shipment->id}", formPayload($s, ['driver_id' => $s['driver']->id]))->assertStatus(422)
            ->assertJsonPath('code', 'INVALID_TRANSITION')
            ->assertJsonPath('message', 'Solo se pueden editar albaranes en borrador o pendientes.');
    }
});

it('una línea de otro albarán no se puede editar desde este', function () {
    $s = shipmentFormScenario();
    $shipment = makeShipment($s['tenant'], $s['a'], $s['centerA']);
    $other = makeShipment($s['tenant'], $s['a'], $s['centerA']);
    $foreign = inTenant($s['tenant'], fn () => $other->items()->create(['position' => 0, 'name' => 'Ajeno', 'quantity' => 1]));
    Sanctum::actingAs($s['pharmacist']);

    $this->putJson("/api/shipments/{$shipment->id}", formPayload($s, ['items' => [['id' => $foreign->id, 'name' => 'Robado', 'quantity' => 1]]]))
        ->assertStatus(422)
        ->assertJsonPath('errors', ['items.0.id' => ['Esta línea no pertenece al albarán.']]);

    expect(inTenant($s['tenant'], fn () => $foreign->fresh()?->name))->toBe('Ajeno');
});

it('un pendiente no se queda sin conductor, y cambiar su farmacia revalida al conductor', function () {
    $s = shipmentFormScenario();
    $pending = makeShipment($s['tenant'], $s['a'], $s['centerA'], ['status' => Shipment::STATUS_PENDING, 'driver_id' => $s['driver']->id]);
    Sanctum::actingAs($s['owner']);

    $this->putJson("/api/shipments/{$pending->id}", formPayload($s, ['driver_id' => null]))->assertStatus(422)
        ->assertJsonPath('errors.driver_id.0', ShipmentService::PENDING_NEEDS_DRIVER);

    // La conductora solo ve la farmacia A.
    $this->putJson("/api/shipments/{$pending->id}", shipmentPayload($s['b']->id, $s['centerB']->id, ['driver_id' => $s['driver']->id]))
        ->assertStatus(422)
        ->assertJsonPath('errors.driver_id.0', DriverEligibility::NOT_ASSIGNABLE);

    $this->putJson("/api/shipments/{$pending->id}", shipmentPayload($s['b']->id, $s['centerB']->id, ['driver_id' => $s['driverB']->id]))
        ->assertOk()
        ->assertJsonPath('data.pharmacy.id', $s['b']->id)
        ->assertJsonPath('data.status', 'pending');
});

it('reenviar el mismo conductor no lo revalida, aunque quien edita no lo vea o haya dejado de ser asignable', function () {
    $s = shipmentFormScenario();
    $editor = makeTenantUser($s['tenant'], ['shipments.view', 'shipments.update']);
    $editor->pharmacies()->attach($s['a']->id);
    $pending = makeShipment($s['tenant'], $s['a'], $s['centerA'], ['status' => Shipment::STATUS_PENDING, 'driver_id' => $s['driver']->id]);
    $draft = makeShipment($s['tenant'], $s['a'], $s['centerA'], ['driver_id' => $s['driver']->id]);
    Sanctum::actingAs($editor);

    $this->putJson("/api/shipments/{$pending->id}", formPayload($s, ['driver_id' => $s['driver']->id, 'notes' => 'Portón trasero']))->assertOk()
        ->assertJsonPath('data.notes', 'Portón trasero');

    inTenant($s['tenant'], fn () => $s['driver']->forceFill(['active' => false])->save());
    $this->putJson("/api/shipments/{$draft->id}", formPayload($s, ['driver_id' => $s['driver']->id]))->assertOk();
});

it('publish: true en la edición publica un borrador', function () {
    $s = shipmentFormScenario();
    $draft = makeShipment($s['tenant'], $s['a'], $s['centerA']);
    Sanctum::actingAs($s['pharmacist']);

    $this->putJson("/api/shipments/{$draft->id}", formPayload($s, ['driver_id' => $s['driver']->id, 'publish' => true]))->assertOk()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.driver.id', $s['driver']->id);
});

it('crear exige shipments.create y editar shipments.update', function () {
    $s = shipmentFormScenario();
    $pending = makeShipment($s['tenant'], $s['a'], $s['centerA'], ['status' => Shipment::STATUS_PENDING, 'driver_id' => $s['driver']->id]);
    Sanctum::actingAs($s['driver']);

    $this->postJson('/api/shipments', formPayload($s))->assertForbidden();
    $this->putJson("/api/shipments/{$pending->id}", formPayload($s, ['driver_id' => $s['driver']->id]))->assertForbidden();
});

it('aísla la edición y no enlaza farmacias, centros ni conductores de otro cliente', function () {
    $victim = shipmentFormScenario();
    $intruder = shipmentFormScenario();
    $shipment = makeShipment($victim['tenant'], $victim['a'], $victim['centerA']);
    $own = fn (array $overrides) => shipmentPayload($intruder['a']->id, $intruder['centerA']->id, $overrides);

    assertTenantIsolation($this, $intruder['owner'], $shipment->id, [
        'update' => ['/api/shipments/{id}', $own([])],
    ]);
    assertTenantIsolation($this, $intruder['owner'], $victim['a']->id, [
        'link' => [['POST', '/api/shipments', $own(['pharmacy_id' => $victim['a']->id]), 'pharmacy_id']],
    ]);
    assertTenantIsolation($this, $intruder['owner'], $victim['centerA']->id, [
        'link' => [['POST', '/api/shipments', $own(['center_id' => $victim['centerA']->id]), 'center_id']],
    ]);
    assertTenantIsolation($this, $intruder['owner'], $victim['driver']->id, [
        'link' => [['POST', '/api/shipments', $own(['driver_id' => $victim['driver']->id]), 'driver_id']],
    ]);
});
