<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\File;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\IncidentMention;
use App\Models\Notification as BellNotification;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Files\FileStorage;
use App\Services\Incidents\IncidentService;
use App\Support\Notifications\BellData;
use App\Support\Permissions\BaseRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => $this->travelTo(Carbon::parse('2026-10-12 10:00:00', 'UTC')));

/**
 * @param  array{center: Center}  $s
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function incidentBody(array $s, array $overrides = []): array
{
    return array_replace([
        'center_id' => $s['center']->id,
        'incident_date' => '2026-10-12',
        'title' => 'Nevera de la planta 2 sin frío',
        'description' => '<p>No enfría desde <strong>anoche</strong>.</p>',
    ], $overrides);
}

/**
 * Técnica asignada a Los Olivos que no creó nada (Marta Vidal).
 *
 * @param  array{tenant: Tenant, pharmacy: Pharmacy, center: Center}  $s
 */
function colleagueTechnician(array $s): User
{
    $marta = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['name' => 'Marta', 'last_name' => 'Vidal']);
    $marta->pharmacies()->attach($s['pharmacy']->id);
    $marta->centers()->attach($s['center']->id);

    return $marta;
}

it('crea la incidencia con un adjunto y responde 201 con la ficha', function () {
    $s = incidentScenario();
    Sanctum::actingAs($s['technician']);

    $response = $this->post('/api/incidents', incidentBody($s, [
        'description' => '<p>No enfría desde <strong>anoche</strong>.<script>alert(1)</script></p>',
        'attachments' => [pdfUpload('parte.pdf')],
    ]), ['Accept' => 'application/json'])->assertCreated();

    $id = $response->json('data.id');
    $file = inTenant($s['tenant'], fn () => File::query()->sole());

    expect($response->json('data'))->toEqual([
        'id' => $id,
        'code' => 'INC-2026-0001',
        'title' => 'Nevera de la planta 2 sin frío',
        'status' => 'open',
        'incident_date' => '2026-10-12',
        'description' => '<p>No enfría desde <strong>anoche</strong>.</p>',
        'resolution_notes' => null,
        'resolved_at' => null,
        'resolved_by' => null,
        'center' => ['id' => $s['center']->id, 'name' => 'Residencia Los Olivos', 'visible' => true],
        'created_by' => ['id' => $s['technician']->id, 'name' => 'Ana Ruiz'],
        'attachments' => [[
            'id' => $file->id,
            'category' => 'attachment',
            'original_name' => 'parte.pdf',
            'mime' => 'application/pdf',
            'size' => $file->size,
            'uploaded_by' => ['id' => $s['technician']->id, 'name' => 'Ana Ruiz'],
            'created_at' => '2026-10-12T10:00:00+00:00',
        ]],
        'timeline' => [],
        'abilities' => ['update' => true, 'start' => true, 'resolve' => true, 'reopen' => false, 'comment' => true, 'delete' => false],
        'created_at' => '2026-10-12T10:00:00+00:00',
        'updated_at' => '2026-10-12T10:00:00+00:00',
    ])
        ->and($file->fileable_type)->toBe(Incident::class)
        // Subido antes de la transacción: la ruta no lleva el id de la incidencia.
        ->and($file->path)->toMatch('#^tenants/'.$s['tenant']->id.'/incidents/[0-9a-f-]{36}\.pdf$#')
        ->and(Storage::disk('files')->exists($file->path))->toBeTrue();
});

it('la descripción se guarda saneada y cifrada; el título, en claro', function () {
    $s = incidentScenario();
    Sanctum::actingAs($s['technician']);

    $id = $this->postJson('/api/incidents', incidentBody($s, [
        'description' => '<p onclick="alert(1)">Caída de <a href="javascript:alert(1)">la nevera</a></p>',
    ]))->assertCreated()->json('data.id');

    $raw = DB::table('incidents')->where('id', $id)->first();
    expect((string) $raw->description)->not->toContain('Caída')
        ->and(Crypt::decryptString((string) $raw->description))->toBe('<p>Caída de <a target="_blank" rel="noopener noreferrer">la nevera</a></p>')
        ->and($raw->title)->toBe('Nevera de la planta 2 sin frío');
});

it('los códigos son consecutivos por cliente y por año', function () {
    $s = incidentScenario();
    $other = incidentScenario();

    Sanctum::actingAs($s['technician']);
    expect($this->postJson('/api/incidents', incidentBody($s))->json('data.code'))->toBe('INC-2026-0001')
        ->and($this->postJson('/api/incidents', incidentBody($s))->json('data.code'))->toBe('INC-2026-0002');

    Sanctum::actingAs($other['technician']);
    expect($this->postJson('/api/incidents', incidentBody($other))->json('data.code'))->toBe('INC-2026-0001');

    $this->travelTo(Carbon::parse('2027-01-02 09:00:00', 'UTC'));
    Sanctum::actingAs($s['technician']);
    expect($this->postJson('/api/incidents', incidentBody($s, ['incident_date' => '2027-01-02']))->json('data.code'))->toBe('INC-2027-0001');
});

dataset('altas no válidas', [
    'fecha futura' => [['incident_date' => '2026-10-13'], 'incident_date'],
    'fecha mal formada' => [['incident_date' => '12/10/2026'], 'incident_date'],
    'sin título' => [['title' => ''], 'title'],
    'título de más de 160' => [['title' => str_repeat('a', 161)], 'title'],
    'sin descripción' => [['description' => null], 'description'],
    'descripción vacía tras sanear' => [['description' => '<p><script>alert(1)</script>&nbsp;</p>'], 'description'],
    'descripción de más de 20 000' => [['description' => '<p>'.str_repeat('a', 20000).'</p>'], 'description'],
    'sin centro' => [['center_id' => null], 'center_id'],
]);

it('valida el alta y no guarda nada', function (array $overrides, string $field) {
    $s = incidentScenario();
    Sanctum::actingAs($s['technician']);

    $this->postJson('/api/incidents', incidentBody($s, $overrides))->assertStatus(422)->assertJsonValidationErrors($field);

    expect(DB::table('incidents')->count())->toBe(0);
})->with('altas no válidas');

it('no deja crear en un centro que no se ve (o borrado), ni sin incidents.create', function () {
    $s = incidentScenario();
    Sanctum::actingAs($s['technician']);
    $this->postJson('/api/incidents', incidentBody($s, ['center_id' => $s['otherCenter']->id]))
        ->assertStatus(422)->assertJsonValidationErrors('center_id');

    inTenant($s['tenant'], fn () => $s['center']->delete());
    $this->postJson('/api/incidents', incidentBody($s))->assertStatus(422)->assertJsonValidationErrors('center_id');

    $viewer = makeTenantUser($s['tenant'], ['incidents.view', 'pharmacies.access_all']);
    Sanctum::actingAs($viewer);
    $this->postJson('/api/incidents', incidentBody($s, ['center_id' => $s['otherCenter']->id]))->assertForbidden();
});

dataset('adjuntos malformados', [
    'once archivos' => [fn (): array => array_map(fn (int $n): UploadedFile => pdfUpload("parte-{$n}.pdf"), range(1, 11)), 'attachments'],
    'un archivo sin []' => [fn (): UploadedFile => pdfUpload(), 'attachments'],
    'texto' => ['hola', 'attachments'],
    'extensión de imagen con contenido de texto' => [fn (): array => [uploadWithContent('foto.jpg', 'esto es texto')], 'attachments.0'],
]);

// Sin `mixed`: Pest no resuelve los Closure del dataset si el parámetro es mixed, Closure o callable.
it('rechaza adjuntos malformados sin guardar la incidencia ni ningún fichero', function (array|UploadedFile|string $attachments, string $field) {
    $s = incidentScenario();
    Sanctum::actingAs($s['technician']);

    $this->post('/api/incidents', incidentBody($s, ['attachments' => $attachments]), ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors($field);

    expect(DB::table('incidents')->count())->toBe(0)
        ->and(DB::table('files')->count())->toBe(0)
        ->and(Storage::disk('files')->allFiles())->toBe([]);
})->with('adjuntos malformados');

it('attachments vacío en el alta cuenta como «sin adjuntos»', function () {
    $s = incidentScenario();
    Sanctum::actingAs($s['technician']);

    $this->postJson('/api/incidents', incidentBody($s, ['attachments' => []]))
        ->assertCreated()
        ->assertJsonPath('data.attachments', []);

    expect(DB::table('files')->count())->toBe(0)
        ->and(Storage::disk('files')->allFiles())->toBe([]);
});

it('una mención no válida deshace el alta y borra los adjuntos ya escritos', function () {
    $s = incidentScenario();
    Sanctum::actingAs($s['technician']);
    $mark = "<span data-type=\"mention\" data-id=\"{$s['outsider']->id}\" data-label=\"Eva\">@Eva</span>";

    $this->post('/api/incidents', incidentBody($s, [
        'description' => "<p>Mira esto {$mark}</p>",
        'attachments' => [pdfUpload('parte.pdf')],
    ]), ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('errors.description.0', 'No puedes mencionar a este usuario');

    expect(DB::table('incidents')->count())->toBe(0)
        ->and(DB::table('files')->count())->toBe(0)
        ->and(DB::table('incident_mentions')->count())->toBe(0)
        ->and(Storage::disk('files')->allFiles())->toBe([]);
});

it('el alta guarda las menciones de la descripción', function () {
    $s = incidentScenario();
    Sanctum::actingAs($s['technician']);
    $mark = "<span data-type=\"mention\" data-id=\"{$s['pharmacist']->id}\" data-label=\"Luis Gil\">@Luis Gil</span>";

    $id = $this->postJson('/api/incidents', incidentBody($s, ['description' => "<p>{$mark}</p>"]))->assertCreated()->json('data.id');

    expect(inTenant($s['tenant'], fn () => IncidentMention::query()->where('incident_id', $id)->whereNull('incident_comment_id')->pluck('user_id')->all()))
        ->toBe([$s['pharmacist']->id]);
});

/**
 * Tres incidencias: A (Los Olivos, de Ana, 1 oct, abierta, 2 comentarios y una entrada de estado), B (Los Olivos, de
 * Luis, 5 oct, en curso) y C (El Pinar, de Luis, 10 oct, resuelta; El Pinar lo atiende también «Farmacia Sur»).
 *
 * @return array{0: array<string, mixed>, 1: Incident, 2: Incident, 3: Incident, 4: Pharmacy}
 */
function incidentListScenario(): array
{
    $s = incidentScenario();
    $a = makeIncident($s['tenant'], $s['center'], $s['technician'], ['code' => 'INC-2026-0001', 'incident_date' => '2026-10-01', 'title' => 'Nevera rota']);
    $b = makeIncident($s['tenant'], $s['center'], $s['pharmacist'], ['code' => 'INC-2026-0002', 'incident_date' => '2026-10-05', 'title' => 'Puerta del almacén', 'status' => 'in_progress']);
    $c = makeIncident($s['tenant'], $s['otherCenter'], $s['pharmacist'], ['code' => 'INC-2026-0003', 'incident_date' => '2026-10-10', 'title' => 'Nevera ruidosa', 'status' => 'resolved']);
    makeIncidentComment($a, $s['pharmacist']);
    makeIncidentComment($a, $s['technician']);
    makeIncidentComment($a, $s['pharmacist'], '', ['type' => IncidentComment::TYPE_STATUS_CHANGED, 'body' => null]);
    $south = inTenant($s['tenant'], fn () => Pharmacy::factory()->create(['name' => 'Farmacia Sur']));
    $s['otherCenter']->pharmacies()->attach($south->id);
    // filter[pharmacy_id] solo cuenta farmacias visibles: el farmacéutico también trabaja en Sur.
    $s['pharmacist']->pharmacies()->attach($south->id);

    return [$s, $a, $b, $c, $south];
}

it('lista con la fila del contrato, filtros, búsqueda y orden', function () {
    [$s, $a, $b, $c, $south] = incidentListScenario();
    Sanctum::actingAs($s['pharmacist']);
    $ids = fn (string $query): array => $this->getJson('/api/incidents'.$query)->assertOk()->json('data.*.id');

    $row = collect($this->getJson('/api/incidents')->json('data'))->firstWhere('id', $a->id);
    expect($row)->toBe([
        'id' => $a->id,
        'code' => 'INC-2026-0001',
        'title' => 'Nevera rota',
        'status' => 'open',
        'incident_date' => '2026-10-01',
        'center' => ['id' => $s['center']->id, 'name' => 'Residencia Los Olivos'],
        'created_by' => ['id' => $s['technician']->id, 'name' => 'Ana Ruiz'],
        'comments_count' => 2,
        'created_at' => '2026-10-12T10:00:00+00:00',
    ])
        ->and($ids(''))->toBe([$c->id, $b->id, $a->id])
        ->and($ids('?filter[status]=open'))->toBe([$a->id])
        ->and($ids("?filter[center_id]={$s['center']->id}"))->toBe([$b->id, $a->id])
        ->and($ids("?filter[pharmacy_id]={$south->id}"))->toBe([$c->id])
        ->and($ids('?filter[from]=2026-10-02&filter[to]=2026-10-05'))->toBe([$b->id])
        ->and($ids('?filter[mine]=true'))->toBe([$c->id, $b->id])
        ->and($ids('?search=nevera'))->toBe([$c->id, $a->id])
        ->and($ids('?search=0002'))->toBe([$b->id])
        ->and($ids('?sort=code'))->toBe([$a->id, $b->id, $c->id])
        ->and($ids('?sort=-status'))->toBe([$c->id, $a->id, $b->id])
        ->and($this->getJson('/api/incidents?per_page=2')->json('meta'))->toBe(['current_page' => 1, 'per_page' => 2, 'total' => 3, 'last_page' => 2]);
});

it('ignora parámetros de listado malformados', function () {
    [$s, $a, $b, $c] = incidentListScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->getJson('/api/incidents?filter[from]=2026-13-45&filter[to]=ayer&filter[mine]=1&filter[status][]=open&filter[center_id]=abc&filter[pharmacy_id]=1x&sort=-description&search[]=x')
        ->assertOk()
        ->assertJsonPath('data.*.id', [$c->id, $b->id, $a->id]);
});

it('filter[pharmacy_id] con una farmacia que no se ve devuelve la lista vacía', function () {
    [$s, $a, $b, $c, $south] = incidentListScenario();
    // Sur también atiende Los Olivos, pero solo la ve quien tiene pharmacies.access_all.
    $s['center']->pharmacies()->attach($south->id);

    Sanctum::actingAs($s['technician']);
    $this->getJson("/api/incidents?filter[pharmacy_id]={$south->id}")->assertOk()->assertJsonPath('data', []);
    $this->getJson("/api/incidents?filter[pharmacy_id]={$s['pharmacy']->id}")->assertOk()->assertJsonPath('data.*.id', [$b->id, $a->id]);

    Sanctum::actingAs($s['owner']);
    $this->getJson("/api/incidents?filter[pharmacy_id]={$south->id}")->assertOk()->assertJsonPath('data.*.id', [$c->id, $b->id, $a->id]);
});

it('cada cual ve solo las incidencias de sus centros; sin incidents.view, 403 al listar y 404 en la ficha', function () {
    [$s, $a, $b, $c] = incidentListScenario();
    $driver = makeTenantUser($s['tenant'], role: BaseRole::DRIVER);
    $driver->pharmacies()->attach($s['pharmacy']->id);

    Sanctum::actingAs($s['technician']);
    $this->getJson('/api/incidents')->assertOk()->assertJsonPath('data.*.id', [$b->id, $a->id]);
    $this->getJson("/api/incidents/{$c->id}")->assertNotFound();
    $this->getJson("/api/incidents/{$a->id}")->assertOk()->assertJsonPath('data.code', 'INC-2026-0001');

    Sanctum::actingAs($s['outsider']);
    $this->getJson('/api/incidents')->assertOk()->assertJsonPath('data.*.id', [$c->id]);
    $this->getJson("/api/incidents/{$a->id}")->assertNotFound();

    Sanctum::actingAs($driver);
    $this->getJson('/api/incidents')->assertForbidden();
    $this->getJson("/api/incidents/{$a->id}")->assertNotFound();
});

it('las incidencias de un centro borrado desaparecen y vuelven al restaurarlo', function () {
    [$s, $a, $b, $c] = incidentListScenario();
    Sanctum::actingAs($s['pharmacist']);
    inTenant($s['tenant'], fn () => $s['center']->delete());

    $this->getJson('/api/incidents')->assertOk()->assertJsonPath('data.*.id', [$c->id]);
    $this->getJson("/api/incidents/{$a->id}")->assertNotFound();
    $this->getJson("/api/incidents/mention-candidates?center_id={$s['center']->id}")->assertStatus(422)->assertJsonValidationErrors('center_id');

    inTenant($s['tenant'], fn () => Center::withTrashed()->findOrFail($s['center']->id)->restore());

    $this->getJson('/api/incidents')->assertOk()->assertJsonPath('data.*.id', [$c->id, $b->id, $a->id]);
    $this->getJson("/api/incidents/{$a->id}")->assertOk();
});

it('center.visible es false para quien ve la incidencia pero no puede abrir el centro', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $reader = makeTenantUser($s['tenant'], ['incidents.view', 'pharmacies.access_all']);
    Sanctum::actingAs($reader);

    $this->getJson("/api/incidents/{$incident->id}")->assertOk()->assertJsonPath('data.center.visible', false);
});

it('edita fecha, título y descripción quien la creó o tiene incidents.update, solo sin resolver', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $body = ['incident_date' => '2026-10-11', 'title' => 'Nevera averiada', 'description' => '<p>Editado<script>x</script></p>'];

    Sanctum::actingAs($s['technician']);
    $this->putJson("/api/incidents/{$incident->id}", $body)->assertOk()
        ->assertJsonPath('data.title', 'Nevera averiada')
        ->assertJsonPath('data.incident_date', '2026-10-11')
        ->assertJsonPath('data.description', '<p>Editado</p>');
    $this->putJson("/api/incidents/{$incident->id}", [...$body, 'incident_date' => '2026-10-13'])
        ->assertStatus(422)->assertJsonValidationErrors('incident_date');

    Sanctum::actingAs(colleagueTechnician($s));
    $this->putJson("/api/incidents/{$incident->id}", $body)->assertForbidden();

    Sanctum::actingAs($s['pharmacist']);
    $this->putJson("/api/incidents/{$incident->id}", [...$body, 'title' => 'Por Luis'])->assertOk()->assertJsonPath('data.title', 'Por Luis');

    inTenant($s['tenant'], fn () => $incident->forceFill(['status' => Incident::STATUS_RESOLVED])->save());
    $this->putJson("/api/incidents/{$incident->id}", $body)->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
});

/**
 * Incidencia de Ana con un adjunto, un comentario de Luis con otro adjunto y una mención de Luis en la descripción.
 *
 * @param  array<string, mixed>  $s
 * @return array{0: Incident, 1: File, 2: File}
 */
function incidentWithFiles(array $s): array
{
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $comment = makeIncidentComment($incident, $s['pharmacist']);

    return inTenant($s['tenant'], function () use ($s, $incident, $comment): array {
        IncidentMention::query()->create(['incident_id' => $incident->id, 'incident_comment_id' => null, 'user_id' => $s['pharmacist']->id]);
        $storage = app(FileStorage::class);

        return [
            $incident,
            $storage->store($incident, pdfUpload('parte.pdf'), File::CATEGORY_ATTACHMENT, $s['technician']),
            $storage->store($comment, pdfUpload('foto.pdf'), File::CATEGORY_ATTACHMENT, $s['pharmacist']),
        ];
    });
}

it('borra la incidencia definitivamente con comentarios, menciones, adjuntos (también del disco) y sus avisos de campana', function () {
    $s = incidentScenario();
    [$incident, $incidentFile, $commentFile] = incidentWithFiles($s);
    $bell = fn (string $type, int $subjectId): BellNotification => inTenant($s['tenant'], fn (): BellNotification => $s['pharmacist']->notifications()->create([
        'id' => (string) Str::uuid(),
        'type' => 'Tests\\IncidentBell',
        'data' => BellData::make("{$type}.created", 'Aviso', 'INC-2026-0001 · Residencia Los Olivos', "/incidencias/{$subjectId}", null, ['type' => $type, 'id' => $subjectId]),
    ]));
    $bell('incident', $incident->id);
    $otherIncident = $bell('incident', $incident->id + 1000);
    $sameIdShipment = $bell('shipment', $incident->id);

    Sanctum::actingAs($s['pharmacist']);
    $this->deleteJson("/api/incidents/{$incident->id}")->assertForbidden();

    Sanctum::actingAs($s['owner']);
    $this->deleteJson("/api/incidents/{$incident->id}")->assertNoContent();

    expect(DB::table('incidents')->count())->toBe(0)
        ->and(DB::table('incident_comments')->count())->toBe(0)
        ->and(DB::table('incident_mentions')->count())->toBe(0)
        ->and(DB::table('files')->count())->toBe(0)
        ->and(Storage::disk('files')->exists($incidentFile->path))->toBeFalse()
        ->and(Storage::disk('files')->exists($commentFile->path))->toBeFalse()
        ->and(DB::table('notifications')->orderBy('id')->pluck('id')->all())->toEqualCanonicalizing([$otherIncident->id, $sameIdShipment->id]);
});

it('si la transacción del borrado se deshace, los ficheros siguen en el disco', function () {
    $s = incidentScenario();
    [$incident, $incidentFile, $commentFile] = incidentWithFiles($s);

    expect(fn () => inTenant($s['tenant'], fn () => DB::transaction(function () use ($incident): void {
        app(IncidentService::class)->delete($incident);

        throw new RuntimeException('Fallo posterior al borrado');
    })))->toThrow(RuntimeException::class);

    expect(DB::table('incidents')->count())->toBe(1)
        ->and(DB::table('files')->count())->toBe(2)
        ->and(Storage::disk('files')->exists($incidentFile->path))->toBeTrue()
        ->and(Storage::disk('files')->exists($commentFile->path))->toBeTrue();
});

it('candidatos a mención: {id, name} de quienes ven el centro, filtrables; 422 sin centro visible y 403 sin incidents.view', function () {
    $s = incidentScenario();
    $driver = makeTenantUser($s['tenant'], role: BaseRole::DRIVER);
    Sanctum::actingAs($s['technician']);

    $this->getJson("/api/incidents/mention-candidates?center_id={$s['center']->id}")->assertOk()->assertExactJson(['data' => [
        ['id' => $s['technician']->id, 'name' => 'Ana Ruiz'],
        ['id' => $s['pharmacist']->id, 'name' => 'Luis Gil'],
        ['id' => $s['owner']->id, 'name' => 'Olga Pérez'],
    ]]);
    $this->getJson("/api/incidents/mention-candidates?center_id={$s['center']->id}&search=gil")->assertOk()
        ->assertExactJson(['data' => [['id' => $s['pharmacist']->id, 'name' => 'Luis Gil']]]);
    $this->getJson("/api/incidents/mention-candidates?center_id={$s['otherCenter']->id}")->assertStatus(422)->assertJsonValidationErrors('center_id');
    $this->getJson('/api/incidents/mention-candidates')->assertStatus(422)->assertJsonValidationErrors('center_id');

    Sanctum::actingAs($driver);
    $this->getJson("/api/incidents/mention-candidates?center_id={$s['center']->id}")->assertForbidden();
});

it('aísla las incidencias entre clientes', function () {
    $victim = incidentScenario();
    $incident = makeIncident($victim['tenant'], $victim['center'], $victim['technician']);
    $intruder = incidentScenario()['owner'];

    assertTenantIsolation($this, $intruder, $incident->id, [
        'list' => '/api/incidents',
        'show' => '/api/incidents/{id}',
        'update' => ['/api/incidents/{id}', ['incident_date' => '2026-10-12', 'title' => 'Intrusa', 'description' => '<p>x</p>']],
        'delete' => '/api/incidents/{id}',
        'link' => [['POST', '/api/incidents', incidentBody($victim), 'center_id']],
    ]);

    $this->getJson("/api/incidents/mention-candidates?center_id={$victim['center']->id}")->assertStatus(422)->assertJsonValidationErrors('center_id');
    expect(DB::table('incidents')->where('id', $incident->id)->value('title'))->toBe('Nevera de la planta 2 sin frío');
});
