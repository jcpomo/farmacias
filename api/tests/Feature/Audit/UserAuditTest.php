<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Users\UserService;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * Farmacia Norte (A) y Farmacia Sur (B); «Residencia Los Olivos» la atiende B. Olga Pérez es Titular.
 *
 * @return array{tenant: Tenant, owner: User, a: Pharmacy, b: Pharmacy, center: Center}
 */
function auditUserScenario(): array
{
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Pérez']);
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Sur']));
    $center = makeCenter($tenant, [$b], ['nombre_centro' => 'Residencia Los Olivos']);

    return compact('tenant', 'owner', 'a', 'b', 'center');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function auditUserBody(int $pharmacyId, array $overrides = []): array
{
    return array_replace([
        'name' => 'Ana',
        'last_name' => 'Ruiz',
        'email' => 'ana@norte.es',
        'phone' => '600000001',
        'role' => BaseRole::TECHNICIAN,
        'pharmacy_ids' => [$pharmacyId],
    ], $overrides);
}

/**
 * @param  list<AuditLog>  $logs
 * @return list<string>
 */
function auditUserEvents(array $logs): array
{
    return array_map(fn (AuditLog $log): string => $log->event, $logs);
}

it('registra el alta de un usuario sin cambios y con su nombre como ficha', function () {
    $s = auditUserScenario();
    Sanctum::actingAs($s['owner']);

    $id = $this->postJson('/api/users', auditUserBody($s['a']->id))->assertCreated()->json('data.id');

    $logs = auditEntries($s['tenant']);

    expect(auditUserEvents($logs))->toBe(['user.created'])
        ->and([$logs[0]->actor_id, $logs[0]->subject_id, $logs[0]->subject_label, $logs[0]->changes])
        ->toBe([$s['owner']->id, $id, 'Ana Ruiz', null]);
});

it('una edición registra por separado el perfil, el rol, las farmacias y los centros, sin el teléfono', function () {
    $s = auditUserScenario();
    Sanctum::actingAs($s['owner']);
    $id = $this->postJson('/api/users', auditUserBody($s['a']->id))->assertCreated()->json('data.id');

    $this->putJson("/api/users/{$id}", auditUserBody($s['b']->id, [
        'name' => 'Ana María',
        'phone' => '699999999',
        'role' => BaseRole::PHARMACIST,
        'center_ids' => [$s['center']->id],
    ]))->assertOk();

    $logs = auditEntries($s['tenant']);

    expect(auditUserEvents($logs))->toBe(['user.created', 'user.updated', 'user.role_changed', 'user.pharmacies_changed', 'user.centers_changed'])
        ->and($logs[1]->changes)->toBe(['name' => ['old' => 'Ana', 'new' => 'Ana María'], 'phone' => ['redacted' => true]])
        ->and($logs[2]->changes)->toBe(['role' => ['old' => 'Técnico', 'new' => 'Farmacéutico']])
        ->and($logs[3]->changes)->toBe(['pharmacies' => ['added' => ['Farmacia Sur'], 'removed' => ['Farmacia Norte']]])
        ->and($logs[4]->changes)->toBe(['centers' => ['added' => ['Residencia Los Olivos'], 'removed' => []]])
        ->and((string) json_encode($logs[1]->changes))->not->toContain('699999999')->not->toContain('600000001');
});

it('guardar un usuario sin cambios no registra nada y sin center_ids no mira los centros', function () {
    $s = auditUserScenario();
    Sanctum::actingAs($s['owner']);
    $id = $this->postJson('/api/users', auditUserBody($s['a']->id))->assertCreated()->json('data.id');

    $this->putJson("/api/users/{$id}", auditUserBody($s['a']->id))->assertOk();

    expect(auditUserEvents(auditEntries($s['tenant'])))->toBe(['user.created']);
});

it('registra desactivar, activar, reenviar la invitación y borrar, solo cuando cambia algo', function () {
    $s = auditUserScenario();
    $ana = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $invited = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['name' => 'Eva', 'last_name' => 'Sanz', 'password_set_at' => null]);
    Sanctum::actingAs($s['owner']);

    $this->postJson("/api/users/{$ana->id}/activate")->assertOk();
    $this->postJson("/api/users/{$ana->id}/deactivate")->assertOk();
    $this->postJson("/api/users/{$ana->id}/deactivate")->assertOk();
    $this->postJson("/api/users/{$ana->id}/activate")->assertOk();
    $this->postJson("/api/users/{$invited->id}/resend-invite")->assertOk();
    $this->deleteJson("/api/users/{$ana->id}")->assertNoContent();

    $logs = auditEntries($s['tenant']);

    expect(auditUserEvents($logs))->toBe(['user.deactivated', 'user.activated', 'user.invitation_resent', 'user.deleted'])
        ->and(array_map(fn (AuditLog $log): ?int => $log->actor_id, $logs))->toBe(array_fill(0, 4, $s['owner']->id))
        ->and($logs[2]->subject_label)->toBe('Eva Sanz')
        ->and($logs[3]->subject_label)->toBe('Ana Ruiz');
});

it('editar el propio perfil registra user.updated con uno mismo como autor', function () {
    $s = auditUserScenario();
    Sanctum::actingAs($s['owner']);

    $this->putJson('/api/me', ['name' => 'Olga María', 'last_name' => 'Pérez', 'dni' => '12345678Z'])->assertOk();

    $log = auditEntries($s['tenant'], 'user.updated')[0];

    expect([$log->actor_id, $log->subject_id])->toBe([$s['owner']->id, $s['owner']->id])
        ->and($log->changes)->toBe(['name' => ['old' => 'Olga', 'new' => 'Olga María'], 'dni' => ['redacted' => true]]);
});

it('las listas de campos de usuarios cubren el perfil y tienen etiqueta', function () {
    $columns = [...UserService::AUDITED_FIELDS, ...UserService::REDACTED_FIELDS];
    $fillable = (new User)->getFillable();
    sort($columns);
    sort($fillable);

    expect($columns)->toBe($fillable);

    foreach ([...$columns, 'role', 'pharmacies', 'centers'] as $field) {
        expect(config('gesfar.audit.fields.user.'.$field))->toBeString("Falta la etiqueta de {$field}");
    }
});

it('una edición rechazada no deja registro', function () {
    $s = auditUserScenario();
    $ana = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    Sanctum::actingAs($s['owner']);

    $this->putJson("/api/users/{$ana->id}", auditUserBody($s['b']->id, ['email' => $s['owner']->email, 'name' => 'Otra']))
        ->assertUnprocessable();

    expect(auditEntries($s['tenant']))->toBe([]);
});
