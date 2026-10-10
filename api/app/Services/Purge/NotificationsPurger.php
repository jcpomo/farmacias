<?php

declare(strict_types=1);

namespace App\Services\Purge;

use App\Contracts\TenantDataPurger;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Avisos de la campana del cliente (hito 6A, §4.4). Va antes de CoreTenantPurger: notifications.tenant_id es FK
 * restrict hacia tenants.
 */
final class NotificationsPurger implements TenantDataPurger
{
    public function purge(Tenant $tenant): void
    {
        DB::table('notifications')->where('tenant_id', $tenant->id)->delete();
    }
}
