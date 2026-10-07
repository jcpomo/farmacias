<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Exceptions\ApiException;
use App\Models\Tenant;
use App\Support\Api\ErrorCode;

final class PlanLimits
{
    private const LABELS = ['pharmacies' => 'farmacias', 'centers' => 'centros', 'users' => 'trabajadores'];

    public function __construct(private readonly PlanUsage $usage) {}

    public function assertCanAdd(Tenant $tenant, string $resource, int $count = 1): void
    {
        if ($this->usage->for($tenant)->get($resource) + $count > $tenant->limits()->get($resource)) {
            throw new ApiException(
                ErrorCode::PlanLimitReached,
                'Has alcanzado el máximo de '.self::LABELS[$resource].' de tu plan. Amplía tu plan en Mi suscripción.',
                422,
            );
        }
    }

    public function assertFits(Tenant $tenant, PlanQuantities $plan): void
    {
        $usage = $this->usage->for($tenant);
        $excess = [];

        foreach (PlanQuantities::RESOURCES as $resource) {
            if ($usage->get($resource) > $plan->get($resource)) {
                $excess[] = sprintf('%d %s (máximo %d)', $usage->get($resource), self::LABELS[$resource], $plan->get($resource));
            }
        }

        if ($excess !== []) {
            $last = array_pop($excess);
            $list = $excess === [] ? $last : implode(', ', $excess).' y '.$last;

            throw new ApiException(
                ErrorCode::PlanBelowUsage,
                "Tu uso actual supera el plan elegido: tienes {$list}. Elimina lo que sobre antes de reducir el plan.",
                422,
            );
        }
    }
}
