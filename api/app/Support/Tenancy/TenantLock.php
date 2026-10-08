<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use App\Models\Tenant;

/**
 * Bloquea la fila del cliente actual (SELECT … FOR UPDATE) para serializar las operaciones que dependen de contadores:
 * límites del plan, última farmacia y último Titular. Debe llamarse dentro de DB::transaction().
 */
final class TenantLock
{
    public function __construct(private readonly TenantContext $context) {}

    public function acquire(): Tenant
    {
        return Tenant::query()->whereKey($this->context->id())->lockForUpdate()->firstOrFail();
    }
}
