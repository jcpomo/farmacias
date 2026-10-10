<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;

/**
 * Aviso de la campana (hito 6A, §4.1). `type` es la clase PHP del aviso; el tipo funcional va en `data.kind`.
 * Lo crea TenantDatabaseChannel; tenant_id nunca se asigna en bloque.
 *
 * @property string $id
 * @property int $tenant_id
 * @property string $type
 * @property string $notifiable_type
 * @property int $notifiable_id
 * @property array<string, mixed> $data
 * @property Carbon|null $read_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Notification extends DatabaseNotification
{
    use BelongsToTenant;

    /**
     * DatabaseNotification no protege nada ($guarded = []): se limita a lo que construye el canal.
     */
    protected $fillable = ['id', 'type', 'data', 'read_at'];
}
