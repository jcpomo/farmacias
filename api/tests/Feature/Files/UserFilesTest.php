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
 * Farmacia A: Titular, farmacéutico (users.view sin users.update) y técnico con un documento privado subido por el Titular.
 *
 * @return array{tenant: Tenant, owner: User, pharmacist: User, technician: User, document: File}
 */
function userFilesScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $technician = makeTenantUser($tenant, role: BaseRole::TECHNICIAN);
    $pharmacist->pharmacies()->attach($a->id);
    $technician->pharmacies()->attach($a->id);
    $document = inTenant($tenant, fn () => app(FileStorage::class)->store($technician, pdfUpload('Contrato técnico.pdf'), File::CATEGORY_DOCUMENT, $owner));

    return compact('tenant', 'owner', 'pharmacist', 'technician', 'document');
}

it('el titular sube y lista los documentos privados de un usuario', function () {
    $s = userFilesScenario();
    Sanctum::actingAs($s['owner']);

    $id = $this->post("/api/users/{$s['technician']->id}/files", ['file' => pdfUpload('Nómina.pdf')], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.original_name', 'Nómina.pdf')
        ->json('data.id');

    $this->getJson("/api/users/{$s['technician']->id}/files")->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $id);
    $path = inTenant($s['tenant'], fn () => File::query()->findOrFail($id)->path);
    expect($path)->toStartWith("tenants/{$s['tenant']->id}/users/{$s['technician']->id}/");
});

it('el propio usuario ve y descarga sus documentos, pero sin users.update no sube ni borra', function () {
    $s = userFilesScenario();
    Sanctum::actingAs($s['technician']);

    $this->getJson("/api/users/{$s['technician']->id}/files")->assertOk()->assertJsonCount(1, 'data');
    $this->getJson("/api/files/{$s['document']->id}/url")->assertOk();
    $this->post("/api/users/{$s['technician']->id}/files", ['file' => pdfUpload()], ['Accept' => 'application/json'])->assertForbidden();
    $this->deleteJson("/api/files/{$s['document']->id}")->assertForbidden();
});

it('ver a un compañero no basta: sus documentos privados exigen users.update', function () {
    $s = userFilesScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->getJson("/api/users/{$s['technician']->id}")->assertOk();
    $this->getJson("/api/users/{$s['technician']->id}/files")->assertForbidden();
    $this->getJson("/api/files/{$s['document']->id}/url")->assertForbidden();
});

it('los documentos de un usuario borrado ya no se sirven, aunque se conservan hasta la purga', function () {
    $s = userFilesScenario();
    Sanctum::actingAs($s['owner']);
    $this->deleteJson("/api/users/{$s['technician']->id}")->assertNoContent();

    $this->getJson("/api/files/{$s['document']->id}/url")->assertNotFound();
    Storage::disk('files')->assertExists($s['document']->path);
});

it('el avatar se descarga si se puede ver al usuario, pero no se borra desde /files', function () {
    $s = userFilesScenario();
    $avatar = inTenant($s['tenant'], fn () => app(FileStorage::class)->store($s['technician'], UploadedFile::fake()->image('yo.png'), File::CATEGORY_AVATAR, $s['technician']));
    Sanctum::actingAs($s['pharmacist']);

    $this->getJson("/api/files/{$avatar->id}/url")->assertOk();

    Sanctum::actingAs($s['owner']);
    $this->deleteJson("/api/files/{$avatar->id}")->assertForbidden();
    $this->getJson("/api/users/{$s['technician']->id}/files")->assertOk()->assertJsonCount(1, 'data');
});

it('aísla los documentos de usuario entre clientes', function () {
    $victim = userFilesScenario();
    $intruder = userFilesScenario();

    assertTenantIsolation($this, $intruder['owner'], $victim['document']->id, [
        'show' => '/api/files/{id}/url',
        'delete' => '/api/files/{id}',
    ]);
    $this->getJson("/api/users/{$victim['technician']->id}/files")->assertNotFound();
    $this->post("/api/users/{$victim['technician']->id}/files", ['file' => pdfUpload()], ['Accept' => 'application/json'])->assertNotFound();
});

it('quien no es Titular no ve, sube, descarga ni borra los documentos privados de un Titular', function () {
    $s = userFilesScenario();
    $ownerDocument = inTenant($s['tenant'], fn () => app(FileStorage::class)->store($s['owner'], pdfUpload('Contrato titular.pdf'), File::CATEGORY_DOCUMENT, $s['owner']));
    Sanctum::actingAs(makeTenantUser($s['tenant'], ['users.view', 'users.update', 'pharmacies.access_all'], BaseRole::TECHNICIAN));

    $this->getJson("/api/users/{$s['owner']->id}/files")->assertForbidden();
    $this->post("/api/users/{$s['owner']->id}/files", ['file' => pdfUpload()], ['Accept' => 'application/json'])->assertForbidden();
    $this->getJson("/api/files/{$ownerDocument->id}/url")->assertForbidden();
    $this->deleteJson("/api/files/{$ownerDocument->id}")->assertForbidden();

    expect(inTenant($s['tenant'], fn () => File::query()->whereKey($ownerDocument->id)->exists()))->toBeTrue();
    Storage::disk('files')->assertExists($ownerDocument->path);
});

it('un gestor autorizado borra el documento privado de un usuario: fila y fichero', function () {
    $s = userFilesScenario();
    Sanctum::actingAs(makeTenantUser($s['tenant'], ['users.view', 'users.update', 'pharmacies.access_all'], BaseRole::TECHNICIAN));

    $this->deleteJson("/api/files/{$s['document']->id}")->assertNoContent();

    expect(inTenant($s['tenant'], fn () => File::query()->whereKey($s['document']->id)->exists()))->toBeFalse();
    Storage::disk('files')->assertMissing($s['document']->path);
});
