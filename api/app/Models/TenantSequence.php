<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Contador por cliente y clave (hito 5, §3.1). Hoy solo `shipments.{año}` (códigos de albarán).
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $key
 * @property int $value
 */
class TenantSequence extends Model
{
    use BelongsToTenant;

    protected $fillable = ['key'];

    protected $attributes = ['value' => 0];

    protected function casts(): array
    {
        return ['value' => 'integer'];
    }

    /**
     * Siguiente valor de la secuencia del cliente actual. Bloquea la fila (SELECT … FOR UPDATE) hasta el final de la
     * transacción que lo pide: dos altas simultáneas esperan su turno y, si la transacción se deshace, el número no se
     * consume (sin huecos ni repetidos).
     */
    public static function next(string $key): int
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('TenantSequence::next() debe llamarse dentro de DB::transaction().');
        }

        $sequence = self::query()->where('key', $key)->lockForUpdate()->first() ?? self::createLocked($key);
        $sequence->value++;
        $sequence->save();

        return $sequence->value;
    }

    /**
     * Primera vez de la clave: la fila insertada queda bloqueada por esta transacción. Si otra la crea a la vez, el índice
     * único rechaza esta inserción y se espera a la otra (en MariaDB/InnoDB un duplicado no deshace la transacción en curso).
     */
    private static function createLocked(string $key): self
    {
        try {
            return self::query()->create(['key' => $key]);
        } catch (UniqueConstraintViolationException) {
            return self::query()->where('key', $key)->lockForUpdate()->firstOrFail();
        }
    }
}
