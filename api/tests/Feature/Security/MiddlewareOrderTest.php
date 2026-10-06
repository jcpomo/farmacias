<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Route::middleware(['api', 'auth:sanctum', 'tenant'])->prefix('api/_test')->group(function () {
        Route::get('/pharmacies/{pharmacy}', fn (Pharmacy $pharmacy) => response()->json(['data' => ['id' => $pharmacy->id]]));
    });
});

it('el route binding de un modelo de cliente se resuelve con el cliente ya fijado', function () {
    $tenant = makeTenant();
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::OWNER));

    $this->getJson("/api/_test/pharmacies/{$pharmacy->id}")->assertOk()->assertJsonPath('data.id', $pharmacy->id);
});

it('el route binding no encuentra farmacias de otro cliente', function () {
    $other = makeTenant();
    $foreign = inTenant($other, fn () => Pharmacy::factory()->create());
    Sanctum::actingAs(makeTenantUser(makeTenant(), role: BaseRole::OWNER));

    $this->getJson("/api/_test/pharmacies/{$foreign->id}")->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
});

it('un cliente suspendido recibe TENANT_SUSPENDED antes del route binding', function () {
    $tenant = makeTenant();
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::OWNER));
    $tenant->forceFill(['status' => 'suspended'])->save();

    $this->getJson("/api/_test/pharmacies/{$pharmacy->id}")->assertStatus(403)->assertJsonPath('code', 'TENANT_SUSPENDED');
});

it('un usuario de cliente recibe 403 en /platform/tenants/{id} exista o no el cliente', function () {
    $tenant = makeTenant();
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::OWNER));

    $this->getJson('/api/platform/tenants/999999')->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
    $this->getJson("/api/platform/tenants/{$tenant->id}")->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
});
