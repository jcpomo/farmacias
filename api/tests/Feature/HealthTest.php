<?php

declare(strict_types=1);

use App\Http\Controllers\HealthController;
use App\Models\ErrorReport;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;

it('responde ok en /api/health', function () {
    $this->getJson('/api/health')
        ->assertOk()
        ->assertExactJson(['data' => ['status' => 'ok']]);
});

it('no expone la página de bienvenida de Laravel', function () {
    $this->get('/')->assertNotFound();

    expect(view()->exists('welcome'))->toBeFalse();
});

function healthQueuedJob(CarbonInterface $availableAt): void
{
    DB::table('jobs')->insert([
        'queue' => 'default',
        'payload' => '{}',
        'attempts' => 0,
        'reserved_at' => null,
        'available_at' => $availableAt->getTimestamp(),
        'created_at' => $availableAt->getTimestamp(),
    ]);
}

it('/up responde 200 con la base de datos y la cola al día', function () {
    $this->getJson('/up')->assertOk()->assertExactJson(['status' => 'up']);
});

it('/up responde 503 si un trabajo debió empezar hace más de 15 minutos', function () {
    healthQueuedJob(now()->subMinutes(16));

    $this->getJson('/up')->assertStatus(503)->assertExactJson(['status' => 'down', 'queue' => 'stuck']);
});

it('/up avisa de la cola atascada después de la respuesta, como mucho un email cada 15 minutos', function () {
    Cache::store(config('gesfar.monitoring.cache_store'))->flush();
    config(['gesfar.monitoring.alert_email' => 'alertas@example.test']);
    Mail::fake();
    $this->freezeTime();
    healthQueuedJob(now()->subMinutes(16));

    $this->getJson('/up')->assertStatus(503);
    $this->getJson('/up')->assertStatus(503);

    $report = ErrorReport::query()->sole();
    expect($report->fingerprint)->toBe(sha1('api|message|'.HealthController::QUEUE_STUCK_KEY))
        ->and($report->occurrences)->toBe(2)
        ->and($report->message)->toContain('cola');
    Mail::assertSentCount(1);

    $this->travel(16)->minutes();
    $this->getJson('/up')->assertStatus(503);
    Mail::assertSentCount(2);
});

it('el aviso de la cola atascada se difiere hasta después de la respuesta', function () {
    config(['gesfar.monitoring.alert_email' => 'alertas@example.test']);
    Mail::fake();
    healthQueuedJob(now()->subMinutes(16));

    $response = app(HealthController::class)();

    expect($response->getStatusCode())->toBe(503)
        ->and(ErrorReport::query()->count())->toBe(0);
    Mail::assertNothingSent();

    app(DeferredCallbackCollection::class)->invoke();

    expect(ErrorReport::query()->count())->toBe(1);
    Mail::assertSentCount(1);
});

it('/up con la cola al día no avisa', function () {
    config(['gesfar.monitoring.alert_email' => 'alertas@example.test']);
    Mail::fake();

    $this->getJson('/up')->assertOk();

    expect(ErrorReport::query()->count())->toBe(0);
    Mail::assertNothingSent();
});

it('/up no cuenta los trabajos recientes ni los programados para más tarde', function () {
    healthQueuedJob(now()->subMinutes(14));
    healthQueuedJob(now()->addHour());

    $this->getJson('/up')->assertOk()->assertExactJson(['status' => 'up']);
});

it('/up responde 503 sin detalles si falla la consulta y lo registra', function () {
    Exceptions::fake();
    config(['queue.connections.database.table' => 'tabla_que_no_existe']);

    $this->getJson('/up')->assertStatus(503)->assertExactJson(['status' => 'down']);

    Exceptions::assertReported(QueryException::class);
});

it('/up es pública y lleva su limitador de 60 peticiones por minuto', function () {
    $route = collect(Route::getRoutes()->getRoutes())->first(fn (RouteDefinition $r): bool => $r->uri() === 'up');

    expect($route)->not->toBeNull()
        ->and($route->gatherMiddleware())->toContain('throttle:health')
        ->and($route->gatherMiddleware())->not->toContain('auth:sanctum');

    for ($i = 0; $i < 60; $i++) {
        $this->getJson('/up')->assertOk();
    }

    $this->getJson('/up')->assertStatus(429);
});

it('/up no cuenta los trabajos que un worker ya está ejecutando', function () {
    healthQueuedJob(now()->subMinutes(30));
    DB::table('jobs')->update(['reserved_at' => now()->getTimestamp(), 'attempts' => 1]);

    $this->getJson('/up')->assertOk()->assertExactJson(['status' => 'up']);
});
