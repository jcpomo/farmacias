<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers\Steps;

use App\Models\Center;
use App\Support\Centers\CenterFloors;
use Closure;

/**
 * Paso 3 — Camas y Comedores. Reglas condicionales 2 y 3. Al editar el paso suelto, no deja reducir las plantas si la
 * farmacia del paso 6 está en una planta que desaparece.
 */
final class CenterStep3Rules extends CenterStepRules
{
    public function step(): int
    {
        return 3;
    }

    public function rules(array $data, ?Center $editing = null): array
    {
        $floors = CenterFloors::valid($data['numero_plantas'] ?? null);
        $numeroPlantas = self::integer(0, CenterFloors::MAX);

        if ($editing !== null) {
            $numeroPlantas[] = function (string $attribute, mixed $value, Closure $fail) use ($editing): void {
                if (array_diff($editing->ubicacion_farmacia ?? [], CenterFloors::valid($value)) !== []) {
                    $fail('Quita antes esa planta de la ubicación de la farmacia.');
                }
            };
        }

        return [
            'numero_plantas' => $numeroPlantas,
            'camas_por_planta' => ['required', 'array', function (string $attribute, mixed $value, Closure $fail) use ($floors): void {
                if (is_array($value) && ! CenterFloors::sameFloors(array_keys($value), $floors)) {
                    $fail('Indica las camas de cada planta del centro, de la planta baja a la última.');
                }
            }],
            'camas_por_planta.*' => self::integer(0, self::SMALL_INT_MAX),
            'numero_comedores' => self::integer(0, self::SMALL_INT_MAX),
            ...(self::atLeastOne($data, 'numero_comedores')
                ? self::multiple('ubicacion_comedores', true, $floors)
                : ['ubicacion_comedores' => self::HIDDEN]),
        ];
    }

    public function normalize(array $validated): array
    {
        $values = parent::normalize($validated);
        /** @var array<string, int|string> $beds */
        $beds = $validated['camas_por_planta'];
        $values['camas_por_planta'] = [];

        foreach (CenterFloors::valid($values['numero_plantas']) as $floor) {
            $values['camas_por_planta'][$floor] = (int) $beds[$floor];
        }

        return $values;
    }
}
