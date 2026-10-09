<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Ubicación del centro en el mapa: las dos coordenadas, o las dos a null para quitarla.
 */
class UpdateCenterLocationRequest extends FormRequest
{
    /**
     * La ruta ya autoriza con `can:`.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'latitude' => ['present', 'nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['present', 'nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
        ];
    }

    public function coordinate(string $key): ?float
    {
        $value = $this->validated($key);

        return is_numeric($value) ? (float) $value : null;
    }
}
