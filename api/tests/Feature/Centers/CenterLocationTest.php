<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Laravel\Sanctum\Sanctum;

/**
 * @return array{tenant: Tenant, owner: User, viewer: User, center: Center}
 */
function centerLocationScenario(): array
{
    $tenant = makeTenant();
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $viewer = makeTenantUser($tenant, ['centers.view']);
    $viewer->pharmacies()->attach($pharmacy->id);
    $center = makeCenter($tenant, [$pharmacy]);

    return compact('tenant', 'owner', 'viewer', 'center');
}

it('guarda y quita la ubicación del centro', function () {
    $s = centerLocationScenario();
    Sanctum::actingAs($s['owner']);
    $url = "/api/centers/{$s['center']->id}/location";

    $this->putJson($url, ['latitude' => 39.4699, 'longitude' => -0.3763])->assertOk()
        ->assertJsonPath('data.latitude', 39.4699)
        ->assertJsonPath('data.longitude', -0.3763);
    $this->putJson($url, ['latitude' => null, 'longitude' => null])->assertOk()
        ->assertJsonPath('data.latitude', null)
        ->assertJsonPath('data.longitude', null);
});

it('valida los rangos y que lleguen las dos coordenadas', function (array $body, array $errors) {
    $s = centerLocationScenario();
    Sanctum::actingAs($s['owner']);

    $this->putJson("/api/centers/{$s['center']->id}/location", $body)->assertStatus(422)->assertJsonValidationErrors($errors);
})->with([
    'latitud fuera de rango' => [['latitude' => 91, 'longitude' => 0], ['latitude']],
    'longitud fuera de rango' => [['latitude' => 0, 'longitude' => -181], ['longitude']],
    'falta la longitud' => [['latitude' => 10, 'longitude' => null], ['longitude']],
    'falta la latitud' => [['latitude' => null, 'longitude' => 10], ['latitude']],
    'sin cuerpo' => [[], ['latitude', 'longitude']],
    'no es un número' => [['latitude' => 'norte', 'longitude' => 1], ['latitude']],
]);

it('sin centers.update responde 403 y entre clientes 404', function () {
    $s = centerLocationScenario();
    Sanctum::actingAs($s['viewer']);
    $this->putJson("/api/centers/{$s['center']->id}/location", ['latitude' => 1, 'longitude' => 1])->assertForbidden();

    assertTenantIsolation($this, centerLocationScenario()['owner'], $s['center']->id, [
        'update' => ['/api/centers/{id}/location', ['latitude' => 1, 'longitude' => 1]],
    ]);
});
