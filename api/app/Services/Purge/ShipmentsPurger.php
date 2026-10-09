<?php

declare(strict_types=1);

namespace App\Services\Purge;

use App\Contracts\TenantDataPurger;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Albaranes del cliente (también los de la papelera), sus tablas hijas y las secuencias. Va el PRIMERO del tag:
 * shipment_signatures apunta a files (FilesPurger) y shipments a centers (CentersPurger), pharmacies y users
 * (CoreTenantPurger). La firma y las fotos son filas de files (FilesPurger) y sus ficheros están bajo
 * tenants/{id}, que borra TenantFilesPurger después del commit.
 */
final class ShipmentsPurger implements TenantDataPurger
{
    private const TABLES = [
        'shipment_locations',
        'shipment_signatures',
        'shipment_status_history',
        'shipment_temperature_logs',
        'shipment_items',
        'shipments',
        'tenant_sequences',
    ];

    public function purge(Tenant $tenant): void
    {
        foreach (self::TABLES as $table) {
            DB::table($table)->where('tenant_id', $tenant->id)->delete();
        }
    }
}
