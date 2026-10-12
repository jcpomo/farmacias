<?php

declare(strict_types=1);

namespace App\Http\Requests\Incidents;

use App\Models\Center;
use App\Models\User;
use App\Rules\TenantExists;
use App\Rules\VisibleTo;
use App\Support\Api\ListQuery;
use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /incidents/mention-candidates?center_id=&search=: el centro debe ser visible (y no borrado) para quien pide.
 */
class MentionCandidatesRequest extends FormRequest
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
        ];
    }

    public function centerId(): int
    {
        return (int) $this->validated('center_id');
    }

    public function search(): ?string
    {
        return ListQuery::stringParam($this, 'search');
    }
}
