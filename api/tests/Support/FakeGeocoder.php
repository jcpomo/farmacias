<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\Geocoder;
use App\Services\Geocoding\GeocoderUnavailable;

/**
 * Geocoder de las pruebas (enlazado en TestCase): nunca sale a Internet.
 */
final class FakeGeocoder implements Geocoder
{
    /** @var list<array{label: string, latitude: float, longitude: float}> */
    public array $results = [['label' => 'Calle Mayor, 1, Valencia, España', 'latitude' => 39.4699, 'longitude' => -0.3763]];

    /** Si es true, simula que el proveedor falla. */
    public bool $fail = false;

    /** @var list<string> consultas recibidas (ya normalizadas) */
    public array $queries = [];

    public function search(string $query): array
    {
        $this->queries[] = $query;

        if ($this->fail) {
            throw new GeocoderUnavailable('Fallo simulado del proveedor.');
        }

        return $this->results;
    }
}
