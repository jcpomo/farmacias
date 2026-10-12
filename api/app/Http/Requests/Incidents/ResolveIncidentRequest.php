<?php

declare(strict_types=1);

namespace App\Http\Requests\Incidents;

use App\Support\Incidents\IncidentHtml;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /incidents/{id}/resolve: notas de resolución obligatorias (HTML saneado; vacío tras sanear = vacío).
 */
class ResolveIncidentRequest extends FormRequest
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
        return ['resolution_notes' => IncidentRules::html(IncidentRules::NOTES_REQUIRED)];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return IncidentRules::messages();
    }

    /**
     * Las notas no admiten menciones: se sanean sin la marca de mención (queda como texto).
     */
    public function notes(): string
    {
        return IncidentHtml::sanitizeNotes((string) $this->validated('resolution_notes'));
    }
}
