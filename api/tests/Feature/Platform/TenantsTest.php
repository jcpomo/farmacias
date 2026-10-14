<?php

declare(strict_types=1);

use App\Enums\TenantStatus;
use App\Models\DemoRequest;
use App\Models\Pharmacy;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\SetPasswordNotification;
use App\Services\Platform\TenantProvisioningService;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

function tenantPayload(array $overrides = []): array
{
    return array_replace_recursive([
        'tenant' => ['name' => 'Farmacia Ruzafa', 'cif' => 'B12345678', 'contact_email' => 'contacto@ruzafa.es', 'contact_phone' => '963000000'],
        'pharmacy' => ['name' => 'Farmacia Ruzafa', 'city' => 'Valencia', 'province' => 'Valencia'],
        'owner' => ['name' => 'Marta', 'last_name' => 'Ruiz', 'email' => 'marta@ruzafa.es'],
        'plan' => ['pharmacies' => 2, 'centers' => 2, 'users' => 4],
        'billing_mode' => 'trial',
    ], $overrides);
}

beforeEach(function () {
    Notification::fake();
    Sanctum::actingAs(User::factory()->superadmin()->create());
});

it('da de alta un cliente con su farmacia, roles base y Titular', function () {
    $response = $this->postJson('/api/platform/tenants', tenantPayload())->assertCreated()
        ->assertJsonPath('data.name', 'Farmacia Ruzafa')
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.pharmacies_count', 1)
        ->assertJsonPath('data.users_count', 1);

    $tenant = Tenant::query()->findOrFail($response->json('data.id'));
    $owner = User::query()->where('email', 'marta@ruzafa.es')->firstOrFail();

    expect($owner->tenant_id)->toBe($tenant->id)
        ->and(Role::query()->where('team_id', $tenant->id)->count())->toBe(4)
        ->and(inTenant($tenant, fn () => $owner->fresh()->hasRole(BaseRole::OWNER)))->toBeTrue()
        ->and(inTenant($tenant, fn () => $owner->pharmacies()->count()))->toBe(1);

    Notification::assertSentTo($owner, SetPasswordNotification::class);
});

it('el Titular dado de alta puede crear su contraseña e iniciar sesión', function () {
    $this->postJson('/api/platform/tenants', tenantPayload())->assertCreated();
    $owner = User::query()->where('email', 'marta@ruzafa.es')->firstOrFail();

    $token = null;
    Notification::assertSentTo($owner, SetPasswordNotification::class, function ($n) use (&$token) {
        $token = $n->token;

        return true;
    });

    $this->postJson('/api/auth/reset-password', ['token' => $token, 'email' => 'marta@ruzafa.es', 'password' => 'Clave12345', 'password_confirmation' => 'Clave12345', 'type' => 'set'])->assertOk();
    $this->postJson('/api/auth/login', ['email' => 'marta@ruzafa.es', 'password' => 'Clave12345'])
        ->assertOk()->assertJsonPath('data.roles', ['Titular'])->assertJsonCount(1, 'data.pharmacies');
});

it('rechaza un email de Titular ya usado aunque cambien las mayúsculas', function () {
    User::factory()->superadmin()->create(['email' => 'marta@ruzafa.es']);

    $this->postJson('/api/platform/tenants', tenantPayload(['owner' => ['email' => ' MARTA@Ruzafa.es']]))
        ->assertStatus(422)->assertJsonValidationErrors('owner.email');

    expect(Tenant::query()->count())->toBe(0);
});

it('convierte una solicitud de demo al dar de alta', function () {
    $demo = DemoRequest::factory()->create();

    $id = $this->postJson('/api/platform/tenants', tenantPayload(['demo_request_id' => $demo->id]))->assertCreated()->json('data.id');

    expect($demo->fresh()->status->value)->toBe('converted')->and($demo->fresh()->tenant_id)->toBe($id);
});

it('no permite convertir dos veces la misma solicitud', function () {
    $demo = DemoRequest::factory()->create(['status' => 'converted']);

    $this->postJson('/api/platform/tenants', tenantPayload(['demo_request_id' => $demo->id]))
        ->assertStatus(422)->assertJsonValidationErrors('demo_request_id');
});

it('lista clientes paginados con filtros y contadores', function () {
    makeTenant(['name' => 'Farmacia Alfa']);
    makeTenant(['name' => 'Farmacia Beta', 'status' => 'suspended']);

    $this->getJson('/api/platform/tenants')->assertOk()->assertJsonPath('meta.total', 2)
        ->assertJsonStructure(['data' => [['id', 'name', 'status', 'pharmacies_count', 'users_count']], 'meta']);
    $this->getJson('/api/platform/tenants?filter[status]=suspended')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Farmacia Beta');
    $this->getJson('/api/platform/tenants?search=Alfa')->assertOk()->assertJsonCount(1, 'data');
});

it('edita los datos de un cliente', function () {
    $tenant = makeTenant();

    $this->patchJson("/api/platform/tenants/{$tenant->id}", ['name' => 'Nuevo nombre', 'notes' => 'Paga por transferencia'])
        ->assertOk()->assertJsonPath('data.name', 'Nuevo nombre')->assertJsonPath('data.notes', 'Paga por transferencia');
});

it('suspender revoca los tokens y bloquea el acceso; reactivar lo devuelve', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $owner->createToken('web');

    $this->postJson("/api/platform/tenants/{$tenant->id}/suspend")->assertOk()->assertJsonPath('data.status', 'suspended');
    expect($owner->tokens()->count())->toBe(0);

    $this->postJson("/api/platform/tenants/{$tenant->id}/suspend")->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
    $this->postJson("/api/platform/tenants/{$tenant->id}/reactivate")->assertOk()->assertJsonPath('data.status', 'active');
});

it('cancelar marca la fecha y revoca los tokens', function () {
    $tenant = makeTenant();
    makeTenantUser($tenant, role: BaseRole::OWNER)->createToken('web');

    $this->postJson("/api/platform/tenants/{$tenant->id}/cancel")->assertOk()
        ->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.cancelled_at', fn ($v) => $v !== null);
    $this->postJson("/api/platform/tenants/{$tenant->id}/cancel")->assertStatus(422);
});

it('un usuario de cliente no puede gestionar clientes', function () {
    Sanctum::actingAs(makeTenantUser(makeTenant(), role: BaseRole::OWNER));

    $this->getJson('/api/platform/tenants')->assertStatus(403);
    $this->postJson('/api/platform/tenants', tenantPayload())->assertStatus(403);
});

it('la plataforma no expone datos operativos: el alta no deja farmacias fuera de su cliente', function () {
    $this->postJson('/api/platform/tenants', tenantPayload())->assertCreated();
    $tenant = Tenant::query()->sole();

    expect(inTenant($tenant, fn () => Pharmacy::query()->count()))->toBe(1);
});

it('el servicio revierte todo si la solicitud de demo ya está convertida', function () {
    $demo = DemoRequest::factory()->create(['status' => 'converted']);
    $tenants = Tenant::query()->count();

    expect(fn () => app(TenantProvisioningService::class)->provision(tenantPayload(['demo_request_id' => $demo->id, 'mode' => 'trial'])))
        ->toThrow(ValidationException::class);

    expect(Tenant::query()->count())->toBe($tenants)
        ->and(User::query()->where('email', 'marta@ruzafa.es')->exists())->toBeFalse()
        ->and(Role::query()->count())->toBe(0);
});

it('el filtro de búsqueda no ignora el valor "0"', function () {
    makeTenant(['name' => 'Farmacia 0', 'cif' => 'B1', 'contact_email' => 'a@x.es']);
    makeTenant(['name' => 'Farmacia Alfa', 'cif' => 'B2', 'contact_email' => 'b@x.es']);

    $this->getJson('/api/platform/tenants?search=0')->assertOk()->assertJsonCount(1, 'data');
});

it('suspender solo revoca los tokens del cliente suspendido', function () {
    $a = makeTenant();
    $b = makeTenant();
    makeTenantUser($a, role: BaseRole::OWNER)->createToken('web');
    $other = makeTenantUser($b, role: BaseRole::OWNER);
    $other->createToken('web');
    $admin = User::factory()->superadmin()->create();
    $admin->createToken('web');

    $this->postJson("/api/platform/tenants/{$a->id}/suspend")->assertOk();

    expect($other->tokens()->count())->toBe(1)->and($admin->tokens()->count())->toBe(1);
});

it('ignora el filtro de estado en forma de array o vacío', function () {
    makeTenant(['name' => 'Farmacia Alfa']);
    makeTenant(['name' => 'Farmacia Beta', 'status' => 'suspended']);

    $this->getJson('/api/platform/tenants?filter[status][]=x')->assertOk()->assertJsonPath('meta.total', 2);
    $this->getJson('/api/platform/tenants?filter[status]=%20')->assertOk()->assertJsonPath('meta.total', 2);
    $this->getJson('/api/platform/tenants?filter=x')->assertOk()->assertJsonPath('meta.total', 2);
});

it('un cliente nuevo está activo por defecto', function () {
    expect((new Tenant(['name' => 'Farmacia Nueva']))->status)->toBe(TenantStatus::Active);
});

it('el alta en prueba fija 15 días de prueba y los límites del plan', function () {
    $this->travelTo(now()->startOfDay());

    $id = $this->postJson('/api/platform/tenants', tenantPayload())->assertCreated()
        ->assertJsonPath('data.billing_status', 'trialing')
        ->assertJsonPath('data.limits', ['pharmacies' => 2, 'centers' => 2, 'users' => 4])
        ->json('data.id');

    expect(Tenant::query()->findOrFail($id)->trial_ends_at->toDateString())->toBe(now()->addDays(15)->toDateString());
});

it('el alta de cortesía no tiene prueba', function () {
    $this->postJson('/api/platform/tenants', tenantPayload(['billing_mode' => 'complimentary']))->assertCreated()
        ->assertJsonPath('data.billing_status', 'complimentary')
        ->assertJsonPath('data.trial_ends_at', null);
});

it('valida las cantidades del plan con los límites configurados', function () {
    $this->postJson('/api/platform/tenants', tenantPayload(['plan' => ['pharmacies' => 0, 'centers' => -1, 'users' => 501]]))
        ->assertStatus(422)->assertJsonValidationErrors(['plan.pharmacies', 'plan.centers', 'plan.users']);
    $this->postJson('/api/platform/tenants', tenantPayload(['billing_mode' => 'gratis']))
        ->assertStatus(422)->assertJsonValidationErrors('billing_mode');
});

it('filtra por estado de cobro y expone el enlace al cliente de Stripe', function () {
    $trial = makeTenant(['billing_status' => 'trialing']);
    makeTenant();
    $trial->forceFill(['stripe_id' => 'cus_123'])->save();

    $this->getJson('/api/platform/tenants?filter[billing_status]=trialing')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.has_stripe_customer', true)
        ->assertJsonPath('data.0.stripe_customer_url', 'https://dashboard.stripe.com/test/customers/cus_123');
});
