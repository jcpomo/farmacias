<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;

const PUBLIC_API_ROUTES = [
    'api/health',
    'api/auth/login',
    'api/auth/forgot-password',
    'api/auth/reset-password',
    'api/public/demo-requests',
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
        $expected = str_starts_with($uri, 'api/platform/') ? 'platform' : 'tenant';
        expect(in_array($expected, $middleware, true))->toBeTrue("La ruta {$uri} debería usar el middleware {$expected}");
    }
});
