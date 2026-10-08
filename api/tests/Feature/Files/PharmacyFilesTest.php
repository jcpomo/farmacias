<?php

declare(strict_types=1);

use App\Models\File;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Files\FileStorage;
use App\Support\Permissions\BaseRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/**
 * Titular (Olga Ruiz), farmacéutico asignado solo a A y un documento ya subido a B.
 *
 * @return array{tenant: Tenant, owner: User, pharmacist: User, a: Pharmacy, b: Pharmacy, fileB: File}
 */
function pharmacyFilesScenario(): array
{
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Ruiz']);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $pharmacist->pharmacies()->attach($a->id);
    $fileB = inTenant($tenant, fn () => app(FileStorage::class)->store($b, pdfUpload('Licencia B.pdf'), File::CATEGORY_DOCUMENT, $owner));

    return compact('tenant', 'owner', 'pharmacist', 'a', 'b', 'fileB');
}

it('el titular sube un documento y aparece en la lista', function () {
    $s = pharmacyFilesScenario();
    Sanctum::actingAs($s['owner']);

    $response = $this->post("/api/pharmacies/{$s['a']->id}/files", ['file' => pdfUpload('Contrato.pdf')], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.category', 'document')
        ->assertJsonPath('data.original_name', 'Contrato.pdf')
        ->assertJsonPath('data.mime', 'application/pdf')
        ->assertJsonPath('data.uploaded_by', ['id' => $s['owner']->id, 'name' => 'Olga Ruiz']);

    $path = inTenant($s['tenant'], fn () => File::query()->findOrFail($response->json('data.id'))->path);
    Storage::disk('files')->assertExists($path);
    $this->getJson("/api/pharmacies/{$s['a']->id}/files")->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $response->json('data.id'));
});

it('quien ve la farmacia lista y descarga, pero sin pharmacies.update no sube ni borra', function () {
    $s = pharmacyFilesScenario();
    $fileA = inTenant($s['tenant'], fn () => app(FileStorage::class)->store($s['a'], pdfUpload(), File::CATEGORY_DOCUMENT, $s['owner']));
    Sanctum::actingAs($s['pharmacist']);

    $this->getJson("/api/pharmacies/{$s['a']->id}/files")->assertOk()->assertJsonCount(1, 'data');
    $this->getJson("/api/files/{$fileA->id}/url")->assertOk()->assertJsonStructure(['data' => ['url', 'expires_at']]);
    $this->post("/api/pharmacies/{$s['a']->id}/files", ['file' => pdfUpload()], ['Accept' => 'application/json'])->assertForbidden();
    $this->deleteJson("/api/files/{$fileA->id}")->assertForbidden();
});

it('los documentos de una farmacia no visible responden 404', function () {
    $s = pharmacyFilesScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->getJson("/api/pharmacies/{$s['b']->id}/files")->assertNotFound();
    $this->getJson("/api/files/{$s['fileB']->id}/url")->assertNotFound();
    $this->deleteJson("/api/files/{$s['fileB']->id}")->assertNotFound();
});

it('rechaza un tipo no permitido aunque la extensión lo parezca, y los ficheros demasiado grandes', function () {
    $s = pharmacyFilesScenario();
    Sanctum::actingAs($s['owner']);
    $url = "/api/pharmacies/{$s['a']->id}/files";

    $this->post($url, ['file' => uploadWithContent('factura.pdf', 'no soy un PDF')], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors('file');

    config(['gesfar.files.max_kb' => 1]);
    $this->post($url, ['file' => uploadWithContent('grande.pdf', "%PDF-1.4\n".str_repeat('0', 4096)."\n%%EOF\n")], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('errors.file.0', 'El archivo supera el tamaño máximo permitido (1 KB).');
});

it('la URL de descarga caduca a los 5 minutos', function () {
    $this->freezeTime();
    $s = pharmacyFilesScenario();
    Sanctum::actingAs($s['owner']);

    $this->getJson("/api/files/{$s['fileB']->id}/url")->assertOk()
        ->assertJsonPath('data.expires_at', now()->addMinutes(5)->toIso8601String());
});

it('el titular borra un documento: desaparecen la fila y el fichero', function () {
    $s = pharmacyFilesScenario();
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/files/{$s['fileB']->id}")->assertNoContent();

    Storage::disk('files')->assertMissing($s['fileB']->path);
    expect(inTenant($s['tenant'], fn () => File::query()->find($s['fileB']->id)))->toBeNull();
});

it('los documentos de una farmacia borrada ya no se sirven', function () {
    $s = pharmacyFilesScenario();
    Sanctum::actingAs($s['owner']);
    $this->deleteJson("/api/pharmacies/{$s['b']->id}")->assertNoContent();

    $this->getJson("/api/files/{$s['fileB']->id}/url")->assertNotFound();
});

it('aísla los documentos entre clientes', function () {
    $victim = pharmacyFilesScenario();
    $intruder = pharmacyFilesScenario();

    assertTenantIsolation($this, $intruder['owner'], $victim['fileB']->id, [
        'show' => '/api/files/{id}/url',
        'delete' => '/api/files/{id}',
    ]);
    $this->getJson("/api/pharmacies/{$victim['b']->id}/files")->assertNotFound();
    $this->post("/api/pharmacies/{$victim['b']->id}/files", ['file' => pdfUpload()], ['Accept' => 'application/json'])->assertNotFound();
    Storage::disk('files')->assertExists($victim['fileB']->path);
});

/**
 * DOCX mínimo real: un zip con [Content_Types].xml y word/document.xml.
 */
function minimalOfficeUpload(string $name, string $mainPart = 'word/document.xml'): UploadedFile
{
    $path = (string) tempnam(sys_get_temp_dir(), 'gesfar-office-');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>');
    $zip->addFromString($mainPart, '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body/></w:document>');
    $zip->close();

    return new UploadedFile($path, $name, null, null, true);
}

it('acepta un DOCX real aunque finfo lo detecte como zip y guarda el MIME de Word', function () {
    $s = pharmacyFilesScenario();
    Sanctum::actingAs($s['owner']);

    $this->post("/api/pharmacies/{$s['a']->id}/files", ['file' => minimalOfficeUpload('Acta.docx')], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.mime', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')
        ->assertJsonPath('data.original_name', 'Acta.docx');

    $path = inTenant($s['tenant'], fn () => File::query()->latest('id')->firstOrFail()->path);
    expect($path)->toEndWith('.docx');
});

it('rechaza un zip normal y un zip con extensión no ofimática', function () {
    $s = pharmacyFilesScenario();
    Sanctum::actingAs($s['owner']);
    $url = "/api/pharmacies/{$s['a']->id}/files";

    $this->post($url, ['file' => minimalOfficeUpload('datos.zip')], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors('file');
    $this->post($url, ['file' => minimalOfficeUpload('script.php')], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors('file');
});
