<?php

declare(strict_types=1);

namespace App\Http\Requests\Incidents;

use App\Support\Incidents\IncidentHtml;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * POST /incidents/{id}/comments (multipart): body (HTML) y attachments[] (hasta 10).
 */
class StoreIncidentCommentRequest extends FormRequest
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
        return ['body' => IncidentRules::html(IncidentRules::BODY_REQUIRED), ...IncidentRules::attachments(required: false)];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return IncidentRules::messages();
    }

    public function body(): string
    {
        return IncidentHtml::sanitize((string) $this->validated('body'));
    }

    /**
     * @return list<UploadedFile>
     */
    public function uploads(): array
    {
        return IncidentRules::uploads($this);
    }
}
