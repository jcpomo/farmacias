<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers;

use App\Models\Center;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Restaurar un centro de la papelera. pharmacy_ids solo se valida y se usa si al centro no le queda ninguna farmacia
 * viva; si le queda alguna, se ignora por completo.
 */
class RestoreCenterRequest extends FormRequest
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
        $center = $this->route('center');
        assert($actor instanceof User && $center instanceof Center);

        if ($center->pharmacies()->exists()) {
            return [];
        }

        return CenterRules::pharmacyIds($actor, required: false);
    }

    /**
     * @return list<int>|null
     */
    public function pharmacyIds(): ?array
    {
        $ids = $this->validated('pharmacy_ids');

        return is_array($ids) ? array_values(array_map('intval', $ids)) : null;
    }
}
