<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\File;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/**
 * @return array{tenant: Tenant, a: Pharmacy, owner: User, pharmacist: User, driver: User, viewer: User, center: Center}
 */
function evidenceScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER);
    $viewer = makeTenantUser($tenant, ['shipments.view']);
    foreach ([$pharmacist, $driver, $viewer] as $user) {
        $user->pharmacies()->attach($a->id);
    }
    $center = makeCenter($tenant, [$a]);

    return compact('tenant', 'a', 'owner', 'pharmacist', 'driver', 'viewer', 'center');
}

/**
 * @param  array{tenant: Tenant, a: Pharmacy, driver: User, center: Center}  $s
 * @param  array<string, mixed>  $attributes
 */
function evidenceShipment(array $s, string $status = Shipment::STATUS_IN_TRANSIT, array $attributes = []): Shipment
{
    return makeShipment($s['tenant'], $s['a'], $s['center'], [
        'status' => $status, 'driver_id' => $s['driver']->id, 'has_room_cooler' => true, 'has_cold_chain_cooler' => false, ...$attributes,
    ]);
}

it('añade una lectura: fuera de rango calculado en el servidor, no el que envía el cliente', function () {
    $this->travelTo(Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    $s = evidenceScenario();
    $shipment = evidenceShipment($s);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/temperature-logs", [
        'cooler_type' => 'room', 'temp_celsius' => 27.5, 'is_out_of_range' => false, 'notes' => 'Parada en gasolinera',
    ])->assertOk()
        ->assertJsonPath('data.temperature_logs.0.temp_celsius', 27.5)
        ->assertJsonPath('data.temperature_logs.0.is_out_of_range', true)
        ->assertJsonPath('data.temperature_logs.0.recorded_at', '2026-10-09T10:00:00+00:00')
        ->assertJsonPath('data.temperature_logs.0.notes', 'Parada en gasolinera')
        ->assertJsonPath('data.temperature_logs.0.source', 'manual');

    $this->postJson("/api/shipments/{$shipment->id}/temperature-logs", [
        'cooler_type' => 'room', 'temp_celsius' => 18, 'recorded_at' => '2026-10-09T11:30:00+02:00',
    ])->assertOk()
        ->assertJsonPath('data.temperature_logs.0.recorded_at', '2026-10-09T09:30:00+00:00')
        ->assertJsonPath('data.temperature_logs.0.is_out_of_range', false);
});

it('el fuera de rango guardado no cambia si luego cambia el rango', function () {
    $s = evidenceScenario();
    $shipment = evidenceShipment($s);
    Sanctum::actingAs($s['driver']);
    $this->postJson("/api/shipments/{$shipment->id}/temperature-logs", ['cooler_type' => 'room', 'temp_celsius' => 27.5])->assertOk();

    config(['gesfar.shipments.temperature_ranges.room' => ['min' => 15, 'max' => 30]]);

    $this->getJson("/api/shipments/{$shipment->id}")->assertOk()
        ->assertJsonPath('data.temperature_logs.0.is_out_of_range', true)
        ->assertJsonPath('data.temperature_ranges.room', ['min' => 15, 'max' => 30]);
});

it('rechaza la lectura de una nevera que no lleva, fuera de −30 a 60 °C, futura o en un albarán cerrado', function () {
    $this->travelTo(Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    $s = evidenceScenario();
    $shipment = evidenceShipment($s);
    $delivered = evidenceShipment($s, Shipment::STATUS_DELIVERED);
    Sanctum::actingAs($s['pharmacist']);
    $post = fn (Shipment $target, array $body) => $this->postJson("/api/shipments/{$target->id}/temperature-logs", $body);

    $post($shipment, ['cooler_type' => 'cold_chain', 'temp_celsius' => 5])->assertStatus(422)
        ->assertJsonPath('errors.cooler_type.0', 'El albarán no lleva nevera de cadena de frío.');
    $post($shipment, ['cooler_type' => 'freezer', 'temp_celsius' => 5])->assertStatus(422)->assertJsonValidationErrors('cooler_type');
    $post($shipment, ['cooler_type' => 'room', 'temp_celsius' => 60.5])->assertStatus(422)->assertJsonValidationErrors('temp_celsius');
    $post($shipment, ['cooler_type' => 'room', 'temp_celsius' => -31])->assertStatus(422)->assertJsonValidationErrors('temp_celsius');
    $post($shipment, ['cooler_type' => 'room', 'temp_celsius' => 20, 'recorded_at' => '2026-10-09T10:10:00+00:00'])->assertStatus(422)
        ->assertJsonPath('errors.recorded_at.0', 'La fecha y hora no pueden ser futuras.');
    $post($delivered, ['cooler_type' => 'room', 'temp_celsius' => 20])->assertStatus(422)
        ->assertJsonPath('code', 'INVALID_TRANSITION')
        ->assertJsonPath('message', 'No se pueden registrar temperaturas en un albarán cerrado.');

    expect(inTenant($s['tenant'], fn () => $shipment->temperatureLogs()->count() + $delivered->temperatureLogs()->count()))->toBe(0);
});

it('sube fotos sueltas hasta el máximo, solo imágenes de hasta 10 MB y no en un albarán cerrado', function () {
    config(['gesfar.shipments.max_photos' => 2]);
    $s = evidenceScenario();
    $shipment = evidenceShipment($s, Shipment::STATUS_PENDING);
    $cancelled = evidenceShipment($s, Shipment::STATUS_CANCELLED);
    Sanctum::actingAs($s['driver']);
    $upload = fn (Shipment $target, UploadedFile $photo) => $this->post("/api/shipments/{$target->id}/photos", ['photo' => $photo], ['Accept' => 'application/json']);

    $upload($shipment, UploadedFile::fake()->image('carga.jpg'))->assertOk()
        ->assertJsonPath('data.photos.0.original_name', 'carga.jpg')
        ->assertJsonPath('data.photos.0.uploaded_by.id', $s['driver']->id);
    $upload($shipment, UploadedFile::fake()->image('precinto.png'))->assertOk()->assertJsonCount(2, 'data.photos');
    $upload($shipment, UploadedFile::fake()->image('otra.jpg'))->assertStatus(422)
        ->assertJsonPath('errors.photo.0', 'Este albarán ya tiene el máximo de 2 fotos.');

    $other = evidenceShipment($s, Shipment::STATUS_PENDING);
    $upload($other, pdfUpload('foto.pdf'))->assertStatus(422)->assertJsonPath('errors.photo.0', 'La foto debe ser una imagen JPG, PNG o WEBP.');
    $upload($other, UploadedFile::fake()->create('enorme.jpg', 10241, 'image/jpeg'))->assertStatus(422)
        ->assertJsonPath('errors.photo.0', 'La foto no puede superar los 10 MB.');
    $upload($cancelled, UploadedFile::fake()->image('tarde.jpg'))->assertStatus(422)
        ->assertJsonPath('message', 'No se pueden añadir fotos a un albarán cerrado.');

    $photos = inTenant($s['tenant'], fn () => $shipment->photos()->get());
    expect($photos)->toHaveCount(2)
        ->and($photos->every(fn (File $file): bool => $file->category === File::CATEGORY_PHOTO))->toBeTrue()
        ->and(Storage::disk('files')->allFiles())->toHaveCount(2);
});

it('las fotos se ven con URL firmada y no se borran por /files', function () {
    $s = evidenceScenario();
    $shipment = evidenceShipment($s);
    Sanctum::actingAs($s['driver']);
    $fileId = $this->post("/api/shipments/{$shipment->id}/photos", ['photo' => UploadedFile::fake()->image('carga.jpg')], ['Accept' => 'application/json'])
        ->assertOk()->json('data.photos.0.file_id');

    $this->getJson("/api/files/{$fileId}/url")->assertOk();
    Sanctum::actingAs($s['pharmacist']);
    $this->deleteJson("/api/files/{$fileId}")->assertForbidden();
});

it('exige su permiso y aísla entre clientes', function () {
    $s = evidenceScenario();
    $shipment = evidenceShipment($s);
    Sanctum::actingAs($s['viewer']);

    $this->postJson("/api/shipments/{$shipment->id}/temperature-logs", ['cooler_type' => 'room', 'temp_celsius' => 20])->assertForbidden();
    $this->post("/api/shipments/{$shipment->id}/photos", ['photo' => UploadedFile::fake()->image('a.jpg')], ['Accept' => 'application/json'])->assertForbidden();

    assertTenantIsolation($this, evidenceScenario()['owner'], $shipment->id, ['post' => [
        '/api/shipments/{id}/temperature-logs',
        '/api/shipments/{id}/photos',
    ]]);
});
