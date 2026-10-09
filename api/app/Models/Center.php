<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasFiles;
use App\Support\Centers\CenterFields;
use App\Support\Tenancy\BelongsToTenant;
use Database\Factories\CenterFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Centro (residencia, centro de día o sociosanitario). Las columnas de la ficha están en CenterFields.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $nombre_centro
 * @property string $status
 * @property string|null $ciudad
 * @property string|null $provincia
 * @property int|null $plazas_autorizadas
 * @property int|null $plazas_ocupadas
 * @property int|null $numero_plantas
 * @property list<string>|null $ubicacion_farmacia
 * @property bool $consentimiento
 * @property numeric-string|null $latitude
 * @property numeric-string|null $longitude
 * @property Carbon|null $consent_at
 * @property int|null $center_invitation_id
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
class Center extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<CenterFactory> */
    use HasFactory;

    use HasFiles;
    use SoftDeletes;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PENDING = 'pending';

    public const STATUS_INACTIVE = 'inactive';

    /**
     * Solo las columnas de los 7 pasos. latitude/longitude, consent_at, center_invitation_id y created_by se asignan
     * con forceFill desde los servicios.
     */
    protected $fillable = CenterFields::COLUMNS;

    protected $attributes = ['status' => self::STATUS_ACTIVE, 'consentimiento' => false];

    protected function casts(): array
    {
        $casts = [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'consent_at' => 'datetime',
            'center_invitation_id' => 'integer',
            'created_by' => 'integer',
        ];

        foreach (CenterFields::BOOLEANS as $column) {
            $casts[$column] = 'boolean';
        }

        foreach (CenterFields::INTEGERS as $column) {
            $casts[$column] = 'integer';
        }

        foreach ([...CenterFields::LISTS, ...CenterFields::OBJECTS] as $column) {
            $casts[$column] = 'array';
        }

        return $casts;
    }

    /**
     * Farmacias que atienden el centro (al menos una).
     *
     * @return BelongsToMany<Pharmacy, $this>
     */
    public function pharmacies(): BelongsToMany
    {
        return $this->belongsToMany(Pharmacy::class, 'center_pharmacy')->withTimestamps();
    }

    /**
     * Técnicos asignados (center_user).
     *
     * @return BelongsToMany<User, $this>
     */
    public function technicians(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'center_user')->withTimestamps();
    }

    /**
     * Foto del centro: un único File de categoría avatar (FileStorage::replaceAvatar borra el anterior).
     *
     * @return MorphOne<File, $this>
     */
    public function avatar(): MorphOne
    {
        return $this->morphOne(File::class, 'fileable')->where('category', File::CATEGORY_AVATAR);
    }

    /**
     * Visibilidad (§3.2 del hito 4): sin pharmacies.access_all, los centros que atiende alguna farmacia visible (viva);
     * con centers.view_assigned_only, además, solo los asignados en center_user. El Titular tiene todos los permisos,
     * también esta restricción, y la especificación pide que vea todo: a él no se le aplica.
     * `$ignoreAssignment` omite la condición de center_user (para saber si un técnico podría ver el centro al asignarlo).
     *
     * @param  Builder<Center>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user, bool $ignoreAssignment = false): void
    {
        if (! $user->hasAllPharmacies()) {
            $query->whereHas('pharmacies', fn (Builder $pharmacies) => $pharmacies->visibleTo($user));
        }

        if (! $ignoreAssignment && ! $user->isOwner() && $user->checkPermissionTo('centers.view_assigned_only')) {
            $query->whereHas('technicians', fn (Builder $technicians) => $technicians->whereKey($user->id));
        }
    }

    /**
     * El mismo scope sobre esta fila, también si está en la papelera (lo usan la Policy, restaurar y la asignación de técnicos).
     */
    public function isVisibleTo(User $user, bool $ignoreAssignment = false): bool
    {
        return self::withTrashed()->visibleTo($user, $ignoreAssignment)->whereKey($this->id)->exists();
    }
}
