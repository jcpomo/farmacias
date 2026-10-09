<?php

declare(strict_types=1);

use App\Models\CenterInvitation;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Centers\CenterOptions;
use App\Support\Permissions\BaseRole;
use App\Support\Tenancy\TenantContext;
use Database\Factories\CenterInvitationFactory;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Cliente «Farmacias Ruzafa» con dos farmacias y una invitación a ambas creada por su Titular.
 *
 * @param  array<string, mixed>  $tenantAttributes
 * @param  (callable(CenterInvitationFactory): CenterInvitationFactory)|null  $state
 * @return array{tenant: Tenant, owner: User, a: Pharmacy, b: Pharmacy, token: string, invitation: CenterInvitation}
 */
function publicInvitation(array $tenantAttributes = [], ?callable $state = null): array
{
    $tenant = makeTenant(['name' => 'Farmacias Ruzafa', ...$tenantAttributes]);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A', 'city' => 'Valencia']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B', 'city' => 'Alicante']));
    $token = Str::random(64);
    $factory = CenterInvitation::factory()->withToken($token);
    $factory = $state !== null ? $state($factory) : $factory;
    $invitation = inTenant($tenant, fn () => $factory->create(['pharmacy_ids' => [$a->id, $b->id], 'created_by' => $owner->id]));

    return compact('tenant', 'owner', 'a', 'b', 'token', 'invitation');
}

it('sin sesión devuelve el cliente, las farmacias vivas, la caducidad y las opciones, y no deja contexto de cliente', function () {
    $s = publicInvitation();
    inTenant($s['tenant'], fn () => $s['b']->delete());

    $this->getJson("/api/public/center-invitations/{$s['token']}")->assertOk()
        ->assertExactJson(['data' => [
            'tenant_name' => 'Farmacias Ruzafa',
            'pharmacies' => [['name' => 'Farmacia A', 'city' => 'Valencia']],
            'expires_at' => $s['invitation']->expires_at->toIso8601String(),
            'options' => CenterOptions::forApi(),
        ]]);

    expect(app(TenantContext::class)->has())->toBeFalse();
});

it('un token inexistente o con formato inválido responde 404', function () {
    publicInvitation();

    $this->getJson('/api/public/center-invitations/'.Str::random(64))->assertNotFound()
        ->assertExactJson(['message' => 'Esta invitación no existe o se ha anulado.', 'code' => 'NOT_FOUND']);
    $this->getJson('/api/public/center-invitations/corto')->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
});

it('una invitación revocada responde 404 aunque además esté caducada', function () {
    $s = publicInvitation(state: fn (CenterInvitationFactory $f) => $f->revoked()->expired());

    $this->getJson("/api/public/center-invitations/{$s['token']}")->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
});

it('una invitación caducada o usada responde 410 INVITATION_EXPIRED', function (string $state) {
    $s = publicInvitation(state: fn (CenterInvitationFactory $f) => $f->{$state}());

    $this->getJson("/api/public/center-invitations/{$s['token']}")->assertStatus(410)
        ->assertExactJson(['message' => 'Esta invitación ya no es válida. Pide a la farmacia un enlace nuevo.', 'code' => 'INVITATION_EXPIRED']);
})->with(['expired', 'used']);

it('si ya no queda ninguna farmacia viva responde 410', function () {
    $s = publicInvitation();
    inTenant($s['tenant'], function () use ($s): void {
        $s['a']->delete();
        $s['b']->delete();
    });

    $this->getJson("/api/public/center-invitations/{$s['token']}")->assertStatus(410)->assertJsonPath('code', 'INVITATION_EXPIRED');
});

it('un cliente suspendido, cancelado o sin suscripción vigente responde 404', function (array $tenantAttributes) {
    $s = publicInvitation($tenantAttributes);

    $this->getJson("/api/public/center-invitations/{$s['token']}")->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
})->with([
    'suspendido' => [['status' => 'suspended']],
    'cancelado' => [['status' => 'cancelled']],
    'suscripción caducada' => [['billing_status' => 'expired']],
]);

it('limita las rutas públicas a 30 peticiones por minuto e IP, también con tokens inexistentes', function () {
    foreach (range(1, 30) as $i) {
        $this->getJson('/api/public/center-invitations/'.Str::random(64))->assertNotFound();
    }

    $this->getJson('/api/public/center-invitations/'.Str::random(64))
        ->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});

it('la ruta pública no exige sesión y lleva su limitador', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RouteDefinition $route): bool => $route->uri() === 'api/public/center-invitations/{token}');

    expect($routes)->not->toBeEmpty();
    foreach ($routes as $route) {
        expect($route->gatherMiddleware())->toContain('throttle:center-invitation')->not->toContain('auth:sanctum');
    }
});
