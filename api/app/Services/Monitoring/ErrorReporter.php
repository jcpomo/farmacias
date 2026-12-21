<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use App\Mail\ErrorAlertMail;
use App\Models\ErrorReport;
use App\Support\Monitoring\ErrorSanitizer;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use PDOException;
use Throwable;

/**
 * Registro y aviso por email de errores (hito 8, §3.1 y §3.2), sin servicios externos.
 *
 * - Agrupa por huella en error_reports (una fila por huella, `occurrences` sumadas bajo bloqueo de fila) y reabre los
 *   resueltos que vuelven.
 * - Avisa a `gesfar.monitoring.alert_email` por email síncrono (`Mail::to()->send()`, nunca en cola: la cola vive en la
 *   base, que puede ser la que falla): el primero y uno reabierto al momento, después como mucho uno cada
 *   `per_fingerprint_minutes`; y en total como mucho `global_per_hour` por hora y por origen (`api`: la API, el
 *   worker y el scheduler; `web`: la ruta pública /client-errors), cada uno con su contador en la caché de archivos
 *   local y un único email «Demasiados errores» al superarlo: la web nunca agota el cupo de la API.
 * - Los errores de la web abren como mucho `web_new_fingerprints_per_hour` huellas nuevas por hora; las demás se suman a
 *   la huella fija de desbordamiento (WEB_OVERFLOW_KEY) sin crear filas.
 * - Si la base no responde, el aviso sale igual, sin agrupar y con el límite por huella de la caché de archivos.
 * - **Nunca lanza** y no se llama a sí mismo: un fallo propio solo va al registro (stderr en producción).
 * - Solo un error de conexión cuenta como «base caída» (los de `DetectsLostConnections` y los códigos de MariaDB
 *   DATABASE_UNAVAILABLE_CODES: demasiadas conexiones, sin conexión o conexión perdida). Ante un interbloqueo o una
 *   espera de bloqueo (1213/1205) la transacción se reintenta una vez (solo fuera de otra transacción); si sigue
 *   fallando, no se registra ni se avisa.
 *
 * Límites conocidos (documentados en CLAUDE.md):
 * - Un `report()` dentro de una transacción abierta de la aplicación registra en ella: si se deshace, la fila se
 *   pierde (el email ya ha salido) y el bloqueo de la fila de la huella dura hasta su commit.
 * - El límite global vive en la caché de archivos de cada contenedor (api, worker, scheduler): es por contenedor y se
 *   reinicia en cada despliegue.
 *
 * @phpstan-type Context array<string, scalar|null>
 * @phpstan-type Entry array{fingerprint: string, source: string, exception_class: string, message: string, file: string|null, line: int|null, trace: string|null, context: Context}
 * @phpstan-type ClientPayload array{source: string, message: string, path?: string|null, stack?: string|null, release?: string|null, user_id?: int|null, tenant_id?: int|null, user_agent?: string|null}
 */
final class ErrorReporter
{
    use DetectsLostConnections;

    public const EXCEPTION_CLASS_CLIENT = 'Error';

    public const EXCEPTION_CLASS_MESSAGE = 'Message';

    /** Huella fija (`sha1('web|overflow')`) de los errores de la web por encima del cupo de huellas nuevas. */
    public const WEB_OVERFLOW_KEY = 'web|overflow';

    public const GROUP_API = 'api';

    public const GROUP_WEB = 'web';

    /**
     * Códigos de MariaDB/MySQL que significan «la base no responde» aunque el mensaje no lo diga con las palabras que
     * busca `DetectsLostConnections`: 1040 demasiadas conexiones, 2002/2003 no se puede conectar, 2006 servidor
     * desaparecido, 2013 conexión perdida durante la consulta.
     */
    private const DATABASE_UNAVAILABLE_CODES = [1040, 2002, 2003, 2006, 2013];

    /** Líneas de la pila que van en el email. */
    private const MAIL_TRACE_LINES = 15;

    private static bool $capturing = false;

    /** Error de la API (engancho de `withExceptions()->report()` en bootstrap/app.php). */
    public function capture(Throwable $e): void
    {
        $this->guarded(fn (): array => $this->fromThrowable($e));
    }

    /**
     * Error de la web (`POST /client-errors`). El controlador ya ha validado las longitudes y resuelve `user_id` y
     * `tenant_id` del token, si lo hay; aquí se limpian la ruta, el mensaje y la pila. Un `source` desconocido se ignora.
     *
     * Huella: `sha1(source|mensaje normalizado|primer marco de la pila)` (números y UUID del mensaje normalizados).
     *
     * @param  ClientPayload  $payload
     */
    public function captureClient(array $payload): void
    {
        $this->guarded(fn (): ?array => $this->fromClient($payload));
    }

    /**
     * Aviso sin excepción con huella fija (`sha1('api|message|'.$fingerprintKey)`), p. ej. el de las tareas
     * programadas paradas. `$context` se añade al contexto de la petición (solo valores escalares).
     *
     * @param  array<string, mixed>  $context
     */
    public function captureMessage(string $fingerprintKey, string $message, array $context = []): void
    {
        $this->guarded(fn (): array => [
            'fingerprint' => sha1(ErrorReport::SOURCE_API.'|message|'.$fingerprintKey),
            'source' => ErrorReport::SOURCE_API,
            'exception_class' => self::EXCEPTION_CLASS_MESSAGE,
            'message' => ErrorSanitizer::message($message),
            'file' => null,
            'line' => null,
            'trace' => null,
            'context' => array_merge($this->requestContext(), $this->scalars($context)),
        ]);
    }

    /**
     * @param  callable(): (Entry|null)  $entry
     */
    private function guarded(callable $entry): void
    {
        if (self::$capturing) {
            return;
        }

        self::$capturing = true;

        try {
            $data = $entry();
            if ($data !== null) {
                $this->record($data);
            }
        } catch (Throwable $failure) {
            $this->logFailure('registrar el error', $failure);
        } finally {
            self::$capturing = false;
        }
    }

    /**
     * @param  Entry  $entry
     */
    private function record(array $entry): void
    {
        $alertEmail = $this->alertEmail();
        // Turno del límite global: como mucho uno por captura, aunque la transacción se reintente o caiga la conexión.
        $slot = null;

        try {
            $outcome = $this->store($entry, $alertEmail !== null, $slot);
        } catch (Throwable $failure) {
            if (! $this->databaseUnavailable($failure)) {
                // Interbloqueo persistente u otro error de la consulta: la base responde, así que no se envía el aviso
                // «sin registrar» (sería falso); solo queda en el registro.
                $this->logFailure('guardar el error en la base (no se avisa)', $failure);

                return;
            }

            $this->logFailure('guardar el error en la base', $failure);

            if ($alertEmail !== null) {
                $this->alertWithoutDatabase($entry, $alertEmail, $slot);
            }

            return;
        }

        if ($alertEmail === null || $outcome['alert'] === 'silent') {
            return;
        }

        if ($outcome['alert'] === 'send') {
            $this->rememberFingerprintAlert($entry['fingerprint']);
        }

        $this->send($alertEmail, $outcome['alert'] === 'flood'
            ? $this->floodMail($entry)
            : ErrorAlertMail::forReport($this->mailDetails($entry, $outcome)));
    }

    /**
     * Suma la ocurrencia y decide el aviso bajo el bloqueo de la fila.
     *
     * `INSERT … ON DUPLICATE KEY UPDATE` toma directamente el bloqueo exclusivo de la fila (nueva o existente) y el
     * `SELECT … FOR UPDATE` posterior ya es nuestro. No usar `INSERT IGNORE` + `FOR UPDATE`: con la huella ya existente,
     * INSERT IGNORE toma un bloqueo compartido y dos procesos con el mismo error se interbloquean (1213). Tampoco
     * «`FOR UPDATE` y después insertar si falta»: se interbloquea con huellas nuevas por los bloqueos de hueco.
     * Fuera de otra transacción, Laravel reintenta una vez ante un interbloqueo (segundo argumento de transaction()).
     *
     * @param  Entry  $entry
     * @param  'send'|'flood'|'silent'|null  $slot  turno global ya tomado en esta captura (se rellena al tomarlo)
     * @return array{id: int, alert: 'send'|'flood'|'silent', occurrences: int, since_alert: int, first: bool, reopened: bool}
     */
    private function store(array $entry, bool $alerts, ?string &$slot): array
    {
        $connection = $this->connection();
        $now = Carbon::now();

        return $connection->transaction(function () use ($connection, $entry, $alerts, $now, &$slot): array {
            $connection->table('error_reports')->upsert([[
                'fingerprint' => $entry['fingerprint'],
                'source' => $entry['source'],
                'exception_class' => $entry['exception_class'],
                'message' => $entry['message'],
                'occurrences' => 1,
                'occurrences_since_alert' => 1,
                'first_seen_at' => $now,
                'last_seen_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]], ['fingerprint'], [
                'occurrences' => $connection->raw('occurrences + 1'),
                'occurrences_since_alert' => $connection->raw('occurrences_since_alert + 1'),
                'last_seen_at' => $now,
            ]);

            /** @var object{id: int|string, occurrences: int|string, occurrences_since_alert: int|string, resolved_at: string|null, last_alerted_at: string|null} $row */
            $row = $connection->table('error_reports')->where('fingerprint', $entry['fingerprint'])->lockForUpdate()->firstOrFail();

            $occurrences = (int) $row->occurrences;
            $first = $occurrences === 1;
            $reopened = $row->resolved_at !== null;
            $sinceAlert = (int) $row->occurrences_since_alert;
            $due = $first || $reopened || $row->last_alerted_at === null
                || Carbon::parse($row->last_alerted_at)->lte($now->copy()->subMinutes($this->perFingerprintMinutes()));

            $alert = 'silent';
            if ($alerts && $due) {
                $slot ??= $this->globalSlot(self::group($entry['source']));
                $alert = $slot;
            }
            $alerted = $alert === 'send';

            $update = [
                'source' => $entry['source'],
                'exception_class' => $entry['exception_class'],
                'message' => $entry['message'],
                'file' => $entry['file'],
                'line' => $entry['line'],
                'trace' => $entry['trace'],
                'last_context' => json_encode($entry['context'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
                'resolved_at' => null,
                'updated_at' => $now,
            ];
            if ($alerted) {
                $update['occurrences_since_alert'] = 0;
                $update['last_alerted_at'] = $now;
            }
            $connection->table('error_reports')->where('id', $row->id)->update($update);

            return [
                'id' => (int) $row->id,
                'alert' => $alert,
                'occurrences' => $occurrences,
                'since_alert' => $sinceAlert,
                'first' => $first,
                'reopened' => $reopened,
            ];
        }, 2);
    }

    /**
     * Base caída: aviso sin agrupar, con el límite por huella de la caché de archivos y el global.
     *
     * @param  Entry  $entry
     * @param  'send'|'flood'|'silent'|null  $slot  turno global ya tomado en esta captura, si lo hay
     */
    private function alertWithoutDatabase(array $entry, string $alertEmail, ?string $slot): void
    {
        try {
            $allowed = $this->cache()->add($this->fingerprintKey($entry['fingerprint']), 1, now()->addMinutes($this->perFingerprintMinutes()));
        } catch (Throwable $failure) {
            $this->logFailure('consultar el límite por huella', $failure);
            $allowed = true;
        }

        if (! $allowed) {
            return;
        }

        $slot ??= $this->globalSlot(self::group($entry['source']));
        if ($slot === 'silent') {
            return;
        }

        $this->send($alertEmail, $slot === 'flood'
            ? $this->floodMail($entry)
            : ErrorAlertMail::forReport($this->mailDetails($entry, null)));
    }

    /**
     * Turno en el límite global de la hora en curso del origen (`api` o `web`): `send` (dentro del límite), `flood` (el
     * primero que lo supera: email único «Demasiados errores») o `silent`. Si la caché falla, se avisa (el límite por
     * huella sigue).
     *
     * @param  self::GROUP_*  $group
     * @return 'send'|'flood'|'silent'
     */
    private function globalSlot(string $group): string
    {
        $limit = self::globalLimit($group);
        $count = $this->hourlyCount('error-alert:global:'.$group.':'.now()->format('YmdH'), 'contar el límite global');

        return match (true) {
            $count <= $limit => 'send',
            $count === $limit + 1 => 'flood',
            default => 'silent',
        };
    }

    /**
     * Suma uno al contador horario `$key` de la caché de archivos y devuelve el total (1 si la caché falla: se deja
     * pasar). El incremento de la caché de archivos no es atómico entre procesos: se serializa con su bloqueo.
     */
    private function hourlyCount(string $key, string $action): int
    {
        try {
            $cache = $this->cache();
            $increment = function () use ($cache, $key): int {
                $cache->add($key, 0, now()->addHours(2));

                return (int) $cache->increment($key);
            };
            $store = $cache->getStore();

            return $store instanceof LockProvider ? $store->lock('error-alert:global', 5)->block(2, $increment) : $increment();
        } catch (LockTimeoutException) {
            return 1;
        } catch (Throwable $failure) {
            $this->logFailure($action, $failure);

            return 1;
        }
    }

    /**
     * Huella nueva de la web por encima de `web_new_fingerprints_per_hour` → la entrada de desbordamiento (huella fija,
     * sin pila): un anónimo no puede llenar error_reports cambiando el mensaje. Si la base no responde a la comprobación,
     * la entrada sigue igual (el registro caerá al aviso sin agrupar).
     *
     * @param  Entry  $entry
     * @return Entry
     */
    private function capNewWebFingerprint(array $entry): array
    {
        try {
            if ($this->connection()->table('error_reports')->where('fingerprint', $entry['fingerprint'])->exists()) {
                return $entry;
            }
        } catch (Throwable) {
            return $entry;
        }

        $count = $this->hourlyCount('error-new-web:'.now()->format('YmdH'), 'contar las huellas nuevas de la web');
        if ($count <= (int) config('gesfar.monitoring.web_new_fingerprints_per_hour')) {
            return $entry;
        }

        return array_merge($entry, [
            'fingerprint' => sha1(self::WEB_OVERFLOW_KEY),
            'message' => 'Demasiados errores distintos de la web en una hora: los nuevos se suman aquí hasta la hora siguiente (el último, en la ruta y la versión del contexto).',
            'file' => null,
            'line' => null,
            'trace' => null,
        ]);
    }

    /** @return self::GROUP_* */
    private static function group(string $source): string
    {
        return in_array($source, [ErrorReport::SOURCE_WEB_BROWSER, ErrorReport::SOURCE_WEB_SERVER], true) ? self::GROUP_WEB : self::GROUP_API;
    }

    private static function globalLimit(string $group): int
    {
        $limit = config('gesfar.monitoring.global_per_hour.'.$group);

        return is_numeric($limit) ? (int) $limit : 0;
    }

    /**
     * @param  Entry  $entry
     */
    private function floodMail(array $entry): ErrorAlertMail
    {
        $group = self::group($entry['source']);

        return ErrorAlertMail::flood($this->environment(), $group === self::GROUP_WEB, self::globalLimit($group));
    }

    /** Para que, si la base cae después, el aviso sin agrupar respete el último aviso de esta huella. */
    private function rememberFingerprintAlert(string $fingerprint): void
    {
        try {
            $this->cache()->put($this->fingerprintKey($fingerprint), 1, now()->addMinutes($this->perFingerprintMinutes()));
        } catch (Throwable $failure) {
            $this->logFailure('guardar el límite por huella', $failure);
        }
    }

    private function send(string $alertEmail, ErrorAlertMail $mail): void
    {
        try {
            Mail::to($alertEmail)->send($mail);
        } catch (Throwable $failure) {
            $this->logFailure('enviar el aviso por email', $failure);
        }
    }

    /**
     * @return Entry
     */
    private function fromThrowable(Throwable $e): array
    {
        $file = $this->relativePath($e->getFile());

        return [
            'fingerprint' => sha1(implode('|', [ErrorReport::SOURCE_API, $e::class, $file, $e->getLine()])),
            'source' => ErrorReport::SOURCE_API,
            'exception_class' => mb_substr($e::class, 0, 255),
            'message' => ErrorSanitizer::message($this->messageOf($e)),
            'file' => mb_substr($file, 0, 255),
            'line' => $e->getLine(),
            'trace' => $this->traceOf($e),
            'context' => $this->requestContext(),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return Entry|null
     */
    private function fromClient(array $payload): ?array
    {
        $source = $payload['source'] ?? null;
        if (! in_array($source, [ErrorReport::SOURCE_WEB_BROWSER, ErrorReport::SOURCE_WEB_SERVER], true)) {
            Log::warning('ErrorReporter: origen de error de la web desconocido; se ignora.');

            return null;
        }

        $message = ErrorSanitizer::message(is_string($payload['message'] ?? null) ? $payload['message'] : '');
        $stack = is_string($payload['stack'] ?? null) && $payload['stack'] !== '' ? ErrorSanitizer::text($payload['stack']) : null;
        $frame = $stack === null ? null : $this->firstFrame($stack);
        $normalized = (string) preg_replace(
            ['/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', '/\d+/'],
            ['{uuid}', '{n}'],
            $message,
        );

        return $this->capNewWebFingerprint([
            'fingerprint' => sha1(implode('|', [$source, $normalized, $frame ?? ''])),
            'source' => $source,
            'exception_class' => self::EXCEPTION_CLASS_CLIENT,
            'message' => $message,
            'file' => $frame === null ? null : mb_substr($frame, 0, 255),
            'line' => null,
            'trace' => $stack,
            'context' => [
                'method' => null,
                'path' => ErrorSanitizer::path(is_string($payload['path'] ?? null) ? $payload['path'] : null),
                'route' => null,
                'tenant_id' => is_int($payload['tenant_id'] ?? null) ? $payload['tenant_id'] : null,
                'user_id' => is_int($payload['user_id'] ?? null) ? $payload['user_id'] : null,
                'release' => is_string($payload['release'] ?? null) && $payload['release'] !== '' ? mb_substr($payload['release'], 0, 64) : null,
                'user_agent' => ErrorSanitizer::userAgent(is_string($payload['user_agent'] ?? null) ? $payload['user_agent'] : null),
            ],
        ]);
    }

    /** Primer marco de una pila de JavaScript (`at f (url:l:c)` en Chrome, `f@url:l:c` en Firefox y Safari). */
    private function firstFrame(string $stack): ?string
    {
        foreach (preg_split('/\R/', $stack) ?: [] as $line) {
            $line = trim($line);
            if (str_starts_with($line, 'at ') || preg_match('/^[^\s]*@\S+:\d+/', $line) === 1) {
                return $line;
            }
        }

        return null;
    }

    /** Las excepciones de consulta llevan los valores en el mensaje: solo el estado SQL y la consulta con `?`. */
    private function messageOf(Throwable $e): string
    {
        if ($e instanceof QueryException) {
            $info = $e->errorInfo;

            return sprintf(
                'SQLSTATE[%s] (%s) en la consulta: %s',
                is_array($info) && isset($info[0]) ? (string) $info[0] : (string) $e->getCode(),
                is_array($info) && isset($info[1]) ? (string) $info[1] : '-',
                $e->getSql(),
            );
        }

        return $e->getMessage();
    }

    /** Solo rutas y funciones, nunca los argumentos. */
    private function traceOf(Throwable $e): string
    {
        $lines = [];
        foreach ($e->getTrace() as $index => $frame) {
            $location = isset($frame['file']) ? $this->relativePath($frame['file']).':'.($frame['line'] ?? '?') : '[interno]';
            $function = ($frame['class'] ?? '').($frame['type'] ?? '').$frame['function'];
            $lines[] = "#{$index} {$location} {$function}()";
        }

        return ErrorSanitizer::text(implode("\n", $lines));
    }

    /**
     * Contexto sin datos personales (§3.1): método, ruta sin consulta, plantilla de la ruta, cliente, usuario, versión y
     * navegador resumido. Nunca cuerpo, cabeceras, cookies, email, nombre ni IP. Sin consultas a la base: el usuario
     * solo si ya estaba resuelto.
     *
     * @return Context
     */
    private function requestContext(): array
    {
        $context = [
            'method' => null,
            'path' => null,
            'route' => null,
            'tenant_id' => null,
            'user_id' => null,
            'release' => $this->release(),
            'user_agent' => null,
        ];

        try {
            $request = app()->bound('request') ? app('request') : null;
            if ($request instanceof Request && ($request->route() !== null || ! app()->runningInConsole())) {
                $route = $request->route();
                $context['method'] = $request->getMethod();
                $context['path'] = ErrorSanitizer::path($request->getPathInfo());
                $context['route'] = is_object($route) ? $route->uri() : null;
                $context['user_agent'] = ErrorSanitizer::userAgent($request->userAgent());
            }

            if (Auth::hasUser()) {
                $user = Auth::user();
                $context['user_id'] = is_numeric($user?->getAuthIdentifier()) ? (int) $user->getAuthIdentifier() : null;
                $tenantId = $user?->getAttribute('tenant_id');
                $context['tenant_id'] = is_numeric($tenantId) ? (int) $tenantId : null;
            }

            $tenants = app(TenantContext::class);
            if ($context['tenant_id'] === null && $tenants->has()) {
                $context['tenant_id'] = $tenants->id();
            }
        } catch (Throwable $failure) {
            $this->logFailure('leer el contexto', $failure);
        }

        return $context;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return Context
     */
    private function scalars(array $values): array
    {
        $clean = [];
        foreach ($values as $key => $value) {
            if (is_string($value)) {
                $clean[$key] = ErrorSanitizer::message($value);
            } elseif (is_scalar($value) || $value === null) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    /**
     * @param  Entry  $entry
     * @param  array{id: int, occurrences: int, since_alert: int, first: bool, reopened: bool}|null  $outcome  null = base caída
     * @return array<string, mixed>
     */
    private function mailDetails(array $entry, ?array $outcome): array
    {
        $trace = $entry['trace'] === null ? [] : array_slice(preg_split('/\R/', $entry['trace']) ?: [], 0, self::MAIL_TRACE_LINES);

        return [
            'report_id' => $outcome['id'] ?? null,
            'url' => $outcome === null ? null : rtrim((string) config('gesfar.app.front_url'), '/').'/platform/errores/'.$outcome['id'],
            'environment' => $this->environment(),
            'release' => $entry['context']['release'] ?? $this->release(),
            'source' => $entry['source'],
            'exception_class' => $entry['exception_class'],
            'message' => $entry['message'],
            'location' => $entry['file'] === null ? null : $entry['file'].($entry['line'] === null ? '' : ':'.$entry['line']),
            'context' => $entry['context'],
            'occurrences' => $outcome['occurrences'] ?? null,
            'occurrences_since_alert' => $outcome['since_alert'] ?? null,
            'first' => $outcome['first'] ?? false,
            'reopened' => $outcome['reopened'] ?? false,
            'trace' => $trace,
        ];
    }

    /** Base caída: error de conexión (mensaje de Laravel o código del driver en la excepción o en sus anteriores). */
    private function databaseUnavailable(Throwable $failure): bool
    {
        if ($this->causedByLostConnection($failure)) {
            return true;
        }

        for ($current = $failure; $current !== null; $current = $current->getPrevious()) {
            $codes = [];
            if ($current instanceof QueryException || $current instanceof PDOException) {
                $codes[] = $current->errorInfo[1] ?? null;
            }
            if ($current instanceof PDOException) {
                // Al conectar, PDO pone el código del driver (2002, 1040…) como código de la excepción.
                $codes[] = $current->getCode();
            }
            // «SQLSTATE[HY000] [1040] …» al conectar, «SQLSTATE[HY000]: General error: 2006 …» en una consulta.
            if (preg_match('/SQLSTATE\[\w{5}\](?:\s*\[(\d+)\]|:[^:]*:\s*(\d+)\b)/', $current->getMessage(), $match, PREG_UNMATCHED_AS_NULL) === 1) {
                $codes[] = $match[1] ?? $match[2];
            }

            foreach ($codes as $code) {
                if (is_numeric($code) && in_array((int) $code, self::DATABASE_UNAVAILABLE_CODES, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function connection(): Connection
    {
        $name = config('gesfar.monitoring.connection');

        /** @var Connection $connection */
        $connection = DB::connection(is_string($name) && $name !== '' ? $name : null);

        return $connection;
    }

    private function cache(): CacheRepository
    {
        return Cache::store((string) config('gesfar.monitoring.cache_store'));
    }

    private function fingerprintKey(string $fingerprint): string
    {
        return 'error-alert:fingerprint:'.$fingerprint;
    }

    private function alertEmail(): ?string
    {
        $email = config('gesfar.monitoring.alert_email');

        return is_string($email) && trim($email) !== '' ? trim($email) : null;
    }

    private function perFingerprintMinutes(): int
    {
        return (int) config('gesfar.monitoring.per_fingerprint_minutes');
    }

    private function release(): ?string
    {
        $release = config('gesfar.monitoring.release');

        return is_string($release) && $release !== '' ? $release : null;
    }

    private function environment(): string
    {
        return (string) app()->environment();
    }

    private function relativePath(string $path): string
    {
        $base = rtrim(base_path(), '/').'/';

        return str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
    }

    private function logFailure(string $action, Throwable $failure): void
    {
        try {
            Log::error("ErrorReporter: no se ha podido {$action}: ".$failure::class.': '.ErrorSanitizer::message($failure->getMessage()));
        } catch (Throwable) {
            error_log("ErrorReporter: no se ha podido {$action}: ".$failure::class);
        }
    }
}
