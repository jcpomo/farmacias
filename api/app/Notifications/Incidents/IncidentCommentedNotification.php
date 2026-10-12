<?php

declare(strict_types=1);

namespace App\Notifications\Incidents;

use App\Services\Incidents\IncidentNotifier;

/**
 * Comentario nuevo: a los participantes. Solo campana.
 */
final class IncidentCommentedNotification extends IncidentNotification
{
    public function kind(): string
    {
        return IncidentNotifier::COMMENTED;
    }

    public function title(): string
    {
        return 'Nuevo comentario en una incidencia';
    }

    public function body(): string
    {
        return "{$this->incident->label()}: comentario de {$this->actorName()}";
    }

    protected function sendsMail(): bool
    {
        return false;
    }
}
