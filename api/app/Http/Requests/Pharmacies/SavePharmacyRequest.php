<?php

declare(strict_types=1);

namespace App\Http\Requests\Pharmacies;

use Illuminate\Foundation\Http\FormRequest;

class SavePharmacyRequest extends FormRequest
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
        $text = ['nullable', 'string', 'max:255'];
        $phone = ['nullable', 'string', 'max:30'];
        $email = ['nullable', 'email', 'max:255'];
        $flag = ['sometimes', 'boolean'];

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'nif' => ['nullable', 'string', 'max:20'],
            'pharmacy_number' => ['nullable', 'string', 'max:50'],
            'address' => $text,
            'city' => ['nullable', 'string', 'max:100'],
            'province' => ['nullable', 'string', 'max:100'],
            'zip_code' => ['nullable', 'string', 'max:10'],
            'country' => ['nullable', 'string', 'max:100'],
            'phone' => $phone,
            'website' => $text,
            'iban' => ['nullable', 'string', 'max:34'],
            'owner_name' => $text,
            'owner_last_name' => $text,
            'professional_college' => $text,
            'collegiate_number' => ['nullable', 'string', 'max:50'],
            'owner_phone' => $phone,
            'owner_email' => $email,
            'has_robot' => $flag,
            'has_robot_space' => $flag,
            'robot_space_area' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'num_technicians' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'num_pharmacists' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'has_spd_experience' => $flag,
            'num_spd_patients' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'current_system' => $text,
            'pharmacy_systems' => ['nullable', 'array', 'max:20'],
            'pharmacy_systems.*' => ['string', 'max:100', 'distinct'],
            'has_center_management_experience' => $flag,
        ];

        foreach (['order_manager', 'order_manager_2', 'robot_manager', 'robot_manager_2'] as $prefix) {
            $rules[$prefix] = $text;
            $rules[$prefix.'_phone'] = $phone;
            $rules[$prefix.'_email'] = $email;
        }

        return $rules;
    }
}
