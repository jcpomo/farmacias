<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasFiles;
use App\Support\Centers\CenterFields;
use App\Support\Tenancy\BelongsToTenant;
use Database\Factories\CenterFactory;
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
}
