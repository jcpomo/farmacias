<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\Pharmacy;
use App\Models\User;
use App\Support\Auth\TwoFactorPolicy;
use App\Support\Billing\PlanUsage;
use App\Support\Tenancy\TenantContext;

final class SessionPayload
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly PlanUsage $usage,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user): array
    {
        $base = [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'last_name' => $user->last_name,
                'email' => $user->email,
                'is_superadmin' => $user->is_superadmin,
            ],
            // Verificación en dos pasos (hito 7, §4.1): la web obliga a configurarla si required && !enabled.
            'two_factor' => [
                'enabled' => $user->hasTwoFactorEnabled(),
                'required' => TwoFactorPolicy::required($user),
            ],
        ];

        $tenant = $user->tenant;

        if ($tenant === null) {
            return $base + ['tenant' => null, 'roles' => [], 'permissions' => [], 'pharmacies' => [], 'billing' => null];
        }

        return $this->context->runAs($tenant, function () use ($user, $tenant, $base): array {
            $user->unsetRelation('roles')->unsetRelation('permissions');
            $permissions = $user->getAllPermissions()->pluck('name')->sort()->values()->all();

            $pharmacies = in_array('pharmacies.access_all', $permissions, true)
                ? Pharmacy::query()->orderBy('name')->get()
                : $user->pharmacies()->orderBy('name')->get();

            return $base + [
                'tenant' => ['id' => $tenant->id, 'name' => $tenant->name, 'status' => $tenant->status->value],
                'roles' => $user->getRoleNames()->values()->all(),
                'permissions' => $permissions,
                'pharmacies' => $pharmacies->map(fn (Pharmacy $p) => ['id' => $p->id, 'name' => $p->name])->values()->all(),
                'billing' => [
                    'status' => $tenant->billing_status->value,
                    'trial_ends_at' => $tenant->trial_ends_at?->toIso8601String(),
                    'purge_scheduled_at' => $tenant->purge_scheduled_at?->toIso8601String(),
                    'limits' => $tenant->limits()->toArray(),
                    // Uso actual del plan (todo el cliente, no lo que ve el usuario): la web adelanta los límites.
                    'usage' => $this->usage->for($tenant)->toArray(),
                ],
            ];
        });
    }
}
