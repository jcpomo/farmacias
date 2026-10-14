<?php

declare(strict_types=1);

use App\Enums\BillingStatus;
use App\Models\Tenant;
use App\Models\TenantConsent;
use App\Models\User;
use App\Notifications\SetPasswordNotification;
use Illuminate\Support\Facades\Notification;

function signupPayload(array $overrides = []): array
{
    return array_replace_recursive([
        'plan' => ['pharmacies' => 2, 'centers' => 2, 'users' => 4],
        'tenant' => ['name' => 'Farmacia Sol', 'cif' => 'B11111111'],
        'pharmacy' => ['name' => 'Farmacia Sol Centro', 'province' => 'Valencia', 'phone' => '600123123'],
        'owner' => ['name' => 'Ana', 'last_name' => 'Sol', 'email' => 'ana@farmaciasol.es'],
        'accept_terms' => true,
        'accept_privacy' => true,
        'captcha_token' => 'captcha-ok',
    ], $overrides);
}

beforeEach(fn () => Notification::fake());

it('crea la cuenta en prueba de 15 días con su plan, Titular y consentimiento', function () {
    $this->travelTo(now()->startOfDay());

    $this->postJson('/api/public/signup', signupPayload())->assertCreated()
        ->assertJsonPath('data.message', 'Cuenta creada. Revisa tu email para crear tu contraseña y empezar tu prueba de 15 días.');

    $tenant = Tenant::query()->sole();
    $owner = User::query()->where('email', 'ana@farmaciasol.es')->sole();

    expect($tenant->billing_status)->toBe(BillingStatus::Trialing)
        ->and($tenant->trial_ends_at->toDateString())->toBe(now()->addDays(15)->toDateString())
        ->and($tenant->limits()->toArray())->toBe(['pharmacies' => 2, 'centers' => 2, 'users' => 4])
        ->and($tenant->contact_email)->toBe('ana@farmaciasol.es')
        ->and($tenant->stripe_id)->toBeNull()
        ->and(inTenant($tenant, fn () => $owner->fresh()->hasRole('Titular')))->toBeTrue()
        ->and(TenantConsent::query()->where('tenant_id', $tenant->id)->sole()->terms_accepted_at)->not->toBeNull();

    Notification::assertSentTo($owner, SetPasswordNotification::class);
    expect(billing()->calls['checkout'])->toBe(0);
});

it('rechaza un email ya usado en cualquier cuenta, aunque cambien las mayúsculas', function () {
    User::factory()->superadmin()->create(['email' => 'ana@farmaciasol.es']);

    $this->postJson('/api/public/signup', signupPayload(['owner' => ['email' => ' ANA@FarmaciaSol.es']]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['owner.email' => 'Ya existe una cuenta de Gesfar con este email. Inicia sesión o recupera tu contraseña. Si trabajabas para otra farmacia, pídele que te elimine.']);

    expect(Tenant::query()->count())->toBe(0);
});

it('exige condiciones, privacidad y cantidades válidas', function () {
    $this->postJson('/api/public/signup', signupPayload(['accept_terms' => false, 'accept_privacy' => false, 'plan' => ['pharmacies' => 51]]))
        ->assertStatus(422)->assertJsonValidationErrors(['accept_terms', 'accept_privacy', 'plan.pharmacies']);
});

it('descarta en silencio con el campo trampa', function () {
    $this->postJson('/api/public/signup', signupPayload(['website' => 'http://spam.test']))->assertCreated();

    expect(Tenant::query()->count())->toBe(0);
});

it('limita a 3 altas por minuto por IP', function () {
    foreach (range(1, 3) as $i) {
        $this->postJson('/api/public/signup', signupPayload(['owner' => ['email' => "a{$i}@f.es"]]));
    }

    $this->postJson('/api/public/signup', signupPayload(['owner' => ['email' => 'a4@f.es']]))->assertStatus(429);
});

it('un email que no es texto da 422, no 500', function () {
    $this->postJson('/api/public/signup', signupPayload(['owner' => ['email' => ['x']]]))
        ->assertStatus(422)->assertJsonValidationErrors('owner.email');
});
