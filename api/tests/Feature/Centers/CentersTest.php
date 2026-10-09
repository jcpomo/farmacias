<?php

declare(strict_types=1);

use App\Http\Requests\Centers\CenterRules;
use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Centers\CenterService;
use App\Support\Centers\CenterFields;
use App\Support\Permissions\BaseRole;
use Database\Factories\CenterFactory;
use Illuminate\Support\Arr;
use Laravel\Sanctum\Sanctum;

/**
 * Farmacias A y B, su Titular y un farmacéutico de A.
 *
 * @param  array<string, mixed>  $tenantAttributes
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, owner: User, pharmacist: User}
 */
function centersScenario(array $tenantAttributes = []): array
{
    $tenant = makeTenant($tenantAttributes);
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $pharmacist->pharmacies()->attach($a->id);

    return compact('tenant', 'a', 'b', 'owner', 'pharmacist');
}

/**
 * Cuerpo de PUT /centers/{id}/steps/{step}: los campos del paso de la ficha de ejemplo (y pharmacy_ids en el paso 6).
 *
 * @param  array<string, mixed>  $overrides
 * @param  list<int>  $pharmacyIds
 * @return array<string, mixed>
 */
function stepBody(int $step, array $overrides = [], array $pharmacyIds = []): array
{
    $fields = [...CenterFields::STEPS[$step], ...($step === 6 ? ['pharmacy_ids'] : [])];

    return Arr::only(centerPayload($pharmacyIds, $overrides), $fields);
}

/**
 * @return list<int>
 */
function centerPharmacyIds(Tenant $tenant, Center $center): array
{
    return inTenant($tenant, fn () => $center->pharmacies()->orderBy('pharmacies.id')->pluck('pharmacies.id')->map(fn ($id): int => (int) $id)->all());
}

it('el titular crea un centro con los 7 pasos y recibe la ficha completa', function () {
    $s = centersScenario();
    Sanctum::actingAs($s['owner']);

    $response = $this->postJson('/api/centers', centerPayload([$s['a']->id]))->assertCreated()
        ->assertJsonPath('data.pharmacies', [['id' => $s['a']->id, 'name' => 'Farmacia A']])
        ->assertJsonPath('data.technicians', [])
        ->assertJsonPath('data.avatar_url', null)
        ->assertJsonPath('data.latitude', null)
        ->assertJsonPath('data.longitude', null)
        ->assertJsonPath('data.consent_at', null)
        ->assertJsonPath('data.deleted_at', null)
        ->assertJsonPath('data.camas_por_planta', ['planta_baja' => 20, 'planta_1' => 25])
        ->assertJsonPath('data.can', ['update' => true, 'delete' => true, 'manage_documents' => true, 'download_report' => true]);

    expect(Arr::only($response->json('data'), CenterFields::COLUMNS))->toEqual(CenterFactory::payload());
    $center = inTenant($s['tenant'], fn () => Center::query()->findOrFail($response->json('data.id')));
    expect($center->tenant_id)->toBe($s['tenant']->id)
        ->and($center->created_by)->toBe($s['owner']->id);
});

it('el servicio crea un centro sin autor (invitación pública de 4C): pendiente, sin plaza y con created_by null', function () {
    $s = centersScenario(['max_centers' => 0]);
    $attributes = [...CenterRules::normalizeAll(CenterFactory::payload()), 'status' => Center::STATUS_PENDING];

    $center = inTenant($s['tenant'], fn () => app(CenterService::class)->create($attributes, [$s['a']->id], null));

    expect($center->created_by)->toBeNull()
        ->and($center->status)->toBe(Center::STATUS_PENDING)
        ->and(centerPharmacyIds($s['tenant'], $center))->toBe([$s['a']->id]);
});

it('solo enlaza farmacias visibles del cliente, y al menos una', function () {
    $s = centersScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson('/api/centers', centerPayload([$s['b']->id]))->assertStatus(422)->assertJsonValidationErrors('pharmacy_ids.0');
    $this->postJson('/api/centers', centerPayload([]))->assertStatus(422)->assertJsonValidationErrors('pharmacy_ids');
    $this->postJson('/api/centers', centerPayload([$s['a']->id, $s['a']->id]))->assertStatus(422)->assertJsonValidationErrors('pharmacy_ids.0');
    $this->postJson('/api/centers', centerPayload([$s['a']->id]))->assertCreated()
        ->assertJsonPath('data.can.delete', false);
});

it('sin centers.create no se crea', function () {
    $s = centersScenario();
    $technician = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN);
    $technician->pharmacies()->attach($s['a']->id);
    Sanctum::actingAs($technician);

    $this->postJson('/api/centers', centerPayload([$s['a']->id]))->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
});

it('crear un centro activo exige plaza; pendiente o inactivo no la consume', function () {
    $s = centersScenario(['max_centers' => 1]);
    makeCenter($s['tenant'], [$s['a']]);
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/centers', centerPayload([$s['a']->id]))->assertStatus(422)
        ->assertJsonPath('code', 'PLAN_LIMIT_REACHED')
        ->assertJsonPath('message', 'Has alcanzado el máximo de centros de tu plan. Amplía tu plan en Mi suscripción.');
    $this->postJson('/api/centers', centerPayload([$s['a']->id], ['status' => 'pending']))->assertCreated();
    $this->postJson('/api/centers', centerPayload([$s['a']->id], ['status' => 'inactive']))->assertCreated();
});

it('pasar un centro a activo exige plaza, y uno ya activo se edita aunque no queden plazas', function () {
    $s = centersScenario(['max_centers' => 1]);
    $active = makeCenter($s['tenant'], [$s['a']]);
    $pending = makeCenter($s['tenant'], [$s['a']], ['status' => 'pending']);
    Sanctum::actingAs($s['owner']);

    $this->putJson("/api/centers/{$pending->id}/steps/1", stepBody(1, ['status' => 'active']))->assertStatus(422)
        ->assertJsonPath('code', 'PLAN_LIMIT_REACHED');
    $this->putJson("/api/centers/{$pending->id}/steps/1", stepBody(1, ['status' => 'inactive']))->assertOk()
        ->assertJsonPath('data.status', 'inactive');
    $this->putJson("/api/centers/{$active->id}/steps/1", stepBody(1, ['nombre_centro' => 'Residencia Nueva']))->assertOk()
        ->assertJsonPath('data.nombre_centro', 'Residencia Nueva')
        ->assertJsonPath('data.status', 'active');
});

it('la ficha trae las farmacias y los técnicos visibles y lo que puede hacer quien la pide', function () {
    $s = centersScenario();
    $center = makeCenter($s['tenant'], [$s['a'], $s['b']]);
    $technician = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['name' => 'Tomás', 'last_name' => 'Técnico', 'email' => 'tomas@farmacia.es']);
    $hidden = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN);
    $technician->pharmacies()->attach($s['a']->id);
    $hidden->pharmacies()->attach($s['b']->id);
    $center->technicians()->attach([$technician->id, $hidden->id]);
    Sanctum::actingAs($s['pharmacist']);

    $this->getJson("/api/centers/{$center->id}")->assertOk()
        ->assertJsonPath('data.id', $center->id)
        ->assertJsonPath('data.pharmacies', [['id' => $s['a']->id, 'name' => 'Farmacia A']])
        ->assertJsonPath('data.technicians', [['id' => $technician->id, 'name' => 'Tomás Técnico', 'email' => 'tomas@farmacia.es', 'removable' => true]])
        ->assertJsonPath('data.can', ['update' => true, 'delete' => false, 'manage_documents' => true, 'download_report' => true])
        ->assertJsonPath('data.horario', ['lunes' => ['inicio' => '09:00', 'fin' => '14:00'], 'miercoles' => ['inicio' => '16:00', 'fin' => '19:00']]);
});

it('edita un paso sin tocar los demás y el paso 6 sustituye las farmacias', function () {
    $s = centersScenario();
    $center = makeCenter($s['tenant'], [$s['a']], ['nombre_centro' => 'Residencia Los Olivos']);
    Sanctum::actingAs($s['owner']);

    $this->putJson("/api/centers/{$center->id}/steps/2", ['tipologia' => ['otros'], 'tipologia_especificar' => 'Personas sin hogar', 'nombre_centro' => 'Ignorado'])
        ->assertOk()
        ->assertJsonPath('data.tipologia', ['otros'])
        ->assertJsonPath('data.tipologia_especificar', 'Personas sin hogar')
        ->assertJsonPath('data.nombre_centro', 'Residencia Los Olivos')
        ->assertJsonPath('data.plazas_autorizadas', 120);

    $this->putJson("/api/centers/{$center->id}/steps/6", stepBody(6, [], [$s['b']->id]))->assertOk()
        ->assertJsonPath('data.pharmacies', [['id' => $s['b']->id, 'name' => 'Farmacia B']]);
    $this->putJson("/api/centers/{$center->id}/steps/6", stepBody(6, ['pharmacy_ids' => []]))->assertStatus(422)
        ->assertJsonValidationErrors('pharmacy_ids');
});

it('al editar un paso guarda null o [] en los campos que oculta una condición', function () {
    $s = centersScenario();
    $center = makeCenter($s['tenant'], [$s['a']]);
    Sanctum::actingAs($s['owner']);

    $this->putJson("/api/centers/{$center->id}/steps/6", stepBody(6, ['tiene_espacio_farmacia' => false], [$s['a']->id]))->assertOk()
        ->assertJsonPath('data.ubicacion_farmacia', [])
        ->assertJsonPath('data.superficie_farmacia', null)
        ->assertJsonPath('data.acceso_sanitario', null)
        ->assertJsonPath('data.senalizado', null)
        ->assertJsonPath('data.nevera', true);
});

it('alta y edición de un paso aplican las mismas reglas', function (int $step, array $overrides, string $error) {
    $s = centersScenario();
    $center = makeCenter($s['tenant'], [$s['a']]);
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/centers', centerPayload([$s['a']->id], $overrides))->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonValidationErrors($error);
    $this->putJson("/api/centers/{$center->id}/steps/{$step}", stepBody($step, $overrides, [$s['a']->id]))->assertStatus(422)
        ->assertJsonValidationErrors($error);
})->with([
    'paso 1' => [1, ['zip' => '4'], 'zip'],
    'paso 2' => [2, ['tipologia' => ['otros']], 'tipologia_especificar'],
    'paso 3' => [3, ['numero_comedores' => 2, 'ubicacion_comedores' => []], 'ubicacion_comedores'],
    'paso 4' => [4, ['cantidad_medicos' => 2], 'medicos'],
    'paso 5' => [5, ['horario' => ['lunes' => ['inicio' => '14:00', 'fin' => '09:00']]], 'horario.lunes.fin'],
    'paso 6' => [6, ['ubicacion_farmacia' => ['planta_2']], 'ubicacion_farmacia.0'],
    'paso 7' => [7, ['auto_admin' => true], 'especificar_auto_admin'],
]);

it('no deja reducir las plantas si la farmacia está en una planta que desaparece', function () {
    $s = centersScenario();
    $center = makeCenter($s['tenant'], [$s['a']], ['ubicacion_farmacia' => ['planta_1']]);
    Sanctum::actingAs($s['owner']);
    $body = ['numero_plantas' => 0, 'camas_por_planta' => ['planta_baja' => 30], 'numero_comedores' => 1, 'ubicacion_comedores' => ['planta_baja']];

    $this->putJson("/api/centers/{$center->id}/steps/3", $body)->assertStatus(422)
        ->assertJsonPath('errors.numero_plantas.0', 'Quita antes esa planta de la ubicación de la farmacia.');

    inTenant($s['tenant'], fn () => $center->update(['ubicacion_farmacia' => ['planta_baja']]));
    $this->putJson("/api/centers/{$center->id}/steps/3", $body)->assertOk()
        ->assertJsonPath('data.numero_plantas', 0)
        ->assertJsonPath('data.camas_por_planta', ['planta_baja' => 30]);
});

it('quien no ve todas las farmacias conserva las que el centro tiene fuera de su alcance', function () {
    $s = centersScenario();
    $center = makeCenter($s['tenant'], [$s['a'], $s['b']]);
    Sanctum::actingAs($s['pharmacist']);

    $this->putJson("/api/centers/{$center->id}/steps/6", stepBody(6, [], [$s['a']->id]))->assertOk()
        ->assertJsonPath('data.pharmacies', [['id' => $s['a']->id, 'name' => 'Farmacia A']]);
    expect(centerPharmacyIds($s['tenant'], $center))->toBe([$s['a']->id, $s['b']->id]);

    $this->putJson("/api/centers/{$center->id}/steps/6", stepBody(6, [], [$s['b']->id]))->assertStatus(422)
        ->assertJsonValidationErrors('pharmacy_ids.0');
});

it('solo existen los pasos 1 a 7 y editar exige centers.update', function () {
    $s = centersScenario();
    $center = makeCenter($s['tenant'], [$s['a']]);
    $technician = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN);
    $technician->pharmacies()->attach($s['a']->id);
    $center->technicians()->attach($technician->id);

    Sanctum::actingAs($s['owner']);
    $this->putJson("/api/centers/{$center->id}/steps/8", stepBody(1))->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    $this->putJson("/api/centers/{$center->id}/steps/0", stepBody(1))->assertNotFound();

    Sanctum::actingAs($technician);
    $this->getJson("/api/centers/{$center->id}")->assertOk();
    $this->putJson("/api/centers/{$center->id}/steps/1", stepBody(1))->assertForbidden();
});

it('la sesión trae el uso del plan: los centros activos de todo el cliente, aunque quien pide no los vea', function () {
    $s = centersScenario();
    makeCenter($s['tenant'], [$s['a']]);
    makeCenter($s['tenant'], [$s['b']]);
    makeCenter($s['tenant'], [$s['a']], ['status' => 'pending']);
    Sanctum::actingAs($s['pharmacist']);

    $this->getJson('/api/auth/me')->assertOk()
        ->assertJsonPath('data.billing.limits.centers', $s['tenant']->limits()->centers)
        ->assertJsonPath('data.billing.usage', ['pharmacies' => 2, 'centers' => 2, 'users' => 2]);
});

it('aísla la ficha, la edición y el enlace de farmacias entre clientes', function () {
    $victim = centersScenario();
    $center = makeCenter($victim['tenant'], [$victim['a']]);
    $intruder = centersScenario();

    assertTenantIsolation($this, $intruder['owner'], $center->id, [
        'show' => '/api/centers/{id}',
        'update' => ['/api/centers/{id}/steps/2', ['tipologia' => ['otros'], 'tipologia_especificar' => 'X']],
    ]);
    $this->postJson('/api/centers', centerPayload([$victim['a']->id]))->assertStatus(422)->assertJsonValidationErrors('pharmacy_ids.0');
});
