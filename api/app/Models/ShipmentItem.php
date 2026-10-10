<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Línea de medicación del albarán. is_returned y return_reason los fija la devolución (forceFill).
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $shipment_id
 * @property int $position
 * @property string $name
 * @property string|null $national_code
 * @property int $quantity
 * @property string|null $batch
 * @property Carbon|null $expiry_date
 * @property bool $requires_cold_chain
 * @property bool $is_returned
 * @property string|null $return_reason
 * @property string|null $notes
 */
class ShipmentItem extends Model
{
    use BelongsToTenant;

    protected $fillable = ['position', 'name', 'national_code', 'quantity', 'batch', 'expiry_date', 'requires_cold_chain', 'notes'];

    protected $attributes = ['requires_cold_chain' => false, 'is_returned' => false];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'quantity' => 'integer',
            'expiry_date' => 'date',
            'requires_cold_chain' => 'boolean',
            'is_returned' => 'boolean',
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
