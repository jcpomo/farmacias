<?php

declare(strict_types=1);

namespace App\Http\Requests\Incidents;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * POST /incidents/{id}/attachments (multipart): attachments[] obligatorio; el máximo total lo comprueba
 * IncidentAttachments con la incidencia bloqueada.
 */
class StoreIncidentAttachmentsRequest extends FormRequest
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
        return IncidentRules::attachments(required: true);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return IncidentRules::messages();
    }

    /**
     * @return list<UploadedFile>
     */
    public function uploads(): array
    {
        return IncidentRules::uploads($this);
    }
}
