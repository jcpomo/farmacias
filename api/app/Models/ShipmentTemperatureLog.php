<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Lectura de temperatura de una nevera. is_out_of_range se calcula en el servidor al guardar (ShipmentEvidence).
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $shipment_id
 * @property string $cooler_type
 * @property numeric-string $temp_celsius
 * @property Carbon $recorded_at
 * @property bool $is_out_of_range
 * @property string $source
 * @property int|null $recorded_by
 * @property string|null $notes
 */
class ShipmentTemperatureLog extends Model
{
    use BelongsToTenant;

    public const SOURCE_MANUAL = 'manual';

    /** Reservado para sensores (fase 2). */
    public const SOURCE_SENSOR = 'sensor';

    protected $fillable = ['cooler_type', 'temp_celsius', 'recorded_at', 'is_out_of_range', 'source', 'recorded_by', 'notes'];

    protected $attributes = ['source' => self::SOURCE_MANUAL, 'is_out_of_range' => false];

    protected function casts(): array
    {
        return [
            'temp_celsius' => 'decimal:2',
            'recorded_at' => 'datetime',
            'is_out_of_range' => 'boolean',
            'recorded_by' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Shipment, $this>
     */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by')->withTrashed();
    }
}
