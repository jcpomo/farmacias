<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Models\File;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Services\Files\FileStorage;
use App\Services\Incidents\IncidentAttachments;
use App\Support\Permissions\BaseRole;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => $this->travelTo(Carbon::parse('2026-10-12 10:00:00', 'UTC')));

/**
 * @param  array<string, mixed>  $s
 */
function storeIncidentFile(array $s, Incident|IncidentComment $owner, string $name = 'parte.pdf'): File
{
    return inTenant($s['tenant'], fn (): File => app(FileStorage::class)->store($owner, pdfUpload($name), File::CATEGORY_ATTACHMENT, $s['technician']));
}

it('quien puede editarla añade adjuntos hasta el máximo de 10', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    foreach (range(1, 8) as $n) {
        storeIncidentFile($s, $incident, "previo-{$n}.pdf");
    }
    Sanctum::actingAs($s['technician']);
    $url = "/api/incidents/{$incident->id}/attachments";

    $this->post($url, ['attachments' => [pdfUpload('a.pdf'), pdfUpload('b.pdf'), pdfUpload('c.pdf')]], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('errors.attachments.0', IncidentAttachments::FULL);
    expect(DB::table('files')->count())->toBe(8)
        ->and(Storage::disk('files')->allFiles())->toHaveCount(8);

    $this->post($url, ['attachments' => [pdfUpload('a.pdf'), pdfUpload('b.pdf')]], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonCount(10, 'data.attachments')
        ->assertJsonPath('data.attachments.9.original_name', 'b.pdf');
});

// Sin `mixed`: Pest no resuelve los Closure del dataset si el parámetro es mixed, Closure o callable.
it('valida los adjuntos que se añaden: obligatorios, en lista y por su contenido', function (array|UploadedFile|null $attachments, string $field) {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    Sanctum::actingAs($s['technician']);

    $this->post("/api/incidents/{$incident->id}/attachments", $attachments === null ? [] : ['attachments' => $attachments], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors($field);

    expect(Storage::disk('files')->allFiles())->toBe([]);
})->with([
    'sin adjuntos' => [null, 'attachments'],
    'un archivo sin []' => [fn (): UploadedFile => pdfUpload(), 'attachments'],
    'contenido que no es del tipo' => [fn (): array => [uploadWithContent('informe.pdf', 'texto plano')], 'attachments.0'],
]);

it('añadir adjuntos exige poder editarla y que no esté resuelta', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $url = "/api/incidents/{$incident->id}/attachments";

    Sanctum::actingAs($s['technician']);
    $this->post($url, ['attachments' => [pdfUpload()]], ['Accept' => 'application/json'])->assertForbidden();

    Sanctum::actingAs($s['outsider']);
    $this->post($url, ['attachments' => [pdfUpload()]], ['Accept' => 'application/json'])->assertNotFound();

    inTenant($s['tenant'], fn () => $incident->forceFill(['status' => Incident::STATUS_RESOLVED])->save());
    Sanctum::actingAs($s['pharmacist']);
    $this->post($url, ['attachments' => [pdfUpload()]], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
    expect(Storage::disk('files')->allFiles())->toBe([]);
});

it('los adjuntos de la incidencia y de sus comentarios se descargan con URL firmada si se ve la incidencia', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $comment = makeIncidentComment($incident, $s['pharmacist']);
    $own = storeIncidentFile($s, $incident);
    $onComment = storeIncidentFile($s, $comment);

    Sanctum::actingAs($s['technician']);
    $this->getJson("/api/files/{$own->id}/url")->assertOk()->assertJsonStructure(['data' => ['url', 'expires_at']]);
    $this->getJson("/api/files/{$onComment->id}/url")->assertOk();

    Sanctum::actingAs($s['outsider']);
    $this->getJson("/api/files/{$own->id}/url")->assertNotFound();
    $this->getJson("/api/files/{$onComment->id}/url")->assertNotFound();
});

it('borra un adjunto de la incidencia quien puede editarla, y el fichero sale del disco', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $file = storeIncidentFile($s, $incident);
    $marta = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN);
    $marta->pharmacies()->attach($s['pharmacy']->id);
    $marta->centers()->attach($s['center']->id);

    Sanctum::actingAs($s['outsider']);
    $this->deleteJson("/api/files/{$file->id}")->assertNotFound();

    Sanctum::actingAs($marta);
    $this->deleteJson("/api/files/{$file->id}")->assertForbidden();

    Sanctum::actingAs($s['technician']);
    $this->deleteJson("/api/files/{$file->id}")->assertNoContent();

    expect(DB::table('files')->count())->toBe(0)
        ->and(Storage::disk('files')->exists($file->path))->toBeFalse();
});

it('no se borran adjuntos de una incidencia resuelta', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician'], ['status' => Incident::STATUS_RESOLVED]);
    $file = storeIncidentFile($s, $incident);
    Sanctum::actingAs($s['pharmacist']);

    $this->deleteJson("/api/files/{$file->id}")->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');

    expect(Storage::disk('files')->exists($file->path))->toBeTrue();
});

it('el adjunto de un comentario sigue la regla de editar el comentario', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $comment = makeIncidentComment($incident, $s['technician']);
    $first = storeIncidentFile($s, $comment, 'uno.pdf');
    $second = storeIncidentFile($s, $comment, 'dos.pdf');
    Sanctum::actingAs($s['technician']);

    $this->deleteJson("/api/files/{$first->id}")->assertNoContent();

    $this->travelTo(Carbon::parse('2026-10-12 10:15:00', 'UTC'));
    $this->deleteJson("/api/files/{$second->id}")->assertForbidden()
        ->assertJsonPath('message', 'Solo puedes editar o borrar tu comentario durante los 15 minutos siguientes a publicarlo.');

    Sanctum::actingAs($s['pharmacist']);
    $this->deleteJson("/api/files/{$second->id}")->assertNoContent();
});

it('si la transacción del borrado de un adjunto se deshace, el fichero sigue en el disco', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $file = storeIncidentFile($s, $incident);

    expect(fn () => inTenant($s['tenant'], fn () => DB::transaction(function () use ($file, $s): void {
        app(IncidentAttachments::class)->delete($file, $s['technician']);

        throw new RuntimeException('Fallo posterior');
    })))->toThrow(RuntimeException::class);

    expect(DB::table('files')->count())->toBe(1)
        ->and(Storage::disk('files')->exists($file->path))->toBeTrue();
});

it('el borrado de un adjunto revalida con la incidencia bloqueada la ventana del comentario y la visibilidad', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $comment = makeIncidentComment($incident, $s['technician']);
    $file = storeIncidentFile($s, $comment);
    $attachments = app(IncidentAttachments::class);

    $this->travelTo(Carbon::parse('2026-10-12 10:15:00', 'UTC'));

    expect(fn () => inTenant($s['tenant'], fn () => $attachments->delete($file, $s['technician'])))
        ->toThrow(ApiException::class, 'Solo puedes editar o borrar tu comentario durante los 15 minutos siguientes a publicarlo.')
        ->and(fn () => inTenant($s['tenant'], fn () => $attachments->delete($file, $s['outsider'])))
        ->toThrow(ModelNotFoundException::class);

    expect(DB::table('files')->count())->toBe(1)
        ->and(IncidentAttachments::owns($file))->toBeTrue();
});

it('aísla los adjuntos entre clientes', function () {
    $victim = incidentScenario();
    $incident = makeIncident($victim['tenant'], $victim['center'], $victim['technician']);
    $file = storeIncidentFile($victim, $incident);

    assertTenantIsolation($this, incidentScenario()['owner'], $incident->id, [
        'post' => ['/api/incidents/{id}/attachments'],
    ]);

    $this->getJson("/api/files/{$file->id}/url")->assertNotFound();
    $this->deleteJson("/api/files/{$file->id}")->assertNotFound();
    expect(Storage::disk('files')->exists($file->path))->toBeTrue();
});
