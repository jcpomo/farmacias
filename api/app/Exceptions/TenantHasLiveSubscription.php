<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

final class TenantHasLiveSubscription extends RuntimeException
{
    public function __construct(public readonly int $tenantId)
    {
        parent::__construct("El cliente {$tenantId} tiene una suscripción viva en Stripe; no se borra.");
    }
}
