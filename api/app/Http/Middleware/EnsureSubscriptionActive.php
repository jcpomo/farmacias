<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Support\Api\ErrorCode;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSubscriptionActive
{
    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->context->tenant()->billingAllowsAccess()) {
            throw new ApiException(
                ErrorCode::SubscriptionRequired,
                'La suscripción de tu farmacia no está activa. El titular puede activarla en Mi suscripción.',
                402,
            );
        }

        return $next($request);
    }
}
