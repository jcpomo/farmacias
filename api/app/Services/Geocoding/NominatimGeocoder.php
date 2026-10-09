<?php

declare(strict_types=1);

namespace App\Services\Geocoding;

use App\Contracts\Geocoder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Nominatim (OpenStreetMap). Su política de uso pide un User-Agent que identifique la aplicación y como máximo
 * 1 petición por segundo: el limitador usa una clave fija, común a toda la aplicación.
 */
final class NominatimGeocoder implements Geocoder
{
    public const LIMITER_KEY = 'geocoder:nominatim';

    public function search(string $query): array
    {
        if (RateLimiter::attempt(self::LIMITER_KEY, 1, fn (): bool => true, 1) === false) {
            throw new GeocoderUnavailable('Se ha superado el límite de 1 petición por segundo a Nominatim.');
        }

        try {
            $response = Http::baseUrl((string) config('gesfar.geocoder.url'))
                ->withUserAgent('Gesfar/1.0 (+'.config('app.url').')')
                ->acceptJson()
                ->timeout((int) config('gesfar.geocoder.timeout'))
                ->get('/search', [
                    'q' => $query,
                    'format' => 'jsonv2',
                    'countrycodes' => 'es',
                    'accept-language' => 'es',
                    'limit' => 5,
                ]);
        } catch (ConnectionException $e) {
            throw new GeocoderUnavailable($e->getMessage(), 0, $e);
        }

        $results = $response->json();

        if ($response->failed() || ! is_array($results)) {
            throw new GeocoderUnavailable('Nominatim ha respondido '.$response->status().'.');
        }

        $places = [];

        foreach ($results as $result) {
            if (! is_array($result) || ! isset($result['display_name'], $result['lat'], $result['lon'])) {
                continue;
            }

            $places[] = [
                'label' => (string) $result['display_name'],
                'latitude' => (float) $result['lat'],
                'longitude' => (float) $result['lon'],
            ];

            if (count($places) === 5) {
                break;
            }
        }

        return $places;
    }
}
