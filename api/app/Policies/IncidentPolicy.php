<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\User;
use App\Support\Api\ErrorCode;
use App\Support\Incidents\IncidentAbilities;
use Illuminate\Auth\Access\Response;

/**
 * 404 si la incidencia no es visible (no se revela que existe), 403 si se ve pero falta el permiso (hito 6B, §3.4).
 * El estado lo validan los servicios con la fila bloqueada (422 INVALID_TRANSITION), no la Policy.
 */
final class IncidentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->checkPermissionTo('incidents.view');
    }

    /**
     * incidents.create y también incidents.view: no se crea lo que no se va a poder ver. Que el centro sea visible y no
     * esté borrado lo valida StoreIncidentRequest (422 en center_id) y lo revalida IncidentService dentro de la transacción.
     */
    public function create(User $user): bool
    {
        return $user->checkPermissionTo('incidents.create') && $user->checkPermissionTo('incidents.view');
    }

    public function view(User $user, Incident $incident): Response
    {
        return $this->hidden($user, $incident) ?? Response::allow();
    }

    public function update(User $user, Incident $incident): Response
    {
        return $this->hidden($user, $incident) ?? $this->allowIf(IncidentAbilities::mayEdit($user, $incident));
    }

    /**
     * Añadir adjuntos a una incidencia ya creada: la misma regla que editarla.
     */
    public function addAttachments(User $user, Incident $incident): Response
    {
        return $this->update($user, $incident);
    }

    public function start(User $user, Incident $incident): Response
    {
        return $this->hidden($user, $incident) ?? $this->allowIf(IncidentAbilities::mayProgress($user, $incident));
    }

    public function resolve(User $user, Incident $incident): Response
    {
        return $this->hidden($user, $incident) ?? $this->allowIf(IncidentAbilities::mayProgress($user, $incident));
    }

    public function reopen(User $user, Incident $incident): Response
    {
        return $this->hidden($user, $incident) ?? $this->allowIf(IncidentAbilities::mayReopen($user));
    }

    public function comment(User $user, Incident $incident): Response
    {
        return $this->hidden($user, $incident) ?? $this->allowIf(IncidentAbilities::mayComment($user));
    }

    public function delete(User $user, Incident $incident): Response
    {
        return $this->hidden($user, $incident) ?? $this->allowIf(IncidentAbilities::mayDelete($user));
    }

    /**
     * El comentario llega por scopeBindings: es de esta incidencia y de tipo comment.
     */
    public function updateComment(User $user, Incident $incident, IncidentComment $comment): Response
    {
        return $this->hidden($user, $incident) ?? $this->commentResponse($user, $comment);
    }

    public function deleteComment(User $user, Incident $incident, IncidentComment $comment): Response
    {
        return $this->hidden($user, $incident) ?? $this->commentResponse($user, $comment);
    }

    private function hidden(User $user, Incident $incident): ?Response
    {
        return $incident->isVisibleTo($user) ? null : Response::denyAsNotFound();
    }

    private function allowIf(bool $allowed): Response
    {
        return $allowed ? Response::allow() : Response::deny();
    }

    private function commentResponse(User $user, IncidentComment $comment): Response
    {
        $denial = IncidentAbilities::commentDenial($user, $comment);

        return $denial === null ? Response::allow() : Response::deny($denial, ErrorCode::Forbidden->value);
    }
}
