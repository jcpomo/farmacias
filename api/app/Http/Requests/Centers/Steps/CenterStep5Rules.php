<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers\Steps;

use App\Models\Center;
use App\Support\Centers\CenterOptions;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Paso 5 — Atención Médica. Regla condicional 8 y horario (días de dias_semana, fin > inicio).
 */
final class CenterStep5Rules extends CenterStepRules
{
    public function step(): int
    {
        return 5;
    }

    public function rules(array $data, ?Center $editing = null): array
    {
        return [
            'horario' => ['required', 'array', 'min:1', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_array($value) && array_diff(array_map('strval', array_keys($value)), CenterOptions::values('dias_semana')) !== []) {
                    $fail('El horario solo admite días de la semana.');
                }
            }],
            'horario.*' => ['required', 'array:inicio,fin'],
            'horario.*.inicio' => ['required', 'date_format:H:i'],
            'horario.*.fin' => ['required', 'date_format:H:i', function (string $attribute, mixed $value, Closure $fail) use ($data): void {
                $start = Arr::get($data, Str::beforeLast($attribute, '.').'.inicio');
                $isTime = fn (mixed $time): bool => is_string($time) && preg_match('/^\d{2}:\d{2}$/', $time) === 1;

                if ($isTime($start) && $isTime($value) && $value <= $start) {
                    $fail('La hora de fin debe ser posterior a la de inicio.');
                }
            }],
            ...self::yesNo('sistema_informatico_recetas', 'recetas_centro_salud'),
            'nombre_centro_salud' => self::yes($data, 'recetas_centro_salud') ? self::text(255, true) : self::HIDDEN,
            ...self::single('nivel_coordinacion'),
        ];
    }

    public function normalize(array $validated): array
    {
        $values = parent::normalize($validated);
        /** @var array<string, array{inicio: string, fin: string}> $schedule */
        $schedule = $validated['horario'];
        $values['horario'] = [];

        foreach (CenterOptions::orderByList('dias_semana', $schedule) as $day => $slot) {
            $values['horario'][$day] = ['inicio' => $slot['inicio'], 'fin' => $slot['fin']];
        }

        return $values;
    }
}
