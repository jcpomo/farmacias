<?php

declare(strict_types=1);

namespace App\Http\Requests\Incidents;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /incidents/{id}: fecha, título y descripción (el centro no cambia).
 */
class UpdateIncidentRequest extends FormRequest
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
        return IncidentRules::incidentFields();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return IncidentRules::messages();
    }

    /**
     * @return array{incident_date: string, title: string, description: string}
     */
    public function incidentAttributes(): array
    {
        return IncidentRules::fieldValues($this);
    }
}
