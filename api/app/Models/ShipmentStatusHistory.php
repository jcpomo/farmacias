<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Historial de estados: una fila por transición y otra en la creación (from_status null). changed_at es cuándo se
 * registró el cambio; la hora real de la salida o la entrega va en departed_at / arrived_at del albarán.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $shipment_id
 * @property string|null $from_status
 * @property string $to_status
 * @property int|null $changed_by
 * @property string|null $reason
 * @property Carbon $changed_at
 */
class ShipmentStatusHistory extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $table = 'shipment_status_history';

    protected $fillable = ['from_status', 'to_status', 'changed_by', 'reason', 'changed_at'];

    protected function casts(): array
    {
        return ['changed_at' => 'datetime', 'changed_by' => 'integer'];
    }

    public static function record(Shipment $shipment, ?string $from, string $to, ?User $actor, ?string $reason): self
    {
        return $shipment->statusHistory()->create([
            'from_status' => $from,
            'to_status' => $to,
            'changed_by' => $actor?->id,
            'reason' => $reason,
            'changed_at' => now(),
        ]);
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
    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by')->withTrashed();
    }
}
