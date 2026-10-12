<?php

declare(strict_types=1);

namespace App\Http\Requests\Incidents;

use App\Models\Center;
use App\Models\User;
use App\Rules\TenantExists;
use App\Rules\VisibleTo;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * POST /incidents (multipart): centro visible y no borrado, fecha no futura, título, descripción y adjuntos.
 */
class StoreIncidentRequest extends FormRequest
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
        $actor = $this->user();
        assert($actor instanceof User);

        return [
            'center_id' => ['bail', 'required', 'integer', new TenantExists(Center::class), new VisibleTo(Center::class, $actor)],
            ...IncidentRules::incidentFields(),
            ...IncidentRules::attachments(required: false),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return IncidentRules::messages();
    }

    /**
     * @return array{center_id: int, incident_date: string, title: string, description: string}
     */
    public function incidentAttributes(): array
    {
        return ['center_id' => (int) $this->validated('center_id'), ...IncidentRules::fieldValues($this)];
    }

    /**
     * @return list<UploadedFile>
     */
    public function uploads(): array
    {
        return IncidentRules::uploads($this);
    }
}
