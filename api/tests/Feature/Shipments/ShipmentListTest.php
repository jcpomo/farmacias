<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 0001 pendiente de Ana en A, programado el 9/10 a las 23:30 UTC (día 10 en Madrid), con dos líneas; 0002 borrador de
 * clínica en A, el 9/10 a las 10:00 UTC; 0003 entregado en B el 11/10; 0004 cancelado en A y en la papelera.
 *
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, owner: User, pharmacist: User, driver: User, centerA: Center, centerB: Center, first: Shipment, trashed: Shipment}
 */
function shipmentListScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $pharmacist->pharmacies()->attach($a->id);
    $driver->pharmacies()->attach($a->id);
    $centerA = makeCenter($tenant, [$a], ['nombre_centro' => 'Residencia A']);
    $centerB = makeCenter($tenant, [$b], ['nombre_centro' => 'Residencia B']);
    $first = makeShipment($tenant, $a, $centerA, [
        'code' => 'ALB-2026-0001', 'status' => Shipment::STATUS_PENDING, 'driver_id' => $driver->id, 'scheduled_at' => '2026-10-09 23:30:00',
    ]);
    makeShipment($tenant, $a, $centerA, ['code' => 'ALB-2026-0002', 'type' => Shipment::TYPE_CLINICA, 'scheduled_at' => '2026-10-09 10:00:00']);
    makeShipment($tenant, $b, $centerB, ['code' => 'ALB-2026-0003', 'status' => Shipment::STATUS_DELIVERED, 'scheduled_at' => '2026-10-11 09:00:00']);
    $trashed = makeShipment($tenant, $a, $centerA, ['code' => 'ALB-2026-0004', 'status' => Shipment::STATUS_CANCELLED]);

    inTenant($tenant, function () use ($first, $trashed): void {
        $first->items()->create(['position' => 0, 'name' => 'Omeprazol', 'quantity' => 1]);
        $first->items()->create(['position' => 1, 'name' => 'Paracetamol', 'quantity' => 1]);
        $trashed->delete();
    });

    return compact('tenant', 'a', 'b', 'owner', 'pharmacist', 'driver', 'centerA', 'centerB', 'first', 'trashed');
}

/**
 * @return list<string>
 */
function listedShipmentCodes(TestCase $test, User $actor, string $query): array
{
    Sanctum::actingAs($actor);

    return (array) $test->getJson('/api/shipments?'.$query)->assertOk()->json('data.*.code');
}

it('lista con la forma de fila del contrato, sin la papelera', function () {
    $s = shipmentListScenario();
    Sanctum::actingAs($s['owner']);

    $this->getJson('/api/shipments?sort=code')->assertOk()
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('data.0.id', $s['first']->id)
        ->assertJsonPath('data.0.code', 'ALB-2026-0001')
        ->assertJsonPath('data.0.type', 'residencia')
        ->assertJsonPath('data.0.status', 'pending')
        ->assertJsonPath('data.0.scheduled_at', '2026-10-09T23:30:00+00:00')
        ->assertJsonPath('data.0.pharmacy', ['id' => $s['a']->id, 'name' => 'Farmacia A'])
        ->assertJsonPath('data.0.center', ['id' => $s['centerA']->id, 'name' => 'Residencia A'])
        ->assertJsonPath('data.0.driver', ['id' => $s['driver']->id, 'name' => 'Ana Ruiz'])
        ->assertJsonPath('data.0.items_count', 2)
        ->assertJsonPath('data.0.deleted_at', null)
        ->assertJsonPath('data.1.driver', null)
        ->assertJsonPath('data.1.items_count', 0);
});

it('ordena por código, fecha programada y estado', function () {
    $s = shipmentListScenario();

    expect(listedShipmentCodes($this, $s['owner'], 'sort=-code'))->toBe(['ALB-2026-0003', 'ALB-2026-0002', 'ALB-2026-0001'])
        ->and(listedShipmentCodes($this, $s['owner'], 'sort=-scheduled_at'))->toBe(['ALB-2026-0003', 'ALB-2026-0001', 'ALB-2026-0002'])
        ->and(listedShipmentCodes($this, $s['owner'], 'sort=status'))->toBe(['ALB-2026-0003', 'ALB-2026-0002', 'ALB-2026-0001']);
});

it('filtra por estado, tipo, farmacia, centro, conductor y busca por código', function () {
    $s = shipmentListScenario();
    $codes = fn (string $query) => listedShipmentCodes($this, $s['owner'], $query.'&sort=code');

    expect($codes('filter[status]=pending'))->toBe(['ALB-2026-0001'])
        ->and($codes('filter[type]=clinica'))->toBe(['ALB-2026-0002'])
        ->and($codes("filter[pharmacy_id]={$s['b']->id}"))->toBe(['ALB-2026-0003'])
        ->and($codes("filter[center_id]={$s['centerA']->id}"))->toBe(['ALB-2026-0001', 'ALB-2026-0002'])
        ->and($codes("filter[driver_id]={$s['driver']->id}"))->toBe(['ALB-2026-0001'])
        ->and($codes('search=0002'))->toBe(['ALB-2026-0002'])
        ->and($codes('search=%25'))->toBe([]);
});

it('las fechas filtran por día de Madrid sobre scheduled_at e ignoran una fecha inválida', function () {
    $s = shipmentListScenario();
    $codes = fn (string $query) => listedShipmentCodes($this, $s['owner'], $query.'&sort=code');

    // 0001 es a las 23:30 UTC del 9: las 01:30 del 10 en Madrid.
    expect($codes('filter[date_from]=2026-10-10&filter[date_to]=2026-10-10'))->toBe(['ALB-2026-0001'])
        ->and($codes('filter[date_to]=2026-10-09'))->toBe(['ALB-2026-0002'])
        ->and($codes('filter[date_from]=2026-10-11'))->toBe(['ALB-2026-0003'])
        ->and($codes('filter[date_from]=2026-02-31'))->toBe(['ALB-2026-0001', 'ALB-2026-0002', 'ALB-2026-0003'])
        ->and($codes('filter[date_to]=ayer'))->toBe(['ALB-2026-0001', 'ALB-2026-0002', 'ALB-2026-0003']);
});

it('cada uno lista lo que ve: el farmacéutico sus farmacias y el conductor lo suyo sin borradores', function () {
    $s = shipmentListScenario();

    expect(listedShipmentCodes($this, $s['pharmacist'], 'sort=code'))->toBe(['ALB-2026-0001', 'ALB-2026-0002'])
        ->and(listedShipmentCodes($this, $s['driver'], 'sort=code'))->toBe(['ALB-2026-0001'])
        ->and(listedShipmentCodes($this, $s['pharmacist'], "filter[pharmacy_id]={$s['b']->id}"))->toBe([]);
});

it('la papelera exige shipments.delete', function () {
    $s = shipmentListScenario();

    expect(listedShipmentCodes($this, $s['pharmacist'], 'filter[trashed]=only'))->toBe(['ALB-2026-0004']);

    Sanctum::actingAs($s['driver']);
    $this->getJson('/api/shipments?filter[trashed]=only')->assertForbidden()
        ->assertJsonPath('message', 'No tienes permiso para ver los albaranes eliminados.');

    Sanctum::actingAs($s['owner']);
    $this->getJson('/api/shipments?filter[trashed]=only')->assertOk()
        ->assertJsonPath('data.0.code', 'ALB-2026-0004')
        ->assertJsonPath('data.0.deleted_at', fn ($value) => is_string($value));
});

it('sin shipments.view, 403; aislado entre clientes', function () {
    $s = shipmentListScenario();
    $technician = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN);
    Sanctum::actingAs($technician);
    $this->getJson('/api/shipments')->assertForbidden();

    assertTenantIsolation($this, shipmentListScenario()['owner'], $s['first']->id, ['list' => '/api/shipments']);
});
