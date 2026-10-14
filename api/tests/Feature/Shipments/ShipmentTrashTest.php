<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\File;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\ShipmentStatusHistory;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Shipments\ShipmentEvidence;
use App\Services\Shipments\ShipmentService;
use App\Support\Permissions\BaseRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * Farmacia A con farmacéutico (borra y restaura, sin borrado definitivo), conductora y un usuario que solo envía a la
 * papelera (keeper).
 *
 * @return array{tenant: Tenant, a: Pharmacy, owner: User, pharmacist: User, driver: User, keeper: User, center: Center}
 */
function shipmentTrashScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER);
    $keeper = makeTenantUser($tenant, ['shipments.view', 'shipments.delete']);
    foreach ([$pharmacist, $driver, $keeper] as $user) {
        $user->pharmacies()->attach($a->id);
    }
    $center = makeCenter($tenant, [$a]);

    return compact('tenant', 'a', 'owner', 'pharmacist', 'driver', 'keeper', 'center');
}

/**
 * @param  array{tenant: Tenant, a: Pharmacy, driver: User, center: Center}  $s
 */
function trashShipment(array $s, string $status, bool $trashed = false): Shipment
{
    $shipment = makeShipment($s['tenant'], $s['a'], $s['center'], ['status' => $status, 'driver_id' => $s['driver']->id]);

    if ($trashed) {
        inTenant($s['tenant'], fn () => $shipment->delete());
    }

    return $shipment;
}

function isTrashed(Tenant $tenant, Shipment $shipment): bool
{
    return inTenant($tenant, fn (): bool => Shipment::withTrashed()->findOrFail($shipment->id)->trashed());
}

it('solo van a la papelera borradores y albaranes cerrados', function () {
    $s = shipmentTrashScenario();
    Sanctum::actingAs($s['pharmacist']);

    foreach ([Shipment::STATUS_PENDING, Shipment::STATUS_IN_TRANSIT] as $status) {
        $shipment = trashShipment($s, $status);
        $this->deleteJson("/api/shipments/{$shipment->id}")->assertStatus(409)
            ->assertJsonPath('code', 'RESOURCE_IN_USE')
            ->assertJsonPath('message', 'Solo se pueden eliminar borradores y albaranes cerrados. Cancélalo o ciérralo antes.');
        expect(isTrashed($s['tenant'], $shipment))->toBeFalse();
    }

    foreach ([Shipment::STATUS_DRAFT, Shipment::STATUS_DELIVERED, Shipment::STATUS_CANCELLED] as $status) {
        $shipment = trashShipment($s, $status);
        $this->deleteJson("/api/shipments/{$shipment->id}")->assertNoContent();
        expect(isTrashed($s['tenant'], $shipment))->toBeTrue();
    }

    Sanctum::actingAs($s['driver']);
    $this->deleteJson('/api/shipments/'.trashShipment($s, Shipment::STATUS_DELIVERED)->id)->assertForbidden();
});

it('restaura un albarán de la papelera; sin shipments.restore, 403', function () {
    $s = shipmentTrashScenario();
    $shipment = trashShipment($s, Shipment::STATUS_DELIVERED, trashed: true);

    Sanctum::actingAs($s['keeper']);
    $this->postJson("/api/shipments/{$shipment->id}/restore")->assertForbidden();

    Sanctum::actingAs($s['pharmacist']);
    $this->postJson("/api/shipments/{$shipment->id}/restore")->assertOk()
        ->assertJsonPath('data.deleted_at', null)
        ->assertJsonPath('data.abilities.delete', true);
    $this->postJson("/api/shipments/{$shipment->id}/restore")->assertOk();

    expect(isTrashed($s['tenant'], $shipment))->toBeFalse();
});

it('un borrador cuyo centro se borró mientras estaba en la papelera no se restaura; uno cerrado, sí', function () {
    $s = shipmentTrashScenario();
    $draft = trashShipment($s, Shipment::STATUS_DRAFT, trashed: true);
    $delivered = trashShipment($s, Shipment::STATUS_DELIVERED, trashed: true);
    Sanctum::actingAs($s['owner']);

    // Los borradores de la papelera no bloquean borrar el centro.
    $this->deleteJson("/api/centers/{$s['center']->id}")->assertNoContent();

    $this->postJson("/api/shipments/{$draft->id}/restore")->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonPath('message', ShipmentService::DESTINATION_GONE);
    $this->postJson("/api/shipments/{$delivered->id}/restore")->assertOk();

    expect(isTrashed($s['tenant'], $draft))->toBeTrue();
});

it('el borrado definitivo exige shipments.force_delete y la papelera, y borra filas, firma y fotos', function () {
    $s = shipmentTrashScenario();
    $shipment = trashShipment($s, Shipment::STATUS_DELIVERED);
    $files = inTenant($s['tenant'], function () use ($s, $shipment): array {
        $shipment->items()->create(['position' => 0, 'name' => 'Omeprazol', 'quantity' => 1]);
        $shipment->temperatureLogs()->create(['cooler_type' => 'room', 'temp_celsius' => 20, 'recorded_at' => now(), 'is_out_of_range' => false]);
        ShipmentStatusHistory::record($shipment, Shipment::STATUS_IN_TRANSIT, Shipment::STATUS_DELIVERED, $s['driver'], null);
        $evidence = app(ShipmentEvidence::class);

        return [
            $evidence->storeSignature($shipment, base64_decode(SIGNATURE_PNG_BASE64), 'María', null, now(), $s['driver']),
            $evidence->storePhoto($shipment, UploadedFile::fake()->image('entrega.jpg'), $s['driver']),
        ];
    });

    Sanctum::actingAs($s['pharmacist']);
    $this->deleteJson("/api/shipments/{$shipment->id}/force")->assertForbidden();

    Sanctum::actingAs($s['owner']);
    $this->deleteJson("/api/shipments/{$shipment->id}/force")->assertStatus(409)
        ->assertJsonPath('message', 'Envía el albarán a la papelera antes de eliminarlo definitivamente.');
    $this->deleteJson("/api/shipments/{$shipment->id}")->assertNoContent();
    $this->deleteJson("/api/shipments/{$shipment->id}/force")->assertNoContent();

    expect(DB::table('shipments')->where('id', $shipment->id)->count())->toBe(0);
    foreach (['shipment_items', 'shipment_temperature_logs', 'shipment_signatures', 'shipment_status_history'] as $table) {
        expect(DB::table($table)->where('shipment_id', $shipment->id)->count())->toBe(0, "Quedan filas en {$table}");
    }
    expect(DB::table('files')->whereIn('id', array_map(fn (File $file): int => $file->id, $files))->count())->toBe(0)
        ->and(Storage::disk('files')->allFiles())->toBe([]);
});

it('el borrado definitivo no libera el número del albarán', function () {
    $this->travelTo(Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    $s = shipmentTrashScenario();
    Sanctum::actingAs($s['owner']);
    $payload = shipmentPayload($s['a']->id, $s['center']->id);

    $id = $this->postJson('/api/shipments', $payload)->assertCreated()->assertJsonPath('data.code', 'ALB-2026-0001')->json('data.id');
    $this->deleteJson("/api/shipments/{$id}")->assertNoContent();
    $this->deleteJson("/api/shipments/{$id}/force")->assertNoContent();

    $this->postJson('/api/shipments', $payload)->assertCreated()->assertJsonPath('data.code', 'ALB-2026-0002');
});

it('las acciones sobre un albarán de la papelera responden 404', function () {
    $s = shipmentTrashScenario();
    $draft = trashShipment($s, Shipment::STATUS_DRAFT, trashed: true);
    Sanctum::actingAs($s['owner']);

    $this->postJson("/api/shipments/{$draft->id}/publish")->assertNotFound();
    $this->postJson("/api/shipments/{$draft->id}/cancel")->assertNotFound();
    $this->putJson("/api/shipments/{$draft->id}", shipmentPayload($s['a']->id, $s['center']->id))->assertNotFound();
    $this->getJson("/api/shipments/{$draft->id}")->assertOk();
});

it('aísla la papelera entre clientes', function () {
    $s = shipmentTrashScenario();
    $draft = trashShipment($s, Shipment::STATUS_DRAFT);
    $trashed = trashShipment($s, Shipment::STATUS_DELIVERED, trashed: true);
    $intruder = shipmentTrashScenario()['owner'];

    assertTenantIsolation($this, $intruder, $draft->id, ['delete' => '/api/shipments/{id}']);
    assertTenantIsolation($this, $intruder, $trashed->id, [
        'post' => ['/api/shipments/{id}/restore'],
        'delete' => '/api/shipments/{id}/force',
        'list' => '/api/shipments?filter[trashed]=only',
    ]);
});

it('enviar a la papelera y borrar definitivamente bloquean antes el cliente que el albarán', function (bool $force) {
    $s = shipmentTrashScenario();
    $shipment = trashShipment($s, Shipment::STATUS_DRAFT, trashed: $force);
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = strtolower($query->sql);
    });

    inTenant($s['tenant'], fn () => $force
        ? app(ShipmentService::class)->forceDelete($shipment)
        : app(ShipmentService::class)->delete($shipment));

    $tenantLock = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from `tenants`') && str_contains($sql, 'for update'));
    $rowLock = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from `shipments`') && str_contains($sql, 'for update'));

    expect($tenantLock)->not->toBeFalse()
        ->and($rowLock)->not->toBeFalse()
        ->and($tenantLock)->toBeLessThan($rowLock);
})->with(['a la papelera' => false, 'definitivo' => true]);
