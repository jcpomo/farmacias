<?php

declare(strict_types=1);

namespace App\Http\Requests\Platform;

use App\Enums\DemoRequestStatus;
use App\Support\Billing\PlanQuantities;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StoreTenantRequest extends FormRequest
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
            'tenant.name' => ['required', 'string', 'max:255'],
            'tenant.cif' => ['nullable', 'string', 'max:20'],
            'tenant.contact_email' => ['required', 'email', 'max:255'],
            'tenant.contact_phone' => ['nullable', 'string', 'max:30'],
            'tenant.notes' => ['nullable', 'string', 'max:5000'],
            'pharmacy.name' => ['required', 'string', 'max:255'],
            'pharmacy.nif' => ['nullable', 'string', 'max:20'],
            'pharmacy.address' => ['nullable', 'string', 'max:255'],
            'pharmacy.city' => ['nullable', 'string', 'max:100'],
            'pharmacy.province' => ['nullable', 'string', 'max:100'],
            'pharmacy.zip_code' => ['nullable', 'string', 'max:10'],
            'pharmacy.phone' => ['nullable', 'string', 'max:30'],
            'owner.name' => ['required', 'string', 'max:255'],
            'owner.last_name' => ['nullable', 'string', 'max:255'],
            'owner.email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'owner.phone' => ['nullable', 'string', 'max:30'],
            ...PlanQuantities::rules('plan.'),
            'billing_mode' => ['required', 'in:trial,complimentary'],
            'demo_request_id' => ['nullable', 'integer', Rule::exists('demo_requests', 'id')->whereNot('status', DemoRequestStatus::Converted->value)],
        ];
    }
}
