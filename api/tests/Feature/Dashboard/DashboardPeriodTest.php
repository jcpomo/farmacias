<?php

declare(strict_types=1);

use App\Support\Dashboard\DashboardPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $range
 * @return array{0: string, 1: string}
 */
function panelRange(array $range): array
{
    expect($range[0]->getTimezone()->getName())->toBe('UTC')
        ->and($range[1]->getTimezone()->getName())->toBe('UTC');

    return [$range[0]->toDateTimeString(), $range[1]->toDateTimeString()];
}

it('hoy y la semana (lunes a domingo) son los de Madrid, pasados a UTC', function () {
    // Martes 13/10/2026 a las 23:30 en Madrid (UTC+2).
    $this->travelTo(Carbon::parse('2026-10-13 21:30:00', 'UTC'));

    expect(panelRange(DashboardPeriod::today()))->toBe(['2026-10-12 22:00:00', '2026-10-13 22:00:00'])
        ->and(panelRange(DashboardPeriod::week()))->toBe(['2026-10-11 22:00:00', '2026-10-18 22:00:00']);
});

it('a las 00:30 en Madrid ya es el día siguiente aunque en UTC siga siendo el anterior', function () {
    $this->travelTo(Carbon::parse('2026-10-13 22:30:00', 'UTC'));

    expect(panelRange(DashboardPeriod::today()))->toBe(['2026-10-13 22:00:00', '2026-10-14 22:00:00'])
        ->and(panelRange(DashboardPeriod::week()))->toBe(['2026-10-11 22:00:00', '2026-10-18 22:00:00']);
});

it('el domingo a las 23:59:59 sigue en la semana; el lunes a las 00:00 empieza la siguiente', function () {
    $this->travelTo(Carbon::parse('2026-10-18 21:59:59', 'UTC'));
    expect(panelRange(DashboardPeriod::week()))->toBe(['2026-10-11 22:00:00', '2026-10-18 22:00:00']);

    // La semana del 19/10 termina tras el cambio de hora del 25/10: el lunes 26 a las 00:00 (UTC+1) son las 23:00 UTC.
    $this->travelTo(Carbon::parse('2026-10-18 22:00:00', 'UTC'));
    expect(panelRange(DashboardPeriod::week()))->toBe(['2026-10-18 22:00:00', '2026-10-25 23:00:00']);
});

it('el día del cambio de hora dura 25 horas', function () {
    $this->travelTo(Carbon::parse('2026-10-25 12:00:00', 'UTC'));

    expect(panelRange(DashboardPeriod::today()))->toBe(['2026-10-24 22:00:00', '2026-10-25 23:00:00'])
        ->and(panelRange(DashboardPeriod::week()))->toBe(['2026-10-18 22:00:00', '2026-10-25 23:00:00']);
});

it('usa la zona horaria configurada en display_timezone', function () {
    config(['gesfar.app.display_timezone' => 'America/New_York']);
    // Lunes 12/10/2026 a las 23:00 en Nueva York (UTC-4), martes 13 en UTC.
    $this->travelTo(Carbon::parse('2026-10-13 03:00:00', 'UTC'));

    expect(panelRange(DashboardPeriod::today()))->toBe(['2026-10-12 04:00:00', '2026-10-13 04:00:00'])
        ->and(panelRange(DashboardPeriod::week()))->toBe(['2026-10-12 04:00:00', '2026-10-19 04:00:00']);
});
