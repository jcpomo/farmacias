<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Sanctum\Sanctum;

/**
 * @param  list<string>  $permissions
 */
function geocodeUser(array $permissions = ['centers.update']): User
{
    return makeTenantUser(makeTenant(), $permissions);
}

it('devuelve las direcciones del proveedor para la consulta normalizada', function () {
    Sanctum::actingAs(geocodeUser());

    $this->getJson('/api/geocode?q='.urlencode('  Calle  MAYOR 1, Valencia '))->assertOk()
        ->assertJsonPath('data', [['label' => 'Calle Mayor, 1, Valencia, España', 'latitude' => 39.4699, 'longitude' => -0.3763]]);

    expect(geocoder()->queries)->toBe(['calle mayor 1, valencia']);
});

it('guarda en caché cada consulta normalizada', function () {
    Sanctum::actingAs(geocodeUser());

    $this->getJson('/api/geocode?q=Calle%20Mayor%201')->assertOk();
    $this->getJson('/api/geocode?q=calle%20%20mayor%201')->assertOk();

    expect(geocoder()->queries)->toHaveCount(1);
});

it('si el proveedor falla responde 503 y no guarda el fallo en caché', function () {
    Sanctum::actingAs(geocodeUser());
    geocoder()->fail = true;

    $this->getJson('/api/geocode?q=Calle%20Mayor%201')->assertStatus(503)
        ->assertJsonPath('code', 'GEOCODER_UNAVAILABLE')
        ->assertJsonPath('message', 'No se ha podido buscar la dirección. Coloca el punto en el mapa.');

    geocoder()->fail = false;
    $this->getJson('/api/geocode?q=Calle%20Mayor%201')->assertOk()->assertJsonCount(1, 'data');
    expect(geocoder()->queries)->toHaveCount(2);
});

it('valida la consulta y exige centers.update', function () {
    Sanctum::actingAs(geocodeUser());
    $this->getJson('/api/geocode?q=ab')->assertStatus(422)->assertJsonValidationErrors('q');
    $this->getJson('/api/geocode')->assertStatus(422)->assertJsonValidationErrors('q');

    Sanctum::actingAs(geocodeUser(['centers.view']));
    $this->getJson('/api/geocode?q=Calle%20Mayor')->assertForbidden();
});

it('limita a 30 búsquedas por minuto y usuario', function () {
    Sanctum::actingAs(geocodeUser());

    foreach (range(1, 30) as $i) {
        $this->getJson("/api/geocode?q=calle%20{$i}")->assertOk();
    }

    $this->getJson('/api/geocode?q=calle%2031')->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});
