<?php

declare(strict_types=1);

namespace App\Services\Purge;

use App\Contracts\TenantDataPurger;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Incidencias del cliente con su línea de tiempo y sus menciones (hito 6B, §4.4). Va justo después de ShipmentsPurger
 * y antes de CentersPurger y CoreTenantPurger: incidents apunta a centers y las tres tablas a users (restrict). Los
 * adjuntos son filas de files (FilesPurger) y sus ficheros están bajo tenants/{id}, que borra TenantFilesPurger después
 * del commit. La secuencia incidents.{año} la borra ShipmentsPurger con el resto de tenant_sequences.
 */
final class IncidentsPurger implements TenantDataPurger
{
    private const TABLES = ['incident_mentions', 'incident_comments', 'incidents'];

    public function purge(Tenant $tenant): void
    {
        foreach (self::TABLES as $table) {
            DB::table($table)->where('tenant_id', $tenant->id)->delete();
        }
    }
}
