<?php

declare(strict_types=1);

use App\Contracts\BillingGateway;
use App\Exceptions\TenantHasLiveSubscription;
use App\Models\PlatformEvent;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Export\ExportFailed;
use App\Services\Purge\AuditPurger;
use App\Services\Purge\CentersPurger;
use App\Services\Purge\CoreTenantPurger;
use App\Services\Purge\IncidentsPurger;
use App\Services\Purge\PurgeResult;
use App\Services\Purge\TenantPurger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeBillingGateway;

it('borra todos los datos del cliente vencido y deja intactos los demás', function () {
    Storage::fake('files');
    $victim = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);
    $other = fullTenant();
    $victimId = $victim->id;

    $this->artisan('gesfar:purge-tenants')->assertSuccessful();

    expect(Tenant::query()->find($victimId))->toBeNull();
    foreach (tablesWith('tenant_id') as $table) {
        expect(DB::table($table)->where('tenant_id', $victimId)->count())->toBe(0, "Quedan filas en {$table}");
    }
    foreach (tablesWith('team_id') as $table) {
        expect(DB::table($table)->where('team_id', $victimId)->count())->toBe(0, "Quedan filas en {$table}");
    }
    $survivor = fn (string $table, string $column = 'tenant_id') => DB::table($table)->where($column, $other->id)->count();
    expect($survivor('pharmacies'))->toBe(1)
        ->and($survivor('center_invitations'))->toBe(1)
        ->and($survivor('tenant_consents'))->toBe(1)
        ->and($survivor('tenant_notices'))->toBe(1)
        ->and($survivor('notifications'))->toBe(2)
        ->and($survivor('subscriptions'))->toBe(1)
        ->and($survivor('files'))->toBe(6)
        ->and($survivor('shipments'))->toBe(2)
        ->and($survivor('shipment_items'))->toBe(1)
        ->and($survivor('shipment_signatures'))->toBe(1)
        ->and($survivor('incidents'))->toBe(1)
        ->and($survivor('incident_comments'))->toBe(1)
        ->and($survivor('incident_mentions'))->toBe(1)
        ->and($survivor('audit_logs'))->toBe(1)
        ->and($survivor('tenant_sequences'))->toBe(2)
        ->and($survivor('centers'))->toBe(2)
        ->and(DB::table('center_pharmacy')->count())->toBe(2)
        ->and(DB::table('center_user')->count())->toBe(1)
        ->and(DB::table('pharmacy_user')->count())->toBe(1)
        ->and(DB::table('password_reset_tokens')->count())->toBe(1)
        ->and(DB::table('password_set_tokens')->count())->toBe(1);
    expect(DB::table('personal_access_tokens')->count())->toBe(1)
        ->and(Storage::disk('files')->exists("tenants/{$victimId}"))->toBeFalse()
        ->and(Storage::disk('files')->exists("tenants/{$other->id}/documentos/a.pdf"))->toBeTrue()
        ->and(User::query()->where('tenant_id', $other->id)->count())->toBe(1)
        ->and(Role::query()->where('team_id', $other->id)->count())->toBe(4)
        ->and(billing()->preparedTenants)->toBe([$victimId])
        ->and(PlatformEvent::query()->where('type', 'tenant_purged')->sole()->payload)->toBe(['tenant_id' => $victimId]);
});

it('no borra cuentas cuyo borrado aún no ha llegado ni cuentas no caducadas', function () {
    Storage::fake('files');
    fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->addDay()]);
    fullTenant(['billing_status' => 'active', 'purge_scheduled_at' => now()->subDay()]);

    $this->artisan('gesfar:purge-tenants')->assertSuccessful();

    expect(Tenant::query()->count())->toBe(2);
});

it('si Stripe falla no borra nada para no seguir cobrando a una cuenta sin datos', function () {
    Storage::fake('files');
    $tenant = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);
    app()->instance(BillingGateway::class, new class extends FakeBillingGateway
    {
        public function prepareForPurge(Tenant $tenant): void
        {
            throw new RuntimeException('Stripe caído');
        }
    });

    expect(fn () => app(TenantPurger::class)->purge($tenant))->toThrow(RuntimeException::class);
    expect(Tenant::query()->find($tenant->id))->not->toBeNull()
        ->and(User::query()->where('tenant_id', $tenant->id)->count())->toBe(1);
});

it('no borra si el cliente se reactivó tras cargarlo el comando', function () {
    Storage::fake('files');
    $tenant = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);
    $stale = Tenant::query()->findOrFail($tenant->id);
    DB::table('tenants')->where('id', $tenant->id)->update(['billing_status' => 'active', 'purge_scheduled_at' => null]);

    expect(app(TenantPurger::class)->purge($stale))->toBe(PurgeResult::StateChanged)
        ->and(Tenant::query()->find($tenant->id))->not->toBeNull()
        ->and(User::query()->where('tenant_id', $tenant->id)->count())->toBe(1)
        ->and(Storage::disk('files')->exists("tenants/{$tenant->id}/documentos/a.pdf"))->toBeTrue()
        ->and(PlatformEvent::query()->count())->toBe(0);
});

it('no borra ni cancela si Stripe tiene una suscripción viva', function () {
    Storage::fake('files');
    Exceptions::fake();
    $tenant = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);
    billing()->liveSubscriptionsInStripe = 1;

    expect(app(TenantPurger::class)->purge($tenant))->toBe(PurgeResult::LiveSubscription)
        ->and(Tenant::query()->find($tenant->id))->not->toBeNull()
        ->and(User::query()->where('tenant_id', $tenant->id)->count())->toBe(1)
        ->and(billing()->preparedTenants)->toBe([]);
    Exceptions::assertReported(TenantHasLiveSubscription::class);
});

it('borra un cliente sin stripe_id sin llamar a la pasarela', function () {
    Storage::fake('files');
    $tenant = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);
    DB::table('tenants')->where('id', $tenant->id)->update(['stripe_id' => null]);

    expect(app(TenantPurger::class)->purge(Tenant::query()->findOrFail($tenant->id)))->toBe(PurgeResult::Purged)
        ->and(Tenant::query()->find($tenant->id))->toBeNull()
        ->and(billing()->preparedTenants)->toBe([]);
});

it('no borra si se pospuso el borrado tras cargar el cliente', function () {
    Storage::fake('files');
    $tenant = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);
    $stale = Tenant::query()->findOrFail($tenant->id);
    DB::table('tenants')->where('id', $tenant->id)->update(['billing_status' => 'expired', 'purge_scheduled_at' => now()->addDays(30)]);

    expect(app(TenantPurger::class)->purge($stale))->toBe(PurgeResult::StateChanged)
        ->and(Tenant::query()->find($tenant->id))->not->toBeNull()
        ->and(User::query()->where('tenant_id', $tenant->id)->count())->toBe(1);
});

it('no borra un cliente activo aunque tenga fecha de borrado pasada', function () {
    Storage::fake('files');
    $tenant = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);
    $stale = Tenant::query()->findOrFail($tenant->id);
    DB::table('tenants')->where('id', $tenant->id)->update(['billing_status' => 'active', 'purge_scheduled_at' => now()->subDay()]);

    expect(app(TenantPurger::class)->purge($stale))->toBe(PurgeResult::StateChanged)
        ->and(Tenant::query()->find($tenant->id))->not->toBeNull();
});

it('force omite solo la fecha: borra un caducado con fecha futura', function () {
    Storage::fake('files');
    $tenant = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->addDays(10)]);

    expect(app(TenantPurger::class)->purge($tenant, force: true))->toBe(PurgeResult::Purged)
        ->and(Tenant::query()->find($tenant->id))->toBeNull();
});

it('force no borra un cliente activo', function () {
    Storage::fake('files');
    $tenant = fullTenant(['billing_status' => 'active']);

    expect(app(TenantPurger::class)->purge($tenant, force: true))->toBe(PurgeResult::StateChanged)
        ->and(Tenant::query()->find($tenant->id))->not->toBeNull();
});

it('al borrar caduca en Stripe los Checkouts abiertos del cliente a través de la pasarela', function () {
    Storage::fake('files');
    $tenant = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);

    expect(app(TenantPurger::class)->purge($tenant))->toBe(PurgeResult::Purged)
        ->and(billing()->preparedTenants)->toBe([$tenant->id])
        ->and(billing()->expiredCheckoutsFor)->toBe([$tenant->id]);
});

it('IncidentsPurger va antes de CentersPurger y de CoreTenantPurger', function () {
    $order = array_map(fn (object $purger): string => $purger::class, iterator_to_array(app()->tagged('gesfar.purgers'), false));
    $position = fn (string $class): int|false => array_search($class, $order, true);

    expect($position(IncidentsPurger::class))->not->toBeFalse()
        ->and($position(CentersPurger::class))->not->toBeFalse()
        ->and($position(CoreTenantPurger::class))->not->toBeFalse()
        ->and($position(IncidentsPurger::class))->toBeLessThan($position(CentersPurger::class))
        ->and($position(IncidentsPurger::class))->toBeLessThan($position(CoreTenantPurger::class));
});

it('AuditPurger va justo antes de CoreTenantPurger', function () {
    $order = array_map(fn (object $purger): string => $purger::class, iterator_to_array(app()->tagged('gesfar.purgers'), false));
    $position = fn (string $class): int|false => array_search($class, $order, true);

    expect($position(AuditPurger::class))->toBeInt()
        ->and($position(AuditPurger::class))->toBe($position(CoreTenantPurger::class) - 1);
});

it('con EXPORT_BEFORE_PURGE exporta el cliente cifrado antes de borrarlo', function () {
    Storage::fake('files');
    Storage::fake('exports');
    fakeAgeEncryption();
    config(['gesfar.export.before_purge' => true]);
    $tenant = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);

    $this->artisan('gesfar:purge-tenants')->assertSuccessful();

    $exports = Storage::disk('exports')->files('exports');
    expect(Tenant::query()->find($tenant->id))->toBeNull()
        ->and($exports)->toHaveCount(1)
        ->and($exports[0])->toStartWith("exports/tenant-{$tenant->id}-");
});

it('si la exportación previa falla no borra nada', function () {
    Storage::fake('files');
    Storage::fake('exports');
    Exceptions::fake();
    config(['gesfar.export.before_purge' => true, 'gesfar.export.age_recipient' => 'age1'.str_repeat('q', 58)]);
    Process::fake(['*' => Process::result(errorOutput: 'age: error', exitCode: 1)]);
    $tenant = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);

    $this->artisan('gesfar:purge-tenants')->assertSuccessful();

    expect(Tenant::query()->find($tenant->id))->not->toBeNull()
        ->and(User::query()->where('tenant_id', $tenant->id)->count())->toBe(1)
        ->and(Storage::disk('exports')->allFiles())->toBe([])
        ->and(billing()->preparedTenants)->toBe([]);
    Exceptions::assertReported(ExportFailed::class);
});

it('no exporta un cliente que ya no toca borrar, ni ninguno sin EXPORT_BEFORE_PURGE', function () {
    Storage::fake('files');
    Storage::fake('exports');
    fakeAgeEncryption();
    config(['gesfar.export.before_purge' => true]);
    $active = fullTenant(['billing_status' => 'active']);

    expect(app(TenantPurger::class)->purge($active, force: true))->toBe(PurgeResult::StateChanged);
    Process::assertNothingRan();

    config(['gesfar.export.before_purge' => false]);
    $expired = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);

    expect(app(TenantPurger::class)->purge($expired))->toBe(PurgeResult::Purged);
    Process::assertNothingRan();
});

it('EXPORT_BEFORE_PURGE vale false salvo en producción', function () {
    expect(config('gesfar.export.before_purge'))->toBeFalse();
});

it('bloquea las suscripciones del cliente antes que la fila del cliente, en el mismo orden que el webhook de Stripe', function () {
    Storage::fake('files');
    $tenant = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);
    $locks = [];
    DB::listen(function ($query) use (&$locks): void {
        $sql = strtolower($query->sql);
        if (str_contains($sql, 'for update')) {
            $locks[] = str_contains($sql, 'from `subscriptions`') ? 'subscriptions' : (str_contains($sql, 'from `tenants`') ? 'tenants' : 'other');
        }
    });

    expect(app(TenantPurger::class)->purge($tenant))->toBe(PurgeResult::Purged);

    $subscriptions = array_search('subscriptions', $locks, true);
    $tenants = array_search('tenants', $locks, true);
    expect($subscriptions)->toBeInt()
        ->and($tenants)->toBeInt()
        ->and($subscriptions)->toBeLessThan($tenants);
});
