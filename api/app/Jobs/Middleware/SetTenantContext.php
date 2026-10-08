<?php

declare(strict_types=1);

namespace App\Jobs\Middleware;

use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Collection;
use ReflectionObject;

/**
 * Middleware de jobs y notificaciones en cola: restaura TenantContext (y el team de Spatie) a partir del id del cliente.
 * Si el cliente ya no existe (purgado), descarta el job sin ejecutarlo.
 */
final class SetTenantContext
{
    public function __construct(public readonly int $tenantId) {}

    public function handle(object $job, Closure $next): mixed
    {
        $tenant = Tenant::query()->find($this->tenantId);

        if ($tenant === null) {
            if (method_exists($job, 'delete')) {
                $job->delete();
            }

            return null;
        }

        return app(TenantContext::class)->runAs($tenant, function () use ($job, $next): mixed {
            $this->forgetPermissionRelations($job);

            return $next($job);
        });
    }

    /**
     * Las relaciones roles/permissions que se cargaron al deserializar el job se leyeron sin team: se descartan.
     */
    private function forgetPermissionRelations(object $job): void
    {
        foreach ((new ReflectionObject($job))->getProperties() as $property) {
            if ($property->isStatic() || ! $property->isInitialized($job)) {
                continue;
            }

            $value = $property->getValue($job);
            $items = match (true) {
                $value instanceof Collection => $value->all(),
                is_array($value) => $value,
                default => [$value],
            };

            foreach ($items as $item) {
                if ($item instanceof User) {
                    $item->unsetRelation('roles')->unsetRelation('permissions');
                }
            }
        }
    }
}
