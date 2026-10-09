<?php

declare(strict_types=1);

namespace App\Services\Geocoding;

use App\Contracts\Geocoder;
use App\Exceptions\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Support\Facades\Cache;

/**
 * Búsqueda de direcciones para el mapa del centro: caché por consulta normalizada y 503 si el proveedor no responde.
 */
final class GeocodeSearch
{
    public function __construct(private readonly Geocoder $geocoder) {}

    /**
     * @return list<array{label: string, latitude: float, longitude: float}>
     */
    public function search(string $query): array
    {
        $normalized = self::normalize($query);

        try {
            // Un fallo lanza excepción y no se guarda en caché.
            /** @var list<array{label: string, latitude: float, longitude: float}> $results */
            $results = Cache::remember(
                'geocode:'.sha1($normalized),
                now()->addDays((int) config('gesfar.geocoder.cache_days')),
                fn (): array => $this->geocoder->search($normalized),
            );
        } catch (GeocoderUnavailable) {
            throw new ApiException(
                ErrorCode::GeocoderUnavailable,
                'No se ha podido buscar la dirección. Coloca el punto en el mapa.',
                503,
            );
        }

        return $results;
    }

    /**
     * Minúsculas, sin espacios al principio ni al final y con los espacios repetidos reducidos a uno.
     */
    public static function normalize(string $query): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $query)));
    }
}
