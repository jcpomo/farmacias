<?php

declare(strict_types=1);

namespace App\Http\Requests\Shipments;

use Illuminate\Foundation\Http\FormRequest;

class FailShipmentRequest extends FormRequest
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
        return ['reason' => ['required', 'string', 'max:500']];
    }

    public function reason(): string
    {
        return (string) $this->validated('reason');
    }
}
