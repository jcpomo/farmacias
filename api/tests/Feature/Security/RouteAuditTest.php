<?php

declare(strict_types=1);

use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\EnsureSubscriptionActive;
use App\Http\Middleware\EnsureTenantActive;
use App\Http\Middleware\EnsureTwoFactor;
use App\Http\Middleware\ResolveTenant;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;

const PUBLIC_API_ROUTES = [
    // Comprobación de salud de producción (hito 7, §3.4): fuera de /api, pero se audita igual.
    'up',
    'api/health',
    // Errores de la web (hito 8, §3.3): con su limitador; el token, si llega, es opcional.
    'api/client-errors',
    'api/auth/login',
    'api/auth/two-factor',
    'api/auth/forgot-password',
    'api/auth/reset-password',
    'api/public/demo-requests',
    'api/public/pricing',
    'api/public/signup',
    'api/public/center-invitations/{token}',
    'api/stripe/webhook',
];

/**
 * Rutas de cliente que no exigen suscripción (grupo tenant.billing) además de /billing: los avisos (hito 6A, §4.2).
 */
const SUBSCRIPTION_EXEMPT_ROUTES = [
    'api/notifications',
    'api/notifications/unread-count',
    'api/notifications/read-all',
    'api/notifications/{notification}/read',
    'api/notifications/{notification}',
    'api/me/notification-preferences',
];

/**
 * Rutas de la propia cuenta fuera de los grupos tenant y platform (hito 7, §4.1): sirven con el token de configuración
 * de la verificación en dos pasos y también al Super-administrador.
 */
const ACCOUNT_ROUTES = [
    'api/me/two-factor',
    'api/me/two-factor/confirm',
    'api/me/two-factor/recovery-codes',
];

/**
 * @return list<RouteDefinition>
 */
function apiRoutes(): array
{
    return array_values(array_filter(
        Route::getRoutes()->getRoutes(),
        fn (RouteDefinition $r) => str_starts_with($r->uri(), 'api/') || $r->uri() === 'up',
    ));
}

it('todas las rutas de la API exigen autenticación salvo la lista pública', function () {
    foreach (apiRoutes() as $route) {
        if (in_array($route->uri(), PUBLIC_API_ROUTES, true)) {
            continue;
        }
        expect(in_array('auth:sanctum', $route->gatherMiddleware(), true))->toBeTrue("La ruta {$route->uri()} no exige autenticación");
    }
});

it('las rutas de plataforma usan platform y el resto de rutas privadas usan tenant', function () {
    foreach (apiRoutes() as $route) {
        $uri = $route->uri();
        if (in_array($uri, PUBLIC_API_ROUTES, true) || str_starts_with($uri, 'api/auth/') || in_array($uri, ACCOUNT_ROUTES, true)) {
            continue;
        }
        $middleware = $route->gatherMiddleware();
        $expected = match (true) {
            str_starts_with($uri, 'api/platform/') => 'platform',
            $uri === 'api/billing' || str_starts_with($uri, 'api/billing/') || in_array($uri, SUBSCRIPTION_EXEMPT_ROUTES, true) => 'tenant.billing',
            default => 'tenant',
        };
        expect(in_array($expected, $middleware, true))->toBeTrue("La ruta {$uri} debería usar el middleware {$expected}");
    }
});

/**
 * @return list<string>
 */
function accessOrderViolations(RouteDefinition $route): array
{
    $declared = $route->gatherMiddleware();
    $guard = match (true) {
        in_array('tenant', $declared, true), in_array('tenant.billing', $declared, true) => ResolveTenant::class,
        in_array('platform', $declared, true) => EnsurePlatformAdmin::class,
        default => null,
    };
    if ($guard === null) {
        return [];
    }

    $uri = $route->uri();
    $sorted = array_map(fn (string $m) => explode(':', $m, 2)[0], app('router')->gatherRouteMiddleware($route));
    $required = [Authenticate::class, $guard, SubstituteBindings::class];
    if ($guard === ResolveTenant::class) {
        $required[] = EnsureTenantActive::class;
    }
    if (in_array('tenant', $declared, true)) {
        $required[] = EnsureSubscriptionActive::class;
    }

    $violations = [];
    $pos = [];
    foreach ($required as $class) {
        $found = array_search($class, $sorted, true);
        if ($found === false) {
            $violations[] = "La ruta {$uri} no incluye {$class}";
        } else {
            $pos[$class] = $found;
        }
    }
    if ($violations !== []) {
        return $violations;
    }

    foreach ([$guard, EnsureTenantActive::class, EnsureSubscriptionActive::class] as $class) {
        if (isset($pos[$class]) && $pos[$class] >= $pos[SubstituteBindings::class]) {
            $violations[] = "En {$uri} {$class} debe ir antes de SubstituteBindings";
        }
    }
    if ($pos[Authenticate::class] >= $pos[$guard]) {
        $violations[] = "En {$uri} Authenticate debe ir antes de {$guard}";
    }

    return $violations;
}

it('las rutas de cliente y plataforma resuelven el acceso antes del route binding', function () {
    $violations = [];
    $checked = 0;
    foreach (apiRoutes() as $route) {
        $v = accessOrderViolations($route);
        $violations = [...$violations, ...$v];
        if (array_intersect(['tenant', 'tenant.billing', 'platform'], $route->gatherMiddleware()) !== []) {
            $checked++;
        }
    }

    expect($violations)->toBe([])->and($checked)->toBeGreaterThan(0);
});

it('la auditoría detecta una ruta de cliente sin EnsureSubscriptionActive', function () {
    $route = Route::middleware(['auth:sanctum', 'tenant'])->get('api/__audit-test/{pharmacy}', fn () => 'x');
    $route->withoutMiddleware(EnsureSubscriptionActive::class);

    expect(accessOrderViolations($route))->not->toBe([])
        ->and(implode(' ', accessOrderViolations($route)))->toContain('EnsureSubscriptionActive');
});

/**
 * Rutas de cliente que no llevan `can:` porque solo actúan sobre el propio usuario o su cliente.
 */
const SELF_SCOPED_TENANT_ROUTES = [
    'api/account', 'api/me', 'api/me/password', 'api/me/avatar',
    // Avisos (hito 6A): cada usuario solo consulta y cambia los suyos.
    'api/notifications', 'api/notifications/unread-count', 'api/notifications/read-all',
    'api/notifications/{notification}/read', 'api/notifications/{notification}', 'api/me/notification-preferences',
];

function lacksAuthorization(RouteDefinition $route): bool
{
    $middleware = $route->gatherMiddleware();

    $isTenantRoute = in_array('tenant', $middleware, true) || in_array('tenant.billing', $middleware, true);

    if (! $isTenantRoute || in_array($route->uri(), SELF_SCOPED_TENANT_ROUTES, true)) {
        return false;
    }

    foreach ($middleware as $item) {
        if (is_string($item) && str_starts_with($item, 'can:')) {
            return false;
        }
    }

    return true;
}

it('toda ruta de cliente declara su autorización con can: (Policy o permiso)', function () {
    $missing = [];
    foreach (apiRoutes() as $route) {
        if (lacksAuthorization($route)) {
            $missing[] = implode('|', $route->methods()).' '.$route->uri();
        }
    }

    expect($missing)->toBe([]);
});

it('la auditoría detecta una ruta de cliente sin can:', function () {
    $bare = Route::middleware(['auth:sanctum', 'tenant'])->get('api/__audit-test/sin-policy', fn () => 'x');
    $authorized = Route::middleware(['auth:sanctum', 'tenant'])->get('api/__audit-test/con-policy', fn () => 'x')->can('roles.manage');

    expect(lacksAuthorization($bare))->toBeTrue()
        ->and(lacksAuthorization($authorized))->toBeFalse();
});

it('las rutas sin suscripción de la lista existen', function () {
    $uris = array_map(fn (RouteDefinition $r) => $r->uri(), apiRoutes());

    foreach (SUBSCRIPTION_EXEMPT_ROUTES as $uri) {
        expect(in_array($uri, $uris, true))->toBeTrue("No existe la ruta {$uri}");
    }
});

it('la auditoría detecta una ruta tenant.billing sin can:', function () {
    $bare = Route::middleware(['auth:sanctum', 'tenant.billing'])->get('api/__audit-test/billing-sin-policy', fn () => 'x');

    expect(lacksAuthorization($bare))->toBeTrue();
});

it('las rutas de la propia cuenta exigen sesión, cuenta activa y su limitador', function () {
    $found = [];
    foreach (apiRoutes() as $route) {
        if (! in_array($route->uri(), ACCOUNT_ROUTES, true)) {
            continue;
        }
        $found[$route->uri()] = true;
        $middleware = $route->gatherMiddleware();

        expect($middleware)->toContain('auth:sanctum')
            ->and($middleware)->toContain(EnsureTenantActive::class)
            ->and($middleware)->toContain('throttle:two-factor-manage');
    }

    expect(array_keys($found))->toEqualCanonicalizing(ACCOUNT_ROUTES);
});
it('toda ruta autenticada pasa por EnsureTwoFactor antes del route binding, salvo la sesión y la propia verificación', function () {
    $exempt = ['api/auth/me', 'api/auth/logout', ...ACCOUNT_ROUTES];
    $checked = 0;

    foreach (apiRoutes() as $route) {
        if (! in_array('auth:sanctum', $route->gatherMiddleware(), true)) {
            continue;
        }

        $sorted = array_map(fn (string $m) => explode(':', $m, 2)[0], app('router')->gatherRouteMiddleware($route));
        $position = array_search(EnsureTwoFactor::class, $sorted, true);

        if (in_array($route->uri(), $exempt, true)) {
            expect($position)->toBeFalse("La ruta {$route->uri()} no debería pasar por EnsureTwoFactor");

            continue;
        }

        expect($position)->not->toBeFalse("La ruta {$route->uri()} no pasa por EnsureTwoFactor")
            ->and($position)->toBeGreaterThan(array_search(Authenticate::class, $sorted, true))
            ->and($position)->toBeLessThan(array_search(SubstituteBindings::class, $sorted, true));
        $checked++;
    }

    expect($checked)->toBeGreaterThan(80);
});
