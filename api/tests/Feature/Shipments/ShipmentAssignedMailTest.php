<?php

declare(strict_types=1);

use App\Jobs\Middleware\SetTenantContext;
use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\Shipments\ShipmentAssignedMail;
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
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $otherDriver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Bruno', 'last_name' => 'Bajo']);
    foreach ([$pharmacist, $driver, $otherDriver] as $user) {
        $user->pharmacies()->attach($a->id);
    }
    $center = makeCenter($tenant, [$a], ['nombre_centro' => 'Residencia Los Olivos']);

    return compact('tenant', 'a', 'pharmacist', 'driver', 'otherDriver', 'center');
}

it('publicar con conductor le envía el email en cola, con el cliente en el contexto', function () {
    $s = assignedMailScenario();
    $draft = makeShipment($s['tenant'], $s['a'], $s['center'], ['code' => 'ALB-2026-0007', 'driver_id' => $s['driver']->id]);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/shipments/{$draft->id}/publish")->assertOk();

    Notification::assertSentTo($s['driver'], ShipmentAssignedMail::class, function (ShipmentAssignedMail $mail) use ($s, $draft): bool {
        $middleware = $mail->middleware($s['driver'], 'mail');

        return $mail->shipmentId === $draft->id
            && $mail->code === 'ALB-2026-0007'
            && $mail->pharmacyName === 'Farmacia Norte'
            && $mail->centerName === 'Residencia Los Olivos'
            && $middleware[0] instanceof SetTenantContext
            && $middleware[0]->tenantId === $s['tenant']->id;
    });
    Notification::assertSentTimes(ShipmentAssignedMail::class, 1);
    Notification::assertNotSentTo($s['otherDriver'], ShipmentAssignedMail::class);
});

it('crear con publish: true envía un email; crear un borrador, ninguno', function () {
    $s = assignedMailScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson('/api/shipments', shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['driver']->id]))->assertCreated();
    Notification::assertNothingSent();

    $this->postJson('/api/shipments', shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['driver']->id, 'publish' => true]))->assertCreated();
    Notification::assertSentTimes(ShipmentAssignedMail::class, 1);
});

it('editar un borrador con publish: true envía un email', function () {
    $s = assignedMailScenario();
    $draft = makeShipment($s['tenant'], $s['a'], $s['center'], ['driver_id' => $s['driver']->id]);
    Sanctum::actingAs($s['pharmacist']);

    $this->putJson("/api/shipments/{$draft->id}", shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['driver']->id, 'publish' => true]))->assertOk();

    Notification::assertSentTo($s['driver'], ShipmentAssignedMail::class);
    Notification::assertSentTimes(ShipmentAssignedMail::class, 1);
});

it('reasignar un pendiente avisa solo al nuevo conductor; guardarlo sin cambiar de conductor no reenvía nada', function () {
    $s = assignedMailScenario();
    $pending = makeShipment($s['tenant'], $s['a'], $s['center'], ['status' => Shipment::STATUS_PENDING, 'driver_id' => $s['driver']->id]);
    Sanctum::actingAs($s['pharmacist']);

    $this->putJson("/api/shipments/{$pending->id}", shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['driver']->id, 'notes' => 'Portón trasero']))->assertOk();
    Notification::assertNothingSent();

    $this->putJson("/api/shipments/{$pending->id}", shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['otherDriver']->id]))->assertOk();
    Notification::assertSentTo($s['otherDriver'], ShipmentAssignedMail::class);
    Notification::assertNotSentTo($s['driver'], ShipmentAssignedMail::class);
    Notification::assertSentTimes(ShipmentAssignedMail::class, 1);
});

it('cambiar el conductor de un borrador no envía nada (el aviso llega al publicar)', function () {
    $s = assignedMailScenario();
    $draft = makeShipment($s['tenant'], $s['a'], $s['center'], ['driver_id' => $s['driver']->id]);
    Sanctum::actingAs($s['pharmacist']);

    $this->putJson("/api/shipments/{$draft->id}", shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['otherDriver']->id]))->assertOk();

    Notification::assertNothingSent();
});

it('el email lleva código, farmacia, centro, fecha en Madrid y el botón a la ficha', function () {
    $s = assignedMailScenario();
    $mail = new ShipmentAssignedMail($s['tenant']->id, 12, 'ALB-2026-0007', 'Farmacia Norte', 'Residencia Los Olivos', Carbon::parse('2026-07-01 08:00:00', 'UTC'));
    $message = $mail->toMail($s['driver']);
    $html = (string) $message->render();

    expect($message->subject)->toBe('Nuevo albarán asignado: ALB-2026-0007')
        ->and($message->actionText)->toBe('Ver albarán')
        ->and($message->actionUrl)->toBe(config('gesfar.app.front_url').'/albaranes/12')
        ->and($html)->toContain('ALB-2026-0007')
        ->toContain('Farmacia Norte')
        ->toContain('Residencia Los Olivos')
        ->toContain('01/07/2026 10:00');

    $unscheduled = (string) (new ShipmentAssignedMail($s['tenant']->id, 12, 'ALB-2026-0008', 'Farmacia Norte', 'Residencia Los Olivos', null))
        ->toMail($s['driver'])->render();
    expect($unscheduled)->toContain('Sin fecha programada');
});

it('va en cola, cifrado y después del commit', function () {
    $mail = new ShipmentAssignedMail(1, 12, 'ALB-2026-0007', 'Farmacia Norte', 'Residencia Los Olivos', null);

    expect($mail)->toBeInstanceOf(ShouldQueue::class)
        ->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($mail->afterCommit)->toBeTrue()
        ->and($mail->via(new User))->toBe(['mail']);
});
