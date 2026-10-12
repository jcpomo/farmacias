<?php

declare(strict_types=1);

namespace App\Services\Incidents;

use App\Models\Incident;
use App\Models\User;
use App\Support\Incidents\IncidentHtml;
use App\Support\Incidents\IncidentStateMachine;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Cambios de estado de una incidencia (hito 6B, §3.3). Cada uno vuelve a leer la fila con lockForUpdate dentro de la
 * transacción (IncidentLocks: visibilidad y regla de la acción), revalida el estado con IncidentStateMachine y deja su
 * entrada en la línea de tiempo.
 */
final class IncidentWorkflow
{
    /** Aviso de cada transición. */
    private const NOTICES = [
        'start' => IncidentNotifier::STARTED,
        'resolve' => IncidentNotifier::RESOLVED,
        'reopen' => IncidentNotifier::REOPENED,
    ];

    public function __construct(private readonly IncidentNotifier $notifier) {}

    public function start(Incident $incident, User $actor): Incident
    {
        return $this->transition($incident, 'start', $actor, null);
    }

    /**
     * Rellena resolution_notes, resolved_at y resolved_by; la entrada `resolved` guarda también las notas. $notes llega
     * ya saneado (IncidentHtml::sanitizeNotes); unas notas en blanco son un error de programación (la validación las
     * rechaza antes con 422).
     */
    public function resolve(Incident $incident, User $actor, string $notes): Incident
    {
        if (IncidentHtml::isBlank($notes)) {
            throw new LogicException('Resolver una incidencia exige notas de resolución.');
        }

        return $this->transition($incident, 'resolve', $actor, $notes);
    }

    /**
     * Vacía la resolución vigente; las notas anteriores siguen en su entrada `resolved`.
     */
    public function reopen(Incident $incident, User $actor): Incident
    {
        return $this->transition($incident, 'reopen', $actor, null);
    }

    /**
     * @param  'start'|'resolve'|'reopen'  $action
     */
    private function transition(Incident $incident, string $action, User $actor, ?string $notes): Incident
    {
        return DB::transaction(function () use ($incident, $action, $actor, $notes): Incident {
            $locked = IncidentLocks::lock($incident, $actor, $action);
            $from = $locked->status;
            $to = IncidentStateMachine::target($action, $from);

            $resolution = match ($action) {
                'resolve' => ['resolution_notes' => $notes, 'resolved_at' => now(), 'resolved_by' => $actor->id],
                'reopen' => ['resolution_notes' => null, 'resolved_at' => null, 'resolved_by' => null],
                default => [],
            };

            $locked->forceFill([...$resolution, 'status' => $to, 'updated_by' => $actor->id])->save();

            $locked->timeline()->create([
                'user_id' => $actor->id,
                'type' => IncidentStateMachine::ENTRY_TYPES[$action],
                'body' => $action === 'resolve' ? $notes : null,
                'status_from' => $from,
                'status_to' => $to,
            ]);

            $this->notifier->notify($locked, self::NOTICES[$action], $actor);

            return $locked;
        });
    }
}
