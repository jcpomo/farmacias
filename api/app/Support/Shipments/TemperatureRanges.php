<?php

declare(strict_types=1);

namespace App\Support\Shipments;

/**
 * Rangos de temperatura de las neveras (config/gesfar/shipments.php). Único sitio que los lee: la ficha los expone en
 * `temperature_ranges` y el PDF los pinta.
 */
final class TemperatureRanges
{
    public const ROOM = 'room';

    public const COLD_CHAIN = 'cold_chain';

    public const COOLERS = [self::ROOM, self::COLD_CHAIN];

    public const LABELS = [self::ROOM => 'Nevera de ambiente', self::COLD_CHAIN => 'Nevera de cadena de frío'];

    /**
     * Tal cual están en la configuración (enteros si lo son, para el JSON de la ficha).
     *
     * @return array<string, array{min: int|float, max: int|float}>
     */
    public static function all(): array
    {
        /** @var array<string, array{min: int|float, max: int|float}> $ranges */
        $ranges = config('gesfar.shipments.temperature_ranges');

        return $ranges;
    }

    /**
     * @return array{min: float, max: float}
     */
    public static function for(string $cooler): array
    {
        $range = self::all()[$cooler];

        return ['min' => (float) $range['min'], 'max' => (float) $range['max']];
    }

    public static function isOutOfRange(string $cooler, float $celsius): bool
    {
        $range = self::for($cooler);

        return $celsius < $range['min'] || $celsius > $range['max'];
    }

    /**
     * «15–25 °C», con coma decimal y sin ceros sobrantes.
     */
    public static function describe(string $cooler): string
    {
        $range = self::for($cooler);

        return self::number($range['min']).'–'.self::number($range['max']).' °C';
    }

    /**
     * «27,5 °C», «-1,5 °C», «26 °C»: lectura para los avisos, con el mismo formato que los rangos.
     */
    public static function formatCelsius(float $celsius): string
    {
        return self::number($celsius).' °C';
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', ''), '0'), ',');
    }
}
