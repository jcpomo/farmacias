<?php

declare(strict_types=1);

namespace App\Notifications\Incidents;

use App\Services\Incidents\IncidentNotifier;

/**
 * Reabierta: a los participantes y a quienes ven el centro y pueden resolverla. Campana y email.
 */
final class IncidentReopenedNotification extends IncidentNotification
{
    public function kind(): string
    {
        return IncidentNotifier::REOPENED;
    }

    public function title(): string
    {
        return 'Incidencia reabierta';
    }

    public function body(): string
    {
        return "{$this->incident->label()}: reabierta por {$this->actorName()}";
    }

    protected function sendsMail(): bool
    {
        return true;
    }
}
