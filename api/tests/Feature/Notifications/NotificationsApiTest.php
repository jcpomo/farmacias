<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * Ana y Bruno en el mismo cliente; el intruso, Titular de otro cliente.
 *
 * @param  array<string, mixed>  $tenantAttributes
 * @return array{tenant: Tenant, ana: User, bruno: User, intruder: User}
 */
function inboxScenario(array $tenantAttributes = []): array
{
    $tenant = makeTenant($tenantAttributes);
    $ana = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $bruno = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $intruder = makeTenantUser(makeTenant(), role: BaseRole::OWNER);

    return compact('tenant', 'ana', 'bruno', 'intruder');
}

it('lista los avisos propios del más reciente al más antiguo con la forma del contrato', function () {
    $this->travelTo(Carbon::parse('2026-10-10 10:00:00', 'UTC'));
    $s = inboxScenario();
    $old = makeBellNotification($s['ana'], 'Antiguo', now()->subDays(2));
    $new = makeBellNotification($s['ana'], 'Nuevo', now()->subHour(), now());
    makeBellNotification($s['bruno'], 'De Bruno');
    Sanctum::actingAs($s['ana']);

    $this->getJson('/api/notifications')->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0', [
            'id' => $new->id,
            'kind' => 'shipment.failed',
            'title' => 'Nuevo',
            'body' => 'ALB-2026-0001 · Residencia Los Olivos',
            'url' => '/albaranes/1',
            'actor' => ['id' => 7, 'name' => 'Ana Ruiz'],
            'read_at' => '2026-10-10T10:00:00+00:00',
            'created_at' => '2026-10-10T09:00:00+00:00',
        ])
        ->assertJsonPath('data.1.id', $old->id)
        ->assertJsonPath('data.1.read_at', null);
});

it('filter[unread]=true deja solo los no leídos; otro valor no filtra; per_page y page paginan', function () {
    $s = inboxScenario();
    $unread = makeBellNotification($s['ana'], 'Sin leer');
    makeBellNotification($s['ana'], 'Leído', readAt: now());
    Sanctum::actingAs($s['ana']);

    $this->getJson('/api/notifications?filter[unread]=true')->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $unread->id);
    $this->getJson('/api/notifications?filter[unread]=false')->assertOk()->assertJsonPath('meta.total', 2);
    $this->getJson('/api/notifications?filter[unread][]=true')->assertOk()->assertJsonPath('meta.total', 2);
    $this->getJson('/api/notifications?per_page=1&page=2')->assertOk()
        ->assertJsonPath('meta.per_page', 1)
        ->assertJsonPath('meta.current_page', 2)
        ->assertJsonCount(1, 'data');
});

it('el contador cuenta solo los no leídos propios', function () {
    $s = inboxScenario();
    makeBellNotification($s['ana'], 'Uno');
    makeBellNotification($s['ana'], 'Dos');
    makeBellNotification($s['ana'], 'Leído', readAt: now());
    makeBellNotification($s['bruno'], 'De Bruno');
    Sanctum::actingAs($s['ana']);

    $this->getJson('/api/notifications/unread-count')->assertOk()->assertExactJson(['data' => ['count' => 2]]);
});

it('marcar uno como leído devuelve el aviso y es idempotente (conserva el primer read_at)', function () {
    $this->travelTo(Carbon::parse('2026-10-10 10:00:00', 'UTC'));
    $s = inboxScenario();
    $notification = makeBellNotification($s['ana']);
    Sanctum::actingAs($s['ana']);

    $this->postJson("/api/notifications/{$notification->id}/read")->assertOk()
        ->assertJsonPath('data.id', $notification->id)
        ->assertJsonPath('data.title', 'Entrega fallida')
        ->assertJsonPath('data.read_at', '2026-10-10T10:00:00+00:00');

    $this->travel(1)->hours();
    $this->postJson("/api/notifications/{$notification->id}/read")->assertOk()
        ->assertJsonPath('data.read_at', '2026-10-10T10:00:00+00:00');
    $this->getJson('/api/notifications/unread-count')->assertOk()->assertJsonPath('data.count', 0);
});

it('marcar todos actualiza solo los no leídos propios y la segunda vez no cambia nada', function () {
    $this->travelTo(Carbon::parse('2026-10-10 10:00:00', 'UTC'));
    $s = inboxScenario();
    $alreadyRead = makeBellNotification($s['ana'], 'Leído antes', readAt: now()->subDay());
    makeBellNotification($s['ana'], 'Uno');
    makeBellNotification($s['ana'], 'Dos');
    $brunos = makeBellNotification($s['bruno'], 'De Bruno');
    $foreign = makeBellNotification($s['intruder'], 'De otro cliente');
    Sanctum::actingAs($s['ana']);

    $this->postJson('/api/notifications/read-all')->assertOk()->assertExactJson(['data' => ['updated' => 2]]);
    $this->postJson('/api/notifications/read-all')->assertOk()->assertExactJson(['data' => ['updated' => 0]]);

    expect(DB::table('notifications')->where('id', $brunos->id)->value('read_at'))->toBeNull()
        ->and(DB::table('notifications')->where('id', $foreign->id)->value('read_at'))->toBeNull()
        ->and(Carbon::parse((string) DB::table('notifications')->where('id', $alreadyRead->id)->value('read_at'))->equalTo(now()->subDay()))->toBeTrue();
});

it('borrar un aviso propio responde 204 sin cuerpo y después 404', function () {
    $s = inboxScenario();
    $notification = makeBellNotification($s['ana']);
    Sanctum::actingAs($s['ana']);

    $this->deleteJson("/api/notifications/{$notification->id}")->assertNoContent();
    $this->deleteJson("/api/notifications/{$notification->id}")->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');

    expect(DB::table('notifications')->where('id', $notification->id)->exists())->toBeFalse();
});

it('no deja ver, marcar ni borrar avisos de otro usuario del mismo cliente (404)', function () {
    $s = inboxScenario();
    $brunos = makeBellNotification($s['bruno']);
    Sanctum::actingAs($s['ana']);

    expect($this->getJson('/api/notifications')->assertOk()->json('data'))->toBe([]);
    $this->postJson("/api/notifications/{$brunos->id}/read")->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    $this->deleteJson("/api/notifications/{$brunos->id}")->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');

    expect(DB::table('notifications')->where('id', $brunos->id)->whereNull('read_at')->exists())->toBeTrue();
});

it('aísla los avisos entre clientes', function () {
    $s = inboxScenario();
    $victim = makeBellNotification($s['ana']);

    assertTenantIsolation($this, $s['intruder'], $victim->id, [
        'list' => '/api/notifications',
        'post' => ['/api/notifications/{id}/read'],
        'delete' => '/api/notifications/{id}',
    ]);
    $this->getJson('/api/notifications/unread-count')->assertOk()->assertJsonPath('data.count', 0);
    $this->postJson('/api/notifications/read-all')->assertOk()->assertJsonPath('data.updated', 0);

    expect(DB::table('notifications')->where('id', $victim->id)->whereNull('read_at')->exists())->toBeTrue();
});

it('un id que no es un aviso propio responde 404, nunca 500', function (string $id) {
    $s = inboxScenario();
    Sanctum::actingAs($s['ana']);

    $this->postJson("/api/notifications/{$id}/read")->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    $this->deleteJson("/api/notifications/{$id}")->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
})->with(['123', 'no-es-un-uuid', '00000000-0000-4000-8000-000000000000']);

it('funciona con la suscripción caducada (grupo tenant.billing)', function () {
    $s = inboxScenario(['billing_status' => 'expired', 'purge_scheduled_at' => now()->addDays(20)]);
    $first = makeBellNotification($s['ana'], 'Uno');
    $second = makeBellNotification($s['ana'], 'Dos');
    Sanctum::actingAs($s['ana']);

    $this->getJson('/api/me')->assertStatus(402);
    $this->getJson('/api/notifications')->assertOk()->assertJsonPath('meta.total', 2);
    $this->getJson('/api/notifications/unread-count')->assertOk()->assertJsonPath('data.count', 2);
    $this->postJson("/api/notifications/{$first->id}/read")->assertOk();
    $this->postJson('/api/notifications/read-all')->assertOk()->assertJsonPath('data.updated', 1);
    $this->deleteJson("/api/notifications/{$second->id}")->assertNoContent();
    $this->getJson('/api/me/notification-preferences')->assertOk();
    $this->putJson('/api/me/notification-preferences', ['shipments' => false])->assertOk();
});
