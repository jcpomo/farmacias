<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\CenterInvitation;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Centers\CenterService;
use App\Support\Centers\CenterFields;
use App\Support\Permissions\BaseRole;
use Database\Factories\CenterFactory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * Farmacia A y Farmacia B; Olga Pérez es Titular y Ana Ruiz, técnica de la farmacia A.
 *
 * @return array{tenant: Tenant, owner: User, technician: User, a: Pharmacy, b: Pharmacy}
 */
function auditCenterScenario(): array
{
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Pérez']);
    $technician = makeTenantUser($tenant, role: BaseRole::TECHNICIAN, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $technician->pharmacies()->attach($a->id);

    return compact('tenant', 'owner', 'technician', 'a', 'b');
}

/**
 * Cuerpo de PUT /centers/{id}/steps/{step} con los datos de ejemplo (y pharmacy_ids en el paso 6).
 *
 * @param  array<string, mixed>  $overrides
 * @param  list<int>  $pharmacyIds
 * @return array<string, mixed>
 */
function auditCenterStep(int $step, array $overrides = [], array $pharmacyIds = []): array
{
    $fields = [...CenterFields::STEPS[$step], ...($step === 6 ? ['pharmacy_ids'] : [])];

    return Arr::only(centerPayload($pharmacyIds, $overrides), $fields);
}

/**
 * @param  list<AuditLog>  $logs
 * @return list<string>
 */
function auditCenterEvents(array $logs): array
{
    return array_map(fn (AuditLog $log): string => $log->event, $logs);
}

it('registra el ciclo de vida de un centro con sus pasos, estado, técnicos y farmacias', function () {
    $s = auditCenterScenario();
    Sanctum::actingAs($s['owner']);

    $id = $this->postJson('/api/centers', centerPayload([$s['a']->id], ['nombre_centro' => 'Residencia Los Olivos']))
        ->assertCreated()->json('data.id');
    $this->putJson("/api/centers/{$id}/technicians", ['user_ids' => [$s['technician']->id]])->assertOk();
    $this->putJson("/api/centers/{$id}/steps/1", auditCenterStep(1, ['nombre_centro' => 'Residencia Olivos', 'status' => 'inactive']))->assertOk();
    $this->putJson("/api/centers/{$id}/steps/6", auditCenterStep(6, [], [$s['b']->id, $s['a']->id]))->assertOk();
    $this->deleteJson("/api/centers/{$id}")->assertNoContent();
    $this->postJson("/api/centers/{$id}/restore")->assertOk();

    $logs = auditEntries($s['tenant']);

    expect(auditCenterEvents($logs))->toBe([
        'center.created', 'center.technicians_changed', 'center.status_changed', 'center.updated', 'center.updated',
        'center.trashed', 'center.restored',
    ])
        ->and([$logs[0]->actor_id, $logs[0]->subject_id, $logs[0]->subject_label, $logs[0]->changes])
        ->toBe([$s['owner']->id, $id, 'Residencia Los Olivos', null])
        ->and($logs[1]->changes)->toBe(['technicians' => ['added' => ['Ana Ruiz'], 'removed' => []]])
        ->and($logs[2]->changes)->toBe(['status' => ['old' => 'Activo', 'new' => 'Inactivo']])
        ->and($logs[3]->changes)->toBe([
            'step' => ['old' => null, 'new' => '1. Datos del Centro'],
            'nombre_centro' => ['old' => 'Residencia Los Olivos', 'new' => 'Residencia Olivos'],
        ])
        ->and($logs[3]->subject_label)->toBe('Residencia Olivos')
        ->and($logs[4]->changes)->toBe([
            'step' => ['old' => null, 'new' => '6. Recursos disponibles para el servicio de atención farmacéutica'],
            'pharmacies' => ['added' => ['Farmacia B'], 'removed' => []],
        ])
        ->and($logs[5]->changes)->toBeNull()
        ->and($logs[6]->changes)->toBeNull();
});

it('los datos de contacto y las notas de un centro se marcan cambiados sin valor', function () {
    $s = auditCenterScenario();
    Sanctum::actingAs($s['owner']);
    $id = $this->postJson('/api/centers', centerPayload([$s['a']->id]))->assertCreated()->json('data.id');

    $this->putJson("/api/centers/{$id}/steps/4", auditCenterStep(4, [
        'director' => ['nombre' => 'Marta Gil', 'telefono' => '699111222', 'email' => 'marta@olivos.es'],
    ]))->assertOk();
    $this->putJson("/api/centers/{$id}/steps/7", auditCenterStep(7, [
        'distribucion_descripcion' => 'Carros por planta, revisión semanal',
        'nombre_responsable_pedidos' => 'Pedro Sanz',
    ]))->assertOk();

    $logs = auditEntries($s['tenant'], 'center.updated');
    $stored = (string) json_encode([$logs[0]->changes, $logs[1]->changes]);

    expect($logs[0]->changes)->toBe([
        'step' => ['old' => null, 'new' => '4. Recursos Humanos y Equipo Interdisciplinar'],
        'director' => ['redacted' => true],
    ])
        ->and($logs[1]->changes)->toMatchArray([
            'nombre_responsable_pedidos' => ['redacted' => true],
            'distribucion_descripcion' => ['redacted' => true],
        ])
        ->and($stored)->not->toContain('Marta')->not->toContain('699111222')->not->toContain('Pedro')->not->toContain('Carros');
});

it('guardar un paso sin cambios no registra nada', function () {
    $s = auditCenterScenario();
    Sanctum::actingAs($s['owner']);
    $id = $this->postJson('/api/centers', centerPayload([$s['a']->id]))->assertCreated()->json('data.id');
    $body = auditCenterStep(3, ['numero_comedores' => 3]);

    $this->putJson("/api/centers/{$id}/steps/3", $body)->assertOk();
    $this->putJson("/api/centers/{$id}/steps/3", $body)->assertOk();
    $this->putJson("/api/centers/{$id}/technicians", ['user_ids' => []])->assertOk();

    expect(auditCenterEvents(auditEntries($s['tenant'])))->toBe(['center.created', 'center.updated']);
});

it('el centro creado por invitación pública queda sin autor', function () {
    $s = auditCenterScenario();
    $token = Str::random(64);
    inTenant($s['tenant'], fn () => CenterInvitation::factory()->withToken($token)->create([
        'pharmacy_ids' => [$s['a']->id], 'created_by' => $s['owner']->id,
    ]));
    $body = array_replace(Arr::except(CenterFactory::payload(), ['status']), ['nombre_centro' => 'Residencia Invitada', 'consentimiento' => true, 'captcha_token' => 'captcha-ok']);

    $this->postJson("/api/public/center-invitations/{$token}", $body)->assertCreated();

    $logs = auditEntries($s['tenant']);

    expect(auditCenterEvents($logs))->toBe(['center.created'])
        ->and([$logs[0]->actor_id, $logs[0]->actor_name, $logs[0]->subject_label])->toBe([null, 'Invitación pública', 'Residencia Invitada']);
});

it('los campos sensibles de centros son columnas de la ficha y todas las columnas tienen etiqueta', function () {
    expect(array_diff(CenterService::REDACTED_FIELDS, CenterFields::COLUMNS))->toBe([]);

    foreach ([...CenterFields::COLUMNS, 'step', 'pharmacies', 'technicians'] as $field) {
        expect(config('gesfar.audit.fields.center.'.$field))->toBeString("Falta la etiqueta de {$field}");
    }
});
