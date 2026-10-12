<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Center;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\User;
use App\Support\Incidents\IncidentAbilities;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * Ficha de la incidencia (contrato del hito 6B). Usar siempre IncidentResource::detail(), que carga las relaciones.
 * `abilities`, `center.visible` y `can_edit`/`can_delete` dependen de quien consulta.
 *
 * @mixin Incident
 */
class IncidentResource extends JsonResource
{
    public static function detail(Incident $incident): self
    {
        $incident->load([
            'center', 'creator', 'resolver', 'attachments.uploader',
            'timeline.author', 'timeline.attachments.uploader',
        ]);

        return new self($incident);
    }

    /**
     * @return array{id: int, name: string}|null
     */
    public static function person(?User $user): ?array
    {
        return $user === null ? null : ['id' => $user->id, 'name' => trim($user->name.' '.$user->last_name)];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        assert($viewer instanceof User);
        $incident = $this->resource;
        assert($incident instanceof Incident);
        $center = $incident->center;
        assert($center instanceof Center);

        return [
            'id' => $incident->id,
            'code' => $incident->code,
            'title' => $incident->title,
            'status' => $incident->status,
            'incident_date' => $incident->incident_date->format('Y-m-d'),
            'description' => $incident->description,
            'resolution_notes' => $incident->resolution_notes,
            'resolved_at' => $incident->resolved_at?->toIso8601String(),
            'resolved_by' => self::person($incident->resolver),
            // visible = quien consulta puede abrir la ficha del centro (centers.view y el centro visible).
            'center' => [
                'id' => $center->id,
                'name' => $center->nombre_centro,
                'visible' => Gate::forUser($viewer)->allows('view', $center),
            ],
            'created_by' => self::person($incident->creator),
            'attachments' => FileResource::collection($incident->attachments)->resolve($request),
            'timeline' => $incident->timeline->map(fn (IncidentComment $entry): array => [
                'id' => $entry->id,
                'type' => $entry->type,
                'author' => self::person($entry->author),
                'body' => $entry->body,
                'status_from' => $entry->status_from,
                'status_to' => $entry->status_to,
                'edited_at' => $entry->edited_at?->toIso8601String(),
                'created_at' => $entry->created_at?->toIso8601String(),
                'attachments' => FileResource::collection($entry->attachments)->resolve($request),
                ...IncidentAbilities::forEntry($entry, $incident, $viewer),
            ])->values()->all(),
            'abilities' => IncidentAbilities::for($incident, $viewer),
            'created_at' => $incident->created_at?->toIso8601String(),
            'updated_at' => $incident->updated_at?->toIso8601String(),
        ];
    }
}
