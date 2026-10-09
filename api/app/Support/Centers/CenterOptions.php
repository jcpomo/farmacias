<?php

declare(strict_types=1);

namespace App\Support\Centers;

use InvalidArgumentException;

/**
 * Lectura de config/gesfar/center_options.php (listas slug => etiqueta del anexo del hito 4).
 */
final class CenterOptions
{
    /**
     * @return array<string, string>
     */
    public static function list(string $list): array
    {
        $options = config('gesfar.center_options.'.$list);

        if (! is_array($options)) {
            throw new InvalidArgumentException("No existe la lista de opciones de centros «{$list}».");
        }

        /** @var array<string, string> $options */
        return $options;
    }

    /**
     * @return list<string>
     */
    public static function values(string $list): array
    {
        return array_map('strval', array_keys(self::list($list)));
    }

    /**
     * Etiqueta de un slug; si no está en la lista (dato antiguo), el propio slug.
     */
    public static function label(string $list, string $value): string
    {
        return self::list($list)[$value] ?? $value;
    }

    /**
     * Catálogo para GET /centers/options (y la página pública de 4C): {lista: [{value, label}]}.
     *
     * @return array<string, list<array{value: string, label: string}>>
     */
    public static function forApi(): array
    {
        $catalog = [];

        foreach (array_keys((array) config('gesfar.center_options')) as $list) {
            $catalog[(string) $list] = array_map(
                fn (string $value): array => ['value' => $value, 'label' => self::label((string) $list, $value)],
                self::values((string) $list),
            );
        }

        return $catalog;
    }

    /**
     * Ordena un objeto cuyas claves son valores de la lista (p. ej. el horario por días) en el orden de la lista.
     *
     * @template T
     *
     * @param  array<array-key, T>  $byValue
     * @return array<string, T>
     */
    public static function orderByList(string $list, array $byValue): array
    {
        $ordered = [];

        foreach (self::values($list) as $value) {
            if (array_key_exists($value, $byValue)) {
                $ordered[$value] = $byValue[$value];
            }
        }

        return $ordered;
    }
}
