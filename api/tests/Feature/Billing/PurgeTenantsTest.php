<?php

declare(strict_types=1);

use App\Contracts\BillingGateway;
use App\Models\Pharmacy;
use App\Models\PlatformEvent;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantConsent;
use App\Models\User;
use App\Services\Purge\TenantPurger;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeBillingGateway;

function fullTenant(array $attributes = []): Tenant
{
    $tenant = makeTenant($attributes);
    $tenant->forceFill(['stripe_id' => 'cus_'.$tenant->id])->save();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $owner->createToken('web');
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $owner->pharmacies()->attach($pharmacy->id);
    TenantConsent::query()->create(['tenant_id' => $tenant->id, 'terms_accepted_at' => now(), 'privacy_accepted_at' => now()]);
    DB::table('tenant_notices')->insert(['tenant_id' => $tenant->id, 'type' => 'blocked', 'reference' => 'x', 'sent_at' => now()]);
    $tenant->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_'.$tenant->id, 'stripe_status' => 'canceled']);
    Storage::disk('local')->put("tenants/{$tenant->id}/documentos/a.pdf", 'pdf');

    return $tenant;
}

/**
 * @return list<string>
 */
function tablesWith(string $column): array
{
    return collect(Schema::getTables())->pluck('name')->filter(fn (string $t) => Schema::hasColumn($t, $column))->values()->all();
}

it('borra todos los datos del cliente vencido y deja intactos los demás', function () {
    Storage::fake('local');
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
    expect(DB::table('personal_access_tokens')->count())->toBe(1)
        ->and(Storage::disk('local')->exists("tenants/{$victimId}"))->toBeFalse()
        ->and(Storage::disk('local')->exists("tenants/{$other->id}/documentos/a.pdf"))->toBeTrue()
        ->and(User::query()->where('tenant_id', $other->id)->count())->toBe(1)
        ->and(Role::query()->where('team_id', $other->id)->count())->toBe(4)
        ->and(billing()->cancelledTenants)->toBe([$victimId])
        ->and(PlatformEvent::query()->where('type', 'tenant_purged')->sole()->payload)->toBe(['tenant_id' => $victimId]);
});

it('no borra cuentas cuyo borrado aún no ha llegado ni cuentas no caducadas', function () {
    Storage::fake('local');
    fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->addDay()]);
    fullTenant(['billing_status' => 'active', 'purge_scheduled_at' => now()->subDay()]);

    $this->artisan('gesfar:purge-tenants')->assertSuccessful();

    expect(Tenant::query()->count())->toBe(2);
});

it('si Stripe falla no borra nada para no seguir cobrando a una cuenta sin datos', function () {
    Storage::fake('local');
    $tenant = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);
    app()->instance(BillingGateway::class, new class extends FakeBillingGateway
    {
        public function cancelSubscriptions(Tenant $tenant): void
        {
            throw new RuntimeException('Stripe caído');
        }
    });

    expect(fn () => app(TenantPurger::class)->purge($tenant))->toThrow(RuntimeException::class);
    expect(Tenant::query()->find($tenant->id))->not->toBeNull();
});
