<?php

declare(strict_types=1);

namespace App\Services\Purge;

use App\Contracts\TenantDataPurger;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Centros del cliente (también los de la papelera) y sus pivotes. Va antes de CoreTenantPurger: los centros apuntan a
 * users (created_by), pharmacies (center_pharmacy) y tenants. Sus documentos y foto los purgan FilesPurger (filas) y
 * TenantFilesPurger (ficheros, después del commit).
 */
final class CentersPurger implements TenantDataPurger
{
    public function purge(Tenant $tenant): void
    {
        $centerIds = DB::table('centers')->where('tenant_id', $tenant->id)->pluck('id');

        DB::table('center_user')->whereIn('center_id', $centerIds)->delete();
        DB::table('center_pharmacy')->whereIn('center_id', $centerIds)->delete();
        // Invitaciones públicas (4C). Sus FK con centers son nullOnDelete en los dos sentidos: el orden no bloquea.
        DB::table('center_invitations')->where('tenant_id', $tenant->id)->delete();
        DB::table('centers')->whereIn('id', $centerIds)->delete();
    }
}
