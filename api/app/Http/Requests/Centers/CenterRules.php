<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers;

use App\Http\Requests\Centers\Steps\CenterStep1Rules;
use App\Http\Requests\Centers\Steps\CenterStep2Rules;
use App\Http\Requests\Centers\Steps\CenterStep3Rules;
use App\Http\Requests\Centers\Steps\CenterStep4Rules;
use App\Http\Requests\Centers\Steps\CenterStep5Rules;
use App\Http\Requests\Centers\Steps\CenterStep6Rules;
use App\Http\Requests\Centers\Steps\CenterStep7Rules;
use App\Http\Requests\Centers\Steps\CenterStepRules;
use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\User;
use App\Rules\TenantExists;
use App\Rules\VisibleTo;
use Illuminate\Support\Arr;
use InvalidArgumentException;

/**
 * Composición de las reglas de los 7 pasos: el alta usa todas; la edición de un paso, solo las suyas.
 */
final class CenterRules
{
    /**
     * @return array<int, CenterStepRules>
     */
    public static function steps(): array
    {
        return [
            1 => new CenterStep1Rules,
            2 => new CenterStep2Rules,
            3 => new CenterStep3Rules,
            4 => new CenterStep4Rules,
            5 => new CenterStep5Rules,
            6 => new CenterStep6Rules,
            7 => new CenterStep7Rules,
        ];
    }

    public static function step(int $step): CenterStepRules
    {
        return self::steps()[$step] ?? throw new InvalidArgumentException("Paso de centro no válido: {$step}.");
    }

    /**
     * Reglas del alta: los 7 pasos sobre el cuerpo completo (sin pharmacy_ids).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function forCreate(array $data): array
    {
        $rules = [];

        foreach (self::steps() as $step) {
            $rules = [...$rules, ...$step->rules($data)];
        }

        return $rules;
    }

    /**
     * Reglas al editar un paso suelto (sin pharmacy_ids).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function forStep(int $step, Center $center, array $input): array
    {
        return self::step($step)->rules(self::effectiveData($step, $center, $input), $center);
    }

    /**
     * Valores con los que se evalúan las condiciones al editar un paso: lo guardado de los demás pasos y lo enviado de este.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function effectiveData(int $step, Center $center, array $input): array
    {
        $fields = self::step($step)->fields();

        return [...Arr::except($center->attributesToArray(), $fields), ...Arr::only($input, $fields)];
    }

    /**
     * Columnas de los 7 pasos listas para guardar.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public static function normalizeAll(array $validated): array
    {
        $values = [];

        foreach (self::steps() as $step) {
            $values = [...$values, ...$step->normalize($validated)];
        }

        return $values;
    }

    /**
     * Farmacias que atienden el centro: al menos una, del cliente y visibles para quien guarda.
     *
     * @return array<string, mixed>
     */
    public static function pharmacyIds(User $actor, bool $required = true): array
    {
        return [
            'pharmacy_ids' => [$required ? 'required' : 'sometimes', 'list', 'min:1'],
            'pharmacy_ids.*' => ['bail', 'integer', 'distinct', new TenantExists(Pharmacy::class), new VisibleTo(Pharmacy::class, $actor)],
        ];
    }
}
