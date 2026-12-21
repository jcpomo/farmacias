<?php

use App\Support\Monitoring\SchedulerHeartbeat;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('sanctum:prune-expired --hours=24')->daily();
Schedule::command('gesfar:expire-trials')->hourly();
Schedule::command('gesfar:billing-reminders')->dailyAt('09:00')->timezone('Europe/Madrid');
Schedule::command('gesfar:purge-tenants')->dailyAt('03:00')->timezone('Europe/Madrid')->withoutOverlapping()->onOneServer();
Schedule::command('gesfar:prune-notifications')->dailyAt('04:30')->timezone('Europe/Madrid')->withoutOverlapping()->onOneServer();
Schedule::command('gesfar:prune-audit')->dailyAt('04:45')->timezone('Europe/Madrid')->withoutOverlapping()->onOneServer();
Schedule::command('gesfar:prune-error-reports')->dailyAt('04:50')->timezone('Europe/Madrid')->withoutOverlapping()->onOneServer();

// Marca del scheduler (hito 8, §3.5): GET /up avisa si tiene más de 10 minutos (SCHEDULER_HEARTBEAT_CHECK).
Schedule::call(fn () => SchedulerHeartbeat::beat())->everyMinute()->name('scheduler:heartbeat');
