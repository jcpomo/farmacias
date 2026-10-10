<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\File;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Files\FileStorage;
use App\Support\Permissions\BaseRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * Farmacia A con farmacéutico y conductora; farmacéutico de B. Albaranes de A con nevera de ambiente R-9.
 *
 * @return array{tenant: Tenant, a: Pharmacy, owner: User, pharmacist: User, driver: User, pharmacistB: User, center: Center}
 */
function deliveryScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER);
    $pharmacistB = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $pharmacist->pharmacies()->attach($a->id);
    $driver->pharmacies()->attach($a->id);
    $pharmacistB->pharmacies()->attach($b->id);
    $center = makeCenter($tenant, [$a]);

    return compact('tenant', 'a', 'owner', 'pharmacist', 'driver', 'pharmacistB', 'center');
}

/**
 * @param  array{tenant: Tenant, a: Pharmacy, driver: User, center: Center}  $s
 * @param  array<string, mixed>  $attributes
 */
function deliveryShipment(array $s, string $status, array $attributes = []): Shipment
{
    return makeShipment($s['tenant'], $s['a'], $s['center'], [
        'status' => $status, 'driver_id' => $s['driver']->id, 'has_room_cooler' => true, 'room_cooler_serial' => 'R-9', ...$attributes,
    ]);
}

/**
 * Cuerpo multipart de la entrega.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function deliveryBody(array $overrides = []): array
{
    return array_replace([
        'signer_name' => 'María López',
        'signer_id_document' => '12345678Z',
        'signature' => signatureDataUri(),
        'room_temp' => '21.5',
    ], $overrides);
}

it('registra la salida con la temperatura de la nevera que lleva y calcula el fuera de rango', function () {
    $this->travelTo(Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    $s = deliveryScenario();
    $shipment = deliveryShipment($s, Shipment::STATUS_PENDING);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/depart", ['room_temp' => 27.5, 'is_out_of_range' => false])->assertOk()
        ->assertJsonPath('data.status', 'in_transit')
        ->assertJsonPath('data.departed_at', '2026-10-09T10:00:00+00:00')
        ->assertJsonPath('data.temperature_logs.0.cooler_type', 'room')
        ->assertJsonPath('data.temperature_logs.0.temp_celsius', 27.5)
        ->assertJsonPath('data.temperature_logs.0.is_out_of_range', true)
        ->assertJsonPath('data.temperature_logs.0.recorded_at', '2026-10-09T10:00:00+00:00')
        ->assertJsonPath('data.temperature_logs.0.recorded_by.id', $s['driver']->id)
        ->assertJsonPath('data.status_history.0.to_status', 'in_transit');
});

it('la salida exige la temperatura de cada nevera que lleva y rechaza la de una que no lleva', function () {
    $s = deliveryScenario();
    $shipment = deliveryShipment($s, Shipment::STATUS_PENDING);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/shipments/{$shipment->id}/depart")->assertStatus(422)
        ->assertJsonPath('errors.room_temp.0', 'Indica la temperatura de la nevera de ambiente.');
    $this->postJson("/api/shipments/{$shipment->id}/depart", ['room_temp' => 20, 'cold_chain_temp' => 5])->assertStatus(422)
        ->assertJsonPath('errors', ['cold_chain_temp' => ['El albarán no lleva nevera de cadena de frío.']]);
    $this->postJson("/api/shipments/{$shipment->id}/depart", ['room_temp' => 61])->assertStatus(422)->assertJsonValidationErrors('room_temp');

    $withoutCoolers = deliveryShipment($s, Shipment::STATUS_PENDING, ['has_room_cooler' => false, 'room_cooler_serial' => null]);
    $this->postJson("/api/shipments/{$withoutCoolers->id}/depart")->assertOk()->assertJsonPath('data.temperature_logs', []);

    expect(inTenant($s['tenant'], fn () => $shipment->fresh()?->status))->toBe('pending');
});

it('occurred_at admite 5 minutos de margen, no más, y se guarda en UTC aunque llegue con desfase', function () {
    $this->travelTo(Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    $s = deliveryScenario();
    Sanctum::actingAs($s['pharmacist']);
    $late = deliveryShipment($s, Shipment::STATUS_PENDING);
    $ok = deliveryShipment($s, Shipment::STATUS_PENDING);
    $offset = deliveryShipment($s, Shipment::STATUS_PENDING);

    $this->postJson("/api/shipments/{$late->id}/depart", ['room_temp' => 20, 'occurred_at' => '2026-10-09T10:06:00+00:00'])->assertStatus(422)
        ->assertJsonPath('errors.occurred_at.0', 'La fecha y hora no pueden ser futuras.');
    $this->postJson("/api/shipments/{$ok->id}/depart", ['room_temp' => 20, 'occurred_at' => '2026-10-09T10:04:00+00:00'])->assertOk()
        ->assertJsonPath('data.departed_at', '2026-10-09T10:04:00+00:00');
    $this->postJson("/api/shipments/{$offset->id}/depart", ['room_temp' => 20, 'occurred_at' => '2026-10-09T09:30:00+02:00'])->assertOk()
        ->assertJsonPath('data.departed_at', '2026-10-09T07:30:00+00:00')
        ->assertJsonPath('data.temperature_logs.0.recorded_at', '2026-10-09T07:30:00+00:00');
});

it('entrega con firma: cierra el albarán y guarda la firma, la foto y las temperaturas', function () {
    $this->travelTo(Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    $s = deliveryScenario();
    $shipment = deliveryShipment($s, Shipment::STATUS_IN_TRANSIT, ['departed_at' => '2026-10-09 09:00:00']);
    Sanctum::actingAs($s['driver']);

    $response = $this->post("/api/shipments/{$shipment->id}/deliver", deliveryBody([
        'photo' => UploadedFile::fake()->image('entrega.jpg', 50, 50),
    ]), ['Accept' => 'application/json'])->assertOk()
        ->assertJsonPath('data.status', 'delivered')
        ->assertJsonPath('data.arrived_at', '2026-10-09T10:00:00+00:00')
        ->assertJsonPath('data.completed_at', '2026-10-09T10:00:00+00:00')
        ->assertJsonPath('data.signature.signer_name', 'María López')
        ->assertJsonPath('data.signature.signer_id_document', '12345678Z')
        ->assertJsonPath('data.signature.signed_at', '2026-10-09T10:00:00+00:00')
        ->assertJsonPath('data.temperature_logs.0.temp_celsius', 21.5)
        ->assertJsonPath('data.temperature_logs.0.is_out_of_range', false)
        ->assertJsonPath('data.photos.0.original_name', 'entrega.jpg')
        ->assertJsonPath('data.photos.0.uploaded_by.id', $s['driver']->id)
        ->assertJsonPath('data.status_history.0.from_status', 'in_transit')
        ->assertJsonPath('data.status_history.0.to_status', 'delivered');

    $signature = inTenant($s['tenant'], fn () => File::query()->findOrFail($response->json('data.signature.file_id')));

    expect($signature->category)->toBe(File::CATEGORY_SIGNATURE)
        ->and($signature->mime)->toBe('image/png')
        ->and($signature->fileable_type)->toBe(Shipment::class)
        ->and($signature->fileable_id)->toBe($shipment->id)
        ->and(Storage::disk('files')->get($signature->path))->toBe(base64_decode(SIGNATURE_PNG_BASE64))
        ->and($signature->path)->toStartWith("tenants/{$s['tenant']->id}/shipments/{$shipment->id}/");
});

it('valida la firma: PNG en base64 de hasta 1 MB, con quien la recibe', function () {
    $s = deliveryScenario();
    $shipment = deliveryShipment($s, Shipment::STATUS_IN_TRANSIT, ['departed_at' => now()->subHour()]);
    Sanctum::actingAs($s['driver']);
    $deliver = fn (array $overrides) => $this->post("/api/shipments/{$shipment->id}/deliver", deliveryBody($overrides), ['Accept' => 'application/json']);
    $notPng = 'La firma debe ser una imagen PNG.';

    $deliver(['signature' => null])->assertStatus(422)->assertJsonValidationErrors('signature');
    $deliver(['signer_name' => null])->assertStatus(422)->assertJsonValidationErrors('signer_name');
    $deliver(['signature' => 'hola'])->assertStatus(422)->assertJsonPath('errors.signature.0', $notPng);
    $deliver(['signature' => 'data:image/png;base64,no-es-base64!'])->assertStatus(422)->assertJsonPath('errors.signature.0', $notPng);
    $deliver(['signature' => 'data:image/png;base64,'.base64_encode('GIF89a-no-es-png')])->assertStatus(422)->assertJsonPath('errors.signature.0', $notPng);
    $deliver(['signature' => 'data:image/jpeg;base64,'.SIGNATURE_PNG_BASE64])->assertStatus(422)->assertJsonPath('errors.signature.0', $notPng);
    $deliver(['signature' => 'data:image/png;base64,'.base64_encode("\x89PNG\r\n\x1a\n".str_repeat('a', 1048576))])
        ->assertStatus(422)->assertJsonPath('errors.signature.0', 'La firma no puede superar 1 MB.');

    expect(inTenant($s['tenant'], fn () => $shipment->fresh()?->status))->toBe('in_transit')
        ->and(Storage::disk('files')->allFiles())->toBe([]);
});

it('la entrega no puede ser anterior a la salida', function () {
    $this->travelTo(Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    $s = deliveryScenario();
    $shipment = deliveryShipment($s, Shipment::STATUS_IN_TRANSIT, ['departed_at' => '2026-10-09 09:00:00']);
    Sanctum::actingAs($s['driver']);

    $this->post("/api/shipments/{$shipment->id}/deliver", deliveryBody(['occurred_at' => '2026-10-09T08:59:00+00:00']), ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('errors.occurred_at.0', 'La entrega no puede ser anterior a la salida.');
    $this->post("/api/shipments/{$shipment->id}/deliver", deliveryBody(['occurred_at' => '2026-10-09T09:45:00+00:00']), ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.arrived_at', '2026-10-09T09:45:00+00:00');
});

it('la foto de entrega cuenta para el máximo de fotos y, si no cabe, no guarda nada', function () {
    config(['gesfar.shipments.max_photos' => 1]);
    $s = deliveryScenario();
    $shipment = deliveryShipment($s, Shipment::STATUS_IN_TRANSIT, ['departed_at' => now()->subHour()]);
    inTenant($s['tenant'], fn () => app(FileStorage::class)->store($shipment, UploadedFile::fake()->image('antes.jpg'), File::CATEGORY_PHOTO, $s['driver']));
    Sanctum::actingAs($s['driver']);

    $this->post("/api/shipments/{$shipment->id}/deliver", deliveryBody(['photo' => UploadedFile::fake()->image('entrega.jpg')]), ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('errors.photo.0', 'Este albarán ya tiene el máximo de 1 fotos.');
    $this->post("/api/shipments/{$shipment->id}/deliver", deliveryBody(['photo' => pdfUpload('entrega.pdf')]), ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('errors.photo.0', 'La foto debe ser una imagen JPG, PNG o WEBP.');

    expect(inTenant($s['tenant'], fn () => $shipment->files()->count()))->toBe(1)
        ->and(Storage::disk('files')->allFiles())->toHaveCount(1)
        ->and(inTenant($s['tenant'], fn () => $shipment->signature()->exists()))->toBeFalse();
});

it('salida y entrega solo desde su estado: 422 INVALID_TRANSITION', function () {
    $s = deliveryScenario();
    Sanctum::actingAs($s['owner']);

    foreach (['draft', 'pending', 'in_transit', 'delivered', 'failed', 'cancelled', 'returned'] as $status) {
        $shipment = deliveryShipment($s, $status, ['has_room_cooler' => false, 'room_cooler_serial' => null]);

        if ($status !== 'pending') {
            $this->postJson("/api/shipments/{$shipment->id}/depart")->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
        }

        if ($status !== 'in_transit') {
            $this->post("/api/shipments/{$shipment->id}/deliver", deliveryBody(['room_temp' => null]), ['Accept' => 'application/json'])
                ->assertStatus(422)
                ->assertJsonPath('code', 'INVALID_TRANSITION');
        }
    }

    expect(Storage::disk('files')->allFiles())->toBe([]);
});

it('la firma se descarga con URL firmada si se ve el albarán y nunca se borra por /files', function () {
    $s = deliveryScenario();
    $shipment = deliveryShipment($s, Shipment::STATUS_IN_TRANSIT, ['departed_at' => now()->subHour()]);
    Sanctum::actingAs($s['driver']);
    $fileId = $this->post("/api/shipments/{$shipment->id}/deliver", deliveryBody(), ['Accept' => 'application/json'])->assertOk()
        ->json('data.signature.file_id');

    Sanctum::actingAs($s['pharmacist']);
    $this->getJson("/api/files/{$fileId}/url")->assertOk()->assertJsonStructure(['data' => ['url', 'expires_at']]);
    Sanctum::actingAs($s['pharmacistB']);
    $this->getJson("/api/files/{$fileId}/url")->assertNotFound();
    $this->deleteJson("/api/files/{$fileId}")->assertNotFound();
    Sanctum::actingAs($s['owner']);
    $this->deleteJson("/api/files/{$fileId}")->assertForbidden()
        ->assertJsonPath('message', 'La firma y las fotos de un albarán no se pueden borrar.');

    assertTenantIsolation($this, deliveryScenario()['owner'], $fileId, ['show' => '/api/files/{id}/url', 'delete' => '/api/files/{id}']);
});

it('aísla salida y entrega entre clientes', function () {
    $s = deliveryScenario();
    $shipment = deliveryShipment($s, Shipment::STATUS_PENDING);

    assertTenantIsolation($this, deliveryScenario()['owner'], $shipment->id, ['post' => [
        '/api/shipments/{id}/depart',
        '/api/shipments/{id}/deliver',
    ]]);
});
