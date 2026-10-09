<?php

declare(strict_types=1);

namespace App\Support\Shipments;

use App\Models\TenantSequence;

final class ShipmentCodes
{
    /**
     * ALB-{año}-{0000} con la clave `shipments.{año}`; el año, en la zona horaria del usuario (display_timezone).
     * Pasado 9999 crece a 5 cifras. Se llama dentro de la transacción del alta: si el alta falla, el número no se consume.
     */
    public static function next(): string
    {
        $year = now()->timezone((string) config('gesfar.app.display_timezone'))->year;

        return sprintf('ALB-%d-%04d', $year, TenantSequence::next("shipments.{$year}"));
    }
}
