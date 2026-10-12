<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Models\File;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\IncidentMention;
use App\Services\Files\FileStorage;
use App\Services\Incidents\IncidentComments;
use App\Support\Permissions\BaseRole;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => $this->travelTo(Carbon::parse('2026-10-12 10:00:00', 'UTC')));

it('comenta con un adjunto y responde 201 con la ficha y la entrada del contrato', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    Sanctum::actingAs($s['pharmacist']);

    $response = $this->post("/api/incidents/{$incident->id}/comments", [
        'body' => '<p>Voy para allá<img src="x" onerror="alert(1)"></p>',
        'attachments' => [pdfUpload('presupuesto.pdf')],
    ], ['Accept' => 'application/json'])->assertCreated();

    $file = inTenant($s['tenant'], fn () => File::query()->sole());
    $entry = $response->json('data.timeline.0');

    expect($entry)->toBe([
        'id' => $entry['id'],
        'type' => 'comment',
        'author' => ['id' => $s['pharmacist']->id, 'name' => 'Luis Gil'],
        'body' => '<p>Voy para allá</p>',
        'status_from' => null,
        'status_to' => null,
        'edited_at' => null,
        'created_at' => '2026-10-12T10:00:00+00:00',
        'attachments' => [[
            'id' => $file->id,
            'category' => 'attachment',
            'original_name' => 'presupuesto.pdf',
            'mime' => 'application/pdf',
            'size' => $file->size,
            'uploaded_by' => ['id' => $s['pharmacist']->id, 'name' => 'Luis Gil'],
            'created_at' => '2026-10-12T10:00:00+00:00',
        ]],
        'can_edit' => true,
        'can_delete' => true,
    ])
        ->and($response->json('data.attachments'))->toBe([])
        ->and($file->fileable_type)->toBe(IncidentComment::class)
        ->and($file->fileable_id)->toBe($entry['id'])
        ->and($file->path)->toMatch('#^tenants/'.$s['tenant']->id.'/incidents/[0-9a-f-]{36}\.pdf$#')
        ->and(Storage::disk('files')->exists($file->path))->toBeTrue()
        ->and((string) DB::table('incident_comments')->value('body'))->not->toContain('Voy para allá');
});

it('valida el comentario: obligatorio, no vacío tras sanear y hasta 10 adjuntos por su contenido', function (array $body, string $field) {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    Sanctum::actingAs($s['technician']);

    $this->post("/api/incidents/{$incident->id}/comments", $body, ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors($field);

    expect(DB::table('incident_comments')->count())->toBe(0)
        ->and(Storage::disk('files')->allFiles())->toBe([]);
})->with([
    'sin texto' => [['body' => ''], 'body'],
    'vacío tras sanear' => [['body' => '<p><br></p><style>p{}</style>'], 'body'],
    'once adjuntos' => [fn (): array => ['body' => '<p>x</p>', 'attachments' => array_map(fn (int $n): UploadedFile => pdfUpload("a{$n}.pdf"), range(1, 11))], 'attachments'],
    'tipo por contenido' => [fn (): array => ['body' => '<p>x</p>', 'attachments' => [uploadWithContent('foto.png', 'no soy un png')]], 'attachments.0'],
]);

it('una mención no válida en el comentario deshace todo y borra el adjunto ya escrito', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    Sanctum::actingAs($s['technician']);

    $this->post("/api/incidents/{$incident->id}/comments", [
        'body' => "<p><span data-type=\"mention\" data-id=\"{$s['outsider']->id}\" data-label=\"Eva\">@Eva</span></p>",
        'attachments' => [pdfUpload()],
    ], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('errors.body.0', 'No puedes mencionar a este usuario');

    expect(DB::table('incident_comments')->count())->toBe(0)
        ->and(DB::table('files')->count())->toBe(0)
        ->and(Storage::disk('files')->allFiles())->toBe([]);
});

it('comentar exige incidents.comment y la incidencia sin resolver', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $reader = makeTenantUser($s['tenant'], ['incidents.view', 'pharmacies.access_all']);

    Sanctum::actingAs($reader);
    $this->postJson("/api/incidents/{$incident->id}/comments", ['body' => '<p>x</p>'])->assertForbidden();

    Sanctum::actingAs($s['outsider']);
    $this->postJson("/api/incidents/{$incident->id}/comments", ['body' => '<p>x</p>'])->assertNotFound();

    inTenant($s['tenant'], fn () => $incident->forceFill(['status' => Incident::STATUS_RESOLVED])->save());
    Sanctum::actingAs($s['technician']);
    $this->postJson("/api/incidents/{$incident->id}/comments", ['body' => '<p>x</p>'])
        ->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
});

it('el autor edita su comentario durante 15 minutos (edited_at y menciones); después, 403 con el motivo', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $comment = makeIncidentComment($incident, $s['technician'], '<p>Primera versión</p>');
    $url = "/api/incidents/{$incident->id}/comments/{$comment->id}";
    $mark = "<span data-type=\"mention\" data-id=\"{$s['pharmacist']->id}\" data-label=\"Luis Gil\">@Luis Gil</span>";
    Sanctum::actingAs($s['technician']);

    $this->travelTo(Carbon::parse('2026-10-12 10:14:59', 'UTC'));
    $entry = collect($this->putJson($url, ['body' => "<p>Corregido {$mark}</p>"])->assertOk()->json('data.timeline'))->firstWhere('id', $comment->id);

    expect($entry['body'])->toBe('<p>Corregido <span data-type="mention" data-id="'.$s['pharmacist']->id.'" data-label="Luis Gil">&#64;Luis Gil</span></p>')
        ->and($entry['edited_at'])->toBe('2026-10-12T10:14:59+00:00')
        ->and($entry['created_at'])->toBe('2026-10-12T10:00:00+00:00')
        ->and(inTenant($s['tenant'], fn () => IncidentMention::query()->where('incident_comment_id', $comment->id)->pluck('user_id')->all()))->toBe([$s['pharmacist']->id]);

    $this->travelTo(Carbon::parse('2026-10-12 10:15:00', 'UTC'));
    $this->putJson($url, ['body' => '<p>Tarde</p>'])
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN')
        ->assertJsonPath('message', 'Solo puedes editar o borrar tu comentario durante los 15 minutos siguientes a publicarlo.');
    $this->deleteJson($url)->assertForbidden();

    Sanctum::actingAs($s['pharmacist']);
    $this->putJson($url, ['body' => '<p>Corregido por Luis</p>'])->assertOk();
});

it('otra técnica no edita ni borra un comentario ajeno', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $comment = makeIncidentComment($incident, $s['technician']);
    $marta = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN);
    $marta->pharmacies()->attach($s['pharmacy']->id);
    $marta->centers()->attach($s['center']->id);
    Sanctum::actingAs($marta);

    $this->putJson("/api/incidents/{$incident->id}/comments/{$comment->id}", ['body' => '<p>x</p>'])
        ->assertForbidden()->assertJsonPath('message', 'Solo quien escribió el comentario puede editarlo o borrarlo.');
    $this->deleteJson("/api/incidents/{$incident->id}/comments/{$comment->id}")->assertForbidden();
});

it('borra el comentario con sus menciones y adjuntos (el fichero, tras el commit)', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $comment = makeIncidentComment($incident, $s['technician']);
    $file = inTenant($s['tenant'], function () use ($s, $incident, $comment): File {
        IncidentMention::query()->create(['incident_id' => $incident->id, 'incident_comment_id' => $comment->id, 'user_id' => $s['pharmacist']->id]);

        return app(FileStorage::class)->store($comment, pdfUpload(), File::CATEGORY_ATTACHMENT, $s['technician']);
    });
    Sanctum::actingAs($s['technician']);

    $this->deleteJson("/api/incidents/{$incident->id}/comments/{$comment->id}")->assertNoContent();

    expect(DB::table('incident_comments')->count())->toBe(0)
        ->and(DB::table('incident_mentions')->count())->toBe(0)
        ->and(DB::table('files')->count())->toBe(0)
        ->and(Storage::disk('files')->exists($file->path))->toBeFalse();
});

it('si la transacción del borrado de un comentario se deshace, el comentario y su fichero siguen', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $comment = makeIncidentComment($incident, $s['technician']);
    $file = inTenant($s['tenant'], fn (): File => app(FileStorage::class)->store($comment, pdfUpload(), File::CATEGORY_ATTACHMENT, $s['technician']));

    expect(fn () => inTenant($s['tenant'], fn () => DB::transaction(function () use ($incident, $comment, $s): void {
        app(IncidentComments::class)->delete($incident, $comment, $s['technician']);

        throw new RuntimeException('Fallo posterior al borrado');
    })))->toThrow(RuntimeException::class);

    expect(DB::table('incident_comments')->count())->toBe(1)
        ->and(DB::table('files')->count())->toBe(1)
        ->and(Storage::disk('files')->exists($file->path))->toBeTrue();
});

it('el servicio revalida con la fila bloqueada la ventana, la autoría y la visibilidad', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $comment = makeIncidentComment($incident, $s['technician']);
    $comments = app(IncidentComments::class);

    $this->travelTo(Carbon::parse('2026-10-12 10:15:00', 'UTC'));

    expect(fn () => inTenant($s['tenant'], fn () => $comments->edit($incident, $comment, '<p>Tarde</p>', $s['technician'])))
        ->toThrow(ApiException::class, 'Solo puedes editar o borrar tu comentario durante los 15 minutos siguientes a publicarlo.')
        ->and(fn () => inTenant($s['tenant'], fn () => $comments->delete($incident, $comment, $s['technician'])))
        ->toThrow(ApiException::class)
        ->and(fn () => inTenant($s['tenant'], fn () => $comments->delete($incident, $comment, $s['outsider'])))
        ->toThrow(ModelNotFoundException::class);

    expect(DB::table('incident_comments')->count())->toBe(1);
});

it('no se editan ni borran entradas de estado, comentarios de otra incidencia ni comentarios de una resuelta', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $other = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $status = makeIncidentComment($incident, $s['pharmacist'], '', ['type' => IncidentComment::TYPE_STATUS_CHANGED, 'body' => null]);
    $foreign = makeIncidentComment($other, $s['pharmacist']);
    $own = makeIncidentComment($incident, $s['pharmacist']);
    Sanctum::actingAs($s['pharmacist']);

    $this->putJson("/api/incidents/{$incident->id}/comments/{$status->id}", ['body' => '<p>x</p>'])->assertNotFound();
    $this->deleteJson("/api/incidents/{$incident->id}/comments/{$status->id}")->assertNotFound();
    $this->putJson("/api/incidents/{$incident->id}/comments/{$foreign->id}", ['body' => '<p>x</p>'])->assertNotFound();
    $this->deleteJson("/api/incidents/{$incident->id}/comments/{$foreign->id}")->assertNotFound();

    inTenant($s['tenant'], fn () => $incident->forceFill(['status' => Incident::STATUS_RESOLVED])->save());
    $this->putJson("/api/incidents/{$incident->id}/comments/{$own->id}", ['body' => '<p>x</p>'])
        ->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
    $this->deleteJson("/api/incidents/{$incident->id}/comments/{$own->id}")
        ->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
});

it('can_edit y can_delete dependen de quien consulta y del reloj', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    makeIncidentComment($incident, $s['technician']);
    $flags = function () use ($incident): array {
        $entry = $this->getJson("/api/incidents/{$incident->id}")->assertOk()->json('data.timeline.0');

        return [$entry['can_edit'], $entry['can_delete']];
    };

    Sanctum::actingAs($s['technician']);
    expect($flags())->toBe([true, true]);

    $this->travelTo(Carbon::parse('2026-10-12 10:20:00', 'UTC'));
    expect($flags())->toBe([false, false]);

    Sanctum::actingAs($s['pharmacist']);
    expect($flags())->toBe([true, true]);
});

it('aísla los comentarios entre clientes', function () {
    $victim = incidentScenario();
    $incident = makeIncident($victim['tenant'], $victim['center'], $victim['technician']);
    $comment = makeIncidentComment($incident, $victim['technician']);

    assertTenantIsolation($this, incidentScenario()['owner'], $incident->id, [
        'post' => ['/api/incidents/{id}/comments'],
    ]);

    $this->putJson("/api/incidents/{$incident->id}/comments/{$comment->id}", ['body' => '<p>x</p>'])->assertNotFound();
    $this->deleteJson("/api/incidents/{$incident->id}/comments/{$comment->id}")->assertNotFound();
    expect(DB::table('incident_comments')->count())->toBe(1);
});
