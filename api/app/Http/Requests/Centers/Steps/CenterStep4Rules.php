<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers\Steps;

use App\Models\Center;
use App\Support\Centers\CenterFields;

/**
 * Paso 4 — Equipo. Reglas condicionales 4 a 7 y regla de filas de profesionales.
 */
final class CenterStep4Rules extends CenterStepRules
{
    public function step(): int
    {
        return 4;
    }

    public function rules(array $data, ?Center $editing = null): array
    {
        $rules = [
            ...self::contact('director'),
            ...self::contact('supervisor'),
            ...self::multiple('miembros_equipo_profesional'),
        ];

        foreach (CenterFields::PROFESSIONS as $profession => [$count, $rows]) {
            if (! self::contains($data, 'miembros_equipo_profesional', $profession)) {
                $rules[$count] = self::HIDDEN;
                $rules[$rows] = self::HIDDEN;

                continue;
            }

            // La cantidad omitida cuenta como 0; la lista debe tener exactamente esa cantidad de filas.
            $size = is_numeric($data[$count] ?? null) ? max(0, (int) $data[$count]) : 0;
            $rules[$count] = self::integer(0, 100, false);
            $rules[$rows] = [$size > 0 ? 'required' : 'nullable', 'list', 'size:'.$size];
            $rules[$rows.'.*'] = ['array:nombre,telefono,email'];
            $rules[$rows.'.*.nombre'] = self::text(255, true);
            $rules[$rows.'.*.telefono'] = self::text(30);
            $rules[$rows.'.*.email'] = ['nullable', 'email:rfc', 'max:255'];
        }

        $otherMeetings = self::is($data, 'periodicidad_reuniones', 'otras');

        return [
            ...$rules,
            'otros_profesionales_descripcion' => self::contains($data, 'miembros_equipo_profesional', 'otros') ? self::text(5000) : self::HIDDEN,
            ...self::multiple('miembros_equipo'),
            'otros_miembros' => self::contains($data, 'miembros_equipo', 'otros') ? self::text(5000) : self::HIDDEN,
            ...self::single('periodicidad_reuniones'),
            'periodicidad_otras' => $otherMeetings ? self::text(255) : self::HIDDEN,
            ...($otherMeetings ? ['dias_semana' => self::HIDDEN] : self::multiple('dias_semana', false)),
        ];
    }

    public function normalize(array $validated): array
    {
        $values = parent::normalize($validated);

        foreach (['director', 'supervisor'] as $contact) {
            /** @var array<string, mixed> $person */
            $person = $validated[$contact];
            $values[$contact] = self::row($person);
        }

        foreach (CenterFields::PROFESSIONS as $profession => [$count, $rows]) {
            if (! in_array($profession, $values['miembros_equipo_profesional'], true)) {
                $values[$count] = null;
                $values[$rows] = [];

                continue;
            }

            /** @var list<array<string, mixed>> $list */
            $list = $validated[$rows] ?? [];
            $values[$count] = (int) ($validated[$count] ?? 0);
            $values[$rows] = array_map(self::row(...), $list);
        }

        return $values;
    }

    /**
     * Director o supervisor: los tres datos obligatorios.
     *
     * @return array<string, mixed>
     */
    private static function contact(string $field): array
    {
        return [
            $field => ['required', 'array:nombre,telefono,email'],
            $field.'.nombre' => self::text(255, true),
            $field.'.telefono' => self::text(30, true),
            $field.'.email' => ['required', 'email:rfc', 'max:255'],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{nombre: mixed, telefono: mixed, email: mixed}
     */
    private static function row(array $row): array
    {
        return ['nombre' => $row['nombre'] ?? null, 'telefono' => $row['telefono'] ?? null, 'email' => $row['email'] ?? null];
    }
}
