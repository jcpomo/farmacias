<?php

declare(strict_types=1);

namespace App\Support\Monitoring;

use App\Services\Monitoring\ErrorReporter;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

use function Illuminate\Support\defer;

/**
 * Vigilancia de las tareas programadas (hito 8, §3.5). El scheduler deja una marca cada minuto (routes/console.php) en
 * la caché `database`, compartida por todos los contenedores, y `GET /up` la comprueba con `SCHEDULER_HEARTBEAT_CHECK`.
 *
 * - Marca de hace más de STALE_MINUTES → «stale» y aviso por ErrorReporter (huella fija, con el límite normal). El
 *   aviso se difiere (`defer()`) hasta después de enviar la respuesta: el healthcheck del compose espera 5 s y el
 *   email sale por SMTP de forma síncrona.
 * - Sin marca: «stale» solo si la API lleva más de STALE_MINUTES respondiendo a /up (FIRST_SEEN_KEY, la primera vez
 *   que /up hizo la comprobación); así un despliegue nuevo no avisa antes de que el scheduler haya podido arrancar.
 */
final class SchedulerHeartbeat
{
    public const HEARTBEAT_KEY = 'scheduler:heartbeat';

    public const FIRST_SEEN_KEY = 'health:first_seen';

    public const FINGERPRINT_KEY = 'scheduler-heartbeat';

    public const STALE_MINUTES = 10;

    public const OK = 'ok';

    public const STALE = 'stale';

    private const STORE = 'database';

    /** La deja el scheduler cada minuto. */
    public static function beat(): void
    {
        self::cache()->forever(self::HEARTBEAT_KEY, Carbon::now()->getTimestamp());
    }

    public static function enabled(): bool
    {
        return (bool) config('gesfar.monitoring.scheduler_heartbeat_check');
    }

    /**
     * Estado de la marca y, si está parada, el aviso (diferido: tras la respuesta). Puede lanzar si la caché falla.
     *
     * @return self::OK|self::STALE
     */
    public static function check(): string
    {
        $cache = self::cache();
        $now = Carbon::now();
        $limit = $now->getTimestamp() - self::STALE_MINUTES * 60;
        $beat = $cache->get(self::HEARTBEAT_KEY);

        if (is_numeric($beat)) {
            if ((int) $beat >= $limit) {
                return self::OK;
            }
        } else {
            $cache->add(self::FIRST_SEEN_KEY, $now->getTimestamp());
            $firstSeen = $cache->get(self::FIRST_SEEN_KEY);
            if (! is_numeric($firstSeen) || (int) $firstSeen >= $limit) {
                return self::OK;
            }
        }

        $message = is_numeric($beat)
            ? 'Las tareas programadas no se ejecutan: la última marca del scheduler es de hace '.intdiv($now->getTimestamp() - (int) $beat, 60).' minutos.'
            : 'Las tareas programadas no se ejecutan: no hay marca del scheduler.';
        $context = ['last_heartbeat_at' => is_numeric($beat) ? Carbon::createFromTimestamp((int) $beat)->utc()->toIso8601String() : null];

        // Tras enviar la respuesta (InvokeDeferredCallbacks; con FrankenPHP, después de frankenphp_finish_request), y
        // también si /up responde 503 por la cola (`always`).
        defer(fn () => app(ErrorReporter::class)->captureMessage(self::FINGERPRINT_KEY, $message, $context), always: true);

        return self::STALE;
    }

    private static function cache(): Repository
    {
        return Cache::store(self::STORE);
    }
}
