<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Pharmacy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Pharmacy
 */
class PharmacyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'nif' => $this->nif,
            'pharmacy_number' => $this->pharmacy_number,
            'address' => $this->address,
            'city' => $this->city,
            'province' => $this->province,
            'zip_code' => $this->zip_code,
            'country' => $this->country,
            'phone' => $this->phone,
            'website' => $this->website,
            'iban' => $this->iban,
            'owner_name' => $this->owner_name,
            'owner_last_name' => $this->owner_last_name,
            'professional_college' => $this->professional_college,
            'collegiate_number' => $this->collegiate_number,
            'owner_phone' => $this->owner_phone,
            'owner_email' => $this->owner_email,
            'order_manager' => $this->order_manager,
            'order_manager_phone' => $this->order_manager_phone,
            'order_manager_email' => $this->order_manager_email,
            'order_manager_2' => $this->order_manager_2,
            'order_manager_2_phone' => $this->order_manager_2_phone,
            'order_manager_2_email' => $this->order_manager_2_email,
            'robot_manager' => $this->robot_manager,
            'robot_manager_phone' => $this->robot_manager_phone,
            'robot_manager_email' => $this->robot_manager_email,
            'robot_manager_2' => $this->robot_manager_2,
            'robot_manager_2_phone' => $this->robot_manager_2_phone,
            'robot_manager_2_email' => $this->robot_manager_2_email,
            'has_robot' => (bool) $this->has_robot,
            'has_robot_space' => (bool) $this->has_robot_space,
            'robot_space_area' => $this->robot_space_area === null ? null : (float) $this->robot_space_area,
            'num_technicians' => $this->num_technicians,
            'num_pharmacists' => $this->num_pharmacists,
            'has_spd_experience' => (bool) $this->has_spd_experience,
            'num_spd_patients' => $this->num_spd_patients,
            'current_system' => $this->current_system,
            'pharmacy_systems' => array_values($this->pharmacy_systems ?? []),
            'has_center_management_experience' => (bool) $this->has_center_management_experience,
            'users_count' => (int) ($this->users_count ?? $this->users()->count()),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
