<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers;

use App\Models\Center;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Edición de un paso del centro: las mismas reglas que el alta, solo con los campos del paso. Las condiciones que miran
 * otros pasos usan lo guardado.
 */
class UpdateCenterStepRequest extends FormRequest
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
        $rules = CenterRules::forStep($this->step(), $this->center(), $this->all());

        if ($this->step() === 6) {
            $actor = $this->user();
            assert($actor instanceof User);
            $rules = [...$rules, ...CenterRules::pharmacyIds($actor)];
        }

        return $rules;
    }

    public function step(): int
    {
        return (int) $this->route('step');
    }

    public function center(): Center
    {
        $center = $this->route('center');
        assert($center instanceof Center);

        return $center;
    }

    /**
     * @return array<string, mixed>
     */
    public function stepAttributes(): array
    {
        return CenterRules::step($this->step())->normalize($this->validated());
    }

    /**
     * Farmacias del paso 6; null en los demás pasos.
     *
     * @return list<int>|null
     */
    public function pharmacyIds(): ?array
    {
        return $this->step() === 6 ? array_values(array_map('intval', (array) $this->validated('pharmacy_ids'))) : null;
    }
}
