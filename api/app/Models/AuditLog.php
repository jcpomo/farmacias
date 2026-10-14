<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Registro de auditoría (hito 6C, §3.1). Inmutable: nadie lo edita ni lo borra desde la aplicación. La limpieza por
 * antigüedad y la purga del cliente borran con consultas (AuditLog::query()->...->delete()), que no pasan por aquí.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int|null $actor_id
 * @property string $actor_name
 * @property string $event
 * @property string $subject_type
 * @property int|null $subject_id
 * @property string $subject_label
 * @property array<string, array<string, mixed>>|null $changes
 * @property string|null $ip
 * @property Carbon|null $created_at
 */
class AuditLog extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    /** Tipos de ficha: el prefijo de cada evento (pharmacy.updated → pharmacy). */
    public const SUBJECT_TYPES = ['pharmacy', 'user', 'role', 'center', 'shipment', 'incident', 'auth', 'tenant'];

    protected $fillable = ['actor_id', 'actor_name', 'event', 'subject_type', 'subject_id', 'subject_label', 'changes', 'ip'];

    protected function casts(): array
    {
        return [
            'actor_id' => 'integer',
            'subject_id' => 'integer',
            'changes' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('Los registros de auditoría no se pueden modificar.'));
        static::deleting(fn (): never => throw new LogicException('Los registros de auditoría no se pueden borrar uno a uno.'));
    }

    /**
     * Etiqueta en español del evento (config/gesfar/audit.php); si falta, el propio evento.
     */
    public static function eventLabel(string $event): string
    {
        $events = (array) config('gesfar.audit.events');
        $label = $events[$event] ?? null;

        return is_string($label) ? $label : $event;
    }
}
