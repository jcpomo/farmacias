<?php

declare(strict_types=1);

namespace App\Support\Audit;

use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Cambios que se guardan en audit_logs.changes (hito 6C, §3.2):
 * - {"campo": {"old": x, "new": y}} para los campos de la lista blanca;
 * - {"campo": {"redacted": true}} para los sensibles que cambian (nunca su valor);
 * - {"campo": {"added": [...], "removed": [...]}} para listas de nombres (farmacias, centros, técnicos, permisos).
 * Solo entra lo que cambia.
 */
final class AuditDiff
{
    /**
     * Recorre $fields y después $redacted; un campo sensible nunca guarda valor. Un campo que no está en ninguno de los
     * dos arrays se salta (p. ej. los sensibles de otro paso de un centro).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  list<string>  $fields
     * @param  list<string>  $redacted
     * @return array<string, array<string, mixed>>
     */
    public static function between(array $before, array $after, array $fields, array $redacted = []): array
    {
        $changes = [];

        foreach (array_values(array_unique([...$fields, ...$redacted])) as $field) {
            if (! array_key_exists($field, $before) && ! array_key_exists($field, $after)) {
                continue;
            }

            $old = self::normalize($before[$field] ?? null);
            $new = self::normalize($after[$field] ?? null);

            if ($old === $new) {
                continue;
            }

            $changes[$field] = in_array($field, $redacted, true) ? ['redacted' => true] : ['old' => $old, 'new' => $new];
        }

        return $changes;
    }

    /**
     * Compara dos listas por su clave (id o nombre de permiso) y devuelve los NOMBRES añadidos y quitados, ordenados.
     *
     * @param  array<array-key, string>  $before
     * @param  array<array-key, string>  $after
     * @return array{added: list<string>, removed: list<string>}|null
     */
    public static function lists(array $before, array $after): ?array
    {
        $added = array_values(array_diff_key($after, $before));
        $removed = array_values(array_diff_key($before, $after));

        if ($added === [] && $removed === []) {
            return null;
        }

        sort($added);
        sort($removed);

        return ['added' => $added, 'removed' => $removed];
    }

    /**
     * Fechas en ISO 8601 UTC (la misma hora en otra zona no es un cambio), enums por su valor y arrays en profundidad.
     */
    public static function normalize(mixed $value): mixed
    {
        return match (true) {
            $value instanceof DateTimeInterface => CarbonImmutable::instance($value)->utc()->toIso8601String(),
            $value instanceof BackedEnum => $value->value,
            is_array($value) => array_map(self::normalize(...), $value),
            default => $value,
        };
    }
}
