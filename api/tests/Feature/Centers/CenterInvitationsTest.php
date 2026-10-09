<?php

declare(strict_types=1);

use App\Enums\CenterInvitationStatus;
use App\Jobs\Middleware\SetTenantContext;
use App\Models\Center;
use App\Models\CenterInvitation;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\Centers\CenterInvitationMail;
use App\Support\Permissions\BaseRole;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/**
 * Cliente con dos farmacias, su Titular (sin farmacias asignadas), dos farmacéuticos en A y un técnico.
 *
 * @return array{tenant: Tenant, owner: User, pharmacist: User, colleague: User, technician: User, a: Pharmacy, b: Pharmacy}
 */
function invitationsScenario(): array
{
    $tenant = makeTenant(['name' => 'Farmacias Ruzafa']);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $colleague = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $technician = makeTenantUser($tenant, role: BaseRole::TECHNICIAN);
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $pharmacist->pharmacies()->attach($a->id);
    $colleague->pharmacies()->attach($a->id);

    return compact('tenant', 'owner', 'pharmacist', 'colleague', 'technician', 'a', 'b');
}

it('crea una invitación: 201 con la url, que solo se devuelve al crearla, y envía el email en cola', function () {
    Notification::fake();
    $this->freezeTime();
    $s = invitationsScenario();
    Sanctum::actingAs($s['owner']);

    $response = $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$s['b']->id, $s['a']->id], 'email' => 'Direccion@Resi.es'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.email', 'direccion@resi.es')
        ->assertJsonPath('data.pharmacies', [['id' => $s['a']->id, 'name' => 'Farmacia A'], ['id' => $s['b']->id, 'name' => 'Farmacia B']])
        ->assertJsonPath('data.expires_at', now()->addDays(14)->toIso8601String())
        ->assertJsonPath('data.created_by.id', $s['owner']->id)
        ->assertJsonPath('data.center', null);

    $url = (string) $response->json('data.url');
    $token = Str::after($url, config('gesfar.app.front_url').'/invitacion-centro/');
    $invitation = inTenant($s['tenant'], fn () => CenterInvitation::query()->sole());

    expect($token)->toMatch('/^[A-Za-z0-9]{64}$/')
        ->and($invitation->token_hash)->toBe(hash('sha256', $token))
        ->and($invitation->pharmacy_ids)->toEqualCanonicalizing([$s['a']->id, $s['b']->id]);

    $this->getJson('/api/center-invitations')->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonMissingPath('data.0.url');

    Notification::assertSentOnDemand(
        CenterInvitationMail::class,
        function (CenterInvitationMail $mail, array $channels, AnonymousNotifiable $notifiable) use ($url, $s): bool {
            $middleware = $mail->middleware($notifiable, 'mail');

            return $notifiable->routes['mail'] === 'direccion@resi.es'
                && $mail->url === $url
                && $mail->toMail($notifiable)->actionUrl === $url
                && $mail->tenantName === 'Farmacias Ruzafa'
                && $middleware[0] instanceof SetTenantContext
                && $middleware[0]->tenantId === $s['tenant']->id;
        }
    );
});

it('sin email no envía nada', function () {
    Notification::fake();
    $s = invitationsScenario();
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$s['a']->id]])->assertCreated()->assertJsonPath('data.email', null);

    Notification::assertNothingSent();
});

it('exige al menos una farmacia del cliente que vea quien invita, y un email válido', function () {
    $s = invitationsScenario();
    $foreign = inTenant(makeTenant(), fn () => Pharmacy::factory()->create());
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson('/api/center-invitations', ['pharmacy_ids' => []])->assertStatus(422)->assertJsonValidationErrors('pharmacy_ids');
    $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$s['b']->id]])->assertStatus(422)->assertJsonValidationErrors('pharmacy_ids.0');
    $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$foreign->id]])->assertStatus(422)->assertJsonValidationErrors('pharmacy_ids.0');
    $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$s['a']->id, $s['a']->id]])->assertStatus(422)->assertJsonValidationErrors('pharmacy_ids.0');
    $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$s['a']->id], 'email' => 'no-es-un-email'])->assertStatus(422)->assertJsonValidationErrors('email');
    $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$s['a']->id]])->assertCreated();
});

it('sin centers.create no se listan, crean, revocan ni reenvían invitaciones (403)', function () {
    $s = invitationsScenario();
    $s['technician']->pharmacies()->attach($s['a']->id);
    $own = inTenant($s['tenant'], fn () => CenterInvitation::factory()->create(['pharmacy_ids' => [$s['a']->id], 'created_by' => $s['technician']->id]));
    Sanctum::actingAs($s['technician']);

    $this->getJson('/api/center-invitations')->assertForbidden();
    $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$s['a']->id]])->assertForbidden();
    $this->deleteJson("/api/center-invitations/{$own->id}")->assertForbidden();
    $this->postJson("/api/center-invitations/{$own->id}/resend")->assertForbidden();
});

it('lista por fecha de creación descendente, con estado y centro, y filtra por estado', function () {
    $s = invitationsScenario();
    $attributes = fn (int $daysAgo): array => ['pharmacy_ids' => [$s['a']->id], 'created_by' => $s['owner']->id, 'created_at' => now()->subDays($daysAgo)];
    [$pending, $expired, $used, $revoked] = inTenant($s['tenant'], function () use ($attributes): array {
        $center = Center::factory()->create(['nombre_centro' => 'Residencia Los Olivos']);

        return [
            CenterInvitation::factory()->create($attributes(4)),
            CenterInvitation::factory()->expired()->create($attributes(3)),
            CenterInvitation::factory()->used()->create([...$attributes(2), 'center_id' => $center->id]),
            CenterInvitation::factory()->revoked()->create($attributes(1)),
        ];
    });
    Sanctum::actingAs($s['owner']);

    $this->getJson('/api/center-invitations')->assertOk()
        ->assertJsonPath('data.*.id', [$revoked->id, $used->id, $expired->id, $pending->id])
        ->assertJsonPath('data.*.status', ['revoked', 'used', 'expired', 'pending'])
        ->assertJsonPath('data.1.center.nombre_centro', 'Residencia Los Olivos');
    $this->getJson('/api/center-invitations?filter[status]=expired')->assertOk()->assertJsonPath('data.*.id', [$expired->id]);
    $this->getJson('/api/center-invitations?sort=created_at')->assertOk()->assertJsonPath('data.0.id', $pending->id);
});

it('sin acceso a todas las farmacias solo ve las invitaciones de usuarios que ve, con sus farmacias visibles; las demás dan 404', function () {
    $s = invitationsScenario();
    [$mine, $colleagues, $owners] = inTenant($s['tenant'], fn (): array => [
        CenterInvitation::factory()->create(['pharmacy_ids' => [$s['a']->id], 'created_by' => $s['pharmacist']->id]),
        CenterInvitation::factory()->create(['pharmacy_ids' => [$s['a']->id, $s['b']->id], 'created_by' => $s['colleague']->id]),
        CenterInvitation::factory()->create(['pharmacy_ids' => [$s['b']->id], 'created_by' => $s['owner']->id]),
    ]);
    // Centro atendido solo por B (que el farmacéutico no ve): la invitación se lista, pero sin su centro.
    $hidden = makeCenter($s['tenant'], [$s['b']], ['nombre_centro' => 'Residencia oculta']);
    inTenant($s['tenant'], fn () => $mine->forceFill(['center_id' => $hidden->id])->save());
    Sanctum::actingAs($s['pharmacist']);

    $response = $this->getJson('/api/center-invitations')->assertOk();
    expect($response->json('data.*.id'))->toEqualCanonicalizing([$mine->id, $colleagues->id]);
    $row = collect($response->json('data'))->firstWhere('id', $colleagues->id);
    expect($row['pharmacies'])->toBe([['id' => $s['a']->id, 'name' => 'Farmacia A']])
        ->and(collect($response->json('data'))->firstWhere('id', $mine->id)['center'])->toBeNull();

    $this->deleteJson("/api/center-invitations/{$owners->id}")->assertNotFound();
    $this->postJson("/api/center-invitations/{$owners->id}/resend")->assertNotFound();
    $this->deleteJson("/api/center-invitations/{$colleagues->id}")->assertNoContent();
});

it('revoca una invitación pendiente o caducada (204, también dos veces) pero no una usada (422)', function () {
    $s = invitationsScenario();
    [$pending, $expired, $used] = inTenant($s['tenant'], fn (): array => [
        CenterInvitation::factory()->create(['created_by' => $s['owner']->id]),
        CenterInvitation::factory()->expired()->create(['created_by' => $s['owner']->id]),
        CenterInvitation::factory()->used()->create(['created_by' => $s['owner']->id]),
    ]);
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/center-invitations/{$pending->id}")->assertNoContent();
    $this->deleteJson("/api/center-invitations/{$pending->id}")->assertNoContent();
    $this->deleteJson("/api/center-invitations/{$expired->id}")->assertNoContent();
    $this->deleteJson("/api/center-invitations/{$used->id}")->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');

    inTenant($s['tenant'], function () use ($pending, $expired, $used): void {
        expect($pending->fresh()?->status())->toBe(CenterInvitationStatus::Revoked)
            ->and($expired->fresh()?->status())->toBe(CenterInvitationStatus::Revoked)
            ->and($used->fresh()?->status())->toBe(CenterInvitationStatus::Used);
    });
});

it('reenviar una caducada genera token y caducidad nuevos, anula el enlace anterior y vuelve a enviar el email', function () {
    Notification::fake();
    $this->freezeTime();
    $s = invitationsScenario();
    $old = str_repeat('a', 64);
    $invitation = inTenant($s['tenant'], fn () => CenterInvitation::factory()->expired()->withToken($old)->create([
        'pharmacy_ids' => [$s['a']->id], 'email' => 'resi@centro.es', 'created_by' => $s['owner']->id,
    ]));
    Sanctum::actingAs($s['owner']);

    $url = (string) $this->postJson("/api/center-invitations/{$invitation->id}/resend")->assertOk()
        ->assertJsonPath('data.id', $invitation->id)
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.expires_at', now()->addDays(14)->toIso8601String())
        ->json('data.url');
    $token = Str::afterLast($url, '/');

    expect($token)->not->toBe($old)
        ->and(CenterInvitation::findByPlainToken($old))->toBeNull()
        ->and(CenterInvitation::findByPlainToken($token)?->id)->toBe($invitation->id);
    Notification::assertSentOnDemand(CenterInvitationMail::class, fn (CenterInvitationMail $mail): bool => $mail->url === $url);
});

it('solo se reenvían invitaciones pendientes o caducadas', function () {
    $s = invitationsScenario();
    [$pending, $used, $revoked] = inTenant($s['tenant'], fn (): array => [
        CenterInvitation::factory()->create(['pharmacy_ids' => [$s['a']->id], 'created_by' => $s['owner']->id]),
        CenterInvitation::factory()->used()->create(['created_by' => $s['owner']->id]),
        CenterInvitation::factory()->revoked()->create(['created_by' => $s['owner']->id]),
    ]);
    Sanctum::actingAs($s['owner']);

    $this->postJson("/api/center-invitations/{$pending->id}/resend")->assertOk();
    $this->postJson("/api/center-invitations/{$used->id}/resend")->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
    $this->postJson("/api/center-invitations/{$revoked->id}/resend")->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
});

it('limita a 20 invitaciones por hora y cliente, contando los reenvíos; otro cliente no se ve afectado', function () {
    $s = invitationsScenario();
    Sanctum::actingAs($s['owner']);

    foreach (range(1, 20) as $i) {
        $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$s['a']->id]])->assertCreated();
    }
    $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$s['a']->id]])
        ->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
    $first = inTenant($s['tenant'], fn () => CenterInvitation::query()->orderBy('id')->firstOrFail());
    $this->postJson("/api/center-invitations/{$first->id}/resend")->assertStatus(429);

    // Otro usuario del mismo cliente comparte el cupo.
    Sanctum::actingAs($s['pharmacist']);
    $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$s['a']->id]])->assertStatus(429);

    $other = makeTenant();
    $otherPharmacy = inTenant($other, fn () => Pharmacy::factory()->create());
    Sanctum::actingAs(makeTenantUser($other, role: BaseRole::OWNER));
    $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$otherPharmacy->id]])->assertCreated();
});

it('las peticiones sin centers.create (403) no consumen el cupo de invitaciones del cliente', function () {
    $s = invitationsScenario();
    $s['technician']->pharmacies()->attach($s['a']->id);

    Sanctum::actingAs($s['technician']);
    foreach (range(1, 25) as $i) {
        $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$s['a']->id]])->assertForbidden();
    }

    Sanctum::actingAs($s['owner']);
    $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$s['a']->id]])->assertCreated();
});

it('aísla las invitaciones entre clientes', function () {
    Notification::fake();
    $s = invitationsScenario();
    $victim = inTenant($s['tenant'], fn () => CenterInvitation::factory()->create(['pharmacy_ids' => [$s['a']->id], 'created_by' => $s['owner']->id]));
    $intruderTenant = makeTenant();
    inTenant($intruderTenant, fn () => Pharmacy::factory()->create());
    $intruder = makeTenantUser($intruderTenant, role: BaseRole::OWNER);

    assertTenantIsolation($this, $intruder, $victim->id, [
        'list' => '/api/center-invitations',
        'delete' => '/api/center-invitations/{id}',
        'post' => ['/api/center-invitations/{id}/resend'],
        'link' => [['POST', '/api/center-invitations', ['pharmacy_ids' => [$s['a']->id]], 'pharmacy_ids.0']],
    ]);

    expect(inTenant($s['tenant'], fn () => $victim->fresh()?->status()))->toBe(CenterInvitationStatus::Pending);
    Notification::assertNothingSent();
});

it('no reenvía una invitación sin farmacias vivas (422) ni emite enlace', function () {
    $s = invitationsScenario();
    $invitation = inTenant($s['tenant'], fn () => CenterInvitation::factory()->create(['pharmacy_ids' => [$s['b']->id], 'created_by' => $s['owner']->id]));
    inTenant($s['tenant'], fn () => $s['b']->delete());
    $hash = $invitation->token_hash;
    Notification::fake();
    Sanctum::actingAs($s['owner']);

    $this->postJson("/api/center-invitations/{$invitation->id}/resend")
        ->assertStatus(422)
        ->assertJsonPath('code', 'INVALID_TRANSITION');

    expect(inTenant($s['tenant'], fn () => CenterInvitation::query()->find($invitation->id)->token_hash))->toBe($hash);
    Notification::assertNothingSent();
});
