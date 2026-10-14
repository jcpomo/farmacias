<?php

declare(strict_types=1);

namespace App\Support\Dashboard;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * «Hoy» y «esta semana» (lunes a domingo) del panel (hito 6C, §2 y §4) en display_timezone, como intervalos [inicio,
 * fin) en UTC para comparar con scheduled_at. El fin se calcula sumando un día o una semana en la zona local: el día del
 * cambio de hora dura 23 o 25 horas, igual que los filtros date_from/date_to del listado de albaranes.
 */
final class DashboardPeriod
{
    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function today(): array
    {
        $start = self::localNow()->startOfDay();

        return [$start->utc(), $start->addDay()->utc()];
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function week(): array
    {
        // Lunes explícito: Carbon 3 puede tomar el primer día de la semana del locale.
        $start = self::localNow()->startOfWeek(CarbonInterface::MONDAY);

        return [$start->utc(), $start->addWeek()->utc()];
    }

    private static function localNow(): CarbonImmutable
    {
        return now()->toImmutable()->setTimezone((string) config('gesfar.app.display_timezone'));
    }
}
