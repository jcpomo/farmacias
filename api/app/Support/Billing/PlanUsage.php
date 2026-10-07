<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Closure;

final class PlanUsage
{
    /** @var array<string, Closure(): int> */
    private static array $counters = [];

    public function __construct(private readonly TenantContext $context) {}

    /**
     * Cada módulo registra cómo se cuenta su recurso. El contador se ejecuta dentro del contexto del cliente.
     *
     * @param  Closure(): int  $counter
     */
    public static function registerCounter(string $resource, Closure $counter): void
    {
        self::$counters[$resource] = $counter;
    }

    public function for(Tenant $tenant): PlanQuantities
    {
        return $this->context->runAs($tenant, function (): PlanQuantities {
            $count = fn (string $resource): int => isset(self::$counters[$resource]) ? (self::$counters[$resource])() : 0;

            return new PlanQuantities($count('pharmacies'), $count('centers'), $count('users'));
        });
    }
}
