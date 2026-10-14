<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

it('borra los registros de más de 730 días en todos los clientes y conserva el límite exacto', function () {
    $this->travelTo(Carbon::parse('2026-10-13 10:00:00', 'UTC'));
    $a = makeTenant();
    $b = makeTenant();
    makeAuditLog($a, [], now()->subDays(731));
    $limit = makeAuditLog($a, [], now()->subDays(730));
    $recent = makeAuditLog($a, [], now()->subDay());
    makeAuditLog($b, [], now()->subDays(800));
    $other = makeAuditLog($b);

    $this->artisan('gesfar:prune-audit')
        ->expectsOutputToContain('2 registros de auditoría borrados.')
        ->assertSuccessful();

    expect(DB::table('audit_logs')->orderBy('id')->pluck('id')->all())->toBe([$limit->id, $recent->id, $other->id]);
});

it('se programa a diario', function () {
    $this->artisan('schedule:list')
        ->expectsOutputToContain('gesfar:prune-audit')
        ->assertSuccessful();
});
