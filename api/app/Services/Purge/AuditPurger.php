<?php

declare(strict_types=1);

namespace App\Services\Purge;

use App\Contracts\TenantDataPurger;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Registro de auditoría del cliente (hito 6C, §3.5). Va justo antes de CoreTenantPurger: audit_logs.tenant_id es FK
 * restrict hacia tenants y actor_id apunta a users. Borra con una consulta y no registra nada.
 */
final class AuditPurger implements TenantDataPurger
{
    public function purge(Tenant $tenant): void
    {
        DB::table('audit_logs')->where('tenant_id', $tenant->id)->delete();
    }
}
