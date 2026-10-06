<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\Permissions\BaseRole;
use Laravel\Sanctum\Sanctum;

it('un usuario de cliente accede a /api/account con su cliente', function () {
    $tenant = makeTenant(['name' => 'Farmacia Norte']);
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::OWNER));

    $this->getJson('/api/account')->assertOk()
        ->assertJsonPath('data.id', $tenant->id)
        ->assertJsonPath('data.name', 'Farmacia Norte');
});

it('un super-administrador no puede usar rutas de cliente', function () {
    Sanctum::actingAs(User::factory()->superadmin()->create());

    $this->getJson('/api/account')->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
});

it('un cliente suspendido recibe TENANT_SUSPENDED aunque tenga token', function () {
    $tenant = makeTenant();
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::OWNER));
    $tenant->forceFill(['status' => 'suspended'])->save();

    $this->getJson('/api/account')->assertStatus(403)->assertJsonPath('code', 'TENANT_SUSPENDED');
});

it('un usuario desactivado recibe USER_DISABLED aunque tenga token', function () {
    $tenant = makeTenant();
    $user = makeTenantUser($tenant, role: BaseRole::OWNER);
    Sanctum::actingAs($user);
    $user->forceFill(['active' => false])->save();

    $this->getJson('/api/account')->assertStatus(403)->assertJsonPath('code', 'USER_DISABLED');
});

it('sin token y sin cabecera Accept responde 401 en JSON', function () {
    $this->get('/api/account')->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
});

it('un usuario sin cliente que no es super-administrador recibe USER_DISABLED', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->getJson('/api/account')->assertStatus(403)->assertJsonPath('code', 'USER_DISABLED');
});
