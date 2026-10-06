<?php

declare(strict_types=1);

namespace App\Services\Platform;

use App\Enums\TenantStatus;
use App\Exceptions\ApiException;
use App\Models\Tenant;
use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;

final class TenantLifecycleService
{
    public function suspend(Tenant $tenant): Tenant
    {
        $this->assertFrom($tenant, [TenantStatus::Active], 'Solo se puede suspender un cliente activo.');
        $tenant->forceFill(['status' => TenantStatus::Suspended, 'suspended_at' => now()])->save();
        $this->revokeTokens($tenant);

        return $tenant;
    }

    public function reactivate(Tenant $tenant): Tenant
    {
        $this->assertFrom($tenant, [TenantStatus::Suspended, TenantStatus::Cancelled], 'El cliente ya está activo.');
        $tenant->forceFill(['status' => TenantStatus::Active, 'suspended_at' => null, 'cancelled_at' => null])->save();

        return $tenant;
    }

    public function cancel(Tenant $tenant): Tenant
    {
        $this->assertFrom($tenant, [TenantStatus::Active, TenantStatus::Suspended], 'El cliente ya está dado de baja.');
        $tenant->forceFill(['status' => TenantStatus::Cancelled, 'cancelled_at' => now()])->save();
        $this->revokeTokens($tenant);

        return $tenant;
    }

    /**
     * @param  list<TenantStatus>  $allowed
     */
    private function assertFrom(Tenant $tenant, array $allowed, string $message): void
    {
        if (! in_array($tenant->status, $allowed, true)) {
            throw ApiException::invalidTransition($message);
        }
    }

    private function revokeTokens(Tenant $tenant): void
    {
        PersonalAccessToken::query()
            ->where('tokenable_type', (new User)->getMorphClass())
            ->whereIn('tokenable_id', User::query()->where('tenant_id', $tenant->id)->select('id'))
            ->delete();
    }
}
