<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $fileable_type
 * @property int $fileable_id
 * @property string $category
 * @property string $disk
 * @property string $path
 * @property string $original_name
 * @property string $mime
 * @property int $size
 * @property int|null $uploaded_by
 */
class File extends Model
{
    use BelongsToTenant;

    public const CATEGORY_DOCUMENT = 'document';

    public const CATEGORY_AVATAR = 'avatar';

    /** Firma de entrega de un albarán (PNG). */
    public const CATEGORY_SIGNATURE = 'signature';

    /** Foto de un albarán. */
    public const CATEGORY_PHOTO = 'photo';

    /** Adjunto de una incidencia o de un comentario (hito 6B). */
    public const CATEGORY_ATTACHMENT = 'attachment';

    protected $fillable = ['category', 'disk', 'path', 'original_name', 'mime', 'size', 'uploaded_by'];

    protected function casts(): array
    {
        return ['size' => 'integer', 'fileable_id' => 'integer', 'uploaded_by' => 'integer'];
    }

    /**
     * Ficha dueña (Pharmacy, User, Center, Shipment, Incident o IncidentComment). Es null si la ficha está borrada: sus archivos ya no se sirven.
     *
     * @return MorphTo<Model, $this>
     */
    public function fileable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by')->withTrashed();
    }
}
