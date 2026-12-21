<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Mail\ErrorAlertMail;
use App\Models\ErrorReport;
use App\Services\Monitoring\ErrorReporter;
use App\Support\Api\ErrorCode;
use App\Support\Monitoring\ErrorSanitizer;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Cache::store(config('gesfar.monitoring.cache_store'))->flush();
    config([
        'gesfar.monitoring.alert_email' => 'alertas@example.test',
        'gesfar.monitoring.release' => 'abc1234',
    ]);
    Mail::fake();
});

afterEach(function () {
    Cache::store(config('gesfar.monitoring.cache_store'))->flush();
});

/** Excepción siempre creada en la misma línea: misma huella. */
function monitoringException(string $message = 'Fallo de prueba'): RuntimeException
{
    return new RuntimeException($message);
}

function reporter(): ErrorReporter
{
    return app(ErrorReporter::class);
}

it('registra un 500 sin cuerpo, cabeceras, cookies ni cadena de consulta', function () {
    $tenant = makeTenant();
    $user = makeTenantUser($tenant);
    $token = $user->createToken('prueba')->plainTextToken;
    $secret = explode('|', $token)[1];

    Route::middleware(['api', 'auth:sanctum'])
        ->post('/api/test-monitoring/{id}', fn () => throw new RuntimeException('Fallo de prueba'));

    $this->withHeaders(['Authorization' => 'Bearer '.$token, 'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36'])
        ->withUnencryptedCookie('gesfar_galleta', 'galleta-secreta')
        ->postJson('/api/test-monitoring/7?email=ana@example.com', ['password' => 'contraseña-secreta'])
        ->assertStatus(500)
        ->assertJson(['code' => ErrorCode::ServerError->value]);

    $report = ErrorReport::query()->sole();
    expect($report->source)->toBe('api')
        ->and($report->exception_class)->toBe(RuntimeException::class)
        ->and($report->message)->toBe('Fallo de prueba')
        ->and($report->file)->toBe('tests/Feature/Monitoring/ErrorReporterTest.php')
        ->and($report->line)->toBeInt()
        ->and($report->fingerprint)->toBe(sha1('api|'.RuntimeException::class.'|'.$report->file.'|'.$report->line))
        ->and($report->occurrences)->toBe(1)
        ->and($report->resolved_at)->toBeNull()
        ->and($report->last_alerted_at)->not->toBeNull()
        ->and($report->trace)->toContain('tests/Feature/Monitoring/ErrorReporterTest.php')
        ->and($report->last_context)->toMatchArray([
            'method' => 'POST',
            'path' => '/api/test-monitoring/7',
            'route' => 'api/test-monitoring/{id}',
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'release' => 'abc1234',
            'user_agent' => 'Chrome 120 / Windows',
        ]);

    $stored = json_encode($report->getAttributes(), JSON_UNESCAPED_UNICODE);
    expect($stored)->not->toContain('contraseña-secreta')
        ->not->toContain('password')
        ->not->toContain($secret)
        ->not->toContain('galleta')
        ->not->toContain('ana@example.com')
        ->not->toContain('?email');

    Mail::assertSent(ErrorAlertMail::class, function (ErrorAlertMail $mail) use ($report): bool {
        $body = $mail->render();

        return $mail->hasTo('alertas@example.test')
            && ! $mail->flood
            && $mail->details['report_id'] === $report->id
            && str_contains($body, 'testing')
            && str_contains($body, 'abc1234')
            && str_contains($body, 'Fallo de prueba')
            && str_contains($body, 'POST /api/test-monitoring/7')
            && str_contains($body, config('gesfar.app.front_url').'/platform/errores/'.$report->id)
            && str_contains($body, 'ErrorReporterTest.php:'.$report->line);
    });
    Mail::assertSentCount(1);
});

it('no registra los errores esperados', function (Throwable $exception) {
    Route::middleware('api')->get('/api/test-monitoring', fn () => throw $exception);

    $this->getJson('/api/test-monitoring')->assertStatus(match (true) {
        $exception instanceof ValidationException => 422,
        $exception instanceof ModelNotFoundException => 404,
        $exception instanceof AuthenticationException => 401,
        $exception instanceof AuthorizationException => 403,
        $exception instanceof ThrottleRequestsException => 429,
        $exception instanceof ApiException => $exception->status,
        default => 0,
    });

    expect(ErrorReport::query()->count())->toBe(0);
    Mail::assertNothingSent();
})->with([
    '422' => fn () => ValidationException::withMessages(['name' => 'Obligatorio']),
    '404' => fn () => new ModelNotFoundException,
    '401' => fn () => new AuthenticationException,
    '403' => fn () => new AuthorizationException,
    '429' => fn () => new ThrottleRequestsException,
    'ApiException 409' => fn () => new ApiException(ErrorCode::ResourceInUse, 'En uso.', 409),
]);

it('registra una ApiException de 5xx', function () {
    Route::middleware('api')->get('/api/test-monitoring', fn () => throw new ApiException(ErrorCode::PaymentProviderUnavailable, 'Caído.', 503));

    $this->getJson('/api/test-monitoring')->assertStatus(503);

    expect(ErrorReport::query()->sole()->exception_class)->toBe(ApiException::class);
});

it('suma las repeticiones y avisa como mucho una vez cada 15 minutos', function () {
    reporter()->capture(monitoringException());
    reporter()->capture(monitoringException());
    reporter()->capture(monitoringException());

    $report = ErrorReport::query()->sole();
    expect($report->occurrences)->toBe(3)
        ->and($report->occurrences_since_alert)->toBe(2);
    Mail::assertSentCount(1);

    $this->travel(14)->minutes();
    reporter()->capture(monitoringException());
    Mail::assertSentCount(1);

    $this->travel(1)->minutes();
    reporter()->capture(monitoringException());

    Mail::assertSentCount(2);
    Mail::assertSent(ErrorAlertMail::class, fn (ErrorAlertMail $mail): bool => $mail->details['occurrences_since_alert'] === 4
        && $mail->details['occurrences'] === 5
        && str_contains($mail->render(), 'se ha repetido 4 veces desde el último aviso'));

    $report->refresh();
    expect($report->occurrences)->toBe(5)
        ->and($report->occurrences_since_alert)->toBe(0)
        ->and($report->last_alerted_at->equalTo(now()->startOfSecond()))->toBeTrue();
});

it('reabre y avisa al momento un error resuelto que vuelve', function () {
    reporter()->capture(monitoringException());
    ErrorReport::query()->sole()->update(['resolved_at' => now()]);

    $this->travel(1)->minutes();
    reporter()->capture(monitoringException());

    $report = ErrorReport::query()->sole();
    expect($report->resolved_at)->toBeNull()
        ->and($report->occurrences)->toBe(2);
    Mail::assertSentCount(2);
    Mail::assertSent(ErrorAlertMail::class, fn (ErrorAlertMail $mail): bool => $mail->details['reopened'] === true
        && str_contains($mail->render(), 'reabierto'));
});

it('sin ERROR_ALERT_EMAIL solo registra', function () {
    config(['gesfar.monitoring.alert_email' => null]);

    reporter()->capture(monitoringException());
    reporter()->captureMessage('prueba', 'Aviso de prueba');

    expect(ErrorReport::query()->count())->toBe(2);
    Mail::assertNothingSent();
});

it('envía como mucho 20 avisos por hora y un único email de demasiados errores', function () {
    foreach (range(1, 25) as $i) {
        reporter()->captureMessage("clave-{$i}", "Aviso {$i}");
    }

    Mail::assertSent(ErrorAlertMail::class, fn (ErrorAlertMail $mail): bool => ! $mail->flood);
    expect(Mail::sent(ErrorAlertMail::class, fn (ErrorAlertMail $mail): bool => ! $mail->flood))->toHaveCount(20)
        ->and(Mail::sent(ErrorAlertMail::class, fn (ErrorAlertMail $mail): bool => $mail->flood))->toHaveCount(1);
    Mail::assertSent(ErrorAlertMail::class, fn (ErrorAlertMail $mail): bool => $mail->flood
        && str_contains($mail->envelope()->subject, 'Demasiados errores: revisa el panel'));
    expect(ErrorReport::query()->count())->toBe(25);

    $this->travelTo(now()->addHour()->startOfHour());
    reporter()->captureMessage('clave-nueva', 'Aviso nuevo');

    expect(Mail::sent(ErrorAlertMail::class, fn (ErrorAlertMail $mail): bool => ! $mail->flood))->toHaveCount(21);
});

it('si la base no responde, la respuesta sigue siendo el 500 normal y el aviso sale sin agrupar', function () {
    config([
        'database.connections.monitoring_down' => array_merge(config('database.connections.mysql'), ['host' => '127.0.0.1', 'port' => 1]),
        'gesfar.monitoring.connection' => 'monitoring_down',
    ]);
    Route::middleware('api')->get('/api/test-monitoring', fn () => throw new RuntimeException('Fallo sin base'));

    $this->getJson('/api/test-monitoring')
        ->assertStatus(500)
        ->assertExactJson(['message' => 'Error interno del servidor.', 'code' => ErrorCode::ServerError->value]);
    $this->getJson('/api/test-monitoring')->assertStatus(500);

    Mail::assertSentCount(1);
    Mail::assertSent(ErrorAlertMail::class, fn (ErrorAlertMail $mail): bool => $mail->details['report_id'] === null
        && str_contains($mail->render(), 'Fallo sin base'));
});

it('nunca lanza aunque falle el envío del email', function () {
    Mail::shouldReceive('to')->andThrow(new RuntimeException('SMTP caído'));

    reporter()->capture(monitoringException());

    expect(ErrorReport::query()->sole()->occurrences)->toBe(1);
});

it('quita datos personales del mensaje y los valores de las consultas', function () {
    reporter()->capture(new RuntimeException("Fallo con ana@example.com\ndesde 192.168.1.20"));
    reporter()->capture(new QueryException('mysql', 'select * from users where email = ?', ['luis@example.com'], new PDOException('SQLSTATE[HY000]: General error')));

    $messages = ErrorReport::query()->pluck('message')->implode(' ');
    expect($messages)->toContain('Fallo con [email] desde [ip]')
        ->toContain('select * from users where email = ?')
        ->not->toContain('ana@example.com')
        ->not->toContain('luis@example.com')
        ->not->toContain('192.168.1.20');
});

it('quita las IPv6 sin tocar horas ni llamadas estáticas', function () {
    reporter()->capture(new RuntimeException('Desde 2001:db8::1, fe80::1ff:fe23:4567:890a, ::1 y 2001:0db8:85a3:0000:0000:8a2e:0370:7334 a las 10:30:45 en Foo::bar()'));

    expect(ErrorReport::query()->sole()->message)
        ->toBe('Desde [ip], [ip], [ip] y [ip] a las 10:30:45 en Foo::bar()')
        ->and(ErrorSanitizer::text("at f (http://[2001:db8::7]:3000/app.js:10:5)\nat g (app.js:1:2)"))
        ->toBe("at f (http://[[ip]]:3000/app.js:10:5)\nat g (app.js:1:2)");
});

/** Lanza `$exception` antes de la consulta de la conexión que empiece por `$sqlPrefix`, `$times` veces. */
function failMonitoringQuery(string $connection, string $sqlPrefix, string $message, int $times = PHP_INT_MAX): void
{
    $remaining = $times;
    DB::connection($connection)->beforeExecuting(function (string $query) use ($connection, $sqlPrefix, $message, &$remaining): void {
        if (str_starts_with($query, $sqlPrefix) && $remaining-- > 0) {
            throw new QueryException($connection, $query, [], new PDOException($message));
        }
    });
}

it('un interbloqueo que persiste no registra ni envía el aviso «sin registrar»', function () {
    failMonitoringQuery('mysql', 'insert into `error_reports`', 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');

    reporter()->capture(monitoringException());

    expect(ErrorReport::query()->count())->toBe(0);
    Mail::assertNothingSent();
});

it('reintenta una vez ante un interbloqueo fuera de una transacción', function () {
    config([
        'database.connections.monitoring_retry' => config('database.connections.mysql'),
        'gesfar.monitoring.connection' => 'monitoring_retry',
    ]);
    failMonitoringQuery('monitoring_retry', 'insert into `error_reports`', 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', 1);

    try {
        reporter()->capture(monitoringException());

        $report = DB::connection('monitoring_retry')->table('error_reports')->sole();
        expect((int) $report->occurrences)->toBe(1);
        Mail::assertSentCount(1);
        Mail::assertSent(ErrorAlertMail::class, fn (ErrorAlertMail $mail): bool => $mail->details['report_id'] === (int) $report->id);
    } finally {
        // Esta conexión no está dentro de la transacción de RefreshDatabase: sus filas quedan confirmadas.
        DB::connection('monitoring_retry')->table('error_reports')->delete();
    }
});

it('si la conexión se pierde a media transacción, el aviso sin agrupar usa el mismo turno global', function () {
    failMonitoringQuery('mysql', 'update `error_reports`', 'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');

    reporter()->capture(monitoringException());

    expect(ErrorReport::query()->count())->toBe(0)
        ->and(Cache::store(config('gesfar.monitoring.cache_store'))->get('error-alert:global:api:'.now()->format('YmdH')))->toBe(1);
    Mail::assertSentCount(1);
    Mail::assertSent(ErrorAlertMail::class, fn (ErrorAlertMail $mail): bool => $mail->details['report_id'] === null);
});

it('limpia el token de las rutas de invitación y la cadena de consulta', function (string $path, string $expected) {
    expect(ErrorSanitizer::path($path))->toBe($expected);
})->with([
    ['/api/public/center-invitations/'.str_repeat('a', 64), '/api/public/center-invitations/[token]'],
    ['/invitacion-centro/abcDEF123?x=1#y', '/invitacion-centro/[token]'],
    ['/invitacion-centro/abcDEF123/gracias', '/invitacion-centro/[token]/gracias'],
    ['/albaranes/5?status=pending', '/albaranes/5'],
]);

it('registra y agrupa los errores de la web', function () {
    $tenant = makeTenant();
    $user = makeTenantUser($tenant);
    $stack = "TypeError: x is undefined\n    at render (https://gestor.example.test/_next/static/chunks/app.js:10:5)\n    at next (https://gestor.example.test/_next/static/chunks/main.js:1:1)";

    reporter()->captureClient([
        'source' => 'web-browser',
        'message' => 'No se encuentra el albarán 123 (c56a4180-65aa-42ec-a945-5fd21dec0538)',
        'stack' => $stack,
        'path' => '/invitacion-centro/'.str_repeat('b', 64).'?a=1',
        'release' => 'web123',
        'user_id' => $user->id,
        'tenant_id' => $tenant->id,
    ]);
    reporter()->captureClient([
        'source' => 'web-browser',
        'message' => 'No se encuentra el albarán 456 (9b2f2a1e-1d2c-4d3e-8f9a-0b1c2d3e4f5a)',
        'stack' => $stack,
        'path' => '/albaranes/456',
    ]);

    $report = ErrorReport::query()->sole();
    expect($report->source)->toBe('web-browser')
        ->and($report->exception_class)->toBe('Error')
        ->and($report->occurrences)->toBe(2)
        ->and($report->file)->toBe('at render (https://gestor.example.test/_next/static/chunks/app.js:10:5)')
        ->and($report->trace)->toBe($stack)
        ->and($report->fingerprint)->toBe(sha1('web-browser|No se encuentra el albarán {n} ({uuid})|at render (https://gestor.example.test/_next/static/chunks/app.js:10:5)'));

    // El contexto es el de la última vez.
    expect($report->last_context)->toMatchArray(['path' => '/albaranes/456', 'release' => null, 'user_id' => null, 'tenant_id' => null, 'method' => null]);
    Mail::assertSentCount(1);
    Mail::assertSent(ErrorAlertMail::class, fn (ErrorAlertMail $mail): bool => $mail->details['context']['path'] === '/invitacion-centro/[token]'
        && $mail->details['context']['user_id'] === $user->id
        && $mail->details['context']['release'] === 'web123');
});

it('ignora un origen de la web desconocido sin lanzar', function () {
    reporter()->captureClient(['source' => 'otro', 'message' => 'x', 'path' => '/']);

    expect(ErrorReport::query()->count())->toBe(0);
});

it('captureMessage usa una huella fija por clave', function () {
    reporter()->captureMessage('scheduler-stale', 'Las tareas programadas no se ejecutan', ['last_heartbeat' => '2026-12-21T10:00:00Z']);
    reporter()->captureMessage('scheduler-stale', 'Las tareas programadas no se ejecutan (otra vez)');

    $report = ErrorReport::query()->sole();
    expect($report->fingerprint)->toBe(sha1('api|message|scheduler-stale'))
        ->and($report->occurrences)->toBe(2)
        ->and($report->exception_class)->toBe('Message');
});

/** Lanza una QueryException con el código del driver en errorInfo antes del primer INSERT del registro. */
function failMonitoringInsertWithCode(string $message, ?int $driverCode): void
{
    DB::connection('mysql')->beforeExecuting(function (string $query) use ($message, $driverCode): void {
        if (str_starts_with($query, 'insert into `error_reports`')) {
            $pdo = new PDOException($message);
            $pdo->errorInfo = $driverCode === null ? null : ['HY000', $driverCode, $message];

            throw new QueryException('mysql', $query, [], $pdo);
        }
    });
}

it('cuenta como base caída «demasiadas conexiones» y los errores de conexión del driver', function (string $message, ?int $driverCode) {
    failMonitoringInsertWithCode($message, $driverCode);

    reporter()->capture(monitoringException());

    expect(ErrorReport::query()->count())->toBe(0);
    Mail::assertSentCount(1);
    Mail::assertSent(ErrorAlertMail::class, fn (ErrorAlertMail $mail): bool => $mail->details['report_id'] === null);
})->with([
    'too many connections (conexión)' => ['SQLSTATE[HY000] [1040] Too many connections', null],
    'too many connections (consulta)' => ['SQLSTATE[08004]: Server rejected the connection: 1040 Too many connections', null],
    'no se puede conectar (2003)' => ["SQLSTATE[HY000] [2003] Can't connect to MySQL server on 'gesfar-mariadb' (111)", null],
    'errorInfo 1040' => ['SQLSTATE[HY000]: General error', 1040],
    'errorInfo 2002' => ['SQLSTATE[HY000]: General error', 2002],
    'errorInfo 2003' => ['SQLSTATE[HY000]: General error', 2003],
    'errorInfo 2006' => ['SQLSTATE[HY000]: General error', 2006],
    'errorInfo 2013' => ['SQLSTATE[HY000]: General error', 2013],
]);

it('otro error de la base con código del driver no cuenta como base caída', function () {
    failMonitoringInsertWithCode('SQLSTATE[HY000]: General error', 1205);

    reporter()->capture(monitoringException());

    Mail::assertNothingSent();
});

/** Error de la web con un mensaje distinto (huella nueva) por cada `$n`. */
function webError(string $n, string $source = 'web-browser'): void
{
    reporter()->captureClient([
        'source' => $source,
        'message' => "Fallo distinto {$n}",
        'stack' => "Error\n    at f{$n} (https://gestor.example.test/_next/static/chunks/app.js:1:1)",
        'path' => '/',
    ]);
}

it('la web tiene su propio cupo de avisos y no puede silenciar los de la API', function () {
    foreach (range(1, 25) as $i) {
        webError("x{$i}");
    }

    $webAlerts = Mail::sent(ErrorAlertMail::class, fn (ErrorAlertMail $mail): bool => ! $mail->flood);
    expect($webAlerts)->toHaveCount(5)
        ->and(Mail::sent(ErrorAlertMail::class, fn (ErrorAlertMail $mail): bool => $mail->flood))->toHaveCount(1);
    Mail::assertSent(ErrorAlertMail::class, fn (ErrorAlertMail $mail): bool => $mail->flood
        && str_contains($mail->envelope()->subject, 'Demasiados errores de la web')
        && str_contains($mail->render(), '5 avisos'));
    expect(ErrorReport::query()->count())->toBe(25);

    // Los errores de la API siguen avisando: su cupo es otro.
    reporter()->captureMessage('api-tras-la-web', 'Error real de la API');

    Mail::assertSent(ErrorAlertMail::class, fn (ErrorAlertMail $mail): bool => ! $mail->flood
        && $mail->details['message'] === 'Error real de la API');
});

it('por encima de 50 huellas nuevas de la web en una hora, suma a una huella fija sin crear filas', function () {
    foreach (range(1, 50) as $i) {
        webError("n{$i}", $i % 2 === 0 ? 'web-server' : 'web-browser');
    }
    expect(ErrorReport::query()->count())->toBe(50);

    webError('n51');
    webError('n52', 'web-server');
    // Una huella que ya existe sigue sumando en su fila.
    webError('n1');

    expect(ErrorReport::query()->count())->toBe(51);
    $overflow = ErrorReport::query()->where('fingerprint', sha1('web|overflow'))->sole();
    expect($overflow->occurrences)->toBe(2)
        ->and($overflow->message)->toContain('Demasiados errores distintos de la web')
        ->and($overflow->trace)->toBeNull()
        ->and(ErrorReport::query()->where('message', 'Fallo distinto n1')->sole()->occurrences)->toBe(2);

    // A la hora siguiente vuelve a haber cupo.
    $this->travelTo(now()->addHour()->startOfHour());
    webError('n53');
    expect(ErrorReport::query()->where('message', 'Fallo distinto n53')->exists())->toBeTrue();
});

it('el asunto de un error de la web es genérico: el texto anónimo va solo en el cuerpo', function () {
    reporter()->captureClient([
        'source' => 'web-browser',
        'message' => 'Urgente: restablece tu contraseña en https://phishing.example/login',
        'path' => '/',
    ]);

    Mail::assertSent(ErrorAlertMail::class, function (ErrorAlertMail $mail): bool {
        $subject = $mail->envelope()->subject;

        return str_contains($subject, '[web, sin verificar]')
            && ! str_contains($subject, 'Urgente')
            && ! str_contains($subject, 'phishing')
            && str_contains($mail->render(), 'https://phishing.example/login')
            && str_contains($mail->render(), 'sin verificar');
    });
});

it('el asunto de un error de la API no lleva caracteres de control y se recorta', function () {
    reporter()->capture(new RuntimeException("Fallo\u{202E}raro\x07 con\x00 bytes ".str_repeat('a', 300)));

    Mail::assertSent(ErrorAlertMail::class, function (ErrorAlertMail $mail): bool {
        $subject = $mail->envelope()->subject;

        return str_starts_with($subject, '[Gesfar testing] Error nuevo: RuntimeException: Fallo')
            && preg_match('/\p{C}/u', $subject) === 0
            && mb_strlen($subject) <= 160;
    });
});

it('quita las cadenas de consulta de los mensajes y las pilas de la API', function () {
    reporter()->capture(new ConnectException(
        'cURL error 28: Operation timed out (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://nominatim.openstreetmap.org/search?q=Calle+Mayor+1&format=json',
        new GuzzleRequest('GET', 'https://nominatim.openstreetmap.org/search?q=Calle+Mayor+1&format=json'),
    ));

    expect(ErrorReport::query()->sole()->message)
        ->toBe('cURL error 28: Operation timed out (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://nominatim.openstreetmap.org/search')
        ->and(ErrorSanitizer::message('Fallo en /api/centers?search=Ana y (https://x.example/a.js?v=1:10:5)'))
        ->toBe('Fallo en /api/centers y (https://x.example/a.js:10:5)')
        ->and(ErrorSanitizer::text("at f (https://x.example/a.js?token=abc:3:7)\nat g (b.js:1:2)"))
        ->toBe("at f (https://x.example/a.js:3:7)\nat g (b.js:1:2)")
        ->and(ErrorSanitizer::message('select * from users where email = ? and id in (?, ?)'))
        ->toBe('select * from users where email = ? and id in (?, ?)');
});
