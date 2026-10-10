<?php

declare(strict_types=1);

namespace App\Support\Shipments;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Momento de un hito (salida, entrega, lectura de temperatura). Permite registrar después lo que pasó antes (hito 5,
 * §3.2): por defecto ahora; no puede ser futuro (con el margen de gesfar.shipments.clock_tolerance_minutes) ni anterior
 * al hito previo. Siempre en UTC: Eloquent guardaría la hora local de una fecha con desfase.
 */
final class OccurredAt
{
    public const FUTURE = 'La fecha y hora no pueden ser futuras.';

    public static function resolve(?string $value, string $field, ?CarbonInterface $notBefore = null, string $beforeMessage = ''): Carbon
    {
        $at = $value === null ? now() : Carbon::parse($value)->utc();
        $limit = now()->addMinutes((int) config('gesfar.shipments.clock_tolerance_minutes'));

        if ($at->greaterThan($limit)) {
            throw ValidationException::withMessages([$field => [self::FUTURE]]);
        }

        if ($notBefore !== null && $at->lessThan($notBefore)) {
            throw ValidationException::withMessages([$field => [$beforeMessage]]);
        }

        return $at;
    }
}
