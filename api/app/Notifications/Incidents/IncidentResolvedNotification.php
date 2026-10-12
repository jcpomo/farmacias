<?php

declare(strict_types=1);

namespace App\Notifications\Incidents;

use App\Services\Incidents\IncidentNotifier;

/**
 * Resuelta: a los participantes. Campana y email (sin las notas).
 */
final class IncidentResolvedNotification extends IncidentNotification
{
    public function kind(): string
    {
        return IncidentNotifier::RESOLVED;
    }

    public function title(): string
    {
        return 'Incidencia resuelta';
    }

    public function body(): string
    {
        return "{$this->incident->label()}: resuelta por {$this->actorName()}";
    }

    protected function sendsMail(): bool
    {
        return true;
    }
}
