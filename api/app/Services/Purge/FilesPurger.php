<?php

declare(strict_types=1);

namespace App\Services\Purge;

use App\Contracts\TenantDataPurger;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Borra las filas de `files` del cliente. Los ficheros del disco los borra TenantFilesPurger DESPUÉS del commit,
 * para no perderlos si la transacción de purga se deshace (Stripe falla, cambia el estado…).
 */
final class FilesPurger implements TenantDataPurger
{
    public function purge(Tenant $tenant): void
    {
        DB::table('files')->where('tenant_id', $tenant->id)->delete();
    }
}
