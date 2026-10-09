<?php

declare(strict_types=1);

use App\Models\Center;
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
 * Titular (Olga Ruiz), farmacéutico de A, un usuario de A que solo tiene centers.view, «Centro A» (A) y «Centro B» (B)
 * con un documento ya subido.
 *
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, owner: User, pharmacist: User, viewer: User, centerA: Center, centerB: Center, fileB: File}
 */
function centerFilesScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Ruiz']);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $viewer = makeTenantUser($tenant, ['centers.view']);
    $pharmacist->pharmacies()->attach($a->id);
    $viewer->pharmacies()->attach($a->id);
    $centerA = makeCenter($tenant, [$a]);
    $centerB = makeCenter($tenant, [$b]);
    $fileB = inTenant($tenant, fn () => app(FileStorage::class)->store($centerB, pdfUpload('Contrato B.pdf'), File::CATEGORY_DOCUMENT, $owner));

    return compact('tenant', 'a', 'b', 'owner', 'pharmacist', 'viewer', 'centerA', 'centerB', 'fileB');
}

/**
 * @return list<File>
 */
function centerAvatars(Tenant $tenant, Center $center): array
{
    return inTenant($tenant, fn () => $center->files()->where('category', File::CATEGORY_AVATAR)->get()->all());
}

it('sube un documento al centro y aparece en su lista', function () {
    $s = centerFilesScenario();
    Sanctum::actingAs($s['owner']);

    $response = $this->post("/api/centers/{$s['centerA']->id}/files", ['file' => pdfUpload('Convenio.pdf')], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.category', 'document')
        ->assertJsonPath('data.original_name', 'Convenio.pdf')
        ->assertJsonPath('data.uploaded_by', ['id' => $s['owner']->id, 'name' => 'Olga Ruiz']);

    $path = inTenant($s['tenant'], fn () => File::query()->findOrFail($response->json('data.id'))->path);
    expect($path)->toStartWith("tenants/{$s['tenant']->id}/centers/{$s['centerA']->id}/");
    Storage::disk('files')->assertExists($path);
    $this->getJson("/api/centers/{$s['centerA']->id}/files")->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $response->json('data.id'));
});

it('quien ve el centro lista y descarga; subir y borrar exigen centers.manage_documents', function () {
    $s = centerFilesScenario();
    $fileA = inTenant($s['tenant'], fn () => app(FileStorage::class)->store($s['centerA'], pdfUpload(), File::CATEGORY_DOCUMENT, $s['owner']));

    Sanctum::actingAs($s['viewer']);
    $this->getJson("/api/centers/{$s['centerA']->id}/files")->assertOk()->assertJsonCount(1, 'data');
    $this->getJson("/api/files/{$fileA->id}/url")->assertOk()->assertJsonStructure(['data' => ['url', 'expires_at']]);
    $this->post("/api/centers/{$s['centerA']->id}/files", ['file' => pdfUpload()], ['Accept' => 'application/json'])->assertForbidden();
    $this->deleteJson("/api/files/{$fileA->id}")->assertForbidden();

    Sanctum::actingAs($s['pharmacist']);
    $this->post("/api/centers/{$s['centerA']->id}/files", ['file' => pdfUpload()], ['Accept' => 'application/json'])->assertCreated();
    $this->deleteJson("/api/files/{$fileA->id}")->assertNoContent();
    Storage::disk('files')->assertMissing($fileA->path);
});

it('los documentos de un centro no visible o borrado responden 404', function () {
    $s = centerFilesScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->getJson("/api/centers/{$s['centerB']->id}/files")->assertNotFound();
    $this->getJson("/api/files/{$s['fileB']->id}/url")->assertNotFound();
    $this->deleteJson("/api/files/{$s['fileB']->id}")->assertNotFound();

    Sanctum::actingAs($s['owner']);
    $this->getJson("/api/files/{$s['fileB']->id}/url")->assertOk();
    inTenant($s['tenant'], fn () => $s['centerB']->delete());
    $this->getJson("/api/files/{$s['fileB']->id}/url")->assertNotFound();
});

it('rechaza un tipo no permitido aunque la extensión lo parezca', function () {
    $s = centerFilesScenario();
    Sanctum::actingAs($s['owner']);

    $this->post("/api/centers/{$s['centerA']->id}/files", ['file' => uploadWithContent('acta.pdf', 'no soy un PDF')], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors('file');
});

it('sube, sustituye y quita la foto del centro', function () {
    $s = centerFilesScenario();
    Sanctum::actingAs($s['owner']);
    $url = "/api/centers/{$s['centerA']->id}/avatar";

    $first = $this->post($url, ['avatar' => UploadedFile::fake()->image('fachada.png', 300, 200)], ['Accept' => 'application/json'])
        ->assertOk()
        ->json('data.avatar_url');
    $old = centerAvatars($s['tenant'], $s['centerA'])[0];
    expect($first)->toContain($old->path)
        ->and($old->path)->toStartWith("tenants/{$s['tenant']->id}/centers/{$s['centerA']->id}/")
        ->and($old->uploaded_by)->toBe($s['owner']->id);

    $this->post($url, ['avatar' => UploadedFile::fake()->image('nueva.jpg')], ['Accept' => 'application/json'])->assertOk();
    $avatars = centerAvatars($s['tenant'], $s['centerA']);
    expect($avatars)->toHaveCount(1)->and($avatars[0]->id)->not->toBe($old->id);
    Storage::disk('files')->assertMissing($old->path);

    $listed = collect($this->getJson('/api/centers')->json('data'))->firstWhere('id', $s['centerA']->id);
    expect($listed['avatar_url'])->toContain($avatars[0]->path);

    // La foto no se borra desde /files: solo desde su endpoint.
    $this->deleteJson("/api/files/{$avatars[0]->id}")->assertForbidden();
    $this->deleteJson($url)->assertNoContent();
    expect(centerAvatars($s['tenant'], $s['centerA']))->toBe([]);
    Storage::disk('files')->assertMissing($avatars[0]->path);
    $this->getJson("/api/centers/{$s['centerA']->id}")->assertOk()->assertJsonPath('data.avatar_url', null);
});

it('la foto solo acepta imágenes de hasta 2 MB y exige centers.update', function () {
    $s = centerFilesScenario();
    $url = "/api/centers/{$s['centerA']->id}/avatar";

    Sanctum::actingAs($s['owner']);
    $this->post($url, ['avatar' => pdfUpload()], ['Accept' => 'application/json'])->assertStatus(422)
        ->assertJsonPath('errors.avatar.0', 'El avatar debe ser una imagen JPG, PNG o WEBP.');
    $this->post($url, ['avatar' => UploadedFile::fake()->image('enorme.png')->size(3000)], ['Accept' => 'application/json'])->assertStatus(422)
        ->assertJsonPath('errors.avatar.0', 'La imagen no puede superar los 2 MB.');

    Sanctum::actingAs($s['viewer']);
    $this->post($url, ['avatar' => UploadedFile::fake()->image('x.png')], ['Accept' => 'application/json'])->assertForbidden();
    $this->deleteJson($url)->assertForbidden();
});

it('quien ve el centro descarga su foto', function () {
    $s = centerFilesScenario();
    $avatar = inTenant($s['tenant'], fn () => app(FileStorage::class)->replaceAvatar($s['centerA'], UploadedFile::fake()->image('f.png'), $s['owner']));
    Sanctum::actingAs($s['viewer']);

    $this->getJson("/api/files/{$avatar->id}/url")->assertOk();
});

it('aísla documentos y foto del centro entre clientes', function () {
    $victim = centerFilesScenario();
    $intruder = centerFilesScenario();

    assertTenantIsolation($this, $intruder['owner'], $victim['centerB']->id, [
        'show' => '/api/centers/{id}/files',
        'post' => ['/api/centers/{id}/files', '/api/centers/{id}/avatar'],
        'delete' => '/api/centers/{id}/avatar',
    ]);
    $this->getJson("/api/files/{$victim['fileB']->id}/url")->assertNotFound();
});
