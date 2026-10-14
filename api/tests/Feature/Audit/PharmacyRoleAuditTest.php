<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\Pharmacy;
use App\Services\Pharmacies\PharmacyService;
use App\Support\Permissions\BaseRole;
use Laravel\Sanctum\Sanctum;

/**
 * @param  list<AuditLog>  $logs
 * @return list<string>
 */
function auditEvents(array $logs): array
{
    return array_map(fn (AuditLog $log): string => $log->event, $logs);
}

it('registra el alta, la edición y el borrado de una farmacia con su autor', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Pérez']);
    // Una segunda farmacia: la única de la cuenta no se puede borrar.
    inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Sur']));
    Sanctum::actingAs($owner);

    $id = $this->postJson('/api/pharmacies', ['name' => 'Farmacia Norte', 'city' => 'Valencia'])->assertCreated()->json('data.id');
    $this->putJson("/api/pharmacies/{$id}", ['name' => 'Farmacia Norte', 'city' => 'Alicante'])->assertOk();
    $this->deleteJson("/api/pharmacies/{$id}")->assertNoContent();

    $logs = auditEntries($tenant);

    expect(auditEvents($logs))->toBe(['pharmacy.created', 'pharmacy.updated', 'pharmacy.deleted']);

    foreach ($logs as $log) {
        expect([$log->actor_id, $log->actor_name, $log->subject_type, $log->subject_id, $log->subject_label])
            ->toBe([$owner->id, 'Olga Pérez', 'pharmacy', $id, 'Farmacia Norte']);
    }

    expect($logs[0]->changes)->toBeNull()
        ->and($logs[1]->changes)->toBe(['city' => ['old' => 'Valencia', 'new' => 'Alicante']])
        ->and($logs[2]->changes)->toBeNull();
});

it('el IBAN, los teléfonos y los emails de una farmacia se marcan cambiados sin valor', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte', 'iban' => 'ES7620770024003102575766', 'owner_email' => 'viejo@norte.es']));
    Sanctum::actingAs($owner);

    $this->putJson("/api/pharmacies/{$pharmacy->id}", [
        'name' => 'Farmacia Norte',
        'iban' => 'ES9121000418450200051332',
        'owner_email' => 'olga@norte.es',
        'order_manager_phone' => '611222333',
    ])->assertOk();

    $log = auditEntries($tenant, 'pharmacy.updated')[0];
    $stored = (string) json_encode($log->changes);

    expect($log->changes)->toBe([
        'iban' => ['redacted' => true],
        'owner_email' => ['redacted' => true],
        'order_manager_phone' => ['redacted' => true],
    ])
        ->and($stored)->not->toContain('ES91')->not->toContain('ES76')->not->toContain('olga@')->not->toContain('viejo@')->not->toContain('611222333');
});

it('guardar una farmacia sin cambios no registra nada', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    Sanctum::actingAs($owner);
    $body = ['name' => 'Farmacia Norte', 'city' => 'Xàtiva', 'robot_space_area' => 12.5, 'pharmacy_systems' => ['Nixfarma']];

    $this->putJson("/api/pharmacies/{$pharmacy->id}", $body)->assertOk();
    $this->putJson("/api/pharmacies/{$pharmacy->id}", $body)->assertOk();

    expect(auditEntries($tenant, 'pharmacy.updated'))->toHaveCount(1);
});

it('las listas de campos de farmacias cubren todas las columnas editables y tienen etiqueta', function () {
    $columns = [...PharmacyService::AUDITED_FIELDS, ...PharmacyService::REDACTED_FIELDS];
    $fillable = (new Pharmacy)->getFillable();
    sort($columns);
    sort($fillable);

    expect($columns)->toBe($fillable)
        ->and(array_intersect(PharmacyService::AUDITED_FIELDS, PharmacyService::REDACTED_FIELDS))->toBe([]);

    foreach ($columns as $column) {
        expect(config('gesfar.audit.fields.pharmacy.'.$column))->toBeString("Falta la etiqueta de {$column}");
    }
});

it('registra el alta de un rol, su nombre, sus permisos con etiqueta y su borrado', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    Sanctum::actingAs($owner);

    $id = $this->postJson('/api/roles', ['name' => 'Mozo', 'permissions' => ['pharmacies.view']])->assertCreated()->json('data.id');
    $this->putJson("/api/roles/{$id}", ['name' => 'Mozo de almacén', 'permissions' => ['pharmacies.view', 'users.view']])->assertOk();
    $this->putJson("/api/roles/{$id}", ['name' => 'Mozo de almacén', 'permissions' => ['users.view']])->assertOk();
    $this->putJson("/api/roles/{$id}", ['name' => 'Mozo de almacén', 'permissions' => ['users.view']])->assertOk();
    $this->deleteJson("/api/roles/{$id}")->assertNoContent();

    $logs = auditEntries($tenant);

    expect(auditEvents($logs))->toBe(['role.created', 'role.updated', 'role.permissions_changed', 'role.permissions_changed', 'role.deleted'])
        ->and($logs[0]->subject_label)->toBe('Mozo')
        ->and($logs[1]->changes)->toBe(['name' => ['old' => 'Mozo', 'new' => 'Mozo de almacén']])
        ->and($logs[2]->changes)->toBe(['permissions' => ['added' => ['Ver usuarios'], 'removed' => []]])
        ->and($logs[3]->changes)->toBe(['permissions' => ['added' => [], 'removed' => ['Ver farmacias']]])
        ->and($logs[4]->subject_label)->toBe('Mozo de almacén')
        ->and($logs[4]->subject_id)->toBe($id);
});
