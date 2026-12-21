<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Monitoring\SchedulerHeartbeat;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * GET /up (hito 7, §3.4): healthcheck del contenedor y del monitor externo. 200 si responde la base de datos y la cola
 * no tiene trabajos que debieron empezar hace más de 15 minutos (los programados para más tarde y los que un worker ya
 * está ejecutando no cuentan); 503 si no. La respuesta nunca lleva datos de clientes ni el motivo del fallo.
 *
 * Con `SCHEDULER_HEARTBEAT_CHECK` (hito 8, §3.5) añade `scheduler: ok|stale` y, si está parado, avisa por
 * ErrorReporter (SchedulerHeartbeat). El estado HTTP no depende de ello: el compose usa /up como healthcheck del
 * contenedor `api`, que no debe reiniciarse porque el scheduler se haya parado.
 */
final class HealthController extends Controller
{
    public const MAX_QUEUE_DELAY_MINUTES = 15;

    public function __invoke(): JsonResponse
    {
        try {
            DB::select('select 1');

            $stuck = DB::table((string) config('queue.connections.database.table', 'jobs'))
                ->whereNull('reserved_at')
                ->where('available_at', '<=', now()->subMinutes(self::MAX_QUEUE_DELAY_MINUTES)->getTimestamp())
                ->exists();
        } catch (Throwable $e) {
            report($e);

            return response()->json(['status' => 'down'], 503);
        }

        $body = ['status' => $stuck ? 'down' : 'up'];

        if (SchedulerHeartbeat::enabled()) {
            try {
                $body['scheduler'] = SchedulerHeartbeat::check();
            } catch (Throwable $e) {
                // Sin caché no se sabe: se omite el campo y el estado no cambia.
                report($e);
            }
        }

        return response()->json($body, $stuck ? 503 : 200);
    }
}
