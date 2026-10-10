<?php

declare(strict_types=1);

use App\Support\Permissions\BaseRole;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

it('borra los leídos de más de 90 días y todos los de más de 180, en todos los clientes', function () {
    $this->travelTo(Carbon::parse('2026-10-10 10:00:00', 'UTC'));
    $a = makeTenant();
    $b = makeTenant();
    $ana = makeTenantUser($a, role: BaseRole::PHARMACIST);
    $bruno = makeTenantUser($b, role: BaseRole::PHARMACIST);
    makeBellNotification($ana, 'Leído hace 91 días', now()->subDays(91), now()->subDays(91));
    $readRecent = makeBellNotification($ana, 'Leído, de hace 89 días', now()->subDays(89), now()->subDay());
    $unread179 = makeBellNotification($ana, 'Sin leer, de hace 179 días', now()->subDays(179));
    makeBellNotification($ana, 'Sin leer, de hace 181 días', now()->subDays(181));
    makeBellNotification($bruno, 'Otro cliente, leído hace 100 días', now()->subDays(100), now()->subDays(95));
    $brunoRecent = makeBellNotification($bruno, 'Otro cliente, reciente');

    $this->artisan('gesfar:prune-notifications')
        ->expectsOutputToContain('3 avisos borrados.')
        ->assertSuccessful();

    expect(DB::table('notifications')->pluck('id')->sort()->values()->all())
        ->toBe(collect([$readRecent->id, $unread179->id, $brunoRecent->id])->sort()->values()->all());
});

it('conserva los avisos que están justo en el límite del plazo (comparación estricta)', function () {
    $this->travelTo(Carbon::parse('2026-10-10 10:00:00', 'UTC'));
    $ana = makeTenantUser(makeTenant(), role: BaseRole::PHARMACIST);
    $read90 = makeBellNotification($ana, 'Leído, de hace 90 días', now()->subDays(90), now()->subDays(90));
    $unread180 = makeBellNotification($ana, 'Sin leer, de hace 180 días', now()->subDays(180));

    $this->artisan('gesfar:prune-notifications')
        ->expectsOutputToContain('0 avisos borrados.')
        ->assertSuccessful();

    expect(DB::table('notifications')->pluck('id')->sort()->values()->all())
        ->toBe(collect([$read90->id, $unread180->id])->sort()->values()->all());
});

it('los plazos salen de la configuración', function () {
    expect(config('gesfar.notifications.prune_read_after_days'))->toBe(90)
        ->and(config('gesfar.notifications.prune_all_after_days'))->toBe(180);
});

it('se programa a diario', function () {
    $this->artisan('schedule:list')
        ->expectsOutputToContain('gesfar:prune-notifications')
        ->assertSuccessful();
});
