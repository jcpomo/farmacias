<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Alta de un centro: el cuerpo completo de los 7 pasos (anexo del hito 4) y sus farmacias.
 */
class StoreCenterRequest extends FormRequest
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

        return [...CenterRules::forCreate($this->all()), ...CenterRules::pharmacyIds($actor)];
    }

    /**
     * @return array<string, mixed>
     */
    public function centerAttributes(): array
    {
        return CenterRules::normalizeAll($this->validated());
    }

    /**
     * @return list<int>
     */
    public function pharmacyIds(): array
    {
        return array_values(array_map('intval', (array) $this->validated('pharmacy_ids')));
    }
}
