<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasFiles;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * Entrada de la línea de tiempo de una incidencia (hito 6B, §3.1): un comentario o un cambio de estado. body va cifrado
 * y saneado; lo llevan los comentarios y las resoluciones (sus notas).
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $incident_id
 * @property int $user_id
 * @property string $type
 * @property string|null $body
 * @property string|null $status_from
 * @property string|null $status_to
 * @property Carbon|null $edited_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class IncidentComment extends Model
{
    use BelongsToTenant;
    use HasFiles;

    public const TYPE_COMMENT = 'comment';

    public const TYPE_STATUS_CHANGED = 'status_changed';

    public const TYPE_RESOLVED = 'resolved';

    public const TYPE_REOPENED = 'reopened';

    /** edited_at se asigna con forceFill al editar. */
    protected $fillable = ['user_id', 'type', 'body', 'status_from', 'status_to'];

    protected function casts(): array
    {
        return [
            'incident_id' => 'integer',
            'user_id' => 'integer',
            'body' => 'encrypted',
            'edited_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Incident, $this>
     */
    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    /**
     * @return MorphMany<File, $this>
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(File::class, 'fileable')
            ->where('category', File::CATEGORY_ATTACHMENT)
            ->orderBy('created_at')
            ->orderBy('id');
    }

    /**
     * @return HasMany<IncidentMention, $this>
     */
    public function mentions(): HasMany
    {
        return $this->hasMany(IncidentMention::class);
    }
}
