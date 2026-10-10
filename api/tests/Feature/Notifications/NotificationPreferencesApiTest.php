<?php

declare(strict_types=1);

use App\Support\Permissions\BaseRole;
use Laravel\Sanctum\Sanctum;

it('GET devuelve todo activado por defecto y billing null para quien no es Titular', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);

    Sanctum::actingAs($owner);
    $this->getJson('/api/me/notification-preferences')->assertOk()->assertExactJson(['data' => ['shipments' => true, 'billing' => true]]);

    Sanctum::actingAs($pharmacist);
    $this->getJson('/api/me/notification-preferences')->assertOk()->assertExactJson(['data' => ['shipments' => true, 'billing' => null]]);
});

it('PUT de un Titular cambia los dos grupos y devuelve lo guardado', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    Sanctum::actingAs($owner);

    $this->putJson('/api/me/notification-preferences', ['shipments' => false, 'billing' => false])->assertOk()
        ->assertExactJson(['data' => ['shipments' => false, 'billing' => false]]);

    expect($owner->fresh()?->notification_preferences)->toEqual(['shipments' => false, 'billing' => false]);

    $this->putJson('/api/me/notification-preferences', ['shipments' => true])->assertOk()
        ->assertExactJson(['data' => ['shipments' => true, 'billing' => false]]);
});

it('PUT de quien no es Titular ignora billing, aunque no sea booleano, y conserva lo guardado', function () {
    $tenant = makeTenant();
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    Sanctum::actingAs($pharmacist);

    $this->putJson('/api/me/notification-preferences', ['shipments' => false, 'billing' => 'sí'])->assertOk()
        ->assertExactJson(['data' => ['shipments' => false, 'billing' => null]]);

    expect($pharmacist->fresh()?->notification_preferences)->toEqual(['shipments' => false, 'billing' => true]);
});

it('valida shipments obligatorio y booleano, y billing booleano para el Titular', function () {
    $tenant = makeTenant();
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::OWNER));

    $this->putJson('/api/me/notification-preferences', [])->assertStatus(422)->assertJsonValidationErrors('shipments');
    $this->putJson('/api/me/notification-preferences', ['shipments' => 'quizá'])->assertStatus(422)->assertJsonValidationErrors('shipments');
    $this->putJson('/api/me/notification-preferences', ['shipments' => true, 'billing' => null])->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonValidationErrors('billing');
});

it('cada usuario cambia solo sus preferencias', function () {
    $tenant = makeTenant();
    $ana = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $bruno = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    Sanctum::actingAs($ana);

    $this->putJson('/api/me/notification-preferences', ['shipments' => false])->assertOk();

    expect($bruno->fresh()?->notification_preferences)->toBeNull();
});
