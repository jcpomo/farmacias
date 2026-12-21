<?php

declare(strict_types=1);

namespace App\Http\Resources\Platform;

use App\Models\ErrorReport;
use Illuminate\Http\Request;

/**
 * Ficha de un error de la plataforma (hito 8, §3.4): la fila del listado más el contexto de la última vez, la pila y
 * el estado de los avisos.
 *
 * @mixin ErrorReport
 */
class ErrorReportResource extends ErrorReportListResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return array_merge(parent::toArray($request), [
            'trace' => $this->trace,
            'context' => $this->last_context,
            'occurrences_since_alert' => $this->occurrences_since_alert,
            'last_alerted_at' => $this->last_alerted_at?->toIso8601String(),
        ]);
    }
}
