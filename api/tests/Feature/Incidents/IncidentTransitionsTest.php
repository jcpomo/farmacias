<?php

declare(strict_types=1);

use App\Models\Incident;
use App\Services\Incidents\IncidentWorkflow;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => $this->travelTo(Carbon::parse('2026-10-12 10:00:00', 'UTC')));

it('en curso, resolver y reabrir dejan su entrada en la línea de tiempo y conservan las notas anteriores', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/incidents/{$incident->id}/start")->assertOk()
        ->assertJsonPath('data.status', 'in_progress')
        ->assertJsonPath('data.abilities.start', false);

    $this->travel(1)->hours();
    $resolved = $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution_notes' => '<p>Cambiado el <em>termostato</em>.<script>x</script></p>'])
        ->assertOk()->json('data');

    expect($resolved['status'])->toBe('resolved')
        ->and($resolved['resolution_notes'])->toBe('<p>Cambiado el <em>termostato</em>.</p>')
        ->and($resolved['resolved_at'])->toBe('2026-10-12T11:00:00+00:00')
        ->and($resolved['resolved_by'])->toBe(['id' => $s['pharmacist']->id, 'name' => 'Luis Gil'])
        ->and($resolved['abilities'])->toBe(['update' => false, 'start' => false, 'resolve' => false, 'reopen' => true, 'comment' => false, 'delete' => false]);

    $reopened = $this->postJson("/api/incidents/{$incident->id}/reopen")->assertOk()->json('data');
    expect($reopened['status'])->toBe('open')
        ->and($reopened['resolution_notes'])->toBeNull()
        ->and($reopened['resolved_at'])->toBeNull()
        ->and($reopened['resolved_by'])->toBeNull();

    $final = $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution_notes' => '<p>Segunda vez</p>'])->assertOk()->json('data');

    $entries = collect($final['timeline'])->map(fn (array $e): array => [$e['type'], $e['status_from'], $e['status_to'], $e['body'], $e['author']['name']])->all();
    expect($entries)->toBe([
        ['status_changed', 'open', 'in_progress', null, 'Luis Gil'],
        ['resolved', 'in_progress', 'resolved', '<p>Cambiado el <em>termostato</em>.</p>', 'Luis Gil'],
        ['reopened', 'resolved', 'open', null, 'Luis Gil'],
        ['resolved', 'open', 'resolved', '<p>Segunda vez</p>', 'Luis Gil'],
    ])
        ->and($final['resolution_notes'])->toBe('<p>Segunda vez</p>')
        ->and(collect($final['timeline'])->pluck('attachments')->flatten()->all())->toBe([])
        ->and(collect($final['timeline'])->pluck('can_edit')->unique()->all())->toBe([false])
        ->and((int) DB::table('incidents')->where('id', $incident->id)->value('updated_by'))->toBe($s['pharmacist']->id);
});

it('una transición no válida responde 422 INVALID_TRANSITION y no deja entrada', function (string $status, string $action, string $message) {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician'], ['status' => $status]);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/incidents/{$incident->id}/{$action}", ['resolution_notes' => '<p>Notas</p>'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'INVALID_TRANSITION')
        ->assertJsonPath('message', $message);

    expect(DB::table('incident_comments')->count())->toBe(0)
        ->and(DB::table('incidents')->where('id', $incident->id)->value('status'))->toBe($status);
})->with([
    'en curso → en curso' => ['in_progress', 'start', 'No se puede pasar a «En curso» una incidencia en estado «En curso».'],
    'resuelta → en curso' => ['resolved', 'start', 'No se puede pasar a «En curso» una incidencia en estado «Resuelta».'],
    'resolver una resuelta' => ['resolved', 'resolve', 'No se puede resolver una incidencia en estado «Resuelta».'],
    'reabrir una abierta' => ['open', 'reopen', 'No se puede reabrir una incidencia en estado «Abierta».'],
]);

it('resolver exige notas que no queden vacías tras sanear', function (?string $notes) {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution_notes' => $notes])
        ->assertStatus(422)
        ->assertJsonPath('errors.resolution_notes.0', 'Escribe las notas de resolución.');
})->with([null, '', '<p>&nbsp;</p>', '<script>alert(1)</script>']);

it('las notas no admiten menciones: la marca queda como texto y no se guarda ninguna mención', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    Sanctum::actingAs($s['pharmacist']);
    $mark = "<span data-type=\"mention\" data-id=\"{$s['owner']->id}\" data-label=\"Olga Pérez\">@Olga Pérez</span>";

    $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution_notes' => "<p>Avisada {$mark}</p>"])
        ->assertOk()
        ->assertJsonPath('data.resolution_notes', '<p>Avisada &#64;Olga Pérez</p>');

    expect(DB::table('incident_mentions')->count())->toBe(0);
});

it('IncidentWorkflow::resolve no acepta notas en blanco aunque se salte la validación', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);

    expect(fn () => inTenant($s['tenant'], fn () => app(IncidentWorkflow::class)->resolve($incident, $s['pharmacist'], '<p> </p>')))
        ->toThrow(LogicException::class);
    expect(DB::table('incidents')->where('id', $incident->id)->value('status'))->toBe(Incident::STATUS_OPEN);
});

it('quien la creó puede pasarla a en curso y resolverla, pero no reabrirla; otra técnica, nada', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $marta = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN);
    $marta->pharmacies()->attach($s['pharmacy']->id);
    $marta->centers()->attach($s['center']->id);

    Sanctum::actingAs($marta);
    $this->postJson("/api/incidents/{$incident->id}/start")->assertForbidden();
    $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution_notes' => '<p>x</p>'])->assertForbidden();

    Sanctum::actingAs($s['technician']);
    $this->postJson("/api/incidents/{$incident->id}/start")->assertOk();
    $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution_notes' => '<p>Arreglado</p>'])->assertOk();
    $this->postJson("/api/incidents/{$incident->id}/reopen")->assertForbidden();

    Sanctum::actingAs($s['outsider']);
    $this->postJson("/api/incidents/{$incident->id}/reopen")->assertNotFound();
});

it('aísla las transiciones entre clientes', function () {
    $victim = incidentScenario();
    $incident = makeIncident($victim['tenant'], $victim['center'], $victim['technician']);

    assertTenantIsolation($this, incidentScenario()['owner'], $incident->id, [
        'post' => ['/api/incidents/{id}/start', '/api/incidents/{id}/resolve', '/api/incidents/{id}/reopen'],
    ]);

    expect(DB::table('incidents')->where('id', $incident->id)->value('status'))->toBe(Incident::STATUS_OPEN);
});

it('las notas de resolución superan el límite antes de sanear: 422 y la incidencia no cambia', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution_notes' => '<p>'.str_repeat('a', 20000).'</p>'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('resolution_notes');

    expect(DB::table('incidents')->where('id', $incident->id)->value('status'))->toBe(Incident::STATUS_OPEN);
});
