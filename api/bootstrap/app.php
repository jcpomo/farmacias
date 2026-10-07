<?php

use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\EnsureSubscriptionActive;
use App\Http\Middleware\EnsureTenantActive;
use App\Http\Middleware\ResolveTenant;
use App\Support\Api\ApiErrorRenderer;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn () => null);
        $middleware->alias(['platform' => EnsurePlatformAdmin::class]);
        $middleware->group('tenant', [
            ResolveTenant::class,
            EnsureTenantActive::class,
            EnsureSubscriptionActive::class,
        ]);
        // Facturación: accesible aunque la suscripción haya caducado, para poder pagar.
        $middleware->group('tenant.billing', [
            ResolveTenant::class,
            EnsureTenantActive::class,
        ]);
        // El cliente y el acceso se resuelven antes del route binding: si no, los modelos de cliente
        // se buscarían sin contexto (500) y un cliente suspendido o un usuario ajeno vería 404 en vez de 403.
        $middleware->prependToPriorityList(SubstituteBindings::class, ResolveTenant::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureTenantActive::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureSubscriptionActive::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsurePlatformAdmin::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        $exceptions->render(fn (Throwable $e, Request $request) => $request->is('api/*') ? ApiErrorRenderer::render($e) : null);
    })->create();
