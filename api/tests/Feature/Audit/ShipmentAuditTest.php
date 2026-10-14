<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Shipments\Delivery;
use App\Services\Shipments\ShipmentService;
use App\Services\Shipments\ShipmentWorkflow;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * Farmacia Norte atiende «Residencia Los Olivos»; Olga Pérez es Titular; Dani Ruta y Eva Sanz, conductores de la farmacia.
 *
 * @return array{tenant: Tenant, a: Pharmacy, center: Center, owner: User, driver: User, driver2: User}
 */
function auditShipmentScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    $center = makeCenter($tenant, [$a], ['nombre_centro' => 'Residencia Los Olivos']);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Pérez']);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Dani', 'last_name' => 'Ruta']);
    $driver2 = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Eva', 'last_name' => 'Sanz']);
    $driver->pharmacies()->attach($a->id);
    $driver2->pharmacies()->attach($a->id);

    return compact('tenant', 'a', 'center', 'owner', 'driver', 'driver2');
}

/**
 * @param  list<AuditLog>  $logs
 * @return list<string>
 */
function auditShipmentEvents(array $logs): array
{
    return array_map(fn (AuditLog $log): string => $log->event, $logs);
}

it('registra el alta publicada, la edición sin las notas ni las líneas y el cambio de conductor', function () {
    $s = auditShipmentScenario();
    Sanctum::actingAs($s['owner']);
    $created = $this->postJson('/api/shipments', shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['driver']->id, 'publish' => true]))
        ->assertCreated();
    $id = $created->json('data.id');
    $edit = shipmentPayload($s['a']->id, $s['center']->id, [
        'driver_id' => $s['driver2']->id,
        'num_packages' => 3,
        'notes' => 'Llamar antes de llegar',
        'items' => [[
            'name' => 'Omeprazol 20mg', 'national_code' => '123456', 'quantity' => 5, 'batch' => 'L1',
            'expiry_date' => '2027-01-31', 'requires_cold_chain' => false, 'notes' => null,
        ]],
    ]);

    $this->putJson("/api/shipments/{$id}", $edit)->assertOk();
    $this->putJson("/api/shipments/{$id}", $edit)->assertOk();

    $logs = auditEntries($s['tenant']);

    expect(auditShipmentEvents($logs))->toBe(['shipment.created', 'shipment.published', 'shipment.updated', 'shipment.driver_changed'])
        ->and($logs[0]->subject_label)->toBe($created->json('data.code'))
        ->and($logs[0]->changes)->toBeNull()
        ->and($logs[1]->changes)->toBe(['status' => ['old' => 'Borrador', 'new' => 'Pendiente']])
        ->and($logs[2]->changes)->toBe([
            'num_packages' => ['old' => 2, 'new' => 3],
            'notes' => ['redacted' => true],
            'items' => ['redacted' => true],
        ])
        ->and($logs[3]->changes)->toBe(['driver' => ['old' => 'Dani Ruta', 'new' => 'Eva Sanz']])
        ->and((string) json_encode($logs[2]->changes))->not->toContain('Llamar')->not->toContain('Omeprazol');

    foreach ($logs as $log) {
        expect($log->actor_id)->toBe($s['owner']->id);
    }
});

it('cada transición registra su evento con el estado en español y sin el motivo', function () {
    $s = auditShipmentScenario();
    $noCoolers = ['driver_id' => $s['driver']->id, 'has_room_cooler' => false, 'has_cold_chain_cooler' => false];
    $pending = makeShipment($s['tenant'], $s['a'], $s['center'], ['status' => Shipment::STATUS_PENDING, ...$noCoolers]);
    $failing = makeShipment($s['tenant'], $s['a'], $s['center'], ['status' => Shipment::STATUS_IN_TRANSIT, ...$noCoolers]);
    $returning = makeShipment($s['tenant'], $s['a'], $s['center'], ['status' => Shipment::STATUS_IN_TRANSIT, ...$noCoolers]);
    $draft = makeShipment($s['tenant'], $s['a'], $s['center'], ['status' => Shipment::STATUS_DRAFT, ...$noCoolers]);

    inTenant($s['tenant'], function () use ($s, $pending, $failing, $returning, $draft): void {
        $workflow = app(ShipmentWorkflow::class);
        $workflow->depart($pending, $s['driver'], null, null, null);
        $workflow->deliver($pending, $s['driver'], new Delivery(null, 'María López', null, (string) base64_decode(SIGNATURE_PNG_BASE64), null, null, null));
        $workflow->fail($failing, $s['driver'], 'Nadie en recepción');
        $workflow->markReturned($returning, $s['driver'], 'Caja dañada', []);
        $workflow->cancel($draft, $s['owner'], 'El centro ha cerrado');
    });

    $logs = auditEntries($s['tenant']);
    $rows = array_map(fn (AuditLog $log): array => [$log->event, $log->subject_id, $log->actor_id, $log->changes], $logs);
    $status = fn (string $old, string $new): array => ['status' => ['old' => $old, 'new' => $new]];

    expect($rows)->toBe([
        ['shipment.departed', $pending->id, $s['driver']->id, $status('Pendiente', 'En ruta')],
        ['shipment.delivered', $pending->id, $s['driver']->id, $status('En ruta', 'Entregado')],
        ['shipment.failed', $failing->id, $s['driver']->id, $status('En ruta', 'Fallido')],
        ['shipment.returned', $returning->id, $s['driver']->id, $status('En ruta', 'Devuelto')],
        ['shipment.cancelled', $draft->id, $s['owner']->id, $status('Borrador', 'Cancelado')],
    ])
        ->and((string) json_encode(array_map(fn (AuditLog $log): mixed => $log->changes, $logs)))
        ->not->toContain('recepción')->not->toContain('dañada')->not->toContain('María');
});

it('registra papelera, restauración y borrado definitivo', function () {
    $s = auditShipmentScenario();
    $shipment = makeShipment($s['tenant'], $s['a'], $s['center'], ['status' => Shipment::STATUS_DELIVERED, 'code' => 'ALB-2026-0007']);
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/shipments/{$shipment->id}")->assertNoContent();
    $this->postJson("/api/shipments/{$shipment->id}/restore")->assertOk();
    $this->deleteJson("/api/shipments/{$shipment->id}")->assertNoContent();
    $this->deleteJson("/api/shipments/{$shipment->id}/force")->assertNoContent();

    $logs = auditEntries($s['tenant']);

    expect(auditShipmentEvents($logs))->toBe(['shipment.trashed', 'shipment.restored', 'shipment.trashed', 'shipment.force_deleted'])
        ->and([$logs[3]->subject_id, $logs[3]->subject_label, $logs[3]->changes])->toBe([$shipment->id, 'ALB-2026-0007', null]);
});

it('si la publicación del alta falla, no queda ni el albarán ni ningún registro', function () {
    $s = auditShipmentScenario();
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/shipments', shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => null, 'publish' => true]))
        ->assertStatus(422)->assertJsonValidationErrors('driver_id');

    expect(DB::table('shipments')->count())->toBe(0)
        ->and(DB::table('audit_logs')->count())->toBe(0);
});

it('los campos auditados de albaranes tienen etiqueta', function () {
    foreach ([...ShipmentService::AUDITED_FIELDS, ...ShipmentService::REDACTED_FIELDS, 'driver', 'status'] as $field) {
        expect(config('gesfar.audit.fields.shipment.'.$field))->toBeString("Falta la etiqueta de {$field}");
    }
});
