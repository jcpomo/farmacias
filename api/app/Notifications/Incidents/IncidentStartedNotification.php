<?php

declare(strict_types=1);

namespace App\Notifications\Incidents;

use App\Services\Incidents\IncidentNotifier;

/**
 * Pasa a «en curso»: a quien la creó. Solo campana.
 */
final class IncidentStartedNotification extends IncidentNotification
{
    public function kind(): string
    {
        return IncidentNotifier::STARTED;
    }

    public function title(): string
    {
        return 'Incidencia en curso';
    }

    public function body(): string
    {
        return "{$this->incident->label()}: pasada a en curso por {$this->actorName()}";
    }

    protected function sendsMail(): bool
    {
        return false;
    }
}
