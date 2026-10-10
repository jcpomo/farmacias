<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasFiles;
use App\Support\Tenancy\BelongsToTenant;
use Database\Factories\ShipmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Albarán de reparto de una farmacia a un centro (hito 5).
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $uuid
 * @property string $code
 * @property string $type
 * @property string $status
 * @property int $pharmacy_id
 * @property int|null $center_id
 * @property int|null $driver_id
 * @property array<string, mixed>|null $destination
 * @property Carbon|null $scheduled_at
 * @property Carbon|null $departed_at
 * @property Carbon|null $arrived_at
 * @property Carbon|null $completed_at
 * @property int $num_packages
 * @property int $num_containers
 * @property string|null $container_serials
 * @property bool $has_food_box
 * @property bool $has_diapers
 * @property string|null $other_products
 * @property bool $documentation_included
 * @property bool $has_room_cooler
 * @property string|null $room_cooler_serial
 * @property bool $has_cold_chain_cooler
 * @property string|null $cold_chain_cooler_serial
 * @property string|null $notes
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property int|null $items_count
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
class Shipment extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ShipmentFactory> */
    use HasFactory;

    use HasFiles;
    use SoftDeletes;

    public const TYPE_RESIDENCIA = 'residencia';

    public const TYPE_CLINICA = 'clinica';

    public const TYPE_DOMICILIO = 'domicilio';

    /** Tipos que admite la API en este hito: domicilio queda reservado (spec §1). */
    public const FORM_TYPES = [self::TYPE_RESIDENCIA, self::TYPE_CLINICA];

    public const TYPE_LABELS = [
        self::TYPE_RESIDENCIA => 'Residencia',
        self::TYPE_CLINICA => 'Clínica',
        self::TYPE_DOMICILIO => 'Domicilio',
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING = 'pending';

    public const STATUS_IN_TRANSIT = 'in_transit';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_RETURNED = 'returned';

    public const STATUS_LABELS = [
        self::STATUS_DRAFT => 'Borrador',
        self::STATUS_PENDING => 'Pendiente',
        self::STATUS_IN_TRANSIT => 'En ruta',
        self::STATUS_DELIVERED => 'Entregado',
        self::STATUS_FAILED => 'Fallido',
        self::STATUS_CANCELLED => 'Cancelado',
        self::STATUS_RETURNED => 'Devuelto',
    ];

    /** Sin cerrar: bloquean borrar su centro o su farmacia (spec §2). */
    public const OPEN_STATUSES = [self::STATUS_DRAFT, self::STATUS_PENDING, self::STATUS_IN_TRANSIT];

    /** Bloquean borrar o desactivar a su conductor (spec §2). */
    public const DRIVING_STATUSES = [self::STATUS_PENDING, self::STATUS_IN_TRANSIT];

    public const FINAL_STATUSES = [self::STATUS_DELIVERED, self::STATUS_FAILED, self::STATUS_CANCELLED, self::STATUS_RETURNED];

    /** Columnas del formulario (alta y edición). uuid, code, status, fechas de los hitos y autores: forceFill. */
    public const FORM_FIELDS = [
        'type', 'pharmacy_id', 'center_id', 'driver_id', 'scheduled_at',
        'num_packages', 'num_containers', 'container_serials', 'has_food_box', 'has_diapers', 'other_products',
        'documentation_included', 'has_room_cooler', 'room_cooler_serial', 'has_cold_chain_cooler', 'cold_chain_cooler_serial',
        'notes',
    ];

    protected $fillable = self::FORM_FIELDS;

    protected $attributes = [
        'status' => self::STATUS_DRAFT,
        'num_packages' => 0,
        'num_containers' => 0,
        'has_food_box' => false,
        'has_diapers' => false,
        'documentation_included' => false,
        'has_room_cooler' => false,
        'has_cold_chain_cooler' => false,
    ];

    protected function casts(): array
    {
        return [
            'pharmacy_id' => 'integer',
            'center_id' => 'integer',
            'driver_id' => 'integer',
            'destination' => 'array',
            'scheduled_at' => 'datetime',
            'departed_at' => 'datetime',
            'arrived_at' => 'datetime',
            'completed_at' => 'datetime',
            'num_packages' => 'integer',
            'num_containers' => 'integer',
            'has_food_box' => 'boolean',
            'has_diapers' => 'boolean',
            'documentation_included' => 'boolean',
            'has_room_cooler' => 'boolean',
            'has_cold_chain_cooler' => 'boolean',
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }

    /**
     * También borrada: los albaranes cerrados conservan su farmacia.
     *
     * @return BelongsTo<Pharmacy, $this>
     */
    public function pharmacy(): BelongsTo
    {
        return $this->belongsTo(Pharmacy::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Center, $this>
     */
    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    /**
     * @return HasMany<ShipmentItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(ShipmentItem::class)->orderBy('position')->orderBy('id');
    }

    /**
     * @return HasMany<ShipmentTemperatureLog, $this>
     */
    public function temperatureLogs(): HasMany
    {
        return $this->hasMany(ShipmentTemperatureLog::class)->orderBy('recorded_at')->orderBy('id');
    }

    /**
     * Firma de la entrega (una por albarán; la imagen es un File de categoría signature).
     *
     * @return HasOne<ShipmentSignature, $this>
     */
    public function signature(): HasOne
    {
        return $this->hasOne(ShipmentSignature::class)->where('type', ShipmentSignature::TYPE_DELIVERY);
    }

    /**
     * @return HasMany<ShipmentStatusHistory, $this>
     */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(ShipmentStatusHistory::class)->orderBy('changed_at')->orderBy('id');
    }

    /**
     * Posiciones GPS (fase 2; vacía en este hito).
     *
     * @return HasMany<ShipmentLocation, $this>
     */
    public function locations(): HasMany
    {
        return $this->hasMany(ShipmentLocation::class);
    }

    /**
     * Fotos (Files de categoría photo), de la más antigua a la más reciente.
     *
     * @return MorphMany<File, $this>
     */
    public function photos(): MorphMany
    {
        return $this->morphMany(File::class, 'fileable')
            ->where('category', File::CATEGORY_PHOTO)
            ->orderBy('created_at')
            ->orderBy('id');
    }

    /**
     * Visibilidad (hito 5, §3.4): sin pharmacies.access_all, los albaranes de las farmacias visibles; con
     * shipments.view_assigned_only (salvo el Titular, que tiene todos los permisos y lo ve todo), además, solo aquellos
     * de los que es conductor y que no son borradores.
     *
     * @param  Builder<Shipment>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->hasAllPharmacies()) {
            $query->whereIn($this->qualifyColumn('pharmacy_id'), Pharmacy::query()->visibleTo($user)->select('pharmacies.id'));
        }

        if (! $user->isOwner() && $user->checkPermissionTo('shipments.view_assigned_only')) {
            $query->where($this->qualifyColumn('driver_id'), $user->id)
                ->where($this->qualifyColumn('status'), '!=', self::STATUS_DRAFT);
        }
    }

    /**
     * El mismo scope sobre esta fila, también si está en la papelera (lo usan la Policy, restaurar y el PDF).
     */
    public function isVisibleTo(User $user): bool
    {
        return self::withTrashed()->visibleTo($user)->whereKey($this->id)->exists();
    }
}
