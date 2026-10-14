<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Sanctum::actingAs(User::factory()->superadmin()->create()));

it('amplía la prueba de una cuenta caducada y la desbloquea', function () {
    $this->travelTo(now()->startOfDay());
    $tenant = makeTenant(['billing_status' => 'expired', 'trial_ends_at' => now()->subDays(2), 'purge_scheduled_at' => now()->addDays(28), 'billing_blocked_at' => now()->subDays(2)]);

    $this->postJson("/api/platform/tenants/{$tenant->id}/billing/extend-trial", ['days' => 7])->assertOk()
        ->assertJsonPath('data.billing_status', 'trialing')
        ->assertJsonPath('data.purge_scheduled_at', null);

    expect($tenant->refresh()->trial_ends_at->toDateString())->toBe(now()->addDays(7)->toDateString());
});

it('amplía una prueba vigente desde su fecha de fin', function () {
    $this->travelTo(now()->startOfDay());
    $tenant = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(5)]);

    $this->postJson("/api/platform/tenants/{$tenant->id}/billing/extend-trial", ['days' => 10])->assertOk();

    expect($tenant->refresh()->trial_ends_at->toDateString())->toBe(now()->addDays(15)->toDateString());
});

it('no amplía la prueba de una cuenta activa ni acepta días fuera de rango', function () {
    $tenant = makeTenant();

    $this->postJson("/api/platform/tenants/{$tenant->id}/billing/extend-trial", ['days' => 7])->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
    $this->postJson("/api/platform/tenants/{$tenant->id}/billing/extend-trial", ['days' => 91])->assertStatus(422)->assertJsonValidationErrors('days');
});

it('marca y quita la cortesía', function () {
    $tenant = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(3)]);

    $this->postJson("/api/platform/tenants/{$tenant->id}/billing/complimentary", ['pharmacies' => 3, 'centers' => 4, 'users' => 9])->assertOk()
        ->assertJsonPath('data.billing_status', 'complimentary')
        ->assertJsonPath('data.limits', ['pharmacies' => 3, 'centers' => 4, 'users' => 9])
        ->assertJsonPath('data.trial_ends_at', null);

    $this->postJson("/api/platform/tenants/{$tenant->id}/billing/restart-trial")->assertOk()
        ->assertJsonPath('data.billing_status', 'trialing');
});

it('los límites manuales solo valen en prueba o cortesía y respetan el uso', function () {
    $active = makeTenant();
    $this->putJson("/api/platform/tenants/{$active->id}/billing/limits", ['pharmacies' => 2, 'centers' => 0, 'users' => 2])
        ->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');

    $trial = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(3)]);
    User::factory()->for($trial)->count(3)->create();
    $this->putJson("/api/platform/tenants/{$trial->id}/billing/limits", ['pharmacies' => 2, 'centers' => 0, 'users' => 2])
        ->assertStatus(422)->assertJsonPath('code', 'PLAN_BELOW_USAGE');
    $this->putJson("/api/platform/tenants/{$trial->id}/billing/limits", ['pharmacies' => 2, 'centers' => 1, 'users' => 5])
        ->assertOk()->assertJsonPath('data.limits.users', 5);
});

it('pospone el borrado de una cuenta caducada', function () {
    $tenant = makeTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->addDays(2)]);
    $before = $tenant->purge_scheduled_at->copy();

    $this->postJson("/api/platform/tenants/{$tenant->id}/billing/postpone-purge", ['days' => 30])->assertOk();

    expect($tenant->refresh()->purge_scheduled_at->toDateString())->toBe($before->addDays(30)->toDateString());
});

it('fuerza el borrado solo de cuentas caducadas y con el nombre exacto', function () {
    $active = makeTenant(['name' => 'Farmacia Activa']);
    $this->postJson("/api/platform/tenants/{$active->id}/billing/purge", ['confirm_name' => 'Farmacia Activa'])
        ->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');

    $expired = makeTenant(['name' => 'Farmacia Vencida', 'billing_status' => 'expired', 'purge_scheduled_at' => now()->addDays(10)]);
    $this->postJson("/api/platform/tenants/{$expired->id}/billing/purge", ['confirm_name' => 'farmacia vencida'])
        ->assertStatus(422)->assertJsonValidationErrors('confirm_name');
    $this->postJson("/api/platform/tenants/{$expired->id}/billing/purge", ['confirm_name' => 'Farmacia Vencida'])->assertNoContent();

    expect(Tenant::query()->find($expired->id))->toBeNull();
});

it('no borra si Stripe tiene una suscripción viva', function () {
    $tenant = makeTenant(['name' => 'Farmacia Viva', 'billing_status' => 'expired', 'purge_scheduled_at' => now()->addDays(10)]);
    DB::table('tenants')->where('id', $tenant->id)->update(['stripe_id' => 'cus_live']);
    billing()->liveSubscriptionsInStripe = 1;

    $this->postJson("/api/platform/tenants/{$tenant->id}/billing/purge", ['confirm_name' => 'Farmacia Viva'])
        ->assertStatus(409)->assertJsonPath('code', 'RESOURCE_IN_USE');

    expect(Tenant::query()->find($tenant->id))->not->toBeNull();
});

it('un usuario de cliente no puede usar las acciones de plataforma', function () {
    $tenant = makeTenant();
    Sanctum::actingAs(makeTenantUser($tenant, role: 'Titular'));

    $this->postJson("/api/platform/tenants/{$tenant->id}/billing/extend-trial", ['days' => 7])->assertStatus(403);
});

it('no pasa a cortesía a un cliente con suscripción viva', function (string $status) {
    $tenant = makeTenant(['max_users' => 7]);
    $tenant->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_'.$status, 'stripe_status' => $status]);
    $before = $tenant->billing_status;

    $this->postJson("/api/platform/tenants/{$tenant->id}/billing/complimentary", ['pharmacies' => 3, 'centers' => 4, 'users' => 9])
        ->assertStatus(409)->assertJsonPath('code', 'RESOURCE_IN_USE');

    $tenant->refresh();
    expect($tenant->billing_status)->toBe($before)->and($tenant->max_users)->toBe(7);
})->with(['active', 'past_due']);

it('la cortesía respeta el uso actual', function () {
    $tenant = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(3)]);
    User::factory()->for($tenant)->count(3)->create();

    $this->postJson("/api/platform/tenants/{$tenant->id}/billing/complimentary", ['pharmacies' => 2, 'centers' => 1, 'users' => 2])
        ->assertStatus(422)->assertJsonPath('code', 'PLAN_BELOW_USAGE');
});

it('no pospone el borrado ni reinicia la prueba fuera de su estado', function () {
    $tenant = makeTenant();

    $this->postJson("/api/platform/tenants/{$tenant->id}/billing/postpone-purge", ['days' => 5])
        ->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
    $this->postJson("/api/platform/tenants/{$tenant->id}/billing/restart-trial")
        ->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
});

it('si la exportación previa falla, el borrado forzado responde EXPORT_FAILED y no borra nada', function () {
    Storage::fake('exports');
    config(['gesfar.export.before_purge' => true, 'gesfar.export.age_recipient' => null]);
    $tenant = makeTenant(['name' => 'Farmacia Vencida', 'billing_status' => 'expired', 'purge_scheduled_at' => now()->addDays(10)]);

    $this->postJson("/api/platform/tenants/{$tenant->id}/billing/purge", ['confirm_name' => 'Farmacia Vencida'])
        ->assertStatus(500)->assertJsonPath('code', 'EXPORT_FAILED');

    expect(Tenant::query()->find($tenant->id))->not->toBeNull();
});
