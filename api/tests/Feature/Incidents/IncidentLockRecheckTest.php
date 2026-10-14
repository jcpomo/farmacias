<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Models\Incident;
use App\Models\User;
use App\Services\Incidents\IncidentAttachments;
use App\Services\Incidents\IncidentComments;
use App\Services\Incidents\IncidentService;
use App\Services\Incidents\IncidentWorkflow;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(fn () => $this->travelTo(Carbon::parse('2026-10-12 10:00:00', 'UTC')));

/**
 * Cada acción de un servicio, llamada como si la Policy ya hubiera autorizado (§3.5: con la fila bloqueada se revalidan
 * visibilidad, reglas y estado).
 *
 * @return array<string, Closure(Incident, User): mixed>
 */
function incidentLockedActions(): array
{
    return [
        'editar' => fn (Incident $i, $u) => app(IncidentService::class)->update($i, ['incident_date' => '2026-10-12', 'title' => 'Otro', 'description' => '<p>Otra</p>'], $u),
        'adjuntar' => fn (Incident $i, $u) => app(IncidentAttachments::class)->add($i, [pdfUpload()], $u),
        'en curso' => fn (Incident $i, $u) => app(IncidentWorkflow::class)->start($i, $u),
        'resolver' => fn (Incident $i, $u) => app(IncidentWorkflow::class)->resolve($i, $u, '<p>Hecho</p>'),
        'reabrir' => fn (Incident $i, $u) => app(IncidentWorkflow::class)->reopen($i, $u),
        'comentar' => fn (Incident $i, $u) => app(IncidentComments::class)->add($i, '<p>Hola</p>', [], $u),
    ];
}

it('con la fila bloqueada, 404 si la incidencia dejó de ser visible (centro borrado)', function (string $action) {
    $s = incidentScenario();
    $status = $action === 'reabrir' ? Incident::STATUS_RESOLVED : ($action === 'resolver' ? Incident::STATUS_IN_PROGRESS : Incident::STATUS_OPEN);
    $incident = makeIncident($s['tenant'], $s['center'], $s['owner'], ['status' => $status]);
    inTenant($s['tenant'], fn () => $s['center']->delete());

    expect(fn () => inTenant($s['tenant'], fn () => incidentLockedActions()[$action]($incident, $s['owner'])))
        ->toThrow(ModelNotFoundException::class);

    expect(DB::table('incident_comments')->count())->toBe(0)
        ->and(DB::table('files')->count())->toBe(0)
        ->and(DB::table('incidents')->where('id', $incident->id)->value('status'))->toBe($status);
})->with(['editar', 'adjuntar', 'en curso', 'resolver', 'reabrir', 'comentar']);

it('con la fila bloqueada, 403 si quien actúa ya no cumple la regla de la acción', function (string $action) {
    $s = incidentScenario();
    $status = $action === 'reabrir' ? Incident::STATUS_RESOLVED : ($action === 'resolver' ? Incident::STATUS_IN_PROGRESS : Incident::STATUS_OPEN);
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist'], ['status' => $status]);
    // Ve la incidencia, pero no la creó ni tiene incidents.update, incidents.resolve ni incidents.comment.
    $viewer = makeTenantUser($s['tenant'], ['incidents.view', 'pharmacies.access_all']);

    expect(fn () => inTenant($s['tenant'], fn () => incidentLockedActions()[$action]($incident, $viewer)))
        ->toThrow(ApiException::class);

    expect(DB::table('incident_comments')->count())->toBe(0)
        ->and(DB::table('files')->count())->toBe(0)
        ->and(DB::table('incidents')->where('id', $incident->id)->value('status'))->toBe($status);
})->with(['editar', 'adjuntar', 'en curso', 'resolver', 'reabrir', 'comentar']);

it('el alta bloquea antes el cliente y lee el centro sin bloqueo compartido', function () {
    $s = incidentScenario();
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = strtolower($query->sql);
    });

    inTenant($s['tenant'], fn () => app(IncidentService::class)->create([
        'center_id' => $s['center']->id,
        'incident_date' => '2026-10-12',
        'title' => 'Nevera',
        'description' => '<p>Sin frío</p>',
    ], [], $s['technician']));

    $tenantLock = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from `tenants`') && str_contains($sql, 'for update'));
    $centerRead = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from `centers`'));
    $sequence = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'tenant_sequences'));

    expect($tenantLock)->not->toBeFalse()
        ->and($centerRead)->not->toBeFalse()
        ->and($sequence)->not->toBeFalse()
        ->and($tenantLock)->toBeLessThan($centerRead)
        ->and($tenantLock)->toBeLessThan($sequence)
        ->and(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'lock in share mode') || str_contains($sql, 'for share')))->toBeFalse();
});

it('el alta responde 422 en center_id si el centro desaparece entre la validación y la transacción', function () {
    $s = incidentScenario();
    inTenant($s['tenant'], fn () => $s['center']->delete());

    try {
        inTenant($s['tenant'], fn () => app(IncidentService::class)->create([
            'center_id' => $s['center']->id,
            'incident_date' => '2026-10-12',
            'title' => 'Nevera',
            'description' => '<p>Sin frío</p>',
        ], [pdfUpload()], $s['technician']));
        $this->fail('Se esperaba un 422.');
    } catch (ValidationException $e) {
        expect($e->errors())->toBe(['center_id' => [IncidentService::CENTER_GONE]]);
    }

    expect(DB::table('incidents')->count())->toBe(0)
        ->and(DB::table('files')->count())->toBe(0)
        ->and(Storage::disk('files')->allFiles())->toBe([]);
});

it('el borrado bloquea antes el cliente que la incidencia', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = strtolower($query->sql);
    });

    inTenant($s['tenant'], fn () => app(IncidentService::class)->delete($incident));

    $tenantLock = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from `tenants`') && str_contains($sql, 'for update'));
    $rowLock = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from `incidents`') && str_contains($sql, 'for update'));

    expect($tenantLock)->not->toBeFalse()
        ->and($rowLock)->not->toBeFalse()
        ->and($tenantLock)->toBeLessThan($rowLock);
});
