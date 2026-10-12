<?php

declare(strict_types=1);

namespace App\Notifications\Incidents;

use App\Services\Incidents\IncidentNotifier;

/**
 * Incidencia nueva: a quienes ven el centro y pueden resolverla. Campana y email.
 */
final class IncidentCreatedNotification extends IncidentNotification
{
    public function kind(): string
    {
        return IncidentNotifier::CREATED;
    }

    public function title(): string
    {
        return 'Nueva incidencia';
    }

    public function body(): string
    {
        return "{$this->incident->label()}: abierta por {$this->actorName()}";
    }

    protected function sendsMail(): bool
    {
        return true;
    }
}
