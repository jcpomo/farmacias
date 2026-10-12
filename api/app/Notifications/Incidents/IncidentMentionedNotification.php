<?php

declare(strict_types=1);

namespace App\Notifications\Incidents;

use App\Services\Incidents\IncidentNotifier;

/**
 * Mención nueva (alta, edición de la descripción o comentario): al mencionado. Campana y email.
 */
final class IncidentMentionedNotification extends IncidentNotification
{
    public function kind(): string
    {
        return IncidentNotifier::MENTIONED;
    }

    public function title(): string
    {
        return 'Te han mencionado en una incidencia';
    }

    public function body(): string
    {
        return "{$this->actorName()} te ha mencionado en {$this->incident->label()}";
    }

    protected function sendsMail(): bool
    {
        return true;
    }
}
