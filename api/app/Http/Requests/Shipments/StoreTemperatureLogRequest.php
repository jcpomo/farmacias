<?php

declare(strict_types=1);

namespace App\Http\Requests\Shipments;

use App\Support\Shipments\TemperatureRanges;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTemperatureLogRequest extends FormRequest
{
    /**
     * La ruta ya autoriza con `can:`.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * is_out_of_range no se acepta: lo calcula el servidor.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'cooler_type' => ['required', 'string', Rule::in(TemperatureRanges::COOLERS)],
            'temp_celsius' => ['required', 'numeric', 'between:-30,60'],
            'recorded_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function cooler(): string
    {
        return (string) $this->validated('cooler_type');
    }

    public function celsius(): float
    {
        return (float) $this->validated('temp_celsius');
    }

    public function recordedAt(): ?string
    {
        $value = $this->validated('recorded_at');

        return is_string($value) ? $value : null;
    }

    public function notes(): ?string
    {
        $value = $this->validated('notes');

        return is_string($value) ? $value : null;
    }
}
