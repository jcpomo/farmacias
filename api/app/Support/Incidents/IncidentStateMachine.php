<?php

declare(strict_types=1);

namespace App\Support\Incidents;

use App\Exceptions\ApiException;
use App\Models\Incident;
use App\Models\IncidentComment;
use LogicException;

/**
 * Único sitio que conoce los estados de una incidencia (hito 6B, §3.3). Lo usan IncidentWorkflow (con la fila
 * bloqueada), los servicios que solo actúan sin resolver (editar, comentar, adjuntos) e IncidentAbilities.
 */
final class IncidentStateMachine
{
    /** Acción → estados de origen y estado de destino. */
    public const TRANSITIONS = [
        'start' => ['from' => [Incident::STATUS_OPEN], 'to' => Incident::STATUS_IN_PROGRESS],
        'resolve' => ['from' => [Incident::STATUS_OPEN, Incident::STATUS_IN_PROGRESS], 'to' => Incident::STATUS_RESOLVED],
        'reopen' => ['from' => [Incident::STATUS_RESOLVED], 'to' => Incident::STATUS_OPEN],
    ];

    /** Entrada de la línea de tiempo que deja cada transición. */
    public const ENTRY_TYPES = [
        'start' => IncidentComment::TYPE_STATUS_CHANGED,
        'resolve' => IncidentComment::TYPE_RESOLVED,
        'reopen' => IncidentComment::TYPE_REOPENED,
    ];

    public const RESOLVED = 'La incidencia está resuelta. Reábrela para hacer cambios.';

    private const ACTION_LABELS = [
        'start' => 'pasar a «En curso»',
        'resolve' => 'resolver',
        'reopen' => 'reabrir',
    ];

    public static function can(string $action, string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$action]['from'] ?? [], true);
    }

    /**
     * Estado de destino de la acción desde $status, o 422 INVALID_TRANSITION. Una acción desconocida es un error de
     * programación (LogicException), nunca un 422.
     */
    public static function target(string $action, string $status): string
    {
        if (! isset(self::TRANSITIONS[$action])) {
            throw new LogicException("Acción de incidencia desconocida: {$action}.");
        }

        if (! self::can($action, $status)) {
            $label = Incident::STATUS_LABELS[$status] ?? $status;

            throw ApiException::invalidTransition('No se puede '.self::ACTION_LABELS[$action]." una incidencia en estado «{$label}».");
        }

        return self::TRANSITIONS[$action]['to'];
    }

    public static function isResolved(string $status): bool
    {
        return $status === Incident::STATUS_RESOLVED;
    }

    /**
     * Editar, comentar, editar o borrar un comentario y añadir o borrar adjuntos solo sin resolver (si no, 422).
     */
    public static function assertNotResolved(string $status): void
    {
        if (self::isResolved($status)) {
            throw ApiException::invalidTransition(self::RESOLVED);
        }
    }
}
