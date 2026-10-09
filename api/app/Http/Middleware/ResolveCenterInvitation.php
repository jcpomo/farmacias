<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\CenterInvitation;
use App\Services\Centers\CenterInvitationService;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rutas públicas de la invitación de centros: el cliente sale SOLO del token (nunca de la sesión, la URL ni el
 * cuerpo). Busca la invitación sin scope de cliente, comprueba el cliente y la invitación, y ejecuta el resto de la
 * petición (validación incluida) dentro de TenantContext::runAs($tenant).
 */
final class ResolveCenterInvitation
{
    private const ATTRIBUTE = 'centerInvitation';

    public function __construct(
        private readonly TenantContext $context,
        private readonly CenterInvitationService $invitations,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->route('token');
        $invitation = is_string($token) ? CenterInvitation::findByPlainToken($token) : null;
        $tenant = $invitation?->tenant;

        // Un cliente suspendido, cancelado o sin suscripción vigente no revela que la invitación existe.
        if ($invitation === null || $tenant === null || ! $tenant->isActive() || ! $tenant->billingAllowsAccess()) {
            throw CenterInvitationService::notFound();
        }

        $this->invitations->assertUsable($invitation);
        $request->attributes->set(self::ATTRIBUTE, $invitation);

        $response = $this->context->runAs($tenant, fn (): mixed => $next($request));
        assert($response instanceof Response);

        return $response;
    }

    public static function from(Request $request): CenterInvitation
    {
        $invitation = $request->attributes->get(self::ATTRIBUTE);

        if (! $invitation instanceof CenterInvitation) {
            throw new LogicException('La ruta no pasa por ResolveCenterInvitation.');
        }

        return $invitation;
    }
}
