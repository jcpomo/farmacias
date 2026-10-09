<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasFiles;
use App\Support\Tenancy\BelongsToTenant;
use Database\Factories\PharmacyFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $name
 * @property string|null $nif
 * @property string|null $pharmacy_number
 * @property string|null $address
 * @property string|null $city
 * @property string|null $province
 * @property string|null $zip_code
 * @property string|null $country
 * @property string|null $phone
 * @property string|null $website
 * @property string|null $iban
 * @property string|null $owner_name
 * @property string|null $owner_last_name
 * @property string|null $professional_college
 * @property string|null $collegiate_number
 * @property string|null $owner_phone
 * @property string|null $owner_email
 * @property string|null $order_manager
 * @property string|null $order_manager_phone
 * @property string|null $order_manager_email
 * @property string|null $order_manager_2
 * @property string|null $order_manager_2_phone
 * @property string|null $order_manager_2_email
 * @property string|null $robot_manager
 * @property string|null $robot_manager_phone
 * @property string|null $robot_manager_email
 * @property string|null $robot_manager_2
 * @property string|null $robot_manager_2_phone
 * @property string|null $robot_manager_2_email
 * @property string|null $current_system
 * @property bool $has_robot
 * @property bool $has_robot_space
 * @property numeric-string|float|null $robot_space_area
 * @property int|null $num_technicians
 * @property int|null $num_pharmacists
 * @property bool $has_spd_experience
 * @property int|null $num_spd_patients
 * @property array<int|string, string>|null $pharmacy_systems
 * @property bool $has_center_management_experience
 * @property int|null $users_count
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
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
            'num_technicians' => 'integer',
            'num_pharmacists' => 'integer',
            'has_spd_experience' => 'boolean',
            'num_spd_patients' => 'integer',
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

    /**
     * Centros que atiende la farmacia.
     *
     * @return BelongsToMany<Center, $this>
     */
    public function centers(): BelongsToMany
    {
        return $this->belongsToMany(Center::class, 'center_pharmacy')->withTimestamps();
    }

    /**
     * Visibilidad (§4.5 de fase 1): con pharmacies.access_all, todas las del cliente; si no, solo las asignadas.
     *
     * @param  Builder<Pharmacy>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->hasAllPharmacies()) {
            return;
        }

        $query->whereIn($this->qualifyColumn('id'), DB::table('pharmacy_user')->where('user_id', $user->id)->select('pharmacy_id'));
    }
}
