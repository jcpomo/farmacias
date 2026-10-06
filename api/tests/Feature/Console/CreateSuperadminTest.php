<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Hash;

it('crea un super-administrador con opciones', function () {
    $this->artisan('gesfar:create-superadmin', ['--email' => 'Admin@Gesfar.es', '--name' => 'Admin', '--password' => 'ClaveSegura123'])
        ->assertSuccessful();

    $user = User::query()->where('email', 'admin@gesfar.es')->firstOrFail();
    expect($user->is_superadmin)->toBeTrue()
        ->and($user->tenant_id)->toBeNull()
        ->and(Hash::check('ClaveSegura123', $user->password))->toBeTrue();
});

it('usa la configuración del entorno si no hay opciones', function () {
    config(['gesfar.app.superadmin' => ['email' => 'env@gesfar.es', 'name' => 'Env', 'password' => 'ClaveSegura123']]);

    $this->artisan('gesfar:create-superadmin')->assertSuccessful();

    expect(User::query()->where('email', 'env@gesfar.es')->exists())->toBeTrue();
});

it('pregunta los datos de forma interactiva', function () {
    config(['gesfar.app.superadmin' => ['email' => null, 'name' => null, 'password' => null]]);

    $this->artisan('gesfar:create-superadmin')
        ->expectsQuestion('Email', 'int@gesfar.es')
        ->expectsQuestion('Nombre', 'Interactivo')
        ->expectsQuestion('Contraseña (mínimo 12 caracteres)', 'ClaveSegura123')
        ->assertSuccessful();

    expect(User::query()->where('email', 'int@gesfar.es')->exists())->toBeTrue();
});

it('rechaza emails repetidos y contraseñas cortas', function () {
    User::factory()->create(['email' => 'admin@gesfar.es']);

    $this->artisan('gesfar:create-superadmin', ['--email' => 'admin@gesfar.es', '--name' => 'A', '--password' => 'ClaveSegura123'])->assertFailed();
    $this->artisan('gesfar:create-superadmin', ['--email' => 'otro@gesfar.es', '--name' => 'A', '--password' => 'corta'])->assertFailed();
});
