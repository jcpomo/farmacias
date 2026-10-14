<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Pharmacy;
use App\Models\User;
use App\Rules\TenantExists;
use App\Rules\VisibleTo;
use App\Support\Api\ListQuery;
use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /dashboard?filter[pharmacy_id]= (hito 6C, §4): la farmacia debe ser visible y viva para quien pide (VisibleTo usa
 * Pharmacy::visibleTo, sin papelera); si no, 422 en `pharmacy_id`. Un filtro vacío o que no es texto se ignora, como en
 * los listados (ListQuery::filter).
 */
class DashboardRequest extends FormRequest
{
    /**
     * La ruta ya autoriza con `can:dashboard.view`.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * El filtro se valida (y su error se devuelve) como `pharmacy_id`. Siempre se sobrescribe: un `?pharmacy_id=` suelto
     * no cuenta como filtro.
     */
    protected function prepareForValidation(): void
    {
        $this->merge(['pharmacy_id' => ListQuery::filter($this, 'pharmacy_id')]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'pharmacy_id' => ['bail', 'nullable', new TenantExists(Pharmacy::class), new VisibleTo(Pharmacy::class, $this->actor())],
        ];
    }

    public function actor(): User
    {
        $user = $this->user();
        assert($user instanceof User);

        return $user;
    }

    public function pharmacy(): ?Pharmacy
    {
        $id = $this->validated('pharmacy_id');

        return $id === null ? null : Pharmacy::query()->findOrFail((int) $id);
    }
}
