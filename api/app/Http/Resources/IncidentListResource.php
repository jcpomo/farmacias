<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Center;
use App\Models\Incident;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Fila del listado de incidencias. Necesita `center` y `creator` cargados y `comments_count` (withCount('comments')).
 *
 * @mixin Incident
 */
class IncidentListResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $center = $this->center;
        assert($center instanceof Center);

        return [
            'id' => $this->id,
            'code' => $this->code,
            'title' => $this->title,
            'status' => $this->status,
            'incident_date' => $this->incident_date->format('Y-m-d'),
            'center' => ['id' => $center->id, 'name' => $center->nombre_centro],
            'created_by' => IncidentResource::person($this->creator),
            'comments_count' => (int) $this->comments_count,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
