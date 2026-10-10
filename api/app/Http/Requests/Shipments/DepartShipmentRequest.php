<?php

declare(strict_types=1);

namespace App\Http\Requests\Shipments;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Salida. Qué temperaturas hacen falta depende de las neveras del albarán y lo decide ShipmentEvidence con la fila
 * bloqueada; aquí solo el formato y el rango físico (−30 a 60 °C).
 */
class DepartShipmentRequest extends FormRequest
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
            'occurred_at' => ['nullable', 'date'],
            'room_temp' => ['nullable', 'numeric', 'between:-30,60'],
            'cold_chain_temp' => ['nullable', 'numeric', 'between:-30,60'],
        ];
    }

    public function occurredAt(): ?string
    {
        $value = $this->validated('occurred_at');

        return is_string($value) ? $value : null;
    }

    public function roomTemp(): ?float
    {
        return $this->temperature('room_temp');
    }

    public function coldChainTemp(): ?float
    {
        return $this->temperature('cold_chain_temp');
    }

    private function temperature(string $field): ?float
    {
        $value = $this->validated($field);

        return is_numeric($value) ? (float) $value : null;
    }
}
