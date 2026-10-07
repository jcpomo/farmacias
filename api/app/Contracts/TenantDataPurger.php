<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\Tenant;

/**
 * Cada módulo borra sus propios datos de cliente. Se registran con el tag `gesfar.purgers`;
 * los módulos con FK hacia usuarios o farmacias se registran antes que CoreTenantPurger.
 */
interface TenantDataPurger
{
    public function purge(Tenant $tenant): void;
}
