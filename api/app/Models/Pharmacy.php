<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasFiles;
use App\Support\Tenancy\BelongsToTenant;
use Database\Factories\PharmacyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Pharmacy extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<PharmacyFactory> */
    use HasFactory;

    use HasFiles;
    use SoftDeletes;

    protected $fillable = [
        'name', 'nif', 'pharmacy_number', 'address', 'city', 'province', 'zip_code', 'country', 'phone', 'website', 'iban',
        'owner_name', 'owner_last_name', 'professional_college', 'collegiate_number', 'owner_phone', 'owner_email',
        'order_manager', 'order_manager_phone', 'order_manager_email',
        'order_manager_2', 'order_manager_2_phone', 'order_manager_2_email',
        'robot_manager', 'robot_manager_phone', 'robot_manager_email',
        'robot_manager_2', 'robot_manager_2_phone', 'robot_manager_2_email',
        'has_robot', 'has_robot_space', 'robot_space_area', 'num_technicians', 'num_pharmacists',
        'has_spd_experience', 'num_spd_patients', 'current_system', 'pharmacy_systems', 'has_center_management_experience',
    ];

    protected function casts(): array
    {
        return [
            'has_robot' => 'boolean',
            'has_robot_space' => 'boolean',
            'robot_space_area' => 'decimal:2',
            'has_spd_experience' => 'boolean',
            'pharmacy_systems' => 'array',
            'has_center_management_experience' => 'boolean',
        ];
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }
}
