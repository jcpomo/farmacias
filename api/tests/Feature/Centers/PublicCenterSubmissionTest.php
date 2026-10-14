<?php

declare(strict_types=1);

use App\Enums\CenterInvitationStatus;
use App\Exceptions\ApiException;
use App\Http\Requests\Centers\CenterRules;
use App\Jobs\Middleware\SetTenantContext;
use App\Models\Center;
use App\Models\CenterInvitation;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\Centers\CenterInvitationCompletedMail;
use App\Services\Centers\CenterInvitationService;
use App\Support\Api\ErrorCode;
use App\Support\Permissions\BaseRole;
use App\Support\Tenancy\TenantContext;
use Database\Factories\CenterFactory;
use Database\Factories\CenterInvitationFactory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeCaptchaVerifier;

/**
 * Cliente con dos farmacias y una invitación a ambas creada por su Titular.
 *
 * @param  array<string, mixed>  $tenantAttributes
 * @param  (callable(CenterInvitationFactory): CenterInvitationFactory)|null  $state
 * @return array{tenant: Tenant, owner: User, a: Pharmacy, b: Pharmacy, token: string, invitation: CenterInvitation, url: string}
 */
function submissionScenario(array $tenantAttributes = [], ?callable $state = null): array
{
    $tenant = makeTenant($tenantAttributes);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $token = Str::random(64);
    $factory = CenterInvitation::factory()->withToken($token);
    $factory = $state !== null ? $state($factory) : $factory;
    $invitation = inTenant($tenant, fn () => $factory->create(['pharmacy_ids' => [$a->id, $b->id], 'created_by' => $owner->id]));
    $url = "/api/public/center-invitations/{$token}";

    return compact('tenant', 'owner', 'a', 'b', 'token', 'invitation', 'url');
}

/**
 * Cuerpo válido del flujo público: los 7 pasos sin estado ni farmacias, con el consentimiento.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function publicCenterBody(array $overrides = []): array
{
    return array_replace(
        Arr::except(CenterFactory::payload(), ['status']),
        ['nombre_centro' => 'Residencia Los Olivos', 'consentimiento' => true, 'captcha_token' => 'captcha-ok'],
        $overrides,
    );
}

/**
 * Farmacias del centro creado (nombre propio: 4A ya define centerPharmacyIds() en CentersTest).
 *
 * @return list<int>
 */
function submittedPharmacyIds(Center $center): array
{
    return $center->pharmacies()->pluck('pharmacies.id')->map(fn (mixed $id): int => (int) $id)->sort()->values()->all();
}

it('crea el centro pendiente con las farmacias de la invitación, guarda el consentimiento y marca la invitación como usada', function () {
    Notification::fake();
    $this->freezeTime();
    $s = submissionScenario();

    $this->postJson($s['url'], publicCenterBody())
        ->assertCreated()
        ->assertExactJson(['data' => ['nombre_centro' => 'Residencia Los Olivos']]);

    inTenant($s['tenant'], function () use ($s): void {
        $center = Center::query()->sole();
        $row = DB::table('centers')->where('id', $center->id)->first();
        $invitation = $s['invitation']->fresh();

        expect($row->status)->toBe('pending')
            ->and((bool) $row->consentimiento)->toBeTrue()
            ->and($row->consent_at)->toBe(now()->format('Y-m-d H:i:s'))
            ->and((int) $row->center_invitation_id)->toBe($s['invitation']->id)
            ->and($row->created_by)->toBeNull()
            ->and(submittedPharmacyIds($center))->toBe([$s['a']->id, $s['b']->id])
            ->and($invitation?->status())->toBe(CenterInvitationStatus::Used)
            ->and($invitation?->center_id)->toBe($center->id);
    });
    expect(app(TenantContext::class)->has())->toBeFalse();
    Notification::assertSentTo(
        $s['owner'],
        CenterInvitationCompletedMail::class,
        fn (CenterInvitationCompletedMail $mail): bool => $mail->centerName === 'Residencia Los Olivos'
            && $mail->middleware($s['owner'], 'mail')[0] instanceof SetTenantContext,
    );
});

it('ignora el estado y las farmacias que envíe el centro: los fija la invitación', function () {
    $s = submissionScenario();
    inTenant($s['tenant'], fn () => $s['invitation']->forceFill(['pharmacy_ids' => [$s['a']->id]])->save());

    $this->postJson($s['url'], publicCenterBody([
        'status' => 'active', 'pharmacy_ids' => [$s['b']->id], 'created_by' => 999999, 'center_invitation_id' => 999999,
        'consent_at' => '2001-01-01 00:00:00', 'tenant_id' => 999999,
    ]))->assertCreated();

    inTenant($s['tenant'], function () use ($s): void {
        $center = Center::query()->sole();
        $row = DB::table('centers')->where('id', $center->id)->first();
        expect($row->created_by)->toBeNull()
            ->and((int) $row->center_invitation_id)->toBe($s['invitation']->id)
            ->and((int) $row->tenant_id)->toBe($s['tenant']->id)
            ->and($row->consent_at)->not->toStartWith('2001')
            ->and($row->status)->toBe('pending')
            ->and(submittedPharmacyIds($center))->toBe([$s['a']->id]);
    });
});

it('un centro pendiente no consume plaza: se crea aunque el plan no tenga plazas de centros', function () {
    $s = submissionScenario(['max_centers' => 0]);

    $this->postJson($s['url'], publicCenterBody())->assertCreated();
});

it('solo enlaza las farmacias de la invitación que siguen vivas', function () {
    $s = submissionScenario();
    inTenant($s['tenant'], fn () => $s['b']->delete());

    $this->postJson($s['url'], publicCenterBody())->assertCreated();

    inTenant($s['tenant'], fn () => expect(submittedPharmacyIds(Center::query()->sole()))->toBe([$s['a']->id]));
});

it('si ya no queda ninguna farmacia viva responde 410 y no crea nada', function () {
    $s = submissionScenario();
    inTenant($s['tenant'], function () use ($s): void {
        $s['a']->delete();
        $s['b']->delete();
    });

    $this->postJson($s['url'], publicCenterBody())->assertStatus(410)->assertJsonPath('code', 'INVITATION_EXPIRED');

    inTenant($s['tenant'], function () use ($s): void {
        expect(Center::query()->count())->toBe(0)
            ->and($s['invitation']->fresh()?->status())->toBe(CenterInvitationStatus::Pending);
    });
});

it('exige el consentimiento y no gasta la invitación', function (array $body) {
    $s = submissionScenario();

    $this->postJson($s['url'], $body)->assertStatus(422)
        ->assertJsonValidationErrors(['consentimiento' => 'Debes aceptar la política de privacidad para enviar la ficha.']);

    inTenant($s['tenant'], function () use ($s): void {
        expect(Center::query()->count())->toBe(0)
            ->and($s['invitation']->fresh()?->status())->toBe(CenterInvitationStatus::Pending);
    });
})->with([
    'sin consentimiento' => fn () => Arr::except(publicCenterBody(), ['consentimiento']),
    'rechazado' => fn () => publicCenterBody(['consentimiento' => false]),
]);

it('guarda el consentimiento como true con cualquier valor que admite accepted', function (mixed $value) {
    $s = submissionScenario();

    $this->postJson($s['url'], publicCenterBody(['consentimiento' => $value]))->assertCreated();

    expect((bool) DB::table('centers')->where('tenant_id', $s['tenant']->id)->value('consentimiento'))->toBeTrue();
})->with(['yes', 'on', 'true', 1]);

it('valida los campos de la ficha con las reglas del asistente y no gasta la invitación', function () {
    $s = submissionScenario();

    $this->postJson($s['url'], publicCenterBody(['nombre_centro' => '']))->assertStatus(422)->assertJsonValidationErrors('nombre_centro');

    inTenant($s['tenant'], fn () => expect($s['invitation']->fresh()?->status())->toBe(CenterInvitationStatus::Pending));
});

it('no se puede reutilizar: el segundo envío responde 410', function () {
    $s = submissionScenario();

    $this->postJson($s['url'], publicCenterBody())->assertCreated();
    $this->postJson($s['url'], publicCenterBody(['nombre_centro' => 'Otra residencia']))
        ->assertStatus(410)->assertJsonPath('code', 'INVITATION_EXPIRED');

    inTenant($s['tenant'], fn () => expect(Center::query()->count())->toBe(1));
});

it('con una invitación obsoleta en memoria, complete la relee tras el bloqueo y solo un envío crea el centro (el bloqueo de fila no se ejercita en Pest)', function () {
    $s = submissionScenario();
    // La segunda petición ya resolvió el token (invitación pendiente en memoria) cuando la primera termina.
    $stale = CenterInvitation::findByPlainToken($s['token']);
    assert($stale !== null);

    $this->postJson($s['url'], publicCenterBody())->assertCreated();

    $attributes = [...CenterRules::normalizeAll(publicCenterBody()), 'status' => Center::STATUS_PENDING];

    expect(fn () => inTenant($s['tenant'], fn () => app(CenterInvitationService::class)->complete($stale, $attributes)))
        ->toThrow(function (ApiException $e): void {
            expect($e->status)->toBe(410)->and($e->errorCode)->toBe(ErrorCode::InvitationExpired);
        });
    inTenant($s['tenant'], fn () => expect(Center::query()->count())->toBe(1));
});

it('caducada responde 410, revocada 404 y con el cliente suspendido 404', function () {
    $expired = submissionScenario(state: fn (CenterInvitationFactory $f) => $f->expired());
    $revoked = submissionScenario(state: fn (CenterInvitationFactory $f) => $f->revoked());
    $suspended = submissionScenario(['status' => 'suspended']);

    $this->postJson($expired['url'], publicCenterBody())->assertStatus(410)->assertJsonPath('code', 'INVITATION_EXPIRED');
    $this->postJson($revoked['url'], publicCenterBody())->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    $this->postJson($suspended['url'], publicCenterBody())->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
});

it('crea el centro en el cliente de la invitación aunque llegue con la sesión de otro cliente', function () {
    $s = submissionScenario();
    $other = makeTenant();
    $otherPharmacy = inTenant($other, fn () => Pharmacy::factory()->create());
    Sanctum::actingAs(makeTenantUser($other, role: BaseRole::OWNER));

    $this->postJson($s['url'], publicCenterBody(['pharmacy_ids' => [$otherPharmacy->id]]))->assertCreated();

    expect(inTenant($other, fn () => Center::query()->count()))->toBe(0);
    inTenant($s['tenant'], fn () => expect(submittedPharmacyIds(Center::query()->sole()))->toBe([$s['a']->id, $s['b']->id]));
});

it('no avisa al creador si está desactivado o borrado', function (string $how) {
    Notification::fake();
    $s = submissionScenario();
    if ($how === 'desactivado') {
        DB::table('users')->where('id', $s['owner']->id)->update(['active' => false]);
    } else {
        $s['owner']->delete();
    }

    $this->postJson($s['url'], publicCenterBody())->assertCreated();

    Notification::assertNothingSent();
})->with(['desactivado', 'borrado']);

it('si un reenvío cambió el token tras resolver el enlace, complete responde 404 y no crea nada', function () {
    $s = submissionScenario();
    $stale = CenterInvitation::findByPlainToken($s['token']);
    assert($stale !== null);
    inTenant($s['tenant'], fn () => app(CenterInvitationService::class)->resend($s['invitation']->fresh()));
    $attributes = [...CenterRules::normalizeAll(publicCenterBody()), 'status' => Center::STATUS_PENDING];

    expect(fn () => inTenant($s['tenant'], fn () => app(CenterInvitationService::class)->complete($stale, $attributes)))
        ->toThrow(function (ApiException $e): void {
            expect($e->status)->toBe(404);
        });
    inTenant($s['tenant'], fn () => expect(Center::query()->count())->toBe(0));
});

it('exige captcha_token y no gasta la invitación si Turnstile lo rechaza o no responde', function () {
    Exceptions::fake();
    $s = submissionScenario();

    $this->postJson($s['url'], Arr::except(publicCenterBody(), ['captcha_token']))
        ->assertStatus(422)->assertJsonValidationErrors(['captcha_token' => 'Completa la comprobación de seguridad.']);
    $this->postJson($s['url'], publicCenterBody(['captcha_token' => FakeCaptchaVerifier::INVALID_TOKEN]))
        ->assertStatus(422)->assertJsonValidationErrors('captcha_token');
    captcha()->unavailable = true;
    $this->postJson($s['url'], publicCenterBody())->assertStatus(503)->assertJsonPath('code', 'CAPTCHA_UNAVAILABLE');

    inTenant($s['tenant'], function () use ($s): void {
        expect(Center::query()->count())->toBe(0)
            ->and($s['invitation']->fresh()?->status())->toBe(CenterInvitationStatus::Pending);
    });
});

it('fuera de local sin TURNSTILE_SECRET_KEY el envío responde 500 y no crea nada; ver la invitación sigue funcionando', function () {
    Exceptions::fake();
    $s = submissionScenario();
    app()->detectEnvironment(fn () => 'production');
    config(['services.turnstile.secret_key' => null]);

    $this->getJson($s['url'])->assertOk();
    $this->postJson($s['url'], publicCenterBody())->assertStatus(500);

    inTenant($s['tenant'], fn () => expect(Center::query()->count())->toBe(0));
});

it('con un captcha inválido la invitación solo devuelve el error de captcha_token', function () {
    $s = submissionScenario();

    $response = $this->postJson($s['url'], ['captcha_token' => FakeCaptchaVerifier::INVALID_TOKEN])->assertStatus(422);

    expect(array_keys($response->json('errors')))->toBe(['captcha_token']);
});
