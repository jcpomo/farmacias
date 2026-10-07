<?php

declare(strict_types=1);

use App\Enums\BillingStatus;
use App\Exceptions\ApiException;
use App\Models\Tenant;
use App\Notifications\Billing\AccountBlockedNotification;
use App\Services\Billing\BillingLifecycle;
use App\Support\Billing\PlanQuantities;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

beforeEach(fn () => Notification::fake());

function lifecycle(): BillingLifecycle
{
    return app(BillingLifecycle::class);
}

/**
 * Carga el cliente en memoria y después cambia la fila por debajo, como haría un webhook concurrente.
 *
 * @param  array<string, mixed>  $tenantAttributes
 * @param  array<string, mixed>  $rowChanges
 */
function staleTenant(array $tenantAttributes, array $rowChanges): Tenant
{
    $tenant = makeTenant($tenantAttributes);
    $stale = Tenant::query()->findOrFail($tenant->id);
    DB::table('tenants')->where('id', $tenant->id)->update($rowChanges);

    return $stale;
}

it('expire no bloquea a un cliente que pagó después de cargarlo y no envía el aviso', function () {
    $stale = staleTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->subMinute()], ['billing_status' => 'active', 'trial_ends_at' => null]);
    $owner = makeTenantUser($stale, role: BaseRole::OWNER);

    lifecycle()->expire($stale);

    $fresh = $stale->fresh();
    expect($fresh->billing_status)->toBe(BillingStatus::Active)
        ->and($fresh->billing_blocked_at)->toBeNull()
        ->and($fresh->purge_scheduled_at)->toBeNull()
        ->and($stale->billing_status)->toBe(BillingStatus::Active)
        ->and(DB::table('tenant_notices')->where('tenant_id', $stale->id)->count())->toBe(0);
    Notification::assertNotSentTo($owner, AccountBlockedNotification::class);
});

it('expire no bloquea una prueba ampliada después de cargarla', function () {
    $stale = staleTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->subMinute()], ['trial_ends_at' => now()->addDays(7)]);

    lifecycle()->expire($stale);

    expect($stale->fresh()->billing_status)->toBe(BillingStatus::Trialing);
    Notification::assertNothingSent();
});

it('expire bloquea y avisa cuando la fila no ha cambiado', function () {
    $tenant = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->subMinute()]);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);

    lifecycle()->expire($tenant);

    expect($tenant->fresh()->billing_status)->toBe(BillingStatus::Expired)
        ->and($tenant->billing_status)->toBe(BillingStatus::Expired);
    Notification::assertSentTo($owner, AccountBlockedNotification::class);
});

it('transition no pisa una cortesía aplicada después de cargar el cliente', function () {
    $stale = staleTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDay()], ['billing_status' => 'complimentary', 'trial_ends_at' => null]);

    lifecycle()->transition($stale, BillingStatus::Active);

    expect($stale->fresh()->billing_status)->toBe(BillingStatus::Complimentary);
});

it('pasar a activa o impago borra la fecha de fin de prueba', function (BillingStatus $to) {
    $tenant = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(5)]);

    lifecycle()->transition($tenant, $to);

    expect($tenant->fresh()->trial_ends_at)->toBeNull()->and($tenant->fresh()->billing_status)->toBe($to);
})->with([BillingStatus::Active, BillingStatus::PastDue]);

it('ampliar la prueba revalida el estado actual de la fila', function () {
    $stale = staleTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDay()], ['billing_status' => 'active', 'trial_ends_at' => null]);

    expect(fn () => lifecycle()->extendTrial($stale, 7))->toThrow(ApiException::class);
    expect($stale->fresh()->billing_status)->toBe(BillingStatus::Active)
        ->and($stale->fresh()->trial_ends_at)->toBeNull();
});

it('la cortesía revalida que no haya pagado entretanto', function () {
    $tenant = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDay()]);
    $stale = Tenant::query()->findOrFail($tenant->id);
    $tenant->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_1', 'stripe_status' => 'active']);
    DB::table('tenants')->where('id', $tenant->id)->update(['billing_status' => 'active']);

    expect(fn () => lifecycle()->makeComplimentary($stale, new PlanQuantities(1, 0, 1)))->toThrow(ApiException::class);
    expect($stale->fresh()->billing_status)->toBe(BillingStatus::Active);
});

it('reiniciar la prueba revalida el estado actual de la fila', function () {
    $stale = staleTenant(['billing_status' => 'complimentary'], ['billing_status' => 'active']);

    expect(fn () => lifecycle()->restartTrial($stale))->toThrow(ApiException::class);
    expect($stale->fresh()->billing_status)->toBe(BillingStatus::Active);
});

it('posponer el borrado parte de la fecha actual de la fila', function () {
    $this->travelTo(now()->startOfDay());
    $stale = staleTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->addDays(2)], ['purge_scheduled_at' => now()->addDays(10)]);

    lifecycle()->postponePurge($stale, 5);

    expect($stale->fresh()->purge_scheduled_at->toDateString())->toBe(now()->addDays(15)->toDateString());
});

it('posponer el borrado de un cliente que ya pagó no hace nada', function () {
    $stale = staleTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->addDays(2)], ['billing_status' => 'active', 'purge_scheduled_at' => null]);

    expect(fn () => lifecycle()->postponePurge($stale, 5))->toThrow(ApiException::class);
    expect($stale->fresh()->purge_scheduled_at)->toBeNull();
});
