<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Hash;

function ownerWithPharmacies(int $assigned = 1, int $others = 0): array
{
    $tenant = makeTenant(['name' => 'Farmacia Centro']);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['email' => 'owner@farmacia.com', 'password' => 'secreto123']);
    $pharmacies = inTenant($tenant, fn () => Pharmacy::factory()->count($assigned + $others)->create());
    $owner->pharmacies()->attach($pharmacies->take($assigned)->pluck('id'));

    return [$tenant, $owner, $pharmacies];
}

it('inicia sesión y devuelve token y sesión completa', function () {
    [$tenant, $owner] = ownerWithPharmacies();

    $response = $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'secreto123'])
        ->assertOk()
        ->assertJsonStructure(['data' => ['token', 'user' => ['id', 'name', 'last_name', 'email', 'is_superadmin'], 'tenant' => ['id', 'name', 'status'], 'roles', 'permissions', 'pharmacies', 'billing']])
        ->assertJsonPath('data.tenant.id', $tenant->id)
        ->assertJsonPath('data.roles', ['Titular']);

    expect($response->json('data.permissions'))->toContain('users.create', 'pharmacies.access_all')
        ->and($owner->fresh()->last_login_at)->not->toBeNull();
});

it('acepta el email con mayúsculas y espacios', function () {
    ownerWithPharmacies();

    $this->postJson('/api/auth/login', ['email' => '  OWNER@Farmacia.com ', 'password' => 'secreto123'])->assertOk();
});

it('responde INVALID_CREDENTIALS igual si el email no existe o la contraseña es incorrecta', function () {
    ownerWithPharmacies();

    $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'mala'])
        ->assertStatus(401)->assertExactJson(['message' => 'Email o contraseña incorrectos.', 'code' => 'INVALID_CREDENTIALS']);
    $this->postJson('/api/auth/login', ['email' => 'nadie@farmacia.com', 'password' => 'mala'])
        ->assertStatus(401)->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

it('rechaza usuarios desactivados', function () {
    [, $owner] = ownerWithPharmacies();
    $owner->forceFill(['active' => false])->save();

    $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'secreto123'])
        ->assertStatus(403)->assertJsonPath('code', 'USER_DISABLED');
});

it('rechaza usuarios sin cliente que no son super-administradores', function () {
    User::factory()->create(['email' => 'huerfano@farmacia.com', 'password' => 'secreto123']);

    $this->postJson('/api/auth/login', ['email' => 'huerfano@farmacia.com', 'password' => 'secreto123'])
        ->assertStatus(403)->assertJsonPath('code', 'USER_DISABLED');
});

it('rechaza usuarios de clientes suspendidos', function () {
    [$tenant] = ownerWithPharmacies();
    $tenant->forceFill(['status' => 'suspended'])->save();

    $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'secreto123'])
        ->assertStatus(403)->assertJsonPath('code', 'TENANT_SUSPENDED');
});

it('limita a 5 intentos por minuto', function () {
    ownerWithPharmacies();

    foreach (range(1, 5) as $i) {
        $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'mala']);
    }

    $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'mala'])
        ->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});

it('sin pharmacies.access_all solo devuelve las farmacias asignadas', function () {
    $tenant = makeTenant();
    $user = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['email' => 'f@farmacia.com', 'password' => 'secreto123']);
    $pharmacies = inTenant($tenant, fn () => Pharmacy::factory()->count(2)->create());
    $user->pharmacies()->attach($pharmacies->first()->id);

    $this->postJson('/api/auth/login', ['email' => 'f@farmacia.com', 'password' => 'secreto123'])
        ->assertOk()->assertJsonCount(1, 'data.pharmacies')
        ->assertJsonPath('data.pharmacies.0.id', $pharmacies->first()->id);
});

it('con pharmacies.access_all devuelve todas las farmacias del cliente', function () {
    ownerWithPharmacies(assigned: 1, others: 2);
    $other = makeTenant();
    inTenant($other, fn () => Pharmacy::factory()->count(2)->create());

    $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'secreto123'])
        ->assertOk()->assertJsonCount(3, 'data.pharmacies');
});

it('un super-administrador inicia sesión sin cliente', function () {
    User::factory()->superadmin()->create(['email' => 'admin@gesfar.es', 'password' => 'secreto123']);

    $this->postJson('/api/auth/login', ['email' => 'admin@gesfar.es', 'password' => 'secreto123'])
        ->assertOk()->assertJsonPath('data.tenant', null)->assertJsonPath('data.user.is_superadmin', true)->assertJsonPath('data.billing', null);
});

it('me devuelve la sesión y logout revoca el token', function () {
    [, $owner] = ownerWithPharmacies();
    $token = $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'secreto123'])->json('data.token');

    $this->withToken($token)->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.user.id', $owner->id);
    $this->withToken($token)->postJson('/api/auth/logout')->assertOk();

    app('auth')->forgetGuards();
    expect($owner->tokens()->count())->toBe(0);
    $this->withToken($token)->getJson('/api/auth/me')->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
});

it('comprueba un hash ficticio cuando el email no existe para igualar tiempos', function () {
    Hash::spy();

    $this->postJson('/api/auth/login', ['email' => 'nadie@farmacia.com', 'password' => 'mala'])
        ->assertStatus(401)->assertJsonPath('code', 'INVALID_CREDENTIALS');

    Hash::shouldHaveReceived('check')->once();
});

it('un email en forma de array responde 422 y no 500', function () {
    $this->postJson('/api/auth/login', ['email' => ['x'], 'password' => 'secreto123'])
        ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonValidationErrors('email');
});

it('con device_name nulo el token se llama web', function () {
    [, $owner] = ownerWithPharmacies();

    $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'secreto123', 'device_name' => null])->assertOk();

    expect($owner->tokens()->sole()->name)->toBe('web');
});

it('rechaza un token con más de 480 minutos de antigüedad', function () {
    [, $owner] = ownerWithPharmacies();
    $token = $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'secreto123'])->json('data.token');

    $this->travel(479)->minutes();
    $this->withToken($token)->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.user.id', $owner->id);

    app('auth')->forgetGuards();
    $this->travel(2)->minutes();
    $this->withToken($token)->getJson('/api/auth/me')->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
});
