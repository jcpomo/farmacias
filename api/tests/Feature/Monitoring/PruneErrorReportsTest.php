<?php

declare(strict_types=1);

use App\Models\ErrorReport;
use App\Services\Monitoring\ErrorReporter;

it('borra los errores que no se han visto en 90 días', function () {
    config(['gesfar.monitoring.alert_email' => null]);

    app(ErrorReporter::class)->captureMessage('viejo', 'Error viejo');
    $this->travel(1)->days();
    app(ErrorReporter::class)->captureMessage('limite', 'Error en el límite');

    $this->travel(90)->days();
    app(ErrorReporter::class)->captureMessage('reciente', 'Error reciente');

    $this->artisan('gesfar:prune-error-reports')
        ->expectsOutputToContain('1 errores borrados')
        ->assertSuccessful();

    expect(ErrorReport::query()->orderBy('id')->pluck('message')->all())->toBe(['Error en el límite', 'Error reciente']);
});

it('está programado a diario', function () {
    $this->artisan('schedule:list')->expectsOutputToContain('gesfar:prune-error-reports')->assertSuccessful();
});
