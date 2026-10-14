<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Services\Incidents\IncidentService;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

it('registra el ciclo de vida de una incidencia sin la descripción ni las notas, y no los comentarios', function () {
    $s = incidentScenario();
    Sanctum::actingAs($s['owner']);
    $today = now('Europe/Madrid')->toDateString();

    $created = $this->postJson('/api/incidents', [
        'center_id' => $s['center']->id,
        'incident_date' => $today,
        'title' => 'Nevera sin frío',
        'description' => '<p>La nevera no enfría.</p>',
    ])->assertCreated();
    $id = $created->json('data.id');
    $edit = ['incident_date' => $today, 'title' => 'Nevera de la planta 2 sin frío', 'description' => '<p>Sigue sin enfriar desde ayer.</p>'];

    $this->putJson("/api/incidents/{$id}", $edit)->assertOk();
    $this->putJson("/api/incidents/{$id}", $edit)->assertOk();
    $this->postJson("/api/incidents/{$id}/comments", ['body' => '<p>Avisado el técnico</p>'])->assertSuccessful();
    $this->postJson("/api/incidents/{$id}/start")->assertOk();
    $this->postJson("/api/incidents/{$id}/resolve", ['resolution_notes' => '<p>Cambiado el termostato</p>'])->assertOk();
    $this->postJson("/api/incidents/{$id}/reopen")->assertOk();
    $this->deleteJson("/api/incidents/{$id}")->assertNoContent();

    $logs = auditEntries($s['tenant']);
    $rows = array_map(fn (AuditLog $log): array => [$log->event, $log->changes], $logs);

    expect($rows)->toBe([
        ['incident.created', null],
        ['incident.updated', [
            'title' => ['old' => 'Nevera sin frío', 'new' => 'Nevera de la planta 2 sin frío'],
            'description' => ['redacted' => true],
        ]],
        ['incident.started', ['status' => ['old' => 'Abierta', 'new' => 'En curso']]],
        ['incident.resolved', ['status' => ['old' => 'En curso', 'new' => 'Resuelta'], 'resolution_notes' => ['redacted' => true]]],
        ['incident.reopened', ['status' => ['old' => 'Resuelta', 'new' => 'Abierta']]],
        ['incident.deleted', null],
    ]);

    foreach ($logs as $log) {
        expect([$log->actor_id, $log->subject_id, $log->subject_label])->toBe([$s['owner']->id, $id, $created->json('data.code')]);
    }

    expect((string) json_encode(array_map(fn (AuditLog $log): mixed => $log->changes, $logs)))
        ->not->toContain('enfría')->not->toContain('enfriar')->not->toContain('termostato')->not->toContain('técnico');
});

it('los campos auditados de incidencias tienen etiqueta', function () {
    foreach ([...IncidentService::AUDITED_FIELDS, ...IncidentService::REDACTED_FIELDS, 'status', 'resolution_notes'] as $field) {
        expect(config('gesfar.audit.fields.incident.'.$field))->toBeString("Falta la etiqueta de {$field}");
    }
});
