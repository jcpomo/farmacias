<?php

declare(strict_types=1);

namespace App\Http\Requests\Roles;

use App\Models\Role;
use App\Services\Roles\RoleService;
use App\Support\Permissions\BaseRole;
use App\Support\Permissions\PermissionCatalog;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveRoleRequest extends FormRequest
{
    /**
     * La ruta autoriza con `can:`. Aquí solo se corta antes de validar si el rol es el Titular,
     * para responder ROLE_PROTECTED y no un error de validación del nombre reservado.
     */
    public function authorize(): bool
    {
        $role = $this->route('role');

        if ($role instanceof Role) {
            RoleService::assertNotProtected($role);
        }

        return true;
    }

    protected function prepareForValidation(): void
    {
        $name = $this->input('name');

        if (is_string($name)) {
            $this->merge(['name' => trim($name)]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $role = $this->route('role');

        return [
            'name' => [
                'required',
                'string',
                'max:100',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && mb_strtolower($value) === mb_strtolower(BaseRole::OWNER)) {
                        $fail('El nombre Titular está reservado.');
                    }
                },
                Rule::unique('roles', 'name')
                    ->where('team_id', app(TenantContext::class)->id())
                    ->where('guard_name', PermissionCatalog::GUARD)
                    ->ignore($role instanceof Role ? $role->id : null),
            ],
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string', 'distinct', Rule::in(app(PermissionCatalog::class)->all())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.unique' => 'Ya existe un rol con ese nombre.',
            'permissions.*.in' => 'El permiso :input no existe.',
        ];
    }

    /**
     * @return list<string>
     */
    public function permissionNames(): array
    {
        return array_values(array_map('strval', (array) $this->validated('permissions', [])));
    }
}
