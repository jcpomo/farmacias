<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Collection;

final class TenantOwners
{
    /**
     * @return Collection<int, User>
     */
    public static function of(Tenant $tenant): Collection
    {
        return app(TenantContext::class)->runAs($tenant, fn () => User::query()
            ->inCurrentTenant()
            ->where('active', true)
            ->role(BaseRole::OWNER)
            ->get());
    }
}
