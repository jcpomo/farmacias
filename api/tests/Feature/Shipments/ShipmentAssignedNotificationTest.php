<?php

declare(strict_types=1);

use App\Jobs\Middleware\SetTenantContext;
use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\Shipments\ShipmentAssignedNotification;
use App\Notifications\Shipments\ShipmentSnapshot;
use App\Services\Shipments\ShipmentNotifier;
use App\Support\Permissions\BaseRole;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * «Farmacia Norte» con el farmacéutico y dos conductores (Ana y Bruno) hacia «Residencia Los Olivos».
 *
 * @return array{tenant: Tenant, a: Pharmacy, pharmacist: User, driver: User, otherDriver: User, center: Center}
 */
function assignedMailScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['name' => 'Pilar', 'last_name' => 'Gómez']);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $otherDriver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Bruno', 'last_name' => 'Bajo']);
    foreach ([$pharmacist, $driver, $otherDriver] as $user) {
        $user->pharmacies()->attach($a->id);
    }
    $center = makeCenter($tenant, [$a], ['nombre_centro' => 'Residencia Los Olivos']);

    return compact('tenant', 'a', 'pharmacist', 'driver', 'otherDriver', 'center');
}

function assignedSnapshot(?Carbon $scheduledAt = null, string $pharmacy = 'Farmacia Norte', string $center = 'Residencia Los Olivos'): ShipmentSnapshot
{
    return new ShipmentSnapshot(12, 'ALB-2026-0007', $pharmacy, $center, $scheduledAt);
}

it('publicar con conductor le envía campana y email en cola, con el cliente en el contexto', function () {
    $s = assignedMailScenario();
    $draft = makeShipment($s['tenant'], $s['a'], $s['center'], ['code' => 'ALB-2026-0007', 'driver_id' => $s['driver']->id]);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/shipments/{$draft->id}/publish")->assertOk();

    Notification::assertSentTo($s['driver'], ShipmentAssignedNotification::class, function (ShipmentAssignedNotification $n, array $channels) use ($s, $draft): bool {
        $middleware = $n->middleware($s['driver'], 'database');

        return $channels === ['database', 'mail']
            && $n->shipment->id === $draft->id
            && $n->shipment->code === 'ALB-2026-0007'
            && $n->shipment->pharmacyName === 'Farmacia Norte'
            && $n->shipment->centerName === 'Residencia Los Olivos'
            && $middleware[0] instanceof SetTenantContext
            && $middleware[0]->tenantId === $s['tenant']->id;
    });
    Notification::assertSentTimes(ShipmentAssignedNotification::class, 1);
    Notification::assertNotSentTo($s['otherDriver'], ShipmentAssignedNotification::class);
});

it('la campana lleva el tipo, el código y el centro, la ruta interna y quién lo publicó', function () {
    $s = assignedMailScenario();
    $draft = makeShipment($s['tenant'], $s['a'], $s['center'], ['code' => 'ALB-2026-0007', 'driver_id' => $s['driver']->id]);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/shipments/{$draft->id}/publish")->assertOk();

    Notification::assertSentTo($s['driver'], ShipmentAssignedNotification::class, fn (ShipmentAssignedNotification $n) => $n->toDatabase($s['driver']) === [
        'kind' => 'shipment.assigned',
        'title' => 'Nuevo albarán asignado',
        'body' => 'ALB-2026-0007 · Residencia Los Olivos',
        'url' => "/albaranes/{$draft->id}",
        'actor' => ['id' => $s['pharmacist']->id, 'name' => 'Pilar Gómez'],
        'subject' => ['type' => 'shipment', 'id' => $draft->id],
    ]);
});

it('con «Albaranes» desactivado el conductor solo recibe la campana', function () {
    $s = assignedMailScenario();
    $s['driver']->forceFill(['notification_preferences' => ['shipments' => false, 'billing' => true]])->save();
    $draft = makeShipment($s['tenant'], $s['a'], $s['center'], ['driver_id' => $s['driver']->id]);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/shipments/{$draft->id}/publish")->assertOk();

    Notification::assertSentTo($s['driver'], ShipmentAssignedNotification::class, fn ($n, array $channels) => $channels === ['database']);
});

it('crear con publish: true envía un aviso; crear un borrador, ninguno', function () {
    $s = assignedMailScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson('/api/shipments', shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['driver']->id]))->assertCreated();
    Notification::assertNothingSent();

    $this->postJson('/api/shipments', shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['driver']->id, 'publish' => true]))->assertCreated();
    Notification::assertSentTimes(ShipmentAssignedNotification::class, 1);
});

it('editar un borrador con publish: true envía un aviso', function () {
    $s = assignedMailScenario();
    $draft = makeShipment($s['tenant'], $s['a'], $s['center'], ['driver_id' => $s['driver']->id]);
    Sanctum::actingAs($s['pharmacist']);

    $this->putJson("/api/shipments/{$draft->id}", shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['driver']->id, 'publish' => true]))->assertOk();

    Notification::assertSentTo($s['driver'], ShipmentAssignedNotification::class);
    Notification::assertSentTimes(ShipmentAssignedNotification::class, 1);
});

it('reasignar un pendiente avisa solo al nuevo conductor; guardarlo sin cambiar de conductor no reenvía nada', function () {
    $s = assignedMailScenario();
    $pending = makeShipment($s['tenant'], $s['a'], $s['center'], ['status' => Shipment::STATUS_PENDING, 'driver_id' => $s['driver']->id]);
    Sanctum::actingAs($s['pharmacist']);

    $this->putJson("/api/shipments/{$pending->id}", shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['driver']->id, 'notes' => 'Portón trasero']))->assertOk();
    Notification::assertNothingSent();

    $this->putJson("/api/shipments/{$pending->id}", shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['otherDriver']->id]))->assertOk();
    Notification::assertSentTo($s['otherDriver'], ShipmentAssignedNotification::class);
    Notification::assertNotSentTo($s['driver'], ShipmentAssignedNotification::class);
    Notification::assertSentTimes(ShipmentAssignedNotification::class, 1);
});

it('cambiar el conductor de un borrador no envía nada (el aviso llega al publicar)', function () {
    $s = assignedMailScenario();
    $draft = makeShipment($s['tenant'], $s['a'], $s['center'], ['driver_id' => $s['driver']->id]);
    Sanctum::actingAs($s['pharmacist']);

    $this->putJson("/api/shipments/{$draft->id}", shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['otherDriver']->id]))->assertOk();

    Notification::assertNothingSent();
});

it('ShipmentNotifier no avisa al conductor si es quien hace la acción, si está inactivo o borrado o si ya no ve el albarán', function (string $case) {
    $s = assignedMailScenario();
    $pending = makeShipment($s['tenant'], $s['a'], $s['center'], ['status' => Shipment::STATUS_PENDING, 'driver_id' => $s['driver']->id]);
    $actor = $case === 'autor' ? $s['driver'] : $s['pharmacist'];
    inTenant($s['tenant'], fn () => match ($case) {
        'autor' => null,
        'inactivo' => $s['driver']->forceFill(['active' => false])->save(),
        'borrado' => $s['driver']->delete(),
        'sin la farmacia' => $s['driver']->pharmacies()->detach(),
    });

    inTenant($s['tenant'], fn () => app(ShipmentNotifier::class)->notify($pending, ShipmentNotifier::ASSIGNED, $actor));

    Notification::assertNothingSent();
})->with(['autor', 'inactivo', 'borrado', 'sin la farmacia']);

it('un tipo de aviso desconocido es un error de programación', function () {
    $s = assignedMailScenario();
    $pending = makeShipment($s['tenant'], $s['a'], $s['center'], ['status' => Shipment::STATUS_PENDING, 'driver_id' => $s['driver']->id]);

    expect(fn () => inTenant($s['tenant'], fn () => app(ShipmentNotifier::class)->notify($pending, 'shipment.cancelled', $s['pharmacist'])))
        ->toThrow(InvalidArgumentException::class);
});

it('el email mantiene asunto, código, farmacia, centro, fecha en Madrid y el botón a la ficha', function () {
    $s = assignedMailScenario();
    $notification = new ShipmentAssignedNotification($s['tenant']->id, assignedSnapshot(Carbon::parse('2026-07-01 08:00:00', 'UTC')), null);
    $message = $notification->toMail($s['driver']);
    $html = (string) $message->render();

    expect($message->subject)->toBe('Nuevo albarán asignado: ALB-2026-0007')
        ->and($message->actionText)->toBe('Ver albarán')
        ->and($message->actionUrl)->toBe(config('gesfar.app.front_url').'/albaranes/12')
        ->and($html)->toContain('ALB-2026-0007')
        ->toContain('Farmacia Norte')
        ->toContain('Residencia Los Olivos')
        ->toContain('01/07/2026 10:00');

    $unscheduled = (string) (new ShipmentAssignedNotification($s['tenant']->id, assignedSnapshot(), null))->toMail($s['driver'])->render();
    expect($unscheduled)->toContain('Sin fecha programada');
});

it('va en cola, cifrado, después del commit y con SetTenantContext', function () {
    $notification = new ShipmentAssignedNotification(1, assignedSnapshot(), null);

    expect($notification)->toBeInstanceOf(ShouldQueue::class)
        ->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($notification->afterCommit)->toBeTrue()
        ->and($notification->via(new User))->toBe(['database', 'mail'])
        ->and($notification->middleware(new User, 'database')[0])->toBeInstanceOf(SetTenantContext::class);
});
