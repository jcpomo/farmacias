<?php

declare(strict_types=1);

use App\Services\Geocoding\GeocoderUnavailable;
use App\Services\Geocoding\NominatimGeocoder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(fn () => config(['gesfar.geocoder.url' => 'https://nominatim.test', 'app.url' => 'https://api.gesfar.test']));

it('consulta Nominatim con su política de uso y devuelve etiqueta y coordenadas', function () {
    Http::fake(['nominatim.test/*' => Http::response([
        ['display_name' => 'Calle Mayor, 1, Valencia, España', 'lat' => '39.4699', 'lon' => '-0.3763'],
        ['display_name' => 'Sin coordenadas'],
    ])]);

    expect(app(NominatimGeocoder::class)->search('calle mayor 1'))
        ->toBe([['label' => 'Calle Mayor, 1, Valencia, España', 'latitude' => 39.4699, 'longitude' => -0.3763]]);

    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://nominatim.test/search?')
        && $request->hasHeader('User-Agent', 'Gesfar/1.0 (+https://api.gesfar.test)')
        && $request['q'] === 'calle mayor 1'
        && $request['format'] === 'jsonv2'
        && $request['countrycodes'] === 'es'
        && $request['accept-language'] === 'es'
        && (int) $request['limit'] === 5);
});

it('lanza GeocoderUnavailable si Nominatim responde con error', function () {
    Http::fake(['nominatim.test/*' => Http::response('Servicio no disponible', 503)]);

    expect(fn () => app(NominatimGeocoder::class)->search('calle mayor 1'))->toThrow(GeocoderUnavailable::class);
});

it('respeta 1 petición por segundo hacia Nominatim', function () {
    Http::fake(['nominatim.test/*' => Http::response([])]);
    $geocoder = app(NominatimGeocoder::class);

    expect($geocoder->search('uno'))->toBe([])
        ->and(fn () => $geocoder->search('dos'))->toThrow(GeocoderUnavailable::class);
    Http::assertSentCount(1);

    $this->travel(2)->seconds();
    expect($geocoder->search('tres'))->toBe([]);
    Http::assertSentCount(2);
});
