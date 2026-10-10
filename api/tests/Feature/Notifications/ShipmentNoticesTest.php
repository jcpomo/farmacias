<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\Shipments\ShipmentDeliveredNotification;
use App\Notifications\Shipments\ShipmentDepartedNotification;
use App\Notifications\Shipments\ShipmentFailedNotification;
use App\Notifications\Shipments\ShipmentNotification;
use App\Notifications\Shipments\ShipmentReturnedNotification;
use App\Services\Shipments\ShipmentWorkflow;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

/**
 * Pilar (farmacéutica) crea los albaranes de «Farmacia Norte» hacia «Residencia Los Olivos»; Ana es la conductora.
 *
 * @return array{tenant: Tenant, a: Pharmacy, pharmacist: User, driver: User, center: Center}
 */
function noticeScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['name' => 'Pilar', 'last_name' => 'Gómez']);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $pharmacist->pharmacies()->attach($a->id);
    $driver->pharmacies()->attach($a->id);
    $center = makeCenter($tenant, [$a], ['nombre_centro' => 'Residencia Los Olivos']);

    return compact('tenant', 'a', 'pharmacist', 'driver', 'center');
}

/**
 * Albarán ALB-2026-0007 creado por Pilar, con Ana de conductora y sin neveras.
 *
 * @param  array{tenant: Tenant, a: Pharmacy, pharmacist: User, driver: User, center: Center}  $s
 * @param  array<string, mixed>  $attributes
 */
function noticeShipment(array $s, string $status, array $attributes = []): Shipment
{
    return makeShipment($s['tenant'], $s['a'], $s['center'], [
        'code' => 'ALB-2026-0007',
        'status' => $status,
        'driver_id' => $s['driver']->id,
        'created_by' => $s['pharmacist']->id,
        'has_room_cooler' => false,
        'has_cold_chain_cooler' => false,
        'departed_at' => $status === Shipment::STATUS_IN_TRANSIT ? now()->subHour() : null,
        ...$attributes,
    ]);
}

/**
 * @return array<string, mixed>
 */
function noticeActionBody(string $action): array
{
    return match ($action) {
        'depart' => [],
        'deliver' => ['signer_name' => 'María López', 'signature' => signatureDataUri()],
        'fail' => ['reason' => 'Nadie en recepción'],
        'return' => ['reason' => 'Caja dañada'],
    };
}

dataset('avisos de estado', [
    'salida' => ['depart', Shipment::STATUS_PENDING, ShipmentDepartedNotification::class, 'shipment.departed', 'Albarán en ruta', ['database']],
    'entrega' => ['deliver', Shipment::STATUS_IN_TRANSIT, ShipmentDeliveredNotification::class, 'shipment.delivered', 'Albarán entregado', ['database']],
    'fallida' => ['fail', Shipment::STATUS_IN_TRANSIT, ShipmentFailedNotification::class, 'shipment.failed', 'Entrega fallida', ['database', 'mail']],
    'devolución' => ['return', Shipment::STATUS_IN_TRANSIT, ShipmentReturnedNotification::class, 'shipment.returned', 'Devolución registrada', ['database', 'mail']],
]);

it('cada cambio de estado avisa a quien creó el albarán, con su tipo, su texto y sus canales', function (string $action, string $from, string $class, string $kind, string $title, array $channels) {
    Notification::fake();
    $s = noticeScenario();
    $shipment = noticeShipment($s, $from);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/{$action}", noticeActionBody($action))->assertOk();

    Notification::assertSentTo($s['pharmacist'], $class, function (ShipmentNotification $n, array $sent) use ($s, $shipment, $kind, $title, $channels): bool {
        $data = $n->toDatabase($s['pharmacist']);

        return $sent === $channels
            && $data['kind'] === $kind
            && $data['title'] === $title
            && $data['body'] === 'ALB-2026-0007 · Residencia Los Olivos'
            && $data['url'] === "/albaranes/{$shipment->id}"
            && $data['actor'] === ['id' => $s['driver']->id, 'name' => 'Ana Ruiz'];
    });
    Notification::assertNotSentTo($s['driver'], $class);
    Notification::assertCount(1);
})->with('avisos de estado');

it('cancelar no avisa a nadie', function () {
    Notification::fake();
    $s = noticeScenario();
    $shipment = noticeShipment($s, Shipment::STATUS_PENDING);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/shipments/{$shipment->id}/cancel")->assertOk();

    Notification::assertNothingSent();
});

it('quien creó el albarán y registra la acción no se avisa a sí mismo', function () {
    Notification::fake();
    $s = noticeScenario();
    $shipment = noticeShipment($s, Shipment::STATUS_IN_TRANSIT);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/shipments/{$shipment->id}/fail", ['reason' => 'Nadie en recepción'])->assertOk();

    Notification::assertNothingSent();
});

it('no avisa a un creador inactivo, borrado o que ya no ve el albarán', function (string $case) {
    Notification::fake();
    $s = noticeScenario();
    $shipment = noticeShipment($s, Shipment::STATUS_IN_TRANSIT);
    inTenant($s['tenant'], fn () => match ($case) {
        'inactivo' => $s['pharmacist']->forceFill(['active' => false])->save(),
        'borrado' => $s['pharmacist']->delete(),
        'sin la farmacia' => $s['pharmacist']->pharmacies()->detach(),
        'sin shipments.view' => $s['pharmacist']->syncRoles([BaseRole::TECHNICIAN]),
    });
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/fail", ['reason' => 'Nadie en recepción'])->assertOk();

    Notification::assertNothingSent();
})->with(['inactivo', 'borrado', 'sin la farmacia', 'sin shipments.view']);

it('un albarán sin creador no avisa a nadie y la acción no falla', function () {
    Notification::fake();
    $s = noticeScenario();
    $shipment = noticeShipment($s, Shipment::STATUS_IN_TRANSIT, ['created_by' => null]);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/fail", ['reason' => 'Nadie en recepción'])->assertOk();

    Notification::assertNothingSent();
});

it('un albarán sin centro: la campana lleva solo el código y el email no pinta «Centro:»', function () {
    Notification::fake();
    $s = noticeScenario();
    $shipment = noticeShipment($s, Shipment::STATUS_IN_TRANSIT, ['center_id' => null]);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/fail", ['reason' => 'Nadie en recepción'])->assertOk();

    Notification::assertSentTo($s['pharmacist'], ShipmentFailedNotification::class, function (ShipmentFailedNotification $n) use ($s): bool {
        $html = (string) $n->toMail($s['pharmacist'])->render();

        return $n->toDatabase($s['pharmacist'])['body'] === 'ALB-2026-0007'
            && ! str_contains($html, 'Centro:');
    });
});

it('con «Albaranes» desactivado la entrega fallida solo va a la campana', function () {
    Notification::fake();
    $s = noticeScenario();
    $s['pharmacist']->forceFill(['notification_preferences' => ['shipments' => false, 'billing' => true]])->save();
    $shipment = noticeShipment($s, Shipment::STATUS_IN_TRANSIT);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/fail", ['reason' => 'Nadie en recepción'])->assertOk();

    Notification::assertSentTo($s['pharmacist'], ShipmentFailedNotification::class, fn ($n, array $channels) => $channels === ['database']);
});

it('la fallida deja en la campana del creador la fila con su cliente y el data de §4.1, sin el motivo, y le envía el email', function () {
    $s = noticeScenario();
    $shipment = noticeShipment($s, Shipment::STATUS_IN_TRANSIT);
    $sent = recordSentNotifications();
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/fail", ['reason' => 'Nadie en recepción'])->assertOk();

    $row = DB::table('notifications')->sole();
    expect((int) $row->tenant_id)->toBe($s['tenant']->id)
        ->and((int) $row->notifiable_id)->toBe($s['pharmacist']->id)
        ->and($row->type)->toBe(ShipmentFailedNotification::class)
        ->and($row->read_at)->toBeNull()
        ->and(json_decode((string) $row->data, true))->toEqual([
            'kind' => 'shipment.failed',
            'title' => 'Entrega fallida',
            'body' => 'ALB-2026-0007 · Residencia Los Olivos',
            'url' => "/albaranes/{$shipment->id}",
            'actor' => ['id' => $s['driver']->id, 'name' => 'Ana Ruiz'],
            'subject' => ['type' => 'shipment', 'id' => $shipment->id],
        ])
        ->and((string) $row->data)->not->toContain('Nadie en recepción')
        ->and($sent->getArrayCopy())->toEqual([
            ['channel' => 'database', 'notification' => ShipmentFailedNotification::class, 'notifiable' => $s['pharmacist']->id],
            ['channel' => 'mail', 'notification' => ShipmentFailedNotification::class, 'notifiable' => $s['pharmacist']->id],
        ]);
});

it('si la transacción se deshace no se crea ningún aviso ni sale ningún email', function () {
    $s = noticeScenario();
    $shipment = noticeShipment($s, Shipment::STATUS_IN_TRANSIT);
    $sent = recordSentNotifications();
    $workflow = app(ShipmentWorkflow::class);

    expect(fn () => inTenant($s['tenant'], fn () => DB::transaction(function () use ($workflow, $shipment, $s): void {
        $workflow->fail($shipment, $s['driver'], 'Nadie en recepción');

        throw new RuntimeException('Fallo posterior a la acción');
    })))->toThrow(RuntimeException::class, 'Fallo posterior a la acción');

    expect(DB::table('notifications')->count())->toBe(0)
        ->and($sent)->toHaveCount(0)
        ->and(inTenant($s['tenant'], fn () => $shipment->fresh()?->status))->toBe(Shipment::STATUS_IN_TRANSIT);

    // Control: la misma acción confirmada sí deja la campana y el email (el canal real funciona en esta prueba).
    inTenant($s['tenant'], fn () => $workflow->fail($shipment, $s['driver'], 'Nadie en recepción'));

    expect(DB::table('notifications')->where('notifiable_id', $s['pharmacist']->id)->count())->toBe(1)
        ->and(array_column($sent->getArrayCopy(), 'channel'))->toBe(['database', 'mail']);
});

it('ni la campana ni el email de fallida o devolución llevan el motivo', function (string $action, string $class, string $reason) {
    Notification::fake();
    $s = noticeScenario();
    $shipment = noticeShipment($s, Shipment::STATUS_IN_TRANSIT);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/{$action}", ['reason' => $reason])->assertOk();

    Notification::assertSentTo($s['pharmacist'], $class, function ($n) use ($s, $reason): bool {
        $html = (string) $n->toMail($s['pharmacist'])->render();
        $bell = json_encode($n->toDatabase($s['pharmacist']), JSON_UNESCAPED_UNICODE);

        return ! str_contains($html, $reason) && ! str_contains((string) $bell, $reason);
    });
})->with([
    'fallida' => ['fail', ShipmentFailedNotification::class, 'Paciente con diagnóstico reservado'],
    'devolución' => ['return', ShipmentReturnedNotification::class, 'Medicación rechazada por el paciente'],
]);

it('dos avisos creados en el mismo segundo se listan el más reciente primero', function () {
    $this->travelTo(now()->startOfSecond());
    $s = noticeScenario();
    $shipment = noticeShipment($s, Shipment::STATUS_PENDING);
    recordSentNotifications();
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/depart")->assertOk();
    $this->postJson("/api/shipments/{$shipment->id}/fail", ['reason' => 'Nadie en recepción'])->assertOk();

    expect(DB::table('notifications')->pluck('created_at')->unique())->toHaveCount(1);

    Sanctum::actingAs($s['pharmacist']);
    $this->getJson('/api/notifications')->assertOk()
        ->assertJsonPath('data.0.title', 'Entrega fallida')
        ->assertJsonPath('data.1.title', 'Albarán en ruta');
});
