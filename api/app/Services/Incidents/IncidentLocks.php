<?php

declare(strict_types=1);

namespace App\Services\Incidents;

use App\Exceptions\ApiException;
use App\Models\Incident;
use App\Models\User;
use App\Support\Incidents\IncidentAbilities;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Lectura de la incidencia con lockForUpdate dentro de la transacción de cada acción (hito 6B, §3.5). Revalida lo que
 * la Policy comprobó antes, porque pudo cambiar mientras se esperaba el bloqueo: visible para $actor (si no, 404) y,
 * con $action, la regla de esa acción (si no, 403 FORBIDDEN). El estado lo revalida después quien llama (422).
 */
final class IncidentLocks
{
    /**
     * @param  'update'|'start'|'resolve'|'reopen'|'comment'|null  $action
     */
    public static function lock(Incident $incident, User $actor, ?string $action = null): Incident
    {
        $locked = Incident::query()->whereKey($incident->id)->lockForUpdate()->firstOrFail();

        if (! $locked->isVisibleTo($actor)) {
            throw (new ModelNotFoundException)->setModel(Incident::class, [$incident->id]);
        }

        if ($action !== null && ! IncidentAbilities::allows($action, $actor, $locked)) {
            throw ApiException::forbidden();
        }

        return $locked;
    }
}
