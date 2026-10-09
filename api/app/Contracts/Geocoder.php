<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Services\Geocoding\GeocoderUnavailable;

/**
 * Proveedor de geocodificado (dirección → coordenadas). Real: NominatimGeocoder; pruebas: Tests\Support\FakeGeocoder.
 */
interface Geocoder
{
    /**
     * Hasta 5 resultados en España.
     *
     * @return list<array{label: string, latitude: float, longitude: float}>
     *
     * @throws GeocoderUnavailable si el proveedor falla o se supera su límite de uso
     */
    public function search(string $query): array;
}
