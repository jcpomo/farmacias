<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers\Steps;

use App\Models\Center;
use App\Support\Centers\CenterFloors;

/**
 * Paso 6 — Farmacia. Reglas condicionales 2 (plantas válidas del paso 3), 9 y 10. Las farmacias (pharmacy_ids) las
 * añade el FormRequest con CenterRules::pharmacyIds().
 */
final class CenterStep6Rules extends CenterStepRules
{
    public function step(): int
    {
        return 6;
    }

    public function rules(array $data, ?Center $editing = null): array
    {
        $floors = CenterFloors::valid($data['numero_plantas'] ?? null);
        $space = self::yes($data, 'tiene_espacio_farmacia');

        return [
            ...self::yesNo('tiene_espacio_farmacia'),
            ...($space ? self::multiple('ubicacion_farmacia', true, $floors) : ['ubicacion_farmacia' => self::HIDDEN]),
            'superficie_farmacia' => $space ? self::integer(0, self::SMALL_INT_MAX, false) : self::HIDDEN,
            'acceso_sanitario' => $space ? ['required', 'boolean'] : self::HIDDEN,
            'senalizado' => $space ? ['required', 'boolean'] : self::HIDDEN,
            ...self::yesNo(
                'nevera', 'estanterias', 'armario_estupefacientes', 'libro_estupefacientes', 'termometro_ambiente',
                'termometro_nevera', 'mesa_preparacion', 'ordenador', 'carros_medicacion',
            ),
            ...self::multiple('custodia'),
            ...self::multiple('sistema_distribucion'),
            ...self::yesNo('otro_almacen'),
            'donde_otro_almacen' => self::yes($data, 'otro_almacen') ? self::text(255) : self::HIDDEN,
        ];
    }
}
