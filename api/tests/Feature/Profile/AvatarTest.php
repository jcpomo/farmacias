<?php

declare(strict_types=1);

use App\Models\File;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

function avatarUser(): User
{
    return makeTenantUser(makeTenant(), role: BaseRole::OWNER);
}

/**
 * @return list<File>
 */
function avatarsOf(User $user): array
{
    return inTenant($user->tenant, fn () => $user->files()->where('category', File::CATEGORY_AVATAR)->get()->all());
}

it('sube el avatar y lo devuelve como URL firmada', function () {
    $user = avatarUser();
    Sanctum::actingAs($user);

    $url = $this->post('/api/me/avatar', ['avatar' => UploadedFile::fake()->image('yo.png', 200, 200)], ['Accept' => 'application/json'])
        ->assertOk()
        ->json('data.avatar_url');

    $avatars = avatarsOf($user);
    expect($avatars)->toHaveCount(1)
        ->and($avatars[0]->path)->toStartWith("tenants/{$user->tenant_id}/users/{$user->id}/")
        ->and($url)->toContain($avatars[0]->path);
    Storage::disk('files')->assertExists($avatars[0]->path);
});

it('un avatar nuevo sustituye al anterior y borra su fichero', function () {
    $user = avatarUser();
    Sanctum::actingAs($user);
    $this->post('/api/me/avatar', ['avatar' => UploadedFile::fake()->image('uno.png')], ['Accept' => 'application/json'])->assertOk();
    $old = avatarsOf($user)[0];

    $this->post('/api/me/avatar', ['avatar' => UploadedFile::fake()->image('dos.jpg')], ['Accept' => 'application/json'])->assertOk();

    $avatars = avatarsOf($user);
    expect($avatars)->toHaveCount(1)->and($avatars[0]->id)->not->toBe($old->id);
    Storage::disk('files')->assertMissing($old->path);
});

it('solo acepta imágenes JPG, PNG o WEBP de hasta 2 MB', function () {
    Sanctum::actingAs(avatarUser());

    $this->post('/api/me/avatar', ['avatar' => pdfUpload()], ['Accept' => 'application/json'])->assertStatus(422)
        ->assertJsonPath('errors.avatar.0', 'El avatar debe ser una imagen JPG, PNG o WEBP.');
    $this->post('/api/me/avatar', ['avatar' => UploadedFile::fake()->image('enorme.png')->size(3000)], ['Accept' => 'application/json'])->assertStatus(422)
        ->assertJsonPath('errors.avatar.0', 'La imagen no puede superar los 2 MB.');
});

it('borra el avatar y su fichero', function () {
    $user = avatarUser();
    Sanctum::actingAs($user);
    $this->post('/api/me/avatar', ['avatar' => UploadedFile::fake()->image('yo.png')], ['Accept' => 'application/json'])->assertOk();
    $path = avatarsOf($user)[0]->path;

    $this->deleteJson('/api/me/avatar')->assertOk()->assertJsonPath('data.avatar_url', null);

    expect(avatarsOf($user))->toBe([]);
    Storage::disk('files')->assertMissing($path);
});

it('el avatar aparece en el listado de usuarios', function () {
    $user = avatarUser();
    Sanctum::actingAs($user);
    $this->post('/api/me/avatar', ['avatar' => UploadedFile::fake()->image('yo.png')], ['Accept' => 'application/json'])->assertOk();

    expect($this->getJson('/api/users')->assertOk()->json('data.0.avatar_url'))->not->toBeNull();
});
