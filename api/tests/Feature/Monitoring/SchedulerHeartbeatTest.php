<?php

declare(strict_types=1);

use App\Mail\ErrorAlertMail;
use App\Models\ErrorReport;
use App\Support\Monitoring\SchedulerHeartbeat;
use Carbon\CarbonInterface;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    Cache::store(config('gesfar.monitoring.cache_store'))->flush();
    config([
        'gesfar.monitoring.alert_email' => 'alertas@example.test',
        'gesfar.monitoring.scheduler_heartbeat_check' => true,
    ]);
    Mail::fake();
    $this->freezeTime();
});

afterEach(function () {
    Cache::store(config('gesfar.monitoring.cache_store'))->flush();
});

function heartbeatCache(): Repository
{
    return Cache::store('database');
}

function heartbeatAt(CarbonInterface $at): void
{
    heartbeatCache()->forever(SchedulerHeartbeat::HEARTBEAT_KEY, $at->getTimestamp());
}

function firstSeenAt(CarbonInterface $at): void
{
    heartbeatCache()->forever(SchedulerHeartbeat::FIRST_SEEN_KEY, $at->getTimestamp());
}

function schedulerStaleReports(): int
{
    return ErrorReport::query()->where('fingerprint', sha1('api|message|'.SchedulerHeartbeat::FINGERPRINT_KEY))->count();
}

it('el scheduler deja la marca cada minuto en la caché database', function () {
    /** @var Event|null $event */
    $event = collect(app(Schedule::class)->events())->first(fn (Event $e): bool => $e->description === 'scheduler:heartbeat');

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *');

    $event->run(app());

    expect(heartbeatCache()->get(SchedulerHeartbeat::HEARTBEAT_KEY))->toBe(now()->getTimestamp());
});

it('sin la comprobación activa, /up no cambia', function () {
    config(['gesfar.monitoring.scheduler_heartbeat_check' => false]);
    heartbeatAt(now()->subHour());

    $this->getJson('/up')->assertOk()->assertExactJson(['status' => 'up']);

    expect(schedulerStaleReports())->toBe(0)
        ->and(heartbeatCache()->get(SchedulerHeartbeat::FIRST_SEEN_KEY))->toBeNull();
    Mail::assertNothingSent();
});

it('con la marca al día responde scheduler ok', function () {
    heartbeatAt(now()->subMinutes(10));

    $this->getJson('/up')->assertOk()->assertExactJson(['status' => 'up', 'scheduler' => 'ok']);

    expect(schedulerStaleReports())->toBe(0);
    Mail::assertNothingSent();
});

it('con la marca de hace más de 10 minutos avisa y responde scheduler stale con 200', function () {
    heartbeatAt(now()->subMinutes(11));

    $this->getJson('/up')->assertOk()->assertExactJson(['status' => 'up', 'scheduler' => 'stale']);
    $this->getJson('/up')->assertOk()->assertExactJson(['status' => 'up', 'scheduler' => 'stale']);

    $report = ErrorReport::query()->sole();
    expect($report->fingerprint)->toBe(sha1('api|message|scheduler-heartbeat'))
        ->and($report->exception_class)->toBe('Message')
        ->and($report->occurrences)->toBe(2)
        ->and($report->message)->toContain('tareas programadas');
    // El límite normal por huella: un solo email.
    Mail::assertSentCount(1);
    Mail::assertSent(ErrorAlertMail::class, fn (ErrorAlertMail $mail): bool => $mail->details['report_id'] === $report->id);
});

it('sin marca, avisa solo cuando la API lleva más de 10 minutos respondiendo', function () {
    $this->getJson('/up')->assertOk()->assertExactJson(['status' => 'up', 'scheduler' => 'ok']);
    expect(heartbeatCache()->get(SchedulerHeartbeat::FIRST_SEEN_KEY))->toBe(now()->getTimestamp());

    $this->travel(10)->minutes();
    $this->getJson('/up')->assertOk()->assertExactJson(['status' => 'up', 'scheduler' => 'ok']);
    // La primera vez no se sobrescribe.
    expect(heartbeatCache()->get(SchedulerHeartbeat::FIRST_SEEN_KEY))->toBe(now()->subMinutes(10)->getTimestamp())
        ->and(schedulerStaleReports())->toBe(0);

    $this->travel(1)->minutes();
    $this->getJson('/up')->assertOk()->assertExactJson(['status' => 'up', 'scheduler' => 'stale']);
    expect(schedulerStaleReports())->toBe(1);
    Mail::assertSentCount(1);
});

it('sin marca y con la API respondiendo desde hace tiempo, avisa', function () {
    firstSeenAt(now()->subHour());

    $this->getJson('/up')->assertOk()->assertExactJson(['status' => 'up', 'scheduler' => 'stale']);

    expect(schedulerStaleReports())->toBe(1);
});

it('el estado HTTP sigue dependiendo solo de la base y la cola', function () {
    heartbeatAt(now()->subMinutes(30));
    DB::table('jobs')->insert([
        'queue' => 'default',
        'payload' => '{}',
        'attempts' => 0,
        'reserved_at' => null,
        'available_at' => now()->subMinutes(16)->getTimestamp(),
        'created_at' => now()->subMinutes(16)->getTimestamp(),
    ]);

    $this->getJson('/up')->assertStatus(503)->assertExactJson(['status' => 'down', 'queue' => 'stuck', 'scheduler' => 'stale']);

    // El aviso diferido sale también con el 503 (y el de la cola atascada, el suyo).
    expect(schedulerStaleReports())->toBe(1)
        ->and(ErrorReport::query()->count())->toBe(2);
    Mail::assertSentCount(2);
});

it('si falla la caché, /up responde igual sin el campo scheduler', function () {
    config(['cache.stores.database.table' => 'tabla_que_no_existe']);

    $this->getJson('/up')->assertOk()->assertExactJson(['status' => 'up']);
});

it('el aviso del scheduler parado sale después de la respuesta, no dentro de ella', function () {
    heartbeatAt(now()->subMinutes(11));

    expect(SchedulerHeartbeat::check())->toBe(SchedulerHeartbeat::STALE)
        ->and(schedulerStaleReports())->toBe(0);
    Mail::assertNothingSent();

    // Lo que hace InvokeDeferredCallbacks al terminar la petición.
    app(DeferredCallbackCollection::class)->invoke();

    expect(schedulerStaleReports())->toBe(1);
    Mail::assertSentCount(1);
});

it('el SMTP tiene un tope de espera', function () {
    expect(config('mail.mailers.smtp.timeout'))->toBe(10);
});
