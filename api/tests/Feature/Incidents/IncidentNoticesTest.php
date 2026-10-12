<?php

declare(strict_types=1);

use App\Jobs\Middleware\SetTenantContext;
use App\Models\Incident;
use App\Models\IncidentMention;
use App\Models\User;
use App\Notifications\Incidents\IncidentCommentedNotification;
use App\Notifications\Incidents\IncidentCreatedNotification;
use App\Notifications\Incidents\IncidentMentionedNotification;
use App\Notifications\Incidents\IncidentNotification;
use App\Notifications\Incidents\IncidentReopenedNotification;
use App\Notifications\Incidents\IncidentResolvedNotification;
use App\Notifications\Incidents\IncidentSnapshot;
use App\Notifications\Incidents\IncidentStartedNotification;
use App\Services\Incidents\IncidentNotifier;
use App\Services\Incidents\IncidentService;
use App\Services\Incidents\IncidentWorkflow;
use App\Support\Permissions\BaseRole;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => $this->travelTo(Carbon::parse('2026-10-12 10:00:00', 'UTC')));

function incidentNoticeMark(User $user): string
{
    $name = trim($user->name.' '.$user->last_name);

    return "<span data-type=\"mention\" data-id=\"{$user->id}\" data-label=\"{$name}\">@{$name}</span>";
}

/**
 * Marta Vidal: técnica asignada a Los Olivos (ve la incidencia, no la resuelve).
 *
 * @param  array<string, mixed>  $s
 */
function noticeColleague(array $s): User
{
    $marta = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['name' => 'Marta', 'last_name' => 'Vidal']);
    $marta->pharmacies()->attach($s['pharmacy']->id);
    $marta->centers()->attach($s['center']->id);

    return $marta;
}

/**
 * @param  array<string, mixed>  $s
 * @return array<string, mixed>
 */
function noticeIncidentBody(array $s, string $description = '<p>No enfría</p>'): array
{
    return ['center_id' => $s['center']->id, 'incident_date' => '2026-10-12', 'title' => 'Nevera', 'description' => $description];
}

it('el alta avisa a quienes ven el centro y pueden resolverla, con su texto y por campana y email', function () {
    Notification::fake();
    $s = incidentScenario();
    $marta = noticeColleague($s);
    Sanctum::actingAs($s['technician']);

    $id = $this->postJson('/api/incidents', noticeIncidentBody($s))->assertCreated()->json('data.id');

    foreach ([$s['pharmacist'], $s['owner']] as $resolver) {
        Notification::assertSentTo($resolver, IncidentCreatedNotification::class, fn (IncidentCreatedNotification $n, array $channels): bool => $channels === ['database', 'mail']
            && $n->toDatabase($resolver) === [
                'kind' => 'incident.created',
                'title' => 'Nueva incidencia',
                'body' => 'INC-2026-0001 · Residencia Los Olivos: abierta por Ana Ruiz',
                'url' => "/incidencias/{$id}",
                'actor' => ['id' => $s['technician']->id, 'name' => 'Ana Ruiz'],
                'subject' => ['type' => 'incident', 'id' => $id],
            ]);
    }
    Notification::assertNotSentTo([$s['technician'], $s['outsider'], $marta], IncidentCreatedNotification::class);
    Notification::assertCount(2);
});

it('una mención en el alta: el mencionado recibe solo incident.mentioned y nadie se avisa a sí mismo', function () {
    Notification::fake();
    $s = incidentScenario();
    $marta = noticeColleague($s);
    Sanctum::actingAs($s['technician']);
    $marks = incidentNoticeMark($s['pharmacist']).incidentNoticeMark($marta).incidentNoticeMark($s['technician']);

    $this->postJson('/api/incidents', noticeIncidentBody($s, "<p>{$marks}</p>"))->assertCreated();

    Notification::assertSentTo($s['pharmacist'], IncidentMentionedNotification::class, fn (IncidentMentionedNotification $n, array $channels): bool => $channels === ['database', 'mail']
        && $n->toDatabase($s['pharmacist'])['title'] === 'Te han mencionado en una incidencia'
        && $n->toDatabase($s['pharmacist'])['body'] === 'Ana Ruiz te ha mencionado en INC-2026-0001 · Residencia Los Olivos');
    Notification::assertSentTo($marta, IncidentMentionedNotification::class);
    Notification::assertNotSentTo($s['pharmacist'], IncidentCreatedNotification::class);
    Notification::assertSentTo($s['owner'], IncidentCreatedNotification::class);
    Notification::assertNothingSentTo($s['technician']);
    Notification::assertCount(3);
});

it('editar la descripción solo avisa a las menciones nuevas', function () {
    $s = incidentScenario();
    $marta = noticeColleague($s);
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician'], ['description' => '<p>'.incidentNoticeMark($s['pharmacist']).'</p>']);
    inTenant($s['tenant'], fn () => IncidentMention::query()->create(['incident_id' => $incident->id, 'incident_comment_id' => null, 'user_id' => $s['pharmacist']->id]));
    Notification::fake();
    Sanctum::actingAs($s['technician']);

    $this->putJson("/api/incidents/{$incident->id}", [
        'incident_date' => '2026-10-12',
        'title' => 'Nevera',
        'description' => '<p>'.incidentNoticeMark($s['pharmacist']).' '.incidentNoticeMark($marta).'</p>',
    ])->assertOk();

    Notification::assertSentTo($marta, IncidentMentionedNotification::class);
    Notification::assertCount(1);
});

it('un comentario avisa a los participantes solo por campana, y al mencionado solo con la mención', function () {
    $s = incidentScenario();
    $marta = noticeColleague($s);
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician'], ['code' => 'INC-2026-0003']);
    makeIncidentComment($incident, $marta);
    inTenant($s['tenant'], fn () => IncidentMention::query()->create(['incident_id' => $incident->id, 'incident_comment_id' => null, 'user_id' => $s['owner']->id]));
    Notification::fake();
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/incidents/{$incident->id}/comments", ['body' => '<p>Mira '.incidentNoticeMark($marta).'</p>'])->assertCreated();

    Notification::assertSentTo($marta, IncidentMentionedNotification::class);
    Notification::assertNotSentTo($marta, IncidentCommentedNotification::class);
    foreach ([$s['technician'], $s['owner']] as $participant) {
        Notification::assertSentTo($participant, IncidentCommentedNotification::class, fn (IncidentCommentedNotification $n, array $channels): bool => $channels === ['database']
            && $n->toDatabase($participant)['title'] === 'Nuevo comentario en una incidencia'
            && $n->toDatabase($participant)['body'] === 'INC-2026-0003 · Residencia Los Olivos: comentario de Luis Gil');
    }
    Notification::assertNothingSentTo($s['pharmacist']);
    Notification::assertCount(3);
});

it('editar un comentario con una mención nueva avisa al nuevo mencionado', function () {
    $s = incidentScenario();
    $marta = noticeColleague($s);
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $comment = makeIncidentComment($incident, $s['technician']);
    Notification::fake();
    Sanctum::actingAs($s['technician']);

    $this->putJson("/api/incidents/{$incident->id}/comments/{$comment->id}", ['body' => '<p>'.incidentNoticeMark($marta).'</p>'])->assertOk();

    Notification::assertSentTo($marta, IncidentMentionedNotification::class);
    Notification::assertCount(1);
});

it('pasar a en curso avisa solo a quien la creó, por campana', function () {
    $s = incidentScenario();
    $marta = noticeColleague($s);
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician'], ['code' => 'INC-2026-0003']);
    makeIncidentComment($incident, $marta);
    Notification::fake();
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/incidents/{$incident->id}/start")->assertOk();

    Notification::assertSentTo($s['technician'], IncidentStartedNotification::class, fn (IncidentStartedNotification $n, array $channels): bool => $channels === ['database']
        && $n->toDatabase($s['technician'])['title'] === 'Incidencia en curso'
        && $n->toDatabase($s['technician'])['body'] === 'INC-2026-0003 · Residencia Los Olivos: pasada a en curso por Luis Gil');
    Notification::assertCount(1);
});

it('resolver avisa a los participantes por campana y email', function () {
    $s = incidentScenario();
    $marta = noticeColleague($s);
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician'], ['code' => 'INC-2026-0003']);
    makeIncidentComment($incident, $marta);
    Notification::fake();
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution_notes' => '<p>Hecho</p>'])->assertOk();

    foreach ([$s['technician'], $marta] as $participant) {
        Notification::assertSentTo($participant, IncidentResolvedNotification::class, fn (IncidentResolvedNotification $n, array $channels): bool => $channels === ['database', 'mail']
            && $n->toDatabase($participant)['title'] === 'Incidencia resuelta'
            && $n->toDatabase($participant)['body'] === 'INC-2026-0003 · Residencia Los Olivos: resuelta por Luis Gil');
    }
    Notification::assertNothingSentTo($s['owner']);
    Notification::assertCount(2);
});

it('reabrir avisa a los participantes y a quienes pueden resolverla, sin repetir', function () {
    $s = incidentScenario();
    $marta = noticeColleague($s);
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician'], ['code' => 'INC-2026-0003', 'status' => Incident::STATUS_RESOLVED]);
    makeIncidentComment($incident, $marta);
    makeIncidentComment($incident, $s['pharmacist']);
    Notification::fake();
    Sanctum::actingAs($s['owner']);

    $this->postJson("/api/incidents/{$incident->id}/reopen")->assertOk();

    foreach ([$s['technician'], $marta, $s['pharmacist']] as $recipient) {
        Notification::assertSentTo($recipient, IncidentReopenedNotification::class, fn (IncidentReopenedNotification $n, array $channels): bool => $channels === ['database', 'mail']
            && $n->toDatabase($recipient)['body'] === 'INC-2026-0003 · Residencia Los Olivos: reabierta por Olga Pérez');
    }
    Notification::assertSentToTimes($s['pharmacist'], IncidentReopenedNotification::class, 1);
    Notification::assertNothingSentTo($s['owner']);
    Notification::assertCount(3);
});

// En el alta el destinatario es Luis (puede resolverla); en el resto, Ana (quien la creó y única participante).
it('no avisa a quien está inactivo, borrado, ya no ve la incidencia o perdió incidents.view', function (string $kind, string $case) {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $target = $kind === 'created' ? $s['pharmacist'] : $s['technician'];
    inTenant($s['tenant'], fn () => match ($case) {
        'inactiva' => $target->forceFill(['active' => false])->save(),
        'borrada' => $target->delete(),
        'sin el centro' => $kind === 'created' ? $target->pharmacies()->detach() : $target->centers()->detach(),
        'sin incidents.view' => $target->syncRoles([BaseRole::DRIVER]),
    });
    Notification::fake();

    if ($kind === 'created') {
        Sanctum::actingAs($s['technician']);
        $this->postJson('/api/incidents', noticeIncidentBody($s))->assertCreated();
    } else {
        Sanctum::actingAs($s['pharmacist']);
        match ($kind) {
            'commented' => $this->postJson("/api/incidents/{$incident->id}/comments", ['body' => '<p>Hola</p>'])->assertCreated(),
            'started' => $this->postJson("/api/incidents/{$incident->id}/start")->assertOk(),
            'resolved' => $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution_notes' => '<p>Hecho</p>'])->assertOk(),
        };
    }

    Notification::assertNothingSentTo($target);
})->with(['created', 'commented', 'started', 'resolved'])->with(['inactiva', 'borrada', 'sin el centro', 'sin incidents.view']);

it('con el centro borrado no sale ningún aviso de sus incidencias', function () {
    $s = incidentScenario();
    $marta = noticeColleague($s);
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    makeIncidentComment($incident, $marta);
    inTenant($s['tenant'], fn () => $s['center']->delete());
    Notification::fake();

    inTenant($s['tenant'], function () use ($incident, $s): void {
        foreach ([IncidentNotifier::RESOLVED, IncidentNotifier::REOPENED, IncidentNotifier::COMMENTED] as $kind) {
            app(IncidentNotifier::class)->notify($incident, $kind, $s['owner'], [$s['pharmacist']->id]);
        }
    });

    Notification::assertNothingSent();
});

it('con «Incidencias» desactivado los avisos con email solo van a la campana', function () {
    Notification::fake();
    $s = incidentScenario();
    $s['pharmacist']->forceFill(['notification_preferences' => ['shipments' => true, 'billing' => true, 'incidents' => false]])->save();
    Sanctum::actingAs($s['technician']);

    $this->postJson('/api/incidents', noticeIncidentBody($s))->assertCreated();

    Notification::assertSentTo($s['pharmacist'], IncidentCreatedNotification::class, fn ($n, array $channels): bool => $channels === ['database']);
    Notification::assertSentTo($s['owner'], IncidentCreatedNotification::class, fn ($n, array $channels): bool => $channels === ['database', 'mail']);
});

it('ni la campana ni el email llevan título, descripción, comentarios ni notas', function () {
    $s = incidentScenario();
    $marta = noticeColleague($s);
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician'], [
        'code' => 'INC-2026-0003',
        'title' => 'Caída de Juan Pérez',
        'description' => '<p>Juan Pérez con fiebre</p>',
    ]);
    makeIncidentComment($incident, $marta, '<p>Juan sigue con fiebre</p>');
    Notification::fake();
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution_notes' => '<p>Juan Pérez trasladado</p>'])->assertOk();

    Notification::assertSentTo($s['technician'], IncidentResolvedNotification::class, function (IncidentResolvedNotification $n) use ($s): bool {
        $bell = (string) json_encode($n->toDatabase($s['technician']), JSON_UNESCAPED_UNICODE);
        $mail = (string) $n->toMail($s['technician'])->render();

        return ! str_contains($bell, 'Juan') && ! str_contains($mail, 'Juan') && ! str_contains($mail, 'fiebre')
            && str_contains($mail, 'INC-2026-0003') && str_contains($mail, 'Ver incidencia')
            && $n->toMail($s['technician'])->subject === 'Incidencia resuelta: INC-2026-0003';
    });
});

it('el aviso guardado lleva el cliente y el data del contrato, y sale el email', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician'], ['code' => 'INC-2026-0003']);
    $sent = recordSentNotifications();
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution_notes' => '<p>Hecho</p>'])->assertOk();

    $row = DB::table('notifications')->sole();
    expect((int) $row->tenant_id)->toBe($s['tenant']->id)
        ->and((int) $row->notifiable_id)->toBe($s['technician']->id)
        ->and($row->type)->toBe(IncidentResolvedNotification::class)
        ->and(json_decode((string) $row->data, true))->toEqual([
            'kind' => 'incident.resolved',
            'title' => 'Incidencia resuelta',
            'body' => 'INC-2026-0003 · Residencia Los Olivos: resuelta por Luis Gil',
            'url' => "/incidencias/{$incident->id}",
            'actor' => ['id' => $s['pharmacist']->id, 'name' => 'Luis Gil'],
            'subject' => ['type' => 'incident', 'id' => $incident->id],
        ])
        ->and($sent->getArrayCopy())->toEqual([
            ['channel' => 'database', 'notification' => IncidentResolvedNotification::class, 'notifiable' => $s['technician']->id],
            ['channel' => 'mail', 'notification' => IncidentResolvedNotification::class, 'notifiable' => $s['technician']->id],
        ]);
});

it('si la transacción se deshace no se crea ningún aviso ni sale ningún email', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $sent = recordSentNotifications();
    $workflow = app(IncidentWorkflow::class);

    expect(fn () => inTenant($s['tenant'], fn () => DB::transaction(function () use ($workflow, $incident, $s): void {
        $workflow->resolve($incident, $s['pharmacist'], '<p>Hecho</p>');

        throw new RuntimeException('Fallo posterior a la acción');
    })))->toThrow(RuntimeException::class, 'Fallo posterior a la acción');

    expect(DB::table('notifications')->count())->toBe(0)
        ->and($sent)->toHaveCount(0)
        ->and(DB::table('incidents')->where('id', $incident->id)->value('status'))->toBe(Incident::STATUS_OPEN);

    // Control: la misma acción confirmada sí deja la campana.
    inTenant($s['tenant'], fn () => $workflow->resolve($incident, $s['pharmacist'], '<p>Hecho</p>'));

    expect(DB::table('notifications')->where('notifiable_id', $s['technician']->id)->count())->toBe(1);
});

it('los avisos van en cola, cifrados, después del commit y con su cliente', function () {
    Notification::fake();
    $s = incidentScenario();
    Sanctum::actingAs($s['technician']);

    $this->postJson('/api/incidents', noticeIncidentBody($s))->assertCreated();

    Notification::assertSentTo($s['pharmacist'], IncidentCreatedNotification::class, function (IncidentNotification $n) use ($s): bool {
        $middleware = $n->middleware($s['pharmacist'], 'database');

        return $n instanceof ShouldQueue
            && $n instanceof ShouldBeEncrypted
            && $n->afterCommit === true
            && $n->tenantId === $s['tenant']->id
            && $middleware[0] instanceof SetTenantContext
            && $middleware[0]->tenantId === $s['tenant']->id;
    });
});

it('un aviso en cola que llega con la incidencia ya borrada no deja ninguna campana ni email', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $snapshot = inTenant($s['tenant'], fn () => IncidentSnapshot::of($incident));
    $sent = recordSentNotifications();
    inTenant($s['tenant'], fn () => app(IncidentService::class)->delete($incident));

    $s['technician']->notify(new IncidentResolvedNotification($s['tenant']->id, $snapshot, ['id' => $s['pharmacist']->id, 'name' => 'Luis Gil']));

    expect(DB::table('notifications')->count())->toBe(0)
        ->and($sent)->toHaveCount(0);

    // Control: con la incidencia viva el mismo aviso sí se guarda.
    $live = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $liveSnapshot = inTenant($s['tenant'], fn () => IncidentSnapshot::of($live));
    $s['technician']->notify(new IncidentResolvedNotification($s['tenant']->id, $liveSnapshot, ['id' => $s['pharmacist']->id, 'name' => 'Luis Gil']));

    expect(DB::table('notifications')->count())->toBe(1);
});
