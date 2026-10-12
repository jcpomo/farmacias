<?php

declare(strict_types=1);

namespace App\Http\Requests\Incidents;

use App\Support\Incidents\IncidentHtml;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /incidents/{id}/comments/{comment}: body (HTML).
 */
class UpdateIncidentCommentRequest extends FormRequest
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
        return ['body' => IncidentRules::html(IncidentRules::BODY_REQUIRED)];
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
}
