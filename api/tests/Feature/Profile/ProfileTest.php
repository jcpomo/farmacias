<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

function profileUser(): User
{
    $tenant = makeTenant();
    $user = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Diego', 'email' => 'diego@farmacia.es']);
    $user->pharmacies()->attach(inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Centro']))->id);

    return $user;
}

it('devuelve el perfil del usuario con su rol y sus farmacias', function () {
    $user = profileUser();
    Sanctum::actingAs($user);

    $this->getJson('/api/me')->assertOk()
        ->assertJsonPath('data.id', $user->id)
        ->assertJsonPath('data.role', BaseRole::DRIVER)
        ->assertJsonPath('data.pharmacies.0.name', 'Farmacia Centro')
        ->assertJsonPath('data.has_password', true);
});

it('edita sus datos pero no su email, su estado, su rol ni sus farmacias', function () {
    $user = profileUser();
    Sanctum::actingAs($user);

    $this->putJson('/api/me', [
        'name' => 'Diego Andrés',
        'phone' => '611000111',
        'city' => 'Valencia',
        'email' => 'otro@farmacia.es',
        'active' => false,
        'role' => BaseRole::OWNER,
        'pharmacy_ids' => [],
    ])->assertOk()
        ->assertJsonPath('data.name', 'Diego Andrés')
        ->assertJsonPath('data.phone', '611000111')
        ->assertJsonPath('data.email', 'diego@farmacia.es')
        ->assertJsonPath('data.active', true)
        ->assertJsonPath('data.role', BaseRole::DRIVER)
        ->assertJsonPath('data.pharmacies.0.name', 'Farmacia Centro');

    $stored = $user->fresh();
    expect($stored->email)->toBe('diego@farmacia.es')->and($stored->active)->toBeTrue();
});

it('el nombre es obligatorio', function () {
    Sanctum::actingAs(profileUser());

    $this->putJson('/api/me', ['name' => ''])->assertStatus(422)->assertJsonValidationErrors('name');
});

it('cambiar la contraseña exige la actual y cierra las demás sesiones', function () {
    $user = profileUser();
    $current = $user->createToken('web');
    $user->createToken('movil');

    $this->withToken($current->plainTextToken)->putJson('/api/me/password', [
        'current_password' => 'password',
        'password' => 'NuevaClave123',
        'password_confirmation' => 'NuevaClave123',
    ])->assertOk()->assertJsonPath('data.message', 'Contraseña actualizada. Se han cerrado tus otras sesiones.');

    expect($user->tokens()->pluck('id')->all())->toBe([$current->accessToken->id])
        ->and(Hash::check('NuevaClave123', $user->fresh()->password))->toBeTrue();
});

it('rechaza una contraseña actual incorrecta o una nueva débil', function () {
    $user = profileUser();
    Sanctum::actingAs($user);

    $this->putJson('/api/me/password', ['current_password' => 'mala', 'password' => 'NuevaClave123', 'password_confirmation' => 'NuevaClave123'])
        ->assertStatus(422)
        ->assertJsonPath('errors.current_password.0', 'La contraseña actual no es correcta.');
    $this->putJson('/api/me/password', ['current_password' => 'password', 'password' => 'corta', 'password_confirmation' => 'corta'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('password');

    expect(Hash::check('password', $user->fresh()->password))->toBeTrue();
});

it('el super-administrador no tiene perfil en este hito', function () {
    Sanctum::actingAs(User::factory()->superadmin()->create());

    $this->getJson('/api/me')->assertForbidden();
});
