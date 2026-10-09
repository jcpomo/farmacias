<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Laravel\Sanctum\Sanctum;

/**
 * Farmacias A y B. «Los Olivos» (A, Valencia, activo), «Los Pinos» (A, Alicante, pendiente) y «El Mar» (B, Castellón, inactivo).
 *
 * @param  array<string, mixed>  $tenantAttributes
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, owner: User, pharmacist: User, olivos: Center, pinos: Center, mar: Center}
 */
function centerListScenario(array $tenantAttributes = []): array
{
    $tenant = makeTenant($tenantAttributes);
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $pharmacist->pharmacies()->attach($a->id);
    $olivos = makeCenter($tenant, [$a], ['nombre_centro' => 'Residencia Los Olivos', 'ciudad' => 'Valencia']);
    $pinos = makeCenter($tenant, [$a], ['nombre_centro' => 'Residencia Los Pinos', 'ciudad' => 'Alicante', 'status' => 'pending']);
    $mar = makeCenter($tenant, [$b], ['nombre_centro' => 'Residencia El Mar', 'ciudad' => 'Castellón', 'status' => 'inactive']);

    return compact('tenant', 'a', 'b', 'owner', 'pharmacist', 'olivos', 'pinos', 'mar');
}

/**
 * @return list<string>
 */
function listedCenterNames(mixed $response): array
{
    return array_column($response->json('data'), 'nombre_centro');
}

it('el titular lista los centros con la forma de listado', function () {
    $s = centerListScenario();
    Sanctum::actingAs($s['owner']);

    $response = $this->getJson('/api/centers?sort=nombre_centro')->assertOk()->assertJsonPath('meta.total', 3);

    expect(listedCenterNames($response))->toBe(['Residencia El Mar', 'Residencia Los Olivos', 'Residencia Los Pinos'])
        ->and($response->json('data.1'))->toBe([
            'id' => $s['olivos']->id,
            'nombre_centro' => 'Residencia Los Olivos',
            'ciudad' => 'Valencia',
            'provincia' => 'Valencia',
            'status' => 'active',
            'plazas_autorizadas' => 120,
            'plazas_ocupadas' => 110,
            'avatar_url' => null,
            'pharmacies' => [['id' => $s['a']->id, 'name' => 'Farmacia A']],
            'deleted_at' => null,
        ]);
});

it('busca por nombre o ciudad, filtra por estado y farmacia y ordena', function () {
    $s = centerListScenario();
    Sanctum::actingAs($s['owner']);

    expect(listedCenterNames($this->getJson('/api/centers?search=castell')))->toBe(['Residencia El Mar'])
        ->and(listedCenterNames($this->getJson('/api/centers?search=pinos')))->toBe(['Residencia Los Pinos'])
        ->and(listedCenterNames($this->getJson('/api/centers?filter[status]=pending')))->toBe(['Residencia Los Pinos'])
        ->and(listedCenterNames($this->getJson("/api/centers?filter[pharmacy]={$s['b']->id}")))->toBe(['Residencia El Mar'])
        ->and(listedCenterNames($this->getJson('/api/centers?sort=-ciudad')))->toBe(['Residencia Los Olivos', 'Residencia El Mar', 'Residencia Los Pinos'])
        ->and(listedCenterNames($this->getJson('/api/centers?sort=status')))->toBe(['Residencia Los Olivos', 'Residencia El Mar', 'Residencia Los Pinos']);
});

it('el farmacéutico solo lista los centros de sus farmacias y no filtra por farmacias ajenas', function () {
    $s = centerListScenario();
    Sanctum::actingAs($s['pharmacist']);

    expect(listedCenterNames($this->getJson('/api/centers?sort=nombre_centro')))->toBe(['Residencia Los Olivos', 'Residencia Los Pinos'])
        ->and(listedCenterNames($this->getJson("/api/centers?filter[pharmacy]={$s['b']->id}")))->toBe([]);
    $this->getJson("/api/centers/{$s['mar']->id}")->assertNotFound();
});

it('el catálogo de opciones devuelve las 29 listas con valor y etiqueta', function () {
    $s = centerListScenario();
    Sanctum::actingAs($s['pharmacist']);

    $response = $this->getJson('/api/centers/options')->assertOk()
        ->assertJsonPath('data.estados_centro.0', ['value' => 'active', 'label' => 'Activo'])
        ->assertJsonPath('data.plantas.0', ['value' => 'planta_baja', 'label' => 'Planta Baja'])
        ->assertJsonPath('data.dias_semana.6', ['value' => 'domingo', 'label' => 'Domingo']);
    expect(array_keys($response->json('data')))->toHaveCount(29);

    Sanctum::actingAs(makeTenantUser($s['tenant'], role: BaseRole::DRIVER));
    $this->getJson('/api/centers/options')->assertForbidden();
    $this->getJson('/api/centers')->assertForbidden();
});

it('borrar manda el centro a la papelera, que solo ve quien tiene centers.delete', function () {
    $s = centerListScenario();
    Sanctum::actingAs($s['pharmacist']);
    $this->deleteJson("/api/centers/{$s['olivos']->id}")->assertForbidden();
    $this->getJson('/api/centers?filter[trashed]=only')->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN')
        ->assertJsonPath('message', 'No tienes permiso para ver los centros eliminados.');

    Sanctum::actingAs($s['owner']);
    $this->deleteJson("/api/centers/{$s['olivos']->id}")->assertNoContent();

    expect(listedCenterNames($this->getJson('/api/centers')))->not->toContain('Residencia Los Olivos');
    $trashed = $this->getJson('/api/centers?filter[trashed]=only')->assertOk()->assertJsonPath('meta.total', 1);
    expect($trashed->json('data.0.nombre_centro'))->toBe('Residencia Los Olivos')
        ->and($trashed->json('data.0.deleted_at'))->not->toBeNull();
    $this->getJson("/api/centers/{$s['olivos']->id}")->assertNotFound();
    expect(inTenant($s['tenant'], fn () => $s['olivos']->pharmacies()->count()))->toBe(1);
});

it('restaura un centro con sus farmacias y sin centers.delete responde 403', function () {
    $s = centerListScenario();
    inTenant($s['tenant'], fn () => $s['olivos']->delete());

    Sanctum::actingAs($s['pharmacist']);
    $this->postJson("/api/centers/{$s['olivos']->id}/restore")->assertForbidden();

    Sanctum::actingAs($s['owner']);
    $this->postJson("/api/centers/{$s['olivos']->id}/restore", ['pharmacy_ids' => [$s['b']->id]])->assertOk()
        ->assertJsonPath('data.deleted_at', null)
        ->assertJsonPath('data.pharmacies', [['id' => $s['a']->id, 'name' => 'Farmacia A']]);
    $this->getJson("/api/centers/{$s['olivos']->id}")->assertOk();
});

it('un centro sin farmacias vivas pide pharmacy_ids para restaurarse', function () {
    $s = centerListScenario();
    inTenant($s['tenant'], function () use ($s): void {
        $s['mar']->delete();
        $s['b']->delete();
    });
    Sanctum::actingAs($s['owner']);

    $this->postJson("/api/centers/{$s['mar']->id}/restore")->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonPath('errors.pharmacy_ids.0', 'Este centro ya no tiene farmacias. Elige al menos una para restaurarlo.');
    $this->postJson("/api/centers/{$s['mar']->id}/restore", ['pharmacy_ids' => [999999]])->assertStatus(422)
        ->assertJsonValidationErrors('pharmacy_ids.0');
    $this->postJson("/api/centers/{$s['mar']->id}/restore", ['pharmacy_ids' => [$s['a']->id]])->assertOk()
        ->assertJsonPath('data.pharmacies', [['id' => $s['a']->id, 'name' => 'Farmacia A']]);
});

it('restaurar un centro activo exige plaza; uno pendiente no', function () {
    $s = centerListScenario(['max_centers' => 1]);
    inTenant($s['tenant'], function () use ($s): void {
        $s['olivos']->delete();
        $s['pinos']->delete();
    });
    makeCenter($s['tenant'], [$s['a']]);
    Sanctum::actingAs($s['owner']);

    $this->postJson("/api/centers/{$s['olivos']->id}/restore")->assertStatus(422)->assertJsonPath('code', 'PLAN_LIMIT_REACHED');
    expect(inTenant($s['tenant'], fn () => Center::onlyTrashed()->whereKey($s['olivos']->id)->exists()))->toBeTrue();
    $this->postJson("/api/centers/{$s['pinos']->id}/restore")->assertOk()->assertJsonPath('data.status', 'pending');
});

it('aísla el listado, el borrado y la restauración entre clientes', function () {
    $victim = centerListScenario();
    $intruder = centerListScenario();
    inTenant($victim['tenant'], fn () => $victim['pinos']->delete());

    assertTenantIsolation($this, $intruder['owner'], $victim['olivos']->id, [
        'list' => '/api/centers',
        'delete' => '/api/centers/{id}',
        'post' => ['/api/centers/{id}/restore'],
    ]);
    assertTenantIsolation($this, $intruder['owner'], $victim['pinos']->id, [
        'list' => '/api/centers?filter[trashed]=only',
        'post' => ['/api/centers/{id}/restore'],
    ]);
});

it('restaurar un centro que conserva una farmacia viva ignora pharmacy_ids sin validarlo', function () {
    $s = centerListScenario();
    inTenant($s['tenant'], fn () => $s['olivos']->delete());
    Sanctum::actingAs($s['owner']);

    $this->postJson("/api/centers/{$s['olivos']->id}/restore", ['pharmacy_ids' => [999999]])->assertOk()
        ->assertJsonPath('data.pharmacies', [['id' => $s['a']->id, 'name' => 'Farmacia A']]);
    expect(inTenant($s['tenant'], fn () => $s['olivos']->pharmacies()->pluck('pharmacies.id')->all()))->toBe([$s['a']->id]);
});
