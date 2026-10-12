<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Persona mencionada en la descripción (incident_comment_id null) o en un comentario. La sincroniza solo
 * IncidentMentions a partir de las marcas del HTML guardado (hito 6B, §4.2).
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $incident_id
 * @property int|null $incident_comment_id
 * @property int $user_id
 * @property Carbon|null $created_at
 */
class IncidentMention extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = ['incident_id', 'incident_comment_id', 'user_id'];

    protected function casts(): array
    {
        return ['incident_id' => 'integer', 'incident_comment_id' => 'integer', 'user_id' => 'integer'];
    }
}
