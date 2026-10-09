<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Shipments\DriverEligibility;
use App\Services\Shipments\ShipmentWorkflow;
use App\Support\Api\ErrorCode;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * @return array{tenant: Tenant, a: Pharmacy, owner: User, pharmacist: User, driver: User, center: Center}
 */
function workflowScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER);
    $pharmacist->pharmacies()->attach($a->id);
    $driver->pharmacies()->attach($a->id);
    $center = makeCenter($tenant, [$a]);

    return compact('tenant', 'a', 'owner', 'pharmacist', 'driver', 'center');
}

/**
 * @param  array{tenant: Tenant, a: Pharmacy, driver: User, center: Center}  $s
 * @param  array<string, mixed>  $attributes
 */
function workflowShipment(array $s, string $status, array $attributes = []): Shipment
{
    return makeShipment($s['tenant'], $s['a'], $s['center'], ['status' => $status, 'driver_id' => $s['driver']->id, ...$attributes]);
}

/**
 * @return list<array{0: string|null, 1: string, 2: string|null}>
 */
function shipmentHistoryRows(Tenant $tenant, Shipment $shipment): array
{
    return inTenant($tenant, fn () => $shipment->statusHistory()->get()
        ->map(fn ($row): array => [$row->from_status, $row->to_status, $row->reason])->all());
}

function shipmentStatus(Tenant $tenant, Shipment $shipment): string
{
    return inTenant($tenant, fn (): string => Shipment::withTrashed()->findOrFail($shipment->id)->status);
}

it('publica un borrador con conductor asignable: pasa a pendiente y deja historial', function () {
    $s = workflowScenario();
    $shipment = workflowShipment($s, Shipment::STATUS_DRAFT);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/shipments/{$shipment->id}/publish")->assertOk()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.status_history.0.from_status', 'draft')
        ->assertJsonPath('data.status_history.0.to_status', 'pending')
        ->assertJsonPath('data.status_history.0.changed_by.id', $s['pharmacist']->id)
        ->assertJsonPath('data.completed_at', null);
});

it('publicar exige conductor', function () {
    $s = workflowScenario();
    $shipment = workflowShipment($s, Shipment::STATUS_DRAFT, ['driver_id' => null]);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/shipments/{$shipment->id}/publish")->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonPath('errors.driver_id.0', DriverEligibility::MISSING);

    expect(shipmentStatus($s['tenant'], $shipment))->toBe('draft')
        ->and(shipmentHistoryRows($s['tenant'], $shipment))->toBe([]);
});

it('no publica si el conductor dejó de ser asignable', function (string $case) {
    $s = workflowScenario();
    $shipment = workflowShipment($s, Shipment::STATUS_DRAFT);
    inTenant($s['tenant'], fn () => match ($case) {
        'desactivado' => $s['driver']->forceFill(['active' => false])->save(),
        'sin shipments.deliver' => $s['driver']->syncRoles([BaseRole::TECHNICIAN]),
        'sin la farmacia' => $s['driver']->pharmacies()->detach(),
    });
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/shipments/{$shipment->id}/publish")->assertStatus(422)
        ->assertJsonPath('errors.driver_id.0', DriverEligibility::NOT_ASSIGNABLE);

    expect(shipmentStatus($s['tenant'], $shipment))->toBe('draft');
})->with(['desactivado', 'sin shipments.deliver', 'sin la farmacia']);

it('cancela borradores y pendientes, con motivo opcional, y cierra el albarán', function () {
    $this->freezeTime();
    $s = workflowScenario();
    $draft = workflowShipment($s, Shipment::STATUS_DRAFT);
    $pending = workflowShipment($s, Shipment::STATUS_PENDING);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/shipments/{$draft->id}/cancel")->assertOk()
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.completed_at', now()->toIso8601String());
    $this->postJson("/api/shipments/{$pending->id}/cancel", ['reason' => 'El centro ha cerrado'])->assertOk();

    expect(shipmentHistoryRows($s['tenant'], $pending))->toBe([['pending', 'cancelled', 'El centro ha cerrado']]);
});

it('marca fallido un albarán en ruta con motivo obligatorio de hasta 500 caracteres', function () {
    $s = workflowScenario();
    $shipment = workflowShipment($s, Shipment::STATUS_IN_TRANSIT);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/fail")->assertStatus(422)->assertJsonValidationErrors('reason');
    $this->postJson("/api/shipments/{$shipment->id}/fail", ['reason' => str_repeat('x', 501)])->assertStatus(422)->assertJsonValidationErrors('reason');
    $this->postJson("/api/shipments/{$shipment->id}/fail", ['reason' => 'Nadie en recepción'])->assertOk()
        ->assertJsonPath('data.status', 'failed');

    expect(shipmentHistoryRows($s['tenant'], $shipment))->toBe([['in_transit', 'failed', 'Nadie en recepción']])
        ->and(inTenant($s['tenant'], fn () => $shipment->fresh()?->completed_at))->not->toBeNull();
});

it('registra una devolución y marca solo las líneas devueltas de este albarán', function () {
    $s = workflowScenario();
    $shipment = workflowShipment($s, Shipment::STATUS_IN_TRANSIT);
    $other = workflowShipment($s, Shipment::STATUS_IN_TRANSIT);
    [$first, $second, $foreign] = inTenant($s['tenant'], fn () => [
        $shipment->items()->create(['position' => 0, 'name' => 'Omeprazol', 'quantity' => 1]),
        $shipment->items()->create(['position' => 1, 'name' => 'Paracetamol', 'quantity' => 1]),
        $other->items()->create(['position' => 0, 'name' => 'Ajeno', 'quantity' => 1]),
    ]);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/shipments/{$shipment->id}/return", ['reason' => 'Caja dañada', 'returned_item_ids' => [$foreign->id]])
        ->assertStatus(422)
        ->assertJsonPath('errors', ['returned_item_ids.0' => ['Esta línea no pertenece al albarán.']]);

    $this->postJson("/api/shipments/{$shipment->id}/return", ['reason' => 'Caja dañada', 'returned_item_ids' => [$first->id]])->assertOk()
        ->assertJsonPath('data.status', 'returned')
        ->assertJsonPath('data.items.0.is_returned', true)
        ->assertJsonPath('data.items.0.return_reason', 'Caja dañada')
        ->assertJsonPath('data.items.1.is_returned', false);

    expect(inTenant($s['tenant'], fn () => $second->fresh()?->is_returned))->toBeFalse();
});

it('cada transición no permitida responde 422 INVALID_TRANSITION sin tocar el albarán', function () {
    $s = workflowScenario();
    Sanctum::actingAs($s['owner']);
    $bodies = ['publish' => [], 'fail' => ['reason' => 'x'], 'return' => ['reason' => 'x'], 'cancel' => []];
    $allowed = ['publish' => ['draft'], 'fail' => ['in_transit'], 'return' => ['in_transit'], 'cancel' => ['draft', 'pending']];

    foreach (['draft', 'pending', 'in_transit', 'delivered', 'failed', 'cancelled', 'returned'] as $status) {
        $shipment = workflowShipment($s, $status);

        foreach ($bodies as $action => $body) {
            if (in_array($status, $allowed[$action], true)) {
                continue;
            }

            $this->postJson("/api/shipments/{$shipment->id}/{$action}", $body)
                ->assertStatus(422)
                ->assertJsonPath('code', 'INVALID_TRANSITION');
        }

        expect(shipmentStatus($s['tenant'], $shipment))->toBe($status)
            ->and(shipmentHistoryRows($s['tenant'], $shipment))->toBe([]);
    }

    $pending = workflowShipment($s, Shipment::STATUS_PENDING);
    $this->postJson("/api/shipments/{$pending->id}/publish")->assertStatus(422)
        ->assertJsonPath('message', 'No se puede publicar un albarán en estado «Pendiente».');
});

it('revalida el estado con la fila bloqueada: un modelo desactualizado no publica', function () {
    $s = workflowScenario();
    $stale = workflowShipment($s, Shipment::STATUS_DRAFT);
    inTenant($s['tenant'], fn () => Shipment::query()->whereKey($stale->id)->update(['status' => Shipment::STATUS_CANCELLED]));

    try {
        inTenant($s['tenant'], fn () => app(ShipmentWorkflow::class)->publish($stale, $s['owner']));
        $this->fail('Debía lanzar ApiException.');
    } catch (ApiException $e) {
        expect($e->errorCode)->toBe(ErrorCode::InvalidTransition);
    }

    expect(shipmentStatus($s['tenant'], $stale))->toBe('cancelled');
});

it('cada acción exige su permiso; el conductor registra fallos pero no publica ni cancela', function () {
    $s = workflowScenario();
    $pending = workflowShipment($s, Shipment::STATUS_PENDING);
    $inTransit = workflowShipment($s, Shipment::STATUS_IN_TRANSIT);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$pending->id}/cancel")->assertForbidden();
    $this->postJson("/api/shipments/{$inTransit->id}/fail", ['reason' => 'Nadie en recepción'])->assertOk();
});

it('aísla las acciones entre clientes', function () {
    $s = workflowScenario();
    $shipment = workflowShipment($s, Shipment::STATUS_IN_TRANSIT);

    assertTenantIsolation($this, workflowScenario()['owner'], $shipment->id, ['post' => [
        '/api/shipments/{id}/publish',
        '/api/shipments/{id}/fail',
        '/api/shipments/{id}/return',
        '/api/shipments/{id}/cancel',
    ]]);
});
