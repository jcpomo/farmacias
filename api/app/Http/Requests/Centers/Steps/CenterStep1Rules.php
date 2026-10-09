<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers\Steps;

use App\Models\Center;

/**
 * Paso 1 — Datos del Centro.
 */
final class CenterStep1Rules extends CenterStepRules
{
    public function step(): int
    {
        return 1;
    }

    public function rules(array $data, ?Center $editing = null): array
    {
        return [
            'nombre_centro' => ['required', 'string', 'min:2', 'max:255'],
            ...self::single('status'),
            'direccion' => self::text(255),
            'ciudad' => self::text(255),
            'provincia' => self::text(255),
            'zip' => ['required', 'string', 'min:3', 'max:10'],
            'pais' => self::text(255),
            ...self::multiple('tipos_centro'),
            ...self::single('gestion'),
            ...self::single('titularidad'),
            'plazas_autorizadas' => self::integer(0, self::SMALL_INT_MAX),
            'media_ocupacion' => self::integer(0, self::SMALL_INT_MAX),
            'plazas_ocupadas' => self::integer(0, self::SMALL_INT_MAX),
            ...self::yesNo('actividad_sanitaria', 'deposito_medicamentos', 'servicio_farmacia'),
        ];
    }
}
