<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\Shipments\ShipmentDepartedNotification;
use App\Notifications\Shipments\ShipmentTemperatureNotification;
use App\Services\Shipments\ShipmentNotifier;
use App\Support\Permissions\BaseRole;
use App\Support\Shipments\TemperatureRanges;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

/**
 * @return array{tenant: Tenant, a: Pharmacy, pharmacist: User, driver: User, center: Center}
 */
function temperatureScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $pharmacist->pharmacies()->attach($a->id);
    $driver->pharmacies()->attach($a->id);
    $center = makeCenter($tenant, [$a], ['nombre_centro' => 'Residencia Los Olivos']);

    return compact('tenant', 'a', 'pharmacist', 'driver', 'center');
}

/**
 * ALB-2026-0007 creado por la farmacéutica, con nevera de ambiente y conducido por Ana.
 *
 * @param  array{tenant: Tenant, a: Pharmacy, pharmacist: User, driver: User, center: Center}  $s
 * @param  array<string, mixed>  $attributes
 */
function temperatureShipment(array $s, string $status, array $attributes = []): Shipment
{
    return makeShipment($s['tenant'], $s['a'], $s['center'], [
        'code' => 'ALB-2026-0007',
        'status' => $status,
        'driver_id' => $s['driver']->id,
        'created_by' => $s['pharmacist']->id,
        'has_room_cooler' => true,
        'room_cooler_serial' => 'R-9',
        'has_cold_chain_cooler' => false,
        'departed_at' => $status === Shipment::STATUS_IN_TRANSIT ? now()->subHour() : null,
        ...$attributes,
    ]);
}

/**
 * @return list<string>
 */
function temperatureBodies(User $recipient): array
{
    return Notification::sent($recipient, ShipmentTemperatureNotification::class)
        ->map(fn (ShipmentTemperatureNotification $n): string => (string) $n->toDatabase($recipient)['body'])
        ->values()
        ->all();
}

it('formatCelsius usa coma decimal, admite negativos y quita ceros sobrantes', function (float $value, string $expected) {
    expect(TemperatureRanges::formatCelsius($value))->toBe($expected);
})->with([[27.5, '27,5 °C'], [-1.5, '-1,5 °C'], [26.0, '26 °C'], [8.25, '8,25 °C']]);

it('una salida con la lectura fuera de rango avisa de la temperatura y de la salida', function () {
    Notification::fake();
    $s = temperatureScenario();
    $shipment = temperatureShipment($s, Shipment::STATUS_PENDING);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/depart", ['room_temp' => 27.5])->assertOk();

    Notification::assertSentTo($s['pharmacist'], ShipmentTemperatureNotification::class, function (ShipmentTemperatureNotification $n, array $channels) use ($s, $shipment): bool {
        $data = $n->toDatabase($s['pharmacist']);

        return $channels === ['database', 'mail']
            && $data['kind'] === 'shipment.temperature_out_of_range'
            && $data['title'] === 'Temperatura fuera de rango'
            && $data['url'] === "/albaranes/{$shipment->id}";
    });
    expect(temperatureBodies($s['pharmacist']))->toBe(['ALB-2026-0007 · Residencia Los Olivos · Nevera de ambiente: 27,5 °C (rango 15–25 °C)']);
    Notification::assertSentTo($s['pharmacist'], ShipmentDepartedNotification::class);
});

it('una lectura en rango no avisa de temperatura', function () {
    Notification::fake();
    $s = temperatureScenario();
    $shipment = temperatureShipment($s, Shipment::STATUS_PENDING);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/depart", ['room_temp' => 20])->assertOk();

    Notification::assertNotSentTo($s['pharmacist'], ShipmentTemperatureNotification::class);
    Notification::assertSentTo($s['pharmacist'], ShipmentDepartedNotification::class);
});

it('dos neveras fuera de rango en la misma salida: un aviso por lectura, con coma decimal y negativos', function () {
    Notification::fake();
    $s = temperatureScenario();
    $shipment = temperatureShipment($s, Shipment::STATUS_PENDING, ['has_cold_chain_cooler' => true, 'cold_chain_cooler_serial' => 'F-1']);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/depart", ['room_temp' => 26, 'cold_chain_temp' => -1.5])->assertOk();

    expect(temperatureBodies($s['pharmacist']))->toBe([
        'ALB-2026-0007 · Residencia Los Olivos · Nevera de ambiente: 26 °C (rango 15–25 °C)',
        'ALB-2026-0007 · Residencia Los Olivos · Nevera de cadena de frío: -1,5 °C (rango 2–8 °C)',
    ]);
});

it('una lectura suelta fuera de rango avisa; una en rango, no', function () {
    Notification::fake();
    $s = temperatureScenario();
    $shipment = temperatureShipment($s, Shipment::STATUS_IN_TRANSIT);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/temperature-logs", ['cooler_type' => 'room', 'temp_celsius' => 27.5])->assertOk();
    $this->postJson("/api/shipments/{$shipment->id}/temperature-logs", ['cooler_type' => 'room', 'temp_celsius' => 18])->assertOk();

    Notification::assertSentToTimes($s['pharmacist'], ShipmentTemperatureNotification::class, 1);
});

it('con «Albaranes» desactivado el aviso de temperatura solo va a la campana', function () {
    Notification::fake();
    $s = temperatureScenario();
    $s['pharmacist']->forceFill(['notification_preferences' => ['shipments' => false, 'billing' => true]])->save();
    $shipment = temperatureShipment($s, Shipment::STATUS_IN_TRANSIT);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/temperature-logs", ['cooler_type' => 'room', 'temp_celsius' => 30])->assertOk();

    Notification::assertSentTo($s['pharmacist'], ShipmentTemperatureNotification::class, fn ($n, array $channels) => $channels === ['database']);
});

it('el aviso de temperatura necesita la lectura', function () {
    Notification::fake();
    $s = temperatureScenario();
    $shipment = temperatureShipment($s, Shipment::STATUS_IN_TRANSIT);

    expect(fn () => inTenant($s['tenant'], fn () => app(ShipmentNotifier::class)->notify($shipment, ShipmentNotifier::TEMPERATURE_OUT_OF_RANGE, $s['driver'])))
        ->toThrow(InvalidArgumentException::class);
});

it('el aviso de temperatura sin lectura lanza aunque no haya destinatario', function () {
    Notification::fake();
    $s = temperatureScenario();
    $shipment = temperatureShipment($s, Shipment::STATUS_IN_TRANSIT);
    $creator = User::query()->findOrFail($shipment->created_by);

    expect(fn () => inTenant($s['tenant'], fn () => app(ShipmentNotifier::class)->notify($shipment, ShipmentNotifier::TEMPERATURE_OUT_OF_RANGE, $creator)))
        ->toThrow(InvalidArgumentException::class);
});

it('una entrega que falla después de registrar una lectura fuera de rango no deja ningún aviso', function () {
    $s = temperatureScenario();
    $shipment = temperatureShipment($s, Shipment::STATUS_IN_TRANSIT);
    config(['gesfar.shipments.max_photos' => 0]);
    $sent = recordSentNotifications();
    Sanctum::actingAs($s['driver']);

    $this->post("/api/shipments/{$shipment->id}/deliver", [
        'signer_name' => 'María López',
        'signature' => signatureDataUri(),
        'room_temp' => '30',
        'photo' => UploadedFile::fake()->image('entrega.jpg', 50, 50),
    ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('photo');

    expect(DB::table('shipment_temperature_logs')->count())->toBe(0)
        ->and(DB::table('notifications')->count())->toBe(0)
        ->and($sent)->toHaveCount(0);
});
