<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Posición GPS del reparto (fase 2: app móvil). La tabla se crea vacía en el hito 5.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $shipment_id
 * @property numeric-string $lat
 * @property numeric-string $lng
 * @property numeric-string|null $accuracy
 * @property numeric-string|null $speed
 * @property Carbon $recorded_at
 */
class ShipmentLocation extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = ['lat', 'lng', 'accuracy', 'speed', 'recorded_at'];

    protected function casts(): array
    {
        return [
            'lat' => 'decimal:7',
            'lng' => 'decimal:7',
            'accuracy' => 'decimal:2',
            'speed' => 'decimal:2',
            'recorded_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Shipment, $this>
     */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }
}
