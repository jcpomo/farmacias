<?php

declare(strict_types=1);

use App\Support\Permissions\BaseRole;
use Laravel\Sanctum\Sanctum;

it('GET devuelve todo activado por defecto, billing null para quien no es Titular e incidents null sin incidents.view', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER);

    Sanctum::actingAs($owner);
    $this->getJson('/api/me/notification-preferences')->assertOk()->assertExactJson(['data' => ['shipments' => true, 'billing' => true, 'incidents' => true]]);

    Sanctum::actingAs($pharmacist);
    $this->getJson('/api/me/notification-preferences')->assertOk()->assertExactJson(['data' => ['shipments' => true, 'billing' => null, 'incidents' => true]]);

    Sanctum::actingAs($driver);
    $this->getJson('/api/me/notification-preferences')->assertOk()->assertExactJson(['data' => ['shipments' => true, 'billing' => null, 'incidents' => null]]);
});

it('PUT de un Titular cambia los tres grupos y conserva lo que no envía', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    Sanctum::actingAs($owner);

    $this->putJson('/api/me/notification-preferences', ['shipments' => false, 'billing' => false, 'incidents' => false])->assertOk()
        ->assertExactJson(['data' => ['shipments' => false, 'billing' => false, 'incidents' => false]]);

    expect($owner->fresh()?->notification_preferences)->toEqual(['shipments' => false, 'billing' => false, 'incidents' => false]);

    $this->putJson('/api/me/notification-preferences', ['shipments' => true])->assertOk()
        ->assertExactJson(['data' => ['shipments' => true, 'billing' => false, 'incidents' => false]]);
});

it('PUT de quien no es Titular ignora billing, aunque no sea booleano, y conserva lo guardado', function () {
    $tenant = makeTenant();
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    Sanctum::actingAs($pharmacist);

    $this->putJson('/api/me/notification-preferences', ['shipments' => false, 'billing' => 'sí', 'incidents' => false])->assertOk()
        ->assertExactJson(['data' => ['shipments' => false, 'billing' => null, 'incidents' => false]]);

    expect($pharmacist->fresh()?->notification_preferences)->toEqual(['shipments' => false, 'billing' => true, 'incidents' => false]);
});

it('PUT de quien no tiene incidents.view ignora incidents, aunque no sea booleano', function () {
    $tenant = makeTenant();
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER);
    Sanctum::actingAs($driver);

    $this->putJson('/api/me/notification-preferences', ['shipments' => false, 'incidents' => 'no'])->assertOk()
        ->assertExactJson(['data' => ['shipments' => false, 'billing' => null, 'incidents' => null]]);

    expect($driver->fresh()?->notification_preferences)->toEqual(['shipments' => false, 'billing' => true, 'incidents' => true]);
});

it('valida shipments obligatorio y booleano, billing booleano para el Titular e incidents booleano con incidents.view', function () {
    $tenant = makeTenant();
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::OWNER));

    $this->putJson('/api/me/notification-preferences', [])->assertStatus(422)->assertJsonValidationErrors('shipments');
    $this->putJson('/api/me/notification-preferences', ['shipments' => 'quizá'])->assertStatus(422)->assertJsonValidationErrors('shipments');
    $this->putJson('/api/me/notification-preferences', ['shipments' => true, 'billing' => null])->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonValidationErrors('billing');
    $this->putJson('/api/me/notification-preferences', ['shipments' => true, 'incidents' => 'quizá'])->assertStatus(422)
        ->assertJsonValidationErrors('incidents');
});

it('cada usuario cambia solo sus preferencias', function () {
    $tenant = makeTenant();
    $ana = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $bruno = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    Sanctum::actingAs($ana);

    $this->putJson('/api/me/notification-preferences', ['shipments' => false])->assertOk();

    expect($bruno->fresh()?->notification_preferences)->toBeNull();
});
