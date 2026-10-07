<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\Tenant;
use App\Support\Billing\PlanQuantities;

final class TenantBillingSync
{
    public function applyLimits(Tenant $tenant, PlanQuantities $plan): void
    {
        $tenant->forceFill([
            'max_pharmacies' => $plan->pharmacies,
            'max_centers' => $plan->centers,
            'max_users' => $plan->users,
        ])->save();
    }
}
