<?php

declare(strict_types=1);

namespace App\Support\Incidents;

use App\Models\TenantSequence;

final class IncidentCodes
{
    /**
     * INC-{año}-{0000} con la clave `incidents.{año}`; el año, en display_timezone. Se llama dentro de la transacción del
     * alta: si el alta falla, el número no se consume.
     */
    public static function next(): string
    {
        $year = now()->timezone((string) config('gesfar.app.display_timezone'))->year;

        return sprintf('INC-%d-%04d', $year, TenantSequence::next("incidents.{$year}"));
    }
}
