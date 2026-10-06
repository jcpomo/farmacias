<?php

declare(strict_types=1);

namespace App\Support\Api;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

final class ListQuery
{
    public static function perPage(Request $request): int
    {
        return max(1, min(100, $request->integer('per_page', 15)));
    }

    /**
     * Devuelve el parámetro de consulta solo si es un texto no vacío (ignora arrays).
     */
    public static function stringParam(Request $request, string $key): ?string
    {
        return self::cleanString($request->query($key));
    }

    /**
     * Lee un filtro `?filter[campo]=` con la misma protección que stringParam().
     */
    public static function filter(Request $request, string $field): ?string
    {
        $filters = $request->query('filter');

        return is_array($filters) ? self::cleanString($filters[$field] ?? null) : null;
    }

    private static function cleanString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * Patrón LIKE "contiene" con los comodines escapados y el término limitado a 100 caracteres.
     */
    public static function like(string $term): string
    {
        return '%'.addcslashes(mb_substr($term, 0, 100), '\\%_').'%';
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<string>  $allowed
     * @return Builder<TModel>
     */
    public static function applySort(Builder $query, Request $request, array $allowed, string $default): Builder
    {
        $sort = self::stringParam($request, 'sort') ?? $default;
        $column = ltrim($sort, '-');

        if (! in_array($column, $allowed, true)) {
            $sort = $default;
            $column = ltrim($default, '-');
        }

        return $query->orderBy($column, str_starts_with($sort, '-') ? 'desc' : 'asc');
    }
}
