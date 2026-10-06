<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Services\Auth\AccountAccess;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenant
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly AccountAccess $access,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Un super-administrador nunca entra en rutas de cliente.
        if (! $user instanceof User || $user->is_superadmin) {
            throw ApiException::forbidden();
        }

        if ($user->tenant === null) {
            // Usuario huérfano: mismo USER_DISABLED que en el login.
            $this->access->assertCanAccess($user);

            throw ApiException::forbidden();
        }

        $this->context->set($user->tenant);

        return $next($request);
    }
}
