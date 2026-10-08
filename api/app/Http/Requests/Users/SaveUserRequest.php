<?php

declare(strict_types=1);

namespace App\Http\Requests\Users;

use App\Models\Pharmacy;
use App\Rules\TenantExists;
use App\Support\Permissions\PermissionCatalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Alta y edición de usuarios. La disponibilidad del email (409/422) la decide UserService, no el validador.
 */
class SaveUserRequest extends FormRequest
{
    /**
     * La ruta ya autoriza con `can:`.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => Str::lower(trim($email))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'dni' => ['nullable', 'string', 'max:20'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'province' => ['nullable', 'string', 'max:100'],
            'zip_code' => ['nullable', 'string', 'max:10'],
            'role' => [
                'required',
                'string',
                Rule::exists('roles', 'name')
                    ->where('team_id', app(TenantContext::class)->id())
                    ->where('guard_name', PermissionCatalog::GUARD),
            ],
            'pharmacy_ids' => ['present', 'array'],
            'pharmacy_ids.*' => ['integer', 'distinct', new TenantExists(Pharmacy::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['role.exists' => 'El rol seleccionado no existe en tu cuenta.'];
    }

    /**
     * @return list<int>
     */
    public function pharmacyIds(): array
    {
        return array_values(array_map('intval', (array) $this->validated('pharmacy_ids', [])));
    }
}
