<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers\Steps;

use App\Models\Center;
use App\Support\Centers\CenterFields;
use App\Support\Centers\CenterOptions;
use Illuminate\Validation\Rule;

/**
 * Reglas de un paso del asistente de centros (anexo del hito 4). Son las mismas en el alta (cuerpo completo) y al
 * editar el paso suelto. Un campo oculto por su condición lleva `exclude`: no se valida lo que envíe el cliente y
 * normalize() lo guarda como null (escalar) o [] (lista).
 */
abstract class CenterStepRules
{
    /** Regla de un campo oculto por su condición. */
    protected const HIDDEN = ['exclude'];

    /** Máximo de una columna unsignedSmallInteger. */
    protected const SMALL_INT_MAX = 65535;

    abstract public function step(): int;

    /**
     * @param  array<string, mixed>  $data  valores con los que se evalúan las condiciones: en el alta, el cuerpo; al
     *                                      editar un paso, lo guardado de los demás pasos y lo enviado de este
     * @param  Center|null  $editing  el centro si se edita el paso suelto; null en el alta
     * @return array<string, mixed>
     */
    abstract public function rules(array $data, ?Center $editing = null): array;

    /**
     * @return list<string>
     */
    public function fields(): array
    {
        return CenterFields::STEPS[$this->step()];
    }

    /**
     * Columnas del paso listas para guardar: lo validado con su tipo, y null o [] en lo que no llegó (campos ocultos).
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public function normalize(array $validated): array
    {
        $values = [];

        foreach ($this->fields() as $field) {
            $values[$field] = self::cast($field, $validated[$field] ?? null);
        }

        return $values;
    }

    protected static function cast(string $field, mixed $value): mixed
    {
        return match (true) {
            in_array($field, CenterFields::LISTS, true) => is_array($value) ? array_values($value) : [],
            $value === null => null,
            in_array($field, CenterFields::BOOLEANS, true) => self::truthy($value),
            in_array($field, CenterFields::INTEGERS, true) => (int) $value,
            default => $value,
        };
    }

    /**
     * Elección única (radio o select) de la lista de opciones del campo.
     *
     * @return array<string, mixed>
     */
    protected static function single(string $field, bool $required = true): array
    {
        return [$field => [$required ? 'required' : 'nullable', 'string', Rule::in(self::optionsOf($field))]];
    }

    /**
     * Elección múltiple: lista de slugs sin repetir.
     *
     * @param  list<string>|null  $allowed  valores admitidos; por defecto, los de la lista de opciones del campo
     * @return array<string, mixed>
     */
    protected static function multiple(string $field, bool $required = true, ?array $allowed = null): array
    {
        return [
            $field => $required ? ['required', 'list', 'min:1'] : ['nullable', 'list'],
            $field.'.*' => ['string', 'distinct', Rule::in($allowed ?? self::optionsOf($field))],
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    protected static function yesNo(string ...$fields): array
    {
        return array_fill_keys($fields, ['required', 'boolean']);
    }

    /**
     * @return list<string>
     */
    protected static function integer(int $min, int $max, bool $required = true): array
    {
        return [$required ? 'required' : 'nullable', 'integer', 'min:'.$min, 'max:'.$max];
    }

    /**
     * @return list<string>
     */
    protected static function text(int $max, bool $required = false): array
    {
        return [$required ? 'required' : 'nullable', 'string', 'max:'.$max];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected static function is(array $data, string $field, string ...$values): bool
    {
        return in_array($data[$field] ?? null, $values, true);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected static function contains(array $data, string $field, string $value): bool
    {
        $list = $data[$field] ?? null;

        return is_array($list) && in_array($value, $list, true);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected static function yes(array $data, string $field): bool
    {
        return self::truthy($data[$field] ?? null);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected static function atLeastOne(array $data, string $field): bool
    {
        $value = $data[$field] ?? null;

        return is_numeric($value) && (int) $value >= 1;
    }

    /**
     * Los valores que admite la regla `boolean` como verdadero.
     */
    protected static function truthy(mixed $value): bool
    {
        return in_array($value, [true, 1, '1'], true);
    }

    /**
     * @return list<string>
     */
    private static function optionsOf(string $field): array
    {
        return CenterOptions::values(CenterFields::OPTION_LISTS[$field]);
    }
}
