<?php

declare(strict_types=1);

use App\Models\DemoRequest;
use App\Models\User;
use App\Notifications\DemoRequestReceived;
use App\Support\Permissions\BaseRole;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

function validDemo(array $overrides = []): array
{
    return array_merge([
        'contact_name' => 'Lucía Pérez',
        'pharmacy_name' => 'Farmacia Pérez',
        'email' => 'lucia@farmaciaperez.es',
        'phone' => '600111222',
        'province' => 'Valencia',
        'num_pharmacies' => 2,
        'message' => 'Queremos ver la gestión de albaranes.',
        'privacy_accepted' => true,
        'captcha_token' => 'captcha-ok',
    ], $overrides);
}

it('guarda una solicitud pública y avisa por email', function () {
    Notification::fake();
    config(['gesfar.app.demo_notify_email' => 'ventas@gesfar.es']);

    $this->postJson('/api/public/demo-requests', validDemo())->assertCreated()
        ->assertJsonPath('data.message', 'Gracias. Nos pondremos en contacto contigo muy pronto.');

    $demo = DemoRequest::query()->sole();
    expect($demo->status->value)->toBe('new')->and($demo->privacy_accepted_at)->not->toBeNull();
    Notification::assertSentOnDemand(DemoRequestReceived::class, fn ($n, $channels, AnonymousNotifiable $notifiable) => $notifiable->routes['mail'] === 'ventas@gesfar.es');
});

it('exige aceptar la privacidad y los campos obligatorios', function () {
    $this->postJson('/api/public/demo-requests', validDemo(['privacy_accepted' => false, 'email' => 'no-es-email']))
        ->assertStatus(422)->assertJsonValidationErrors(['privacy_accepted', 'email']);
});

it('rechaza con 422 un email que no es texto', function () {
    $this->postJson('/api/public/demo-requests', validDemo(['email' => ['x']]))
        ->assertStatus(422)->assertJsonValidationErrors(['email']);
});

it('descarta en silencio las solicitudes con el campo trampa relleno', function () {
    $this->postJson('/api/public/demo-requests', validDemo(['website' => 'http://spam.example']))->assertCreated();

    expect(DemoRequest::query()->count())->toBe(0);
});

it('limita a 5 solicitudes por minuto por IP', function () {
    foreach (range(1, 5) as $i) {
        $this->postJson('/api/public/demo-requests', validDemo());
    }

    $this->postJson('/api/public/demo-requests', validDemo())->assertStatus(429);
});

it('el super-administrador lista, filtra y actualiza solicitudes', function () {
    Sanctum::actingAs(User::factory()->superadmin()->create());
    DemoRequest::factory()->count(3)->create();
    $contacted = DemoRequest::factory()->create(['status' => 'contacted', 'pharmacy_name' => 'Farmacia Buscada']);

    $this->getJson('/api/platform/demo-requests?per_page=2')->assertOk()
        ->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 4)->assertJsonPath('meta.last_page', 2);
    $this->getJson('/api/platform/demo-requests?filter[status]=contacted')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/platform/demo-requests?search=Buscada')->assertOk()->assertJsonPath('data.0.id', $contacted->id);

    $this->patchJson("/api/platform/demo-requests/{$contacted->id}", ['status' => 'discarded', 'internal_notes' => 'No interesa'])
        ->assertOk()->assertJsonPath('data.status', 'discarded')->assertJsonPath('data.internal_notes', 'No interesa');
});

it('no permite cambiar el estado a converted a mano ni tocar una convertida', function () {
    Sanctum::actingAs(User::factory()->superadmin()->create());
    $demo = DemoRequest::factory()->create();
    $converted = DemoRequest::factory()->create(['status' => 'converted']);

    $this->patchJson("/api/platform/demo-requests/{$demo->id}", ['status' => 'converted'])->assertStatus(422)->assertJsonValidationErrors('status');
    $this->patchJson("/api/platform/demo-requests/{$converted->id}", ['status' => 'new'])->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
});

it('un usuario de cliente no accede a la plataforma', function () {
    Sanctum::actingAs(makeTenantUser(makeTenant(), role: BaseRole::OWNER));

    $this->getJson('/api/platform/demo-requests')->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
});

it('no falla con parámetros de listado en forma de array', function () {
    Sanctum::actingAs(User::factory()->superadmin()->create());

    $this->getJson('/api/platform/demo-requests?sort[]=x&search[]=y&filter[status][]=z')->assertOk();
});

it('escapa los comodines LIKE de la búsqueda', function () {
    Sanctum::actingAs(User::factory()->superadmin()->create());
    DemoRequest::factory()->count(2)->create();

    $this->getJson('/api/platform/demo-requests?search=%25')->assertOk()->assertJsonCount(0, 'data');
});

it('ignora una ordenación no permitida', function () {
    Sanctum::actingAs(User::factory()->superadmin()->create());
    DemoRequest::factory()->count(2)->create();

    $this->getJson('/api/platform/demo-requests?sort=password')->assertOk()->assertJsonCount(2, 'data');
});
