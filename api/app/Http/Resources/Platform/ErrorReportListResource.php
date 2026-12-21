<?php

declare(strict_types=1);

namespace App\Http\Resources\Platform;

use App\Models\ErrorReport;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Fila del listado de errores de la plataforma (hito 8, §3.4). Sin pila ni contexto: van en ErrorReportResource.
 *
 * @mixin ErrorReport
 */
class ErrorReportListResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'source' => $this->source,
            'exception_class' => $this->exception_class,
            'message' => $this->message,
            'file' => $this->file,
            'line' => $this->line,
            'occurrences' => $this->occurrences,
            'status' => $this->resolved_at === null ? 'open' : 'resolved',
            'first_seen_at' => $this->first_seen_at->toIso8601String(),
            'last_seen_at' => $this->last_seen_at->toIso8601String(),
            'resolved_at' => $this->resolved_at?->toIso8601String(),
        ];
    }
}
