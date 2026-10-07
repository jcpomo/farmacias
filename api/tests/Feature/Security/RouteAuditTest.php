<?php

declare(strict_types=1);

use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\EnsureSubscriptionActive;
use App\Http\Middleware\EnsureTenantActive;
use App\Http\Middleware\ResolveTenant;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;

const PUBLIC_API_ROUTES = [
    'api/health',
    'api/auth/login',
    'api/auth/forgot-password',
    'api/auth/reset-password',
    'api/public/demo-requests',
    'api/public/pricing',
    'api/public/signup',
];

/**
 * @return list<RouteDefinition>
 */
function apiRoutes(): array
{
    return array_values(array_filter(Route::getRoutes()->getRoutes(), fn (RouteDefinition $r) => str_starts_with($r->uri(), 'api/')));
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
        if (in_array($uri, PUBLIC_API_ROUTES, true) || str_starts_with($uri, 'api/auth/')) {
            continue;
        }
        $middleware = $route->gatherMiddleware();
        $expected = match (true) {
            str_starts_with($uri, 'api/platform/') => 'platform',
            str_starts_with($uri, 'api/billing') => 'tenant.billing',
            default => 'tenant',
        };
        expect(in_array($expected, $middleware, true))->toBeTrue("La ruta {$uri} debería usar el middleware {$expected}");
    }
});

it('las rutas de cliente y plataforma resuelven el acceso antes del route binding', function () {
    $router = app('router');
    $checked = 0;

    foreach (apiRoutes() as $route) {
        $declared = $route->gatherMiddleware();
        $guard = match (true) {
            in_array('tenant', $declared, true), in_array('tenant.billing', $declared, true) => ResolveTenant::class,
            in_array('platform', $declared, true) => EnsurePlatformAdmin::class,
            default => null,
        };
        if ($guard === null) {
            continue;
        }

        $sorted = array_map(fn (string $m) => explode(':', $m, 2)[0], $router->gatherRouteMiddleware($route));
        $bindings = array_search(SubstituteBindings::class, $sorted, true);
        $access = array_search($guard, $sorted, true);
        $auth = array_search(Authenticate::class, $sorted, true);

        expect($access)->not->toBeFalse("La ruta {$route->uri()} no incluye {$guard}")
            ->and($bindings)->not->toBeFalse("La ruta {$route->uri()} no incluye SubstituteBindings")
            ->and($auth)->not->toBeFalse("La ruta {$route->uri()} no incluye Authenticate")
            ->and($access)->toBeLessThan($bindings, "En {$route->uri()} {$guard} debe ir antes de SubstituteBindings")
            ->and($auth)->toBeLessThan($access, "En {$route->uri()} Authenticate debe ir antes de {$guard}");

        if ($guard === ResolveTenant::class) {
            expect(array_search(EnsureTenantActive::class, $sorted, true))->toBeLessThan($bindings);
        }
        if (in_array('tenant', $declared, true)) {
            expect(array_search(EnsureSubscriptionActive::class, $sorted, true))->toBeLessThan($bindings);
        }
        $checked++;
    }

    expect($checked)->toBeGreaterThan(0);
});
