<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Firma de entrega. La imagen PNG es un File de categoría signature del albarán.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $shipment_id
 * @property string $type
 * @property string $signer_name
 * @property string|null $signer_id_document
 * @property Carbon $signed_at
 * @property int $file_id
 */
class ShipmentSignature extends Model
{
    use BelongsToTenant;

    public const TYPE_DELIVERY = 'delivery';

    protected $fillable = ['type', 'signer_name', 'signer_id_document', 'signed_at', 'file_id'];

    protected function casts(): array
    {
        return ['signed_at' => 'datetime', 'file_id' => 'integer'];
    }

    /**
     * @return BelongsTo<Shipment, $this>
     */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /**
     * @return BelongsTo<File, $this>
     */
    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }
}
