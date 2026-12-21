<?php

use App\Exceptions\ApiException;
use App\Http\Controllers\HealthController;
use App\Http\Middleware\EnsureCaptchaConfigured;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\EnsureSubscriptionActive;
use App\Http\Middleware\EnsureTenantActive;
use App\Http\Middleware\EnsureTwoFactor;
use App\Http\Middleware\ResolveTenant;
use App\Services\Monitoring\ErrorReporter;
use App\Support\Api\ApiErrorRenderer;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        // Comprobación de salud propia (hito 7, §3.4) en lugar de `health: '/up'` de Laravel: fuera de /api, sin el grupo
        // web (ni sesión ni cookies) y con su limitador. La usan el healthcheck de Docker y, cuando exista, la aplicación
        // de monitorización propia.
        then: function (): void {
            Route::get('/up', HealthController::class)->middleware('throttle:health');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Detrás de Traefik (hito 7, §3.3): los proxies de confianza salen de config/trustedproxy.php (TRUSTED_PROXIES).
        // Sin ellos, los limitadores verían la IP del proxy.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO);
        $middleware->preventRequestsDuringMaintenance(except: ['/up']);
        $middleware->redirectGuestsTo(fn () => null);
        // Formularios públicos con Turnstile (hito 7, §4.2): sin secreto fuera de local/testing, 500.
        $middleware->alias(['captcha' => EnsureCaptchaConfigured::class]);
        // EnsureTwoFactor (hito 7, §4.1): el token de solo configuración de la verificación en dos pasos no entra aquí.
        $middleware->group('tenant', [
            ResolveTenant::class,
            EnsureTenantActive::class,
            EnsureTwoFactor::class,
            EnsureSubscriptionActive::class,
        ]);
        // Facturación: accesible aunque la suscripción haya caducado, para poder pagar.
        $middleware->group('tenant.billing', [
            ResolveTenant::class,
            EnsureTenantActive::class,
            EnsureTwoFactor::class,
        ]);
        // Plataforma: grupo (antes alias de EnsurePlatformAdmin) para añadir EnsureTwoFactor.
        $middleware->group('platform', [
            EnsurePlatformAdmin::class,
            EnsureTwoFactor::class,
        ]);
        // El cliente y el acceso se resuelven antes del route binding: si no, los modelos de cliente
        // se buscarían sin contexto (500) y un cliente suspendido o un usuario ajeno vería 404 en vez de 403.
        $middleware->prependToPriorityList(SubstituteBindings::class, ResolveTenant::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureTenantActive::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureTwoFactor::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureSubscriptionActive::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsurePlatformAdmin::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Registro y aviso de errores (hito 8, §3.1). Laravel ya no reporta validación, autenticación, autorización,
        // 404, limitadores ni CSRF; tampoco los errores de negocio esperados (ApiException < 500). El callback no
        // detiene el registro normal (stderr) y ErrorReporter nunca lanza.
        $exceptions->dontReportWhen(fn (Throwable $e): bool => $e instanceof ApiException && $e->status < 500);
        $exceptions->report(function (Throwable $e): void {
            app(ErrorReporter::class)->capture($e);
        });
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        $exceptions->render(fn (Throwable $e, Request $request) => $request->is('api/*') ? ApiErrorRenderer::render($e) : null);
    })->create();
