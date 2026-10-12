<?php

declare(strict_types=1);

namespace App\Support\Incidents;

use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\User;

/**
 * Quién puede qué sobre una incidencia (hito 6B, §3.4). La Policy usa la parte de permisos y autoría (403); la ficha
 * (`abilities`, `can_edit`, `can_delete`) la combina con el estado. No comprueba la visibilidad: quien recibe la ficha
 * ya ve la incidencia.
 */
final class IncidentAbilities
{
    public const COMMENT_EDIT_MINUTES = 15;

    public const COMMENT_WINDOW_EXPIRED = 'Solo puedes editar o borrar tu comentario durante los 15 minutos siguientes a publicarlo.';

    public const NOT_COMMENT_AUTHOR = 'Solo quien escribió el comentario puede editarlo o borrarlo.';

    /**
     * Editar fecha, título y descripción, y añadir o borrar adjuntos de la incidencia.
     */
    public static function mayEdit(User $user, Incident $incident): bool
    {
        return $user->checkPermissionTo('incidents.update') || $incident->created_by === $user->id;
    }

    /**
     * Pasar a «en curso» y resolver.
     */
    public static function mayProgress(User $user, Incident $incident): bool
    {
        return $user->checkPermissionTo('incidents.resolve') || $incident->created_by === $user->id;
    }

    public static function mayReopen(User $user): bool
    {
        return $user->checkPermissionTo('incidents.resolve');
    }

    public static function mayComment(User $user): bool
    {
        return $user->checkPermissionTo('incidents.comment');
    }

    public static function mayDelete(User $user): bool
    {
        return $user->checkPermissionTo('incidents.delete');
    }

    /**
     * La regla de permisos y autoría de una acción sobre la incidencia (la misma que aplica IncidentPolicy). La usan los
     * servicios para revalidarla con la fila bloqueada (IncidentLocks).
     *
     * @param  'update'|'start'|'resolve'|'reopen'|'comment'  $action
     */
    public static function allows(string $action, User $user, Incident $incident): bool
    {
        return match ($action) {
            'update' => self::mayEdit($user, $incident),
            'start', 'resolve' => self::mayProgress($user, $incident),
            'reopen' => self::mayReopen($user),
            'comment' => self::mayComment($user),
        };
    }

    /**
     * null si puede editar o borrar el comentario; si no, el motivo. Con incidents.update, siempre; si no, solo su autor
     * y antes de que pasen COMMENT_EDIT_MINUTES desde su creación.
     */
    public static function commentDenial(User $user, IncidentComment $comment): ?string
    {
        if ($user->checkPermissionTo('incidents.update')) {
            return null;
        }

        if ($comment->user_id !== $user->id) {
            return self::NOT_COMMENT_AUTHOR;
        }

        $deadline = $comment->created_at?->copy()->addMinutes(self::COMMENT_EDIT_MINUTES);

        return $deadline !== null && now()->lessThan($deadline) ? null : self::COMMENT_WINDOW_EXPIRED;
    }

    /**
     * @return array{update: bool, start: bool, resolve: bool, reopen: bool, comment: bool, delete: bool}
     */
    public static function for(Incident $incident, User $viewer): array
    {
        $status = $incident->status;
        $unresolved = ! IncidentStateMachine::isResolved($status);

        return [
            'update' => $unresolved && self::mayEdit($viewer, $incident),
            'start' => IncidentStateMachine::can('start', $status) && self::mayProgress($viewer, $incident),
            'resolve' => IncidentStateMachine::can('resolve', $status) && self::mayProgress($viewer, $incident),
            'reopen' => IncidentStateMachine::can('reopen', $status) && self::mayReopen($viewer),
            'comment' => $unresolved && self::mayComment($viewer),
            'delete' => self::mayDelete($viewer),
        ];
    }

    /**
     * @return array{can_edit: bool, can_delete: bool}
     */
    public static function forEntry(IncidentComment $entry, Incident $incident, User $viewer): array
    {
        $allowed = $entry->type === IncidentComment::TYPE_COMMENT
            && ! IncidentStateMachine::isResolved($incident->status)
            && self::commentDenial($viewer, $entry) === null;

        return ['can_edit' => $allowed, 'can_delete' => $allowed];
    }
}
