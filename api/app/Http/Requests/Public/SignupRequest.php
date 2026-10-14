<?php

declare(strict_types=1);

namespace App\Http\Requests\Public;

use App\Rules\ValidCaptcha;
use App\Support\Billing\PlanQuantities;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SignupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $owner = $this->input('owner');
        if (is_array($owner) && is_string($owner['email'] ?? null)) {
            $owner['email'] = Str::lower(trim($owner['email']));
            $this->merge(['owner' => $owner]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...PlanQuantities::rules('plan.'),
            'tenant.name' => ['required', 'string', 'max:255'],
            'tenant.cif' => ['nullable', 'string', 'max:20'],
            'pharmacy.name' => ['required', 'string', 'max:255'],
            'pharmacy.province' => ['nullable', 'string', 'max:100'],
            'pharmacy.phone' => ['nullable', 'string', 'max:30'],
            'owner.name' => ['required', 'string', 'max:255'],
            'owner.last_name' => ['nullable', 'string', 'max:255'],
            'owner.email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            'accept_terms' => ['accepted'],
            'accept_privacy' => ['accepted'],
            'website' => ['nullable', 'string', 'max:255'],
            ...ValidCaptcha::rules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...ValidCaptcha::messages(),
            'owner.email.unique' => 'Ya existe una cuenta de Gesfar con este email. Inicia sesión o recupera tu contraseña. Si trabajabas para otra farmacia, pídele que te elimine.',
        ];
    }

    /**
     * @return list<ValidCaptcha>
     */
    public function after(): array
    {
        return [new ValidCaptcha($this->input(ValidCaptcha::FIELD), $this->ip())];
    }
}
