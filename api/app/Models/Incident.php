<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasFiles;
use App\Support\Tenancy\BelongsToTenant;
use Database\Factories\IncidentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * Incidencia de un centro (hito 6B). description y resolution_notes van cifrados y ya saneados (IncidentHtml).
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $code
 * @property int $center_id
 * @property Carbon $incident_date
 * @property string $title
 * @property string $description
 * @property string $status
 * @property string|null $resolution_notes
 * @property Carbon|null $resolved_at
 * @property int|null $resolved_by
 * @property int $created_by
 * @property int $updated_by
 * @property int|null $comments_count
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Incident extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<IncidentFactory> */
    use HasFactory;

    use HasFiles;

    public const STATUS_OPEN = 'open';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUSES = [self::STATUS_OPEN, self::STATUS_IN_PROGRESS, self::STATUS_RESOLVED];

    public const STATUS_LABELS = [
        self::STATUS_OPEN => 'Abierta',
        self::STATUS_IN_PROGRESS => 'En curso',
        self::STATUS_RESOLVED => 'Resuelta',
    ];

    /** code, center_id, status, la resolución y los autores se asignan con forceFill desde los servicios. */
    protected $fillable = ['incident_date', 'title', 'description'];

    protected $attributes = ['status' => self::STATUS_OPEN];

    protected function casts(): array
    {
        return [
            'center_id' => 'integer',
            'incident_date' => 'date',
            'description' => 'encrypted',
            'resolution_notes' => 'encrypted',
            'resolved_at' => 'datetime',
            'resolved_by' => 'integer',
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }

    /**
     * También borrado (los avisos y la ficha conservan su nombre); un centro borrado oculta sus incidencias (visibleTo).
     *
     * @return BelongsTo<Center, $this>
     */
    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by')->withTrashed();
    }

    /**
     * Línea de tiempo completa (comentarios y cambios de estado), de la más antigua a la más reciente.
     *
     * @return HasMany<IncidentComment, $this>
     */
    public function timeline(): HasMany
    {
        return $this->hasMany(IncidentComment::class)->orderBy('created_at')->orderBy('id');
    }

    /**
     * Solo los comentarios. La usa el route binding con scopeBindings de /incidents/{incident}/comments/{comment}: una
     * entrada de estado no se puede editar ni borrar (404).
     *
     * @return HasMany<IncidentComment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(IncidentComment::class)
            ->where('type', IncidentComment::TYPE_COMMENT)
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

    /**
     * Adjuntos de la incidencia (no los de sus comentarios), del más antiguo al más reciente.
     *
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
     * Visibilidad (hito 6B, §3.2): con incidents.view, las incidencias de los centros que ve (Center::visibleTo, que ya
     * aplica pharmacies.access_all y centers.view_assigned_only). Center::query() excluye los centros borrados: sus
     * incidencias dejan de verse. Sin incidents.view, ninguna.
     *
     * @param  Builder<Incident>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->checkPermissionTo('incidents.view')) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereIn($this->qualifyColumn('center_id'), Center::query()->visibleTo($user)->select('centers.id'));
    }

    /**
     * El mismo scope sobre esta fila (lo usan la Policy, los destinatarios de los avisos y FilePolicy).
     */
    public function isVisibleTo(User $user): bool
    {
        return self::query()->visibleTo($user)->whereKey($this->id)->exists();
    }
}
