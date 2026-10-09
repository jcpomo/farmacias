<?php

declare(strict_types=1);

namespace App\Support\Centers;

/**
 * Plantas de un centro: planta_baja … planta_{numero_plantas} (anexo, pasos 3 y 6).
 */
final class CenterFloors
{
    public const MAX = 10;

    /**
     * Plantas válidas para un número de plantas sobre la baja. Un valor que no es un número cuenta como 0 y se limita a 0–10.
     *
     * @return list<string>
     */
    public static function valid(mixed $numeroPlantas): array
    {
        $count = is_numeric($numeroPlantas) ? max(0, min(self::MAX, (int) $numeroPlantas)) : 0;
        $floors = ['planta_baja'];

        for ($i = 1; $i <= $count; $i++) {
            $floors[] = 'planta_'.$i;
        }

        return $floors;
    }

    /**
     * ¿Las claves recibidas son exactamente estas plantas (en cualquier orden)?
     *
     * @param  array<int, int|string>  $keys
     * @param  list<string>  $floors
     */
    public static function sameFloors(array $keys, array $floors): bool
    {
        $given = array_map('strval', $keys);
        sort($given);
        sort($floors);

        return $given === $floors;
    }

    /**
     * Objeto {planta: valor} en el orden planta_baja, planta_1 … (la BD puede devolver las claves en otro orden).
     *
     * @template T
     *
     * @param  array<array-key, T>  $byFloor
     * @return array<string, T>
     */
    public static function ordered(array $byFloor): array
    {
        $ordered = [];

        foreach (self::valid(self::MAX) as $floor) {
            if (array_key_exists($floor, $byFloor)) {
                $ordered[$floor] = $byFloor[$floor];
            }
        }

        return $ordered;
    }
}
