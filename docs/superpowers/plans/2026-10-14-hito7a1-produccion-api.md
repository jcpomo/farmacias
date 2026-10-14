# Hito 7A-1: Plan de implementación de la preparación para producción en la API

> **Para agentes que ejecuten este plan:** usad obligatoriamente la sub-skill superpowers:subagent-driven-development (recomendada) o superpowers:executing-plans para ir tarea por tarea. Los pasos usan casillas (`- [ ]`) para el seguimiento.

**Objetivo (Goal):** dejar la API lista para producción detrás de Traefik: IP real del cliente, comprobación de salud `/up`, verificación en dos pasos (obligatoria para Titular, Super-administrador y `roles.manage`), límite de login por IP, CAPTCHA de Cloudflare Turnstile en los formularios públicos, restricciones de integridad en la base, exportación cifrada de un cliente (también antes de purgarlo), errores y orden de eventos de Stripe, y CI con MariaDB y `composer audit`.

**Arquitectura (Architecture):**
- Red y salud: `config/trustedproxy.php` (`TRUSTED_PROXIES`) lo lee el middleware `TrustProxies` de Laravel en cada petición; `GET /up` es una ruta propia (`HealthController`, `throttle:health`) registrada en `withRouting(then:)`.
- 2FA: columnas en `users` y tabla `two_factor_challenges` (reto opaco guardado como hash). Toda la lógica TOTP y de códigos de recuperación vive en `App\Services\Auth\TwoFactorAuthenticator`; quién la necesita, en `App\Support\Auth\TwoFactorPolicy`; el login en dos pasos, en `TwoFactorChallenges` + `SessionIssuer`. El token «solo configuración» (habilidad Sanctum `two-factor-setup`) lo bloquea `EnsureTwoFactor` en los grupos `tenant`, `tenant.billing` y `platform` (que pasa de alias a grupo).
- CAPTCHA: contrato `App\Contracts\CaptchaVerifier` (real `TurnstileVerifier`, pruebas `Tests\Support\FakeCaptchaVerifier`), comprobado en el `after()` de cada FormRequest pública con `App\Rules\ValidCaptcha` (solo si el resto del formulario es válido) y middleware `captcha` (`EnsureCaptchaConfigured`) que responde 500 sin secreto fuera de local/testing.
- Exportación: `App\Services\Export\TenantExporter` (ZIP con un JSON por tabla y `files/`, cifrado con `age` vía `Process`, al disco `exports` o a una carpeta local) usado por `gesfar:export-tenant` y por `TenantPurger` antes de borrar.
- Stripe: `StripeBillingGateway::guarded()` traduce los errores de Stripe a `ApiException` 502/503; `TenantBillingSync::isStaleSubscriptionEvent()`/`rememberSubscriptionEvent()` con `subscriptions.stripe_event_at`, llamados desde el webhook antes y después de Cashier.

**Stack técnico (Tech Stack):** Laravel 12, PHP 8.4, Sanctum 4, Spatie Permission (teams), Cashier 16 (stripe-php 21), Pest 3, Pint, Larastan nivel 6, MariaDB (`gesfar_test` para las pruebas). Dependencia nueva única: `pragmarx/google2fa` `^9.1` (v9.1.0, la última estable comprobada con `composer show -a`). Binario externo `age` solo para cifrar exportaciones (en CI se instala; en local la prueba real se salta si no está).

**Especificación (Spec):** `docs/superpowers/specs/2026-10-14-gesfar-hito7-despliegue-design.md`: §3.3, §3.4, §4.1 a §4.5 completos y, de §4.7, solo `api.yml` (servicio MariaDB y `composer audit`). Es el primero de tres planes (7A-1 API, 7A-2 web, 7B infraestructura) que se ejecutan en ese orden en la rama `feature/hito7-despliegue`; 7A-2 consume tal cual la sección «Contrato para la web (7A-2)» del final y 7B, las variables de entorno nuevas (tarea 10, paso del `.env.example`).

## Desviaciones del contrato

Concreciones o cambios respecto de la especificación (las que afectan a la web están también en «Contrato para la web»):

1. **`/up` es una ruta propia** (`HealthController`) registrada con `withRouting(then:)` en lugar de `health: '/up'` de Laravel (que devuelve HTML y no mira la cola). Responde `{"status":"up"}` (200) o `{"status":"down"}` (503). Como no empieza por `api/`, `RouteAuditTest` amplía `apiRoutes()` a la URI `up` para que entre en `PUBLIC_API_ROUTES`. Los trabajos programados para más tarde no cuentan: «atascado» = `available_at` de hace más de 15 minutos.
2. **`EnsureTwoFactor` mira el token, no el estado:** bloquea (403 `TWO_FACTOR_REQUIRED`) los tokens con la habilidad `two-factor-setup` y sin `*`. Quien pasa a necesitar la verificación con una sesión abierta (le dan `roles.manage`) conserva su token hasta que caduca (`SANCTUM_EXPIRATION`, 480 min) y en el siguiente login recibe el de configuración. Así `Sanctum::actingAs` de las 436 pruebas existentes no cambia de comportamiento.
3. **Confirmar con el token de configuración lo sustituye:** `POST /me/two-factor/confirm` borra ese token y devuelve uno completo en `data.token` (`null` si se llamó con un token normal). Sin esto la web tendría que pedir otro login.
4. **Columna extra `users.two_factor_last_timestep`** (último intervalo TOTP usado): el mismo código de 6 cifras no sirve dos veces. **Reto:** tabla `two_factor_challenges` (`user_id`, `token_hash` SHA-256, `device_name`, `attempts`, `expires_at`); un reto vivo por usuario (crear uno borra los anteriores); tras 5 códigos incorrectos el reto muere (401) además del limitador `throttle:two-factor`.
5. **Rutas `/me/two-factor*` fuera de los grupos `tenant` y `platform`** (`auth:sanctum` + `EnsureTenantActive` + `throttle:two-factor-manage`, 10/min por usuario): funcionan con el token de configuración y para el Super-administrador. `RouteAuditTest` las lista en `ACCOUNT_ROUTES`. `POST /me/two-factor` con la verificación ya activa y `confirm`/`recovery-codes`/`DELETE` sin el estado adecuado responden 422 `INVALID_TRANSITION`; desactivarla siendo obligatoria, 403 `FORBIDDEN`.
6. **Restablecer (`DELETE /users/{user}/two-factor`):** solo Titular, nunca sobre uno mismo (403 con motivo), 422 `INVALID_TRANSITION` si el usuario no la tiene activada; borra también sus retos. `gesfar:reset-two-factor` y la exportación auditan con autor «Sistema» (`Audit::SYSTEM_ACTOR`). `auth.two_factor_failed` va sin autor («Desconocido»), como `auth.login_failed`.
7. **Errores del login en dos pasos:** reto inexistente, caducado, usado o agotado → 401 `TWO_FACTOR_CHALLENGE_EXPIRED`; código incorrecto → 422 `VALIDATION_FAILED` en `errors.code` (o `errors.recovery_code`), para que la web lo pinte en el campo.
8. **Turnstile solo se consulta si el resto del formulario es válido** (`after()` de la FormRequest): un token de un solo uso no se gasta en un envío que iba a fallar igualmente. El 500 sin `TURNSTILE_SECRET_KEY` lo da el middleware `captcha` antes de validar; en local/testing sin secreto, `TurnstileVerifier` acepta sin llamar a Cloudflare.
9. **Exportación:** además de las tablas con `tenant_id` incluye la fila de `tenants`, `roles`, `role_has_permissions`, `permissions` (catálogo), `model_has_roles`, `model_has_permissions`, `pharmacy_user`, `center_user`, `center_pharmacy` y `subscription_items`; omite secretos (`users.password`, `remember_token`, columnas `two_factor_*`, `center_invitations.token_hash`). Es una lista explícita (`TenantExporter::TENANT_TABLES`) probada contra `information_schema`. El evento `tenant.exported` necesita un tipo de ficha nuevo, **`tenant` («Cliente»)**, en `AuditLog::SUBJECT_TYPES`: la web del panel de auditoría debe añadir esa etiqueta a su filtro.
10. **Exportar antes de purgar vive en `TenantPurger::purge()`** (no solo en el comando): cubre también el borrado forzado desde la plataforma. Solo exporta si el cliente sigue debiendo borrarse; si la exportación falla, lanza y no se borra nada.
11. **Orden de eventos de Stripe:** los métodos están en `TenantBillingSync` (como dice la especificación), pero se llaman desde `StripeWebhookController` antes de que Cashier escriba la suscripción local (si no, Cashier ya habría aplicado el evento viejo). Mismo segundo = se aplica (`created` estrictamente anterior = se ignora).
12. **`afterCommit()` en `BillingNotification` ya existe desde 6A** (constructor y prueba «BillingNotification activa afterCommit en su constructor…» en `BillingNoticesTest`): no hay tarea.
13. **Integridad:** la factoría `UserFactory` crea por defecto el usuario con un cliente nuevo (`Tenant::factory()`); `->for($tenant)` y `->superadmin()` lo sustituyen. Se borran las dos pruebas de «usuario sin cliente que no es super-administrador», que la base ya no admite. CI pasa de `mysql:8.0` a `mariadb:11.4` (la base de producción).

## Global Constraints (restricciones globales)

- Todas las reglas de `CLAUDE.md` siguen vigentes; en particular:
  - `declare(strict_types=1)` en todo archivo PHP nuevo; código en inglés, textos al usuario en español;
  - errores con `ApiException(ErrorCode::X, 'mensaje', status)` o `ValidationException`; respuestas `{data}`; un `DELETE` correcto responde 204 sin cuerpo;
  - `tenant_id`, `active`, `password` y las columnas `two_factor_*` nunca en `$fillable`: se escriben con `forceFill`;
  - toda ruta nueva queda cubierta por `tests/Feature/Security/RouteAuditTest.php` (rutas públicas en `PUBLIC_API_ROUTES`, ruta de cliente con `->can(...)`); toda ruta pública nueva lleva su limitador;
  - auditoría solo con `Audit::record()` (o `Audit::recordForUserTenant()` sin cliente en el contexto), dentro de la transacción de la acción y con su etiqueta en `config/gesfar/audit.php`;
  - toda llamada a Stripe pasa por `App\Contracts\BillingGateway`; fuera del ciclo HTTP, `TenantContext::runAs()`;
  - commits convencionales en español (`feat(api): …`, `fix(api): …`, `test(api): …`, `ci: …`, `docs: …`) con el trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Valores literales de la especificación:
  - TOTP RFC 6238 con ventana ±1 intervalo; 10 códigos de recuperación de 10 caracteres guardados con `Hash::make`, cada uno de un solo uso;
  - reto de login: aleatorio, guardado como hash, 5 minutos, un solo uso, ligado al usuario; limitador `throttle:two-factor` 5/min por reto y por IP;
  - obligatoria para Super-administrador, rol Titular o permiso `roles.manage`; habilidad Sanctum `two-factor-setup`; código `TWO_FACTOR_REQUIRED`; sesión `two_factor: {enabled, required}`;
  - eventos `user.two_factor_enabled`, `user.two_factor_disabled`, `user.two_factor_reset`, `auth.two_factor_failed`, `tenant.exported`;
  - login: límite global por IP de 30/min y 200/hora además del actual por email+IP (5/min);
  - Turnstile contra `https://challenges.cloudflare.com/turnstile/v0/siteverify`; campo `captcha_token` en `POST /public/signup`, `POST /public/demo-requests` y `POST /public/center-invitations/{token}`; 503 `CAPTCHA_UNAVAILABLE`;
  - `/up`: 200 si responde la base y la cola no tiene trabajos de más de 15 minutos; 503 si no; sin datos de clientes;
  - `roles.team_id` NOT NULL con FK a `tenants` (restrict); `CHECK (is_superadmin = 0 OR tenant_id IS NULL)` y su inversa en `users`;
  - Stripe: 502 `PAYMENT_PROVIDER_ERROR`, 503 `PAYMENT_PROVIDER_UNAVAILABLE`; `subscriptions.stripe_event_at`;
  - exportación: `gesfar:export-tenant {tenant} {--output=}` (+ `--recipient=`), `EXPORT_AGE_RECIPIENT`, `EXPORT_BEFORE_PURGE` (por defecto `true` solo con `APP_ENV=production`), destino `exports/` del disco de copias.
- **Dependencias:** solo `pragmarx/google2fa:^9.1`. Ninguna otra (ni composer ni pnpm).
- **Ningún comando destructivo contra la base de desarrollo `gesfar`:** prohibidos siempre `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `db:wipe`, `DROP` y los seeders que vacían tablas. **Ninguna tarea ejecuta `php artisan migrate`** ni otro comando contra `gesfar`: las migraciones nuevas se prueban solo a través de `RefreshDatabase` en `gesfar_test` (`composer test` / `./vendor/bin/pest`). Las pruebas de `age` usan carpetas temporales propias y nunca AWS real; ninguna prueba sale a Internet (Stripe, Cloudflare y `age` se sustituyen o se saltan).
- Nada de credenciales reales en el repositorio: `.env.example` lleva solo nombres de variables y valores vacíos o de ejemplo.
- Pest no admite dos funciones globales con el mismo nombre: los helpers locales de cada archivo de prueba llevan prefijo propio (`tf`, `captcha`, `export`, `stripeHttp`…). Solo se comparten los de `tests/Pest.php` y `tests/Support/*`.
- Todos los comandos se ejecutan desde `api/` salvo que se indique otra cosa.

## Review Focus

1. **Un token de «solo configuración» no abre nada más:** con el token que recibe un Titular sin verificación, `GET /account` (grupo `tenant`), `GET /notifications` (`tenant.billing`) y, para el Super-administrador, `GET /platform/tenants` responden 403 `TWO_FACTOR_REQUIRED`; `/auth/me`, `/auth/logout` y `/me/two-factor*` sí funcionan; al confirmar, el token viejo deja de existir y el nuevo abre `/account`. Lo prueban la tarea 5 (y `RouteAuditTest`, que exige `EnsureTwoFactor` en toda ruta autenticada salvo esas) y la tarea 4.
2. **Reutilizar lo que solo vale una vez:** el mismo código TOTP en dos logins seguidos, un código de recuperación ya usado (también en minúsculas o con guion), un reto ya canjeado, un reto con 5 fallos y un reto de hace 6 minutos no abren sesión (422 o 401) y no emiten token. Lo prueban las tareas 3 y 5.
3. **Turnstile caído, mal configurado o malgastado:** Cloudflare sin conexión o con 5xx → 503 `CAPTCHA_UNAVAILABLE` (no 500 ni 422); producción sin `TURNSTILE_SECRET_KEY` → 500 y nada guardado (no aceptar en silencio); un formulario con otro error no consulta a Cloudflare. Lo prueba la tarea 7 (también para la invitación pública).
4. **La exportación no filtra datos de otro cliente ni secretos, y no se queda corta:** cada fila exportada de una tabla con `tenant_id`/`team_id` es del cliente; no salen contraseñas, secretos 2FA ni `token_hash`; los campos cifrados salen en claro; una tabla con `tenant_id` nueva en el esquema y fuera de la lista rompe la prueba. Lo prueba la tarea 8.
5. **Webhooks de Stripe desordenados:** un `customer.subscription.updated` con `created` anterior al último aplicado no cambia ni la suscripción ni el estado del cliente (y responde 200); dos eventos del mismo segundo se aplican; las pruebas existentes que viajan en el tiempo (`travelTo`) siguen en verde. Lo prueba la tarea 9.

## Mapa de archivos

| Archivo | Responsabilidad | Tarea |
|---|---|---|
| `config/trustedproxy.php`, `bootstrap/app.php` | Proxies de confianza (`TRUSTED_PROXIES`) y cabeceras `X-Forwarded-*` | 1 |
| `app/Http/Controllers/HealthController.php`, `bootstrap/app.php`, `app/Providers/AppServiceProvider.php` | `GET /up` con limitador `health` | 1 |
| `database/migrations/2026_10_14_000000_enforce_tenant_integrity.php`, `database/factories/UserFactory.php` | `roles.team_id` NOT NULL + FK; CHECK de `users` | 2 |
| `database/migrations/2026_10_14_000100_add_two_factor_to_users_table.php`, `app/Models/User.php`, `app/Models/TwoFactorChallenge.php` | Columnas 2FA y tabla de retos | 3 |
| `app/Services/Auth/TwoFactorAuthenticator.php`, `app/Support/Auth/TwoFactorPolicy.php` | TOTP, códigos de recuperación, quién la necesita, token de configuración | 3 |
| `app/Support/Api/ErrorCode.php`, `config/gesfar/audit.php` | Códigos y eventos nuevos | 3, 7, 8, 9 |
| `app/Http/Controllers/Auth/TwoFactorController.php`, `app/Http/Requests/Auth/{ConfirmTwoFactorRequest,TwoFactorPasswordRequest}.php`, `app/Services/Auth/SessionPayload.php` | `/me/two-factor*` y `two_factor` en la sesión | 4 |
| `app/Http/Controllers/Auth/AuthController.php`, `app/Http/Controllers/Auth/TwoFactorChallengeController.php`, `app/Http/Requests/Auth/TwoFactorChallengeRequest.php`, `app/Services/Auth/{SessionIssuer,TwoFactorChallenges,ChallengeAttempt}.php`, `app/Http/Middleware/EnsureTwoFactor.php` | Login en dos pasos y bloqueo del token de configuración | 5 |
| `app/Http/Controllers/UserTwoFactorController.php`, `app/Policies/UserPolicy.php`, `app/Http/Resources/UserResource.php`, `app/Console/Commands/ResetTwoFactor.php`, `app/Services/Audit/Audit.php` | Restablecer (Titular y comando) | 6 |
| `app/Contracts/CaptchaVerifier.php`, `app/Services/Captcha/{TurnstileVerifier,CaptchaUnavailable}.php`, `app/Rules/ValidCaptcha.php`, `app/Http/Middleware/EnsureCaptchaConfigured.php`, `config/services.php`, las tres FormRequest públicas | Turnstile | 7 |
| `app/Providers/AppServiceProvider.php` (limitador `login`) | Límite global de login por IP | 7 |
| `app/Services/Export/{TenantExporter,ExportFailed}.php`, `app/Console/Commands/ExportTenant.php`, `config/gesfar/export.php`, `config/filesystems.php`, `app/Services/Purge/TenantPurger.php`, `app/Models/AuditLog.php` | Exportación y exportar antes de purgar | 8 |
| `app/Services/Billing/StripeBillingGateway.php`, `app/Services/Billing/TenantBillingSync.php`, `app/Http/Controllers/Billing/StripeWebhookController.php`, `database/migrations/2026_10_14_000200_add_stripe_event_at_to_subscriptions_table.php` | Errores y orden de eventos de Stripe | 9 |
| `.github/workflows/api.yml`, `CLAUDE.md`, `api/.env.example` | CI con MariaDB, `composer audit` y `age`; reglas nuevas | 10 |

Pruebas nuevas: `tests/Feature/Security/TrustedProxiesTest.php`, `tests/Feature/Tenancy/DatabaseIntegrityTest.php`, `tests/Feature/Auth/{TwoFactorAuthenticatorTest,TwoFactorSetupTest,TwoFactorLoginTest,TwoFactorResetTest,LoginRateLimitTest}.php`, `tests/Feature/Security/{CaptchaTest,TurnstileVerifierTest}.php`, `tests/Feature/Console/ExportTenantTest.php`, `tests/Feature/Billing/StripeGatewayErrorsTest.php`, `tests/Support/FakeCaptchaVerifier.php`. Cambios en `HealthTest`, `RouteAuditTest`, `LoginTest`, `TenantMiddlewareTest`, `AuditLogModelTest`, `SignupTest`, `DemoRequestsTest`, `PublicCenterSubmissionTest`, `CenterAuditTest`, `PurgeTenantsTest`, `StripeWebhookTest`, `tests/Support/StripeWebhooks.php`, `tests/TestCase.php` y `tests/Pest.php`.

---

### Task 1: Proxies de confianza y comprobación de salud `/up`

**Files:**
- Create: `api/config/trustedproxy.php`
- Create: `api/app/Http/Controllers/HealthController.php`
- Modify: `api/bootstrap/app.php`
- Modify: `api/app/Providers/AppServiceProvider.php` (limitador `health`)
- Modify: `api/.env.example`
- Modify: `api/tests/Feature/Security/RouteAuditTest.php`
- Test: `api/tests/Feature/HealthTest.php`, `api/tests/Feature/Security/TrustedProxiesTest.php`

**Interfaces:**
- Consumes: middleware global `Illuminate\Http\Middleware\TrustProxies` (lee `config('trustedproxy.proxies')` si no se fijó con `at()`).
- Produces:
  - `config('trustedproxy.proxies')`: `string|null` (CIDR separados por comas, de `TRUSTED_PROXIES`);
  - `App\Http\Controllers\HealthController` (`MAX_QUEUE_DELAY_MINUTES = 15`), ruta `GET /up` con `throttle:health` (60/min por IP);
  - `RouteAuditTest`: `apiRoutes()` incluye la URI `up`; `PUBLIC_API_ROUTES` contiene `'up'`.

- [ ] **Step 1: Escribir las pruebas que fallan**

Añadir al final de `api/tests/Feature/HealthTest.php` (y estos `use` debajo de `declare(strict_types=1);`):

```php
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
```

```php
function healthQueuedJob(CarbonInterface $availableAt): void
{
    DB::table('jobs')->insert([
        'queue' => 'default',
        'payload' => '{}',
        'attempts' => 0,
        'reserved_at' => null,
        'available_at' => $availableAt->getTimestamp(),
        'created_at' => $availableAt->getTimestamp(),
    ]);
}

it('/up responde 200 con la base de datos y la cola al día', function () {
    $this->getJson('/up')->assertOk()->assertExactJson(['status' => 'up']);
});

it('/up responde 503 si un trabajo debió empezar hace más de 15 minutos', function () {
    healthQueuedJob(now()->subMinutes(16));

    $this->getJson('/up')->assertStatus(503)->assertExactJson(['status' => 'down']);
});

it('/up no cuenta los trabajos recientes ni los programados para más tarde', function () {
    healthQueuedJob(now()->subMinutes(14));
    healthQueuedJob(now()->addHour());

    $this->getJson('/up')->assertOk()->assertExactJson(['status' => 'up']);
});

it('/up responde 503 sin detalles si falla la consulta y lo registra', function () {
    Exceptions::fake();
    config(['queue.connections.database.table' => 'tabla_que_no_existe']);

    $this->getJson('/up')->assertStatus(503)->assertExactJson(['status' => 'down']);

    Exceptions::assertReported(QueryException::class);
});

it('/up es pública y lleva su limitador de 60 peticiones por minuto', function () {
    $route = collect(Route::getRoutes()->getRoutes())->first(fn (RouteDefinition $r): bool => $r->uri() === 'up');

    expect($route)->not->toBeNull()
        ->and($route->gatherMiddleware())->toContain('throttle:health')
        ->and($route->gatherMiddleware())->not->toContain('auth:sanctum');

    for ($i = 0; $i < 60; $i++) {
        $this->getJson('/up')->assertOk();
    }

    $this->getJson('/up')->assertStatus(429);
});
```

Crear `api/tests/Feature/Security/TrustedProxiesTest.php`:

```php
<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Route::get('api/__proxy-test', fn (Request $request) => response()->json([
        'ip' => $request->ip(),
        'secure' => $request->isSecure(),
        'host' => $request->getHost(),
    ]));
});

function proxyTestRequest(string $remoteAddr): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $remoteAddr])
        ->withHeaders([
            'X-Forwarded-For' => '83.45.10.2',
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'api.gesfar.test',
            'X-Forwarded-Port' => '443',
        ])
        ->getJson('/api/__proxy-test');
}

it('con TRUSTED_PROXIES toma la IP, el esquema y el host de las cabeceras de Traefik', function () {
    config(['trustedproxy.proxies' => '172.18.0.0/16']);

    proxyTestRequest('172.18.0.5')->assertOk()
        ->assertJson(['ip' => '83.45.10.2', 'secure' => true, 'host' => 'api.gesfar.test']);
});

it('ignora las cabeceras X-Forwarded de quien no es el proxy de confianza', function () {
    config(['trustedproxy.proxies' => '172.18.0.0/16']);

    proxyTestRequest('10.1.2.3')->assertOk()
        ->assertJson(['ip' => '10.1.2.3', 'secure' => false, 'host' => 'localhost']);
});

it('sin TRUSTED_PROXIES no confía en ninguna cabecera', function () {
    config(['trustedproxy.proxies' => null]);

    proxyTestRequest('172.18.0.5')->assertOk()
        ->assertJson(['ip' => '172.18.0.5', 'secure' => false]);
});
```

- [ ] **Step 2: Ejecutar las pruebas y ver que fallan**

Run: `./vendor/bin/pest tests/Feature/HealthTest.php tests/Feature/Security/TrustedProxiesTest.php`
Expected: FAIL (`/up` devuelve la página HTML de Laravel sin `status`, no existe `throttle:health`; con `trustedproxy.proxies` la IP sigue siendo la del proxy).

- [ ] **Step 3: Configuración de proxies**

Crear `api/config/trustedproxy.php`:

```php
<?php

declare(strict_types=1);

return [
    // Proxies de confianza (hito 7, §3.3): el rango de la red Docker de Traefik, separado por comas (p. ej. 172.18.0.0/16).
    // Vacío = no se confía en ninguna cabecera X-Forwarded-*. El middleware TrustProxies lo lee en cada petición.
    'proxies' => env('TRUSTED_PROXIES') ?: null,
];
```

- [ ] **Step 4: Controlador de salud**

Crear `api/app/Http/Controllers/HealthController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * GET /up (hito 7, §3.4): healthcheck del contenedor y del monitor externo. 200 si responde la base de datos y la cola
 * no tiene trabajos que debieron empezar hace más de 15 minutos (los programados para más tarde no cuentan); 503 si
 * no. La respuesta nunca lleva datos de clientes ni el motivo del fallo.
 */
final class HealthController extends Controller
{
    public const MAX_QUEUE_DELAY_MINUTES = 15;

    public function __invoke(): JsonResponse
    {
        try {
            DB::select('select 1');

            $stuck = DB::table((string) config('queue.connections.database.table', 'jobs'))
                ->where('available_at', '<=', now()->subMinutes(self::MAX_QUEUE_DELAY_MINUTES)->getTimestamp())
                ->exists();
        } catch (Throwable $e) {
            report($e);

            return response()->json(['status' => 'down'], 503);
        }

        return $stuck
            ? response()->json(['status' => 'down'], 503)
            : response()->json(['status' => 'up']);
    }
}
```

- [ ] **Step 5: Ruta, proxies y mantenimiento en `bootstrap/app.php`**

Sustituir el contenido de `api/bootstrap/app.php` por:

```php
<?php

use App\Http\Controllers\HealthController;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\EnsureSubscriptionActive;
use App\Http\Middleware\EnsureTenantActive;
use App\Http\Middleware\ResolveTenant;
use App\Support\Api\ApiErrorRenderer;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        // Comprobación de salud propia (hito 7, §3.4) en lugar de `health: '/up'` de Laravel: fuera de /api, sin el grupo
        // web (ni sesión ni cookies) y con su limitador. La usan el healthcheck de Docker y el monitor externo.
        then: function (): void {
            Route::get('/up', HealthController::class)->middleware('throttle:health');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Detrás de Traefik (hito 7, §3.3): los proxies de confianza salen de config/trustedproxy.php (TRUSTED_PROXIES).
        // Sin ellos, los limitadores verían la IP del proxy.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO);
        $middleware->preventRequestsDuringMaintenance(except: ['/up']);
        $middleware->redirectGuestsTo(fn () => null);
        $middleware->alias(['platform' => EnsurePlatformAdmin::class]);
        $middleware->group('tenant', [
            ResolveTenant::class,
            EnsureTenantActive::class,
            EnsureSubscriptionActive::class,
        ]);
        // Facturación: accesible aunque la suscripción haya caducado, para poder pagar.
        $middleware->group('tenant.billing', [
            ResolveTenant::class,
            EnsureTenantActive::class,
        ]);
        // El cliente y el acceso se resuelven antes del route binding: si no, los modelos de cliente
        // se buscarían sin contexto (500) y un cliente suspendido o un usuario ajeno vería 404 en vez de 403.
        $middleware->prependToPriorityList(SubstituteBindings::class, ResolveTenant::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureTenantActive::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureSubscriptionActive::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsurePlatformAdmin::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        $exceptions->render(fn (Throwable $e, Request $request) => $request->is('api/*') ? ApiErrorRenderer::render($e) : null);
    })->create();
```

- [ ] **Step 6: Limitador `health`**

En `api/app/Providers/AppServiceProvider.php`, justo después de la línea

```php
        RateLimiter::for('center-invitation', fn (Request $request) => Limit::perMinute(30)->by('center-invitation|'.$request->ip()));
```

añadir:

```php
        // Comprobación de salud (hito 7, §3.4): el healthcheck de Docker y el monitor externo van muy por debajo.
        RateLimiter::for('health', fn (Request $request) => Limit::perMinute(60)->by('health|'.$request->ip()));
```

- [ ] **Step 7: `RouteAuditTest` conoce `/up`**

En `api/tests/Feature/Security/RouteAuditTest.php`, sustituir

```php
const PUBLIC_API_ROUTES = [
    'api/health',
```

por

```php
const PUBLIC_API_ROUTES = [
    // Comprobación de salud de producción (hito 7, §3.4): fuera de /api, pero se audita igual.
    'up',
    'api/health',
```

y sustituir

```php
    return array_values(array_filter(Route::getRoutes()->getRoutes(), fn (RouteDefinition $r) => str_starts_with($r->uri(), 'api/')));
```

por

```php
    return array_values(array_filter(
        Route::getRoutes()->getRoutes(),
        fn (RouteDefinition $r) => str_starts_with($r->uri(), 'api/') || $r->uri() === 'up',
    ));
```

- [ ] **Step 8: Variable en `.env.example`**

En `api/.env.example`, justo después de `APP_URL=http://localhost`, añadir:

```
# Rango de la red Docker de Traefik (hito 7, §3.3), p. ej. 172.18.0.0/16. Vacío en local: no se confía en X-Forwarded-*.
TRUSTED_PROXIES=
```

- [ ] **Step 9: Ejecutar las pruebas y ver que pasan**

Run: `./vendor/bin/pest tests/Feature/HealthTest.php tests/Feature/Security/TrustedProxiesTest.php tests/Feature/Security/RouteAuditTest.php tests/Feature/Security/CorsTest.php`
Expected: PASS.

- [ ] **Step 10: Commit**

```bash
git add config/trustedproxy.php app/Http/Controllers/HealthController.php bootstrap/app.php app/Providers/AppServiceProvider.php .env.example tests/Feature/HealthTest.php tests/Feature/Security/TrustedProxiesTest.php tests/Feature/Security/RouteAuditTest.php
git commit -m "$(cat <<'MSG'
feat(api): proxies de confianza y comprobación de salud /up

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 2: Integridad de la base (roles con cliente y super-administradores sin él)

**Files:**
- Create: `api/database/migrations/2026_10_14_000000_enforce_tenant_integrity.php`
- Modify: `api/database/factories/UserFactory.php`
- Modify: `api/tests/Feature/Auth/LoginTest.php` (borrar la prueba del usuario huérfano)
- Modify: `api/tests/Feature/Auth/TenantMiddlewareTest.php` (ídem)
- Modify: `api/.env.example`
- Test: `api/tests/Feature/Tenancy/DatabaseIntegrityTest.php`

**Interfaces:**
- Consumes: `makeTenant()`, `App\Models\Tenant`, `App\Models\User`.
- Produces:
  - restricción `users_superadmin_tenant_check` y FK `roles_team_id_foreign` (restrict);
  - `UserFactory::definition()` con `'tenant_id' => Tenant::factory()` (los estados `superadmin()` y `->for($tenant)` lo sustituyen).

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Tenancy/DatabaseIntegrityTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * @param  array<string, mixed>  $attributes
 */
function integrityUserRow(array $attributes): void
{
    DB::table('users')->insert([
        'name' => 'Prueba',
        'password' => 'x',
        'created_at' => now(),
        'updated_at' => now(),
        ...$attributes,
    ]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function integrityRoleRow(array $attributes): void
{
    DB::table('roles')->insert(['name' => 'Rol suelto', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now(), ...$attributes]);
}

it('la base rechaza un rol sin cliente o de un cliente que no existe', function () {
    expect(fn () => integrityRoleRow(['team_id' => null]))->toThrow(QueryException::class)
        ->and(fn () => integrityRoleRow(['team_id' => 999999]))->toThrow(QueryException::class);
});

it('no se puede borrar un cliente que aún tiene roles', function () {
    $tenant = makeTenant();

    expect(fn () => DB::table('tenants')->where('id', $tenant->id)->delete())->toThrow(QueryException::class);
});

it('la base exige que el super-administrador no tenga cliente y que el resto de usuarios sí', function () {
    $tenant = makeTenant();

    expect(fn () => integrityUserRow(['email' => 'huerfano@x.es', 'is_superadmin' => false, 'tenant_id' => null]))
        ->toThrow(QueryException::class)
        ->and(fn () => integrityUserRow(['email' => 'admin-con-cliente@x.es', 'is_superadmin' => true, 'tenant_id' => $tenant->id]))
        ->toThrow(QueryException::class);

    integrityUserRow(['email' => 'admin@x.es', 'is_superadmin' => true, 'tenant_id' => null]);
    integrityUserRow(['email' => 'ana@x.es', 'is_superadmin' => false, 'tenant_id' => $tenant->id]);

    expect(DB::table('users')->whereIn('email', ['admin@x.es', 'ana@x.es'])->count())->toBe(2);
});

it('la factoría crea por defecto usuarios con cliente y no crea clientes de más con for() ni superadmin()', function () {
    $tenant = makeTenant();
    $withTenant = User::factory()->for($tenant)->create();
    $admin = User::factory()->superadmin()->create();

    expect($withTenant->tenant_id)->toBe($tenant->id)
        ->and($admin->tenant_id)->toBeNull()
        ->and(Tenant::query()->count())->toBe(1)
        ->and(User::factory()->create()->tenant_id)->not->toBeNull()
        ->and(Tenant::query()->count())->toBe(2);
});
```

- [ ] **Step 2: Ejecutar la prueba y ver que falla**

Run: `./vendor/bin/pest tests/Feature/Tenancy/DatabaseIntegrityTest.php`
Expected: FAIL (los `insert` con `team_id` nulo o de un cliente inexistente y el usuario huérfano se guardan; `User::factory()->create()` deja `tenant_id` nulo).

- [ ] **Step 3: Migración**

Crear `api/database/migrations/2026_10_14_000000_enforce_tenant_integrity.php`:

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Integridad de datos (hito 7, §4.3). Antes de tocar el esquema comprueba que no hay filas que lo violen y, si las hay,
 * aborta: esta migración no corrige datos sola (hay que revisarlos a mano). La columna de equipo de Spatie es `team_id`
 * (config/permission.php, column_names.team_foreign_key).
 */
return new class extends Migration
{
    public function up(): void
    {
        $rolesWithoutTenant = DB::table('roles')
            ->where(fn (Builder $q) => $q->whereNull('team_id')->orWhereNotIn('team_id', DB::table('tenants')->select('id')))
            ->count();

        if ($rolesWithoutTenant > 0) {
            throw new RuntimeException("Hay {$rolesWithoutTenant} roles sin cliente o con un cliente que no existe. Revísalos a mano antes de migrar.");
        }

        $badUsers = DB::table('users')
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $w) => $w->where('is_superadmin', true)->whereNotNull('tenant_id'))
                ->orWhere(fn (Builder $w) => $w->where('is_superadmin', false)->whereNull('tenant_id')))
            ->count();

        if ($badUsers > 0) {
            throw new RuntimeException("Hay {$badUsers} usuarios super-administradores con cliente o usuarios normales sin cliente. Revísalos a mano antes de migrar.");
        }

        Schema::table('roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('team_id')->nullable(false)->change();
            $table->foreign('team_id')->references('id')->on('tenants')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE users ADD CONSTRAINT users_superadmin_tenant_check CHECK ((is_superadmin = 1 AND tenant_id IS NULL) OR (is_superadmin = 0 AND tenant_id IS NOT NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE users DROP CONSTRAINT users_superadmin_tenant_check');

        Schema::table('roles', function (Blueprint $table): void {
            $table->dropForeign(['team_id']);
            $table->unsignedBigInteger('team_id')->nullable()->change();
        });
    }
};
```

- [ ] **Step 4: Factoría con cliente por defecto**

En `api/database/factories/UserFactory.php`, añadir `use App\Models\Tenant;` a los `use` y sustituir

```php
        return [
            'name' => fake()->name(),
```

por

```php
        return [
            // Todo usuario que no es super-administrador tiene cliente (CHECK de users, hito 7). for($tenant) y
            // superadmin() lo sustituyen sin crear el cliente de más.
            'tenant_id' => Tenant::factory(),
            'name' => fake()->name(),
```

- [ ] **Step 5: Borrar las pruebas del usuario huérfano**

En `api/tests/Feature/Auth/LoginTest.php`, borrar entera la prueba:

```php
it('rechaza usuarios sin cliente que no son super-administradores', function () {
    User::factory()->create(['email' => 'huerfano@farmacia.com', 'password' => 'secreto123']);

    $this->postJson('/api/auth/login', ['email' => 'huerfano@farmacia.com', 'password' => 'secreto123'])
        ->assertStatus(403)->assertJsonPath('code', 'USER_DISABLED');
});
```

En `api/tests/Feature/Auth/TenantMiddlewareTest.php`, borrar entera la prueba:

```php
it('un usuario sin cliente que no es super-administrador recibe USER_DISABLED', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->getJson('/api/account')->assertStatus(403)->assertJsonPath('code', 'USER_DISABLED');
});
```

(La comprobación de `AccountAccess` y de `ResolveTenant` se queda como defensa: la base ya no admite ese usuario.)

- [ ] **Step 6: Documentar `DB_CONNECTION`**

En `api/.env.example`, sustituir la línea `DB_CONNECTION=mysql` por:

```
# Obligatorio en producción y staging: mysql (MariaDB 11.4). Las FK y los CHECK de integridad del hito 7 lo exigen.
DB_CONNECTION=mysql
```

- [ ] **Step 7: Ejecutar las pruebas y ver que pasan**

Run: `./vendor/bin/pest tests/Feature/Tenancy tests/Feature/Auth tests/Feature/Permissions tests/Feature/Platform tests/Feature/Billing/SignupTest.php tests/Feature/Console tests/Feature/Users/UserModelTest.php`
Expected: PASS (las pruebas que creaban un usuario «suelto» con la factoría —`SignupTest`, `TenantsTest`, `CreateSuperadminTest`, `BelongsToTenantTest`, `UserModelTest`— ahora lo crean con su propio cliente).

Run: `composer test`
Expected: PASS (toda la batería; la migración se aplica en `gesfar_test` por `RefreshDatabase`).

- [ ] **Step 8: Commit**

```bash
git add database/migrations/2026_10_14_000000_enforce_tenant_integrity.php database/factories/UserFactory.php .env.example tests/Feature/Tenancy/DatabaseIntegrityTest.php tests/Feature/Auth/LoginTest.php tests/Feature/Auth/TenantMiddlewareTest.php
git commit -m "$(cat <<'MSG'
feat(api): restricciones de integridad de roles y super-administradores

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---
### Task 3: Núcleo de la verificación en dos pasos (columnas, TOTP, códigos de recuperación y política)

**Files:**
- Modify: `api/composer.json`, `api/composer.lock` (`pragmarx/google2fa:^9.1`)
- Create: `api/database/migrations/2026_10_14_000100_add_two_factor_to_users_table.php`
- Create: `api/app/Models/TwoFactorChallenge.php`
- Create: `api/app/Services/Auth/TwoFactorAuthenticator.php`
- Create: `api/app/Support/Auth/TwoFactorPolicy.php`
- Modify: `api/app/Models/User.php`
- Modify: `api/app/Support/Api/ErrorCode.php`
- Modify: `api/config/gesfar/audit.php`
- Modify: `api/tests/Pest.php` (helpers `enableTwoFactor()`, `totp()`, `wrongTotp()`)
- Modify: `api/tests/Feature/Audit/AuditLogModelTest.php` (catálogo)
- Test: `api/tests/Feature/Auth/TwoFactorAuthenticatorTest.php`

**Interfaces:**
- Consumes: `PragmaRX\Google2FA\Google2FA` (`generateSecretKey(int)`, `getQRCodeUrl(string, string, string)`, `verifyKeyNewer(string, string, int, int): bool|int`, `getCurrentOtp(string)`, `verifyKey(string, string, int): bool`), `TenantContext::runAs()`, `User::isOwner()`.
- Produces:
  - `User`: `hasTwoFactorEnabled(): bool`; atributos `two_factor_secret` (`string|null`, cast `encrypted`), `two_factor_recovery_codes` (`list<string>|null`, hashes), `two_factor_confirmed_at` (`Carbon|null`), `two_factor_last_timestep` (`int|null`); los cuatro en `$hidden` salvo `two_factor_confirmed_at`;
  - `App\Models\TwoFactorChallenge` (`user_id`, `token_hash`, `device_name`, `attempts`, `expires_at`, `created_at`; `UPDATED_AT = null`);
  - `App\Services\Auth\TwoFactorAuthenticator`: `RECOVERY_CODES = 10`, `RECOVERY_CODE_LENGTH = 10`, `generateSecret(): string`, `otpauthUrl(User, string): string`, `startSetup(User): string`, `confirm(User, string): ?array` (`list<string>|null`), `verifyCode(User, string): bool`, `useRecoveryCode(User, string): bool`, `regenerateRecoveryCodes(User): array` (`list<string>`), `disable(User): void`, `reset(User): void`, `generateRecoveryCodes(): array`, `static normalizeRecoveryCode(string): string`;
  - `App\Support\Auth\TwoFactorPolicy`: `SETUP_ABILITY = 'two-factor-setup'`, `static required(User): bool`, `static hasSetupOnlyToken(User): bool`;
  - `ErrorCode::TwoFactorRequired` (`TWO_FACTOR_REQUIRED`), `ErrorCode::TwoFactorChallengeExpired` (`TWO_FACTOR_CHALLENGE_EXPIRED`);
  - eventos `user.two_factor_enabled`, `user.two_factor_disabled`, `user.two_factor_reset`, `auth.two_factor_failed`;
  - helpers de prueba `enableTwoFactor(User $user): array{secret: string, recovery_codes: list<string>}`, `totp(string $secret): string`, `wrongTotp(string $secret): string`.

- [ ] **Step 1: Instalar la librería**

Run: `composer require pragmarx/google2fa:^9.1`
Expected: `composer.json` gana `"pragmarx/google2fa": "^9.1"` en `require` y se instala `pragmarx/google2fa (v9.1.0)` (con `paragonie/constant_time_encoding` si no estaba). Ningún otro paquete nuevo.

- [ ] **Step 2: Escribir la prueba que falla**

Crear `api/tests/Feature/Auth/TwoFactorAuthenticatorTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Auth\TwoFactorAuthenticator;
use App\Support\Auth\TwoFactorPolicy;
use App\Support\Permissions\BaseRole;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

it('guarda el secreto cifrado y los códigos como hashes, fuera de $fillable y de toArray', function () {
    $user = makeTenantUser(makeTenant());
    ['secret' => $secret, 'recovery_codes' => $codes] = enableTwoFactor($user);

    $row = DB::table('users')->where('id', $user->id)->first();
    $stored = json_decode((string) $row->two_factor_recovery_codes, true);
    $fresh = $user->fresh();

    expect($row->two_factor_secret)->not->toBe($secret)
        ->and($fresh->two_factor_secret)->toBe($secret)
        ->and($stored)->toHaveCount(10)
        ->and((string) $row->two_factor_recovery_codes)->not->toContain($codes[0])
        ->and(Hash::check($codes[0], $stored[0]))->toBeTrue()
        ->and($fresh->hasTwoFactorEnabled())->toBeTrue()
        ->and(array_intersect(
            ['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'two_factor_last_timestep'],
            $fresh->getFillable(),
        ))->toBe([])
        ->and($fresh->toArray())->not->toHaveKeys(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_timestep']);
});

it('acepta el código actual (también con espacios) una sola vez y rechaza uno incorrecto o con letras', function () {
    $user = makeTenantUser(makeTenant());
    ['secret' => $secret] = enableTwoFactor($user);
    $auth = app(TwoFactorAuthenticator::class);
    $code = totp($secret);

    expect($auth->verifyCode($user, wrongTotp($secret)))->toBeFalse()
        ->and($auth->verifyCode($user, 'abcdef'))->toBeFalse()
        ->and($auth->verifyCode($user, substr($code, 0, 3).' '.substr($code, 3)))->toBeTrue()
        ->and($user->fresh()->two_factor_last_timestep)->toBeInt()
        ->and($auth->verifyCode($user->fresh(), $code))->toBeFalse();
});

it('sin secreto ningún código vale', function () {
    $user = makeTenantUser(makeTenant());

    expect(app(TwoFactorAuthenticator::class)->verifyCode($user, '123456'))->toBeFalse();
});

it('genera 10 códigos de recuperación distintos de 10 caracteres sin I, O, 0 ni 1', function () {
    $codes = app(TwoFactorAuthenticator::class)->generateRecoveryCodes();

    expect($codes)->toHaveCount(10)
        ->and(array_unique($codes))->toHaveCount(10)
        ->and(array_is_list($codes))->toBeTrue();

    foreach ($codes as $code) {
        expect($code)->toMatch('/^[A-HJ-NP-Z2-9]{10}$/');
    }
});

it('un código de recuperación sirve una sola vez, también en minúsculas o con guion', function () {
    $user = makeTenantUser(makeTenant());
    ['recovery_codes' => $codes] = enableTwoFactor($user);
    $auth = app(TwoFactorAuthenticator::class);
    $typed = strtolower(substr($codes[0], 0, 5).'-'.substr($codes[0], 5));

    expect($auth->useRecoveryCode($user, 'NOEXISTE00'))->toBeFalse()
        ->and($auth->useRecoveryCode($user, 'corto'))->toBeFalse()
        ->and($auth->useRecoveryCode($user, $typed))->toBeTrue()
        ->and($user->fresh()->two_factor_recovery_codes)->toHaveCount(9)
        ->and($auth->useRecoveryCode($user->fresh(), $codes[0]))->toBeFalse()
        ->and($auth->useRecoveryCode($user->fresh(), $codes[1]))->toBeTrue();
});

it('startSetup deja un secreto sin confirmar y confirm lo activa solo con un código correcto', function () {
    $user = makeTenantUser(makeTenant());
    $auth = app(TwoFactorAuthenticator::class);

    $secret = $auth->startSetup($user);

    expect($secret)->toMatch('/^[A-Z2-7]{32}$/')
        ->and($user->fresh()->hasTwoFactorEnabled())->toBeFalse()
        ->and($auth->confirm($user, wrongTotp($secret)))->toBeNull()
        ->and($user->fresh()->hasTwoFactorEnabled())->toBeFalse();

    $codes = $auth->confirm($user, totp($secret));

    expect($codes)->toHaveCount(10)
        ->and($user->fresh()->hasTwoFactorEnabled())->toBeTrue()
        ->and($user->fresh()->two_factor_confirmed_at)->not->toBeNull();
});

it('regenerar sustituye los códigos y desactivar o restablecer lo borra todo', function () {
    $user = makeTenantUser(makeTenant());
    ['recovery_codes' => $old] = enableTwoFactor($user);
    $user->createToken('web');
    $auth = app(TwoFactorAuthenticator::class);

    $new = $auth->regenerateRecoveryCodes($user);

    expect($auth->useRecoveryCode($user->fresh(), $old[0]))->toBeFalse()
        ->and($auth->useRecoveryCode($user->fresh(), $new[0]))->toBeTrue();

    $auth->disable($user);
    $fresh = $user->fresh();

    expect($fresh->hasTwoFactorEnabled())->toBeFalse()
        ->and($fresh->two_factor_secret)->toBeNull()
        ->and($fresh->two_factor_recovery_codes)->toBeNull()
        ->and($fresh->two_factor_confirmed_at)->toBeNull()
        ->and($fresh->two_factor_last_timestep)->toBeNull()
        ->and($fresh->tokens()->count())->toBe(1);

    enableTwoFactor($fresh);
    $auth->reset($fresh);

    expect($fresh->fresh()->hasTwoFactorEnabled())->toBeFalse()
        ->and($fresh->tokens()->count())->toBe(0);
});

it('es obligatoria para el Super-administrador, el Titular y quien tiene roles.manage', function () {
    $tenant = makeTenant();

    expect(TwoFactorPolicy::required(User::factory()->superadmin()->create()))->toBeTrue()
        ->and(TwoFactorPolicy::required(makeTenantUser($tenant, role: BaseRole::OWNER)))->toBeTrue()
        ->and(TwoFactorPolicy::required(makeTenantUser($tenant, ['roles.manage'], BaseRole::TECHNICIAN)))->toBeTrue()
        ->and(TwoFactorPolicy::required(makeTenantUser($tenant, role: BaseRole::PHARMACIST)))->toBeFalse()
        ->and(TwoFactorPolicy::required(makeTenantUser($tenant, role: BaseRole::TECHNICIAN)))->toBeFalse()
        ->and(app(TenantContext::class)->has())->toBeFalse();
});

it('reconoce el token de solo configuración y no confunde un token completo', function () {
    $user = makeTenantUser(makeTenant(), role: BaseRole::OWNER);

    $setup = $user->createToken('web', [TwoFactorPolicy::SETUP_ABILITY])->accessToken;
    $full = $user->createToken('web')->accessToken;

    expect(TwoFactorPolicy::hasSetupOnlyToken($user->withAccessToken($setup)))->toBeTrue()
        ->and(TwoFactorPolicy::hasSetupOnlyToken($user->withAccessToken($full)))->toBeFalse();
});
```

- [ ] **Step 3: Helpers de prueba**

En `api/tests/Pest.php`, añadir a los `use`:

```php
use App\Services\Auth\TwoFactorAuthenticator;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
```

y al final del archivo:

```php
/**
 * Activa la verificación en dos pasos del usuario (secreto confirmado y 10 códigos de recuperación), sin pasar por la API.
 *
 * @return array{secret: string, recovery_codes: list<string>}
 */
function enableTwoFactor(User $user): array
{
    $auth = app(TwoFactorAuthenticator::class);
    $secret = $auth->generateSecret();
    $codes = $auth->generateRecoveryCodes();

    $user->forceFill([
        'two_factor_secret' => $secret,
        'two_factor_recovery_codes' => array_map(fn (string $code): string => Hash::make($code), $codes),
        'two_factor_confirmed_at' => now(),
        'two_factor_last_timestep' => null,
    ])->save();

    return ['secret' => $secret, 'recovery_codes' => $codes];
}

/** Código TOTP actual del secreto (el que mostraría la app de autenticación). */
function totp(string $secret): string
{
    return app(Google2FA::class)->getCurrentOtp($secret);
}

/** Código de 6 cifras que no vale ahora (ni en la ventana de ±1 intervalo). */
function wrongTotp(string $secret): string
{
    foreach (['000000', '111111', '222222', '333333', '444444', '555555'] as $candidate) {
        if (app(Google2FA::class)->verifyKey($secret, $candidate, 1) === false) {
            return $candidate;
        }
    }

    throw new LogicException('No hay un código incorrecto disponible.');
}
```

- [ ] **Step 4: Ejecutar la prueba y ver que falla**

Run: `./vendor/bin/pest tests/Feature/Auth/TwoFactorAuthenticatorTest.php`
Expected: FAIL (`Class "App\Services\Auth\TwoFactorAuthenticator" not found` / columnas inexistentes).

- [ ] **Step 5: Migración**

Crear `api/database/migrations/2026_10_14_000100_add_two_factor_to_users_table.php`:

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Verificación en dos pasos (hito 7, §4.1): secreto TOTP cifrado, hashes de los códigos de recuperación, confirmación y
 * último intervalo usado (un código no sirve dos veces). Retos del login en dos pasos: solo el hash del token.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->text('two_factor_secret')->nullable()->after('password');
            $table->json('two_factor_recovery_codes')->nullable()->after('two_factor_secret');
            $table->timestamp('two_factor_confirmed_at')->nullable()->after('two_factor_recovery_codes');
            $table->unsignedBigInteger('two_factor_last_timestep')->nullable()->after('two_factor_confirmed_at');
        });

        Schema::create('two_factor_challenges', function (Blueprint $table): void {
            $table->id();
            // Sin tenant_id (como personal_access_tokens): al purgar un cliente, se borran con sus usuarios.
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->string('device_name', 100);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('expires_at');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('two_factor_challenges');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'two_factor_last_timestep']);
        });
    }
};
```

- [ ] **Step 6: Modelos**

Crear `api/app/Models/TwoFactorChallenge.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Reto del login en dos pasos (hito 7, §4.1): token opaco de un solo uso, 5 minutos, ligado al usuario. Solo se guarda
 * el hash SHA-256 del token. Lo gestiona App\Services\Auth\TwoFactorChallenges.
 *
 * @property int $id
 * @property int $user_id
 * @property string $token_hash
 * @property string $device_name
 * @property int $attempts
 * @property Carbon $expires_at
 * @property Carbon|null $created_at
 */
final class TwoFactorChallenge extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'attempts' => 'integer',
            'expires_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
```

En `api/app/Models/User.php`:

1. Sustituir el bloque de propiedades

```php
/**
 * @property Carbon|null $password_set_at
 * @property Carbon|null $last_login_at
 * @property array<string, bool>|null $notification_preferences
 */
```

por

```php
/**
 * @property Carbon|null $password_set_at
 * @property Carbon|null $last_login_at
 * @property array<string, bool>|null $notification_preferences
 * @property string|null $two_factor_secret
 * @property list<string>|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property int|null $two_factor_last_timestep
 */
```

2. Sustituir

```php
    /**
     * `active`, `tenant_id`, `password` y `password_set_at` se asignan con forceFill desde los servicios, nunca en bloque.
     */
    protected $fillable = ['name', 'last_name', 'email', 'dni', 'phone', 'address', 'city', 'province', 'zip_code'];

    protected $hidden = ['password', 'remember_token'];
```

por

```php
    /**
     * `active`, `tenant_id`, `password`, `password_set_at` y las columnas `two_factor_*` se asignan con forceFill desde
     * los servicios, nunca en bloque.
     */
    protected $fillable = ['name', 'last_name', 'email', 'dni', 'phone', 'address', 'city', 'province', 'zip_code'];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_timestep'];
```

3. En `casts()`, añadir tras `'notification_preferences' => 'array',`:

```php
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'array',
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_last_timestep' => 'integer',
```

4. Añadir justo después del método `hasPassword()`:

```php
    /**
     * Verificación en dos pasos confirmada (hito 7, §4.1): un secreto generado pero sin confirmar no cuenta.
     */
    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_confirmed_at !== null && $this->two_factor_secret !== null;
    }
```

- [ ] **Step 7: Servicio TOTP y códigos de recuperación**

Crear `api/app/Services/Auth/TwoFactorAuthenticator.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\TwoFactorChallenge;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;

/**
 * Verificación en dos pasos (hito 7, §4.1): TOTP RFC 6238 con ventana de ±1 intervalo y 10 códigos de recuperación de
 * 10 caracteres guardados con Hash::make (cada uno sirve una vez). Es el único sitio que escribe las columnas
 * `two_factor_*` (con forceFill). Las llamadas que deben ir juntas con la auditoría se hacen dentro de una transacción.
 */
final class TwoFactorAuthenticator
{
    public const RECOVERY_CODES = 10;

    public const RECOVERY_CODE_LENGTH = 10;

    /** Sin I, O, 0 ni 1: se confunden al copiarlos a mano. */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const WINDOW = 1;

    public function __construct(private readonly Google2FA $google2fa) {}

    public function generateSecret(): string
    {
        return $this->google2fa->generateSecretKey(32);
    }

    /**
     * URI otpauth:// del QR (la web genera la imagen en el navegador). Emisor: APP_NAME; cuenta: el email.
     */
    public function otpauthUrl(User $user, string $secret): string
    {
        return $this->google2fa->getQRCodeUrl((string) config('app.name'), $user->email, $secret);
    }

    /**
     * Genera un secreto nuevo sin confirmar (sustituye a uno anterior sin confirmar).
     */
    public function startSetup(User $user): string
    {
        $secret = $this->generateSecret();

        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_timestep' => null,
        ])->save();

        return $secret;
    }

    /**
     * Confirma el secreto con un código de la app y devuelve los códigos de recuperación en claro (única vez que salen).
     * null si el código no vale.
     *
     * @return list<string>|null
     */
    public function confirm(User $user, string $code): ?array
    {
        if (! $this->verifyCode($user, $code)) {
            return null;
        }

        $codes = $this->generateRecoveryCodes();
        $user->forceFill([
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => $this->hashCodes($codes),
        ])->save();

        return $codes;
    }

    /**
     * Comprueba un código TOTP de 6 cifras y guarda su intervalo: el mismo código (o uno anterior) no vuelve a valer.
     */
    public function verifyCode(User $user, string $code): bool
    {
        $secret = $user->two_factor_secret;
        $code = (string) preg_replace('/\s+/', '', $code);

        if ($secret === null || preg_match('/^\d{6}$/', $code) !== 1) {
            return false;
        }

        $step = $this->google2fa->verifyKeyNewer($secret, $code, $user->two_factor_last_timestep ?? 0, self::WINDOW);

        if (! is_int($step)) {
            return false;
        }

        $user->forceFill(['two_factor_last_timestep' => $step])->save();

        return true;
    }

    /**
     * Gasta un código de recuperación (sin distinguir mayúsculas, espacios ni guiones). false si no existe o ya se usó.
     */
    public function useRecoveryCode(User $user, string $code): bool
    {
        $normalized = self::normalizeRecoveryCode($code);

        if (strlen($normalized) !== self::RECOVERY_CODE_LENGTH) {
            return false;
        }

        $hashes = $user->two_factor_recovery_codes ?? [];

        foreach ($hashes as $index => $hash) {
            if (Hash::check($normalized, $hash)) {
                unset($hashes[$index]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($hashes)])->save();

                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function regenerateRecoveryCodes(User $user): array
    {
        $codes = $this->generateRecoveryCodes();
        $user->forceFill(['two_factor_recovery_codes' => $this->hashCodes($codes)])->save();

        return $codes;
    }

    public function disable(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_timestep' => null,
        ])->save();
    }

    /**
     * Restablecimiento por un Titular o por soporte: además de desactivarla, cierra todas sus sesiones y retos.
     */
    public function reset(User $user): void
    {
        $this->disable($user);
        $user->tokens()->delete();
        TwoFactorChallenge::query()->where('user_id', $user->id)->delete();
    }

    /**
     * @return list<string>
     */
    public function generateRecoveryCodes(): array
    {
        $codes = [];

        while (count($codes) < self::RECOVERY_CODES) {
            $code = '';

            for ($i = 0; $i < self::RECOVERY_CODE_LENGTH; $i++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }

            if (! in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    public static function normalizeRecoveryCode(string $code): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
    }

    /**
     * @param  list<string>  $codes
     * @return list<string>
     */
    private function hashCodes(array $codes): array
    {
        return array_map(fn (string $code): string => Hash::make($code), $codes);
    }
}
```

- [ ] **Step 8: Política (quién la necesita y token de configuración)**

Crear `api/app/Support/Auth/TwoFactorPolicy.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Auth;

use App\Models\User;
use App\Support\Tenancy\TenantContext;

/**
 * Quién debe tener la verificación en dos pasos (hito 7, §4.1): el Super-administrador, el rol Titular y quien tiene
 * `roles.manage` (equivale a administrador). Al resto le es opcional. Sin ella, el login de quien la necesita emite un
 * token con la sola habilidad SETUP_ABILITY, que EnsureTwoFactor bloquea fuera de /auth/me, /auth/logout y /me/two-factor*.
 */
final class TwoFactorPolicy
{
    public const SETUP_ABILITY = 'two-factor-setup';

    public static function required(User $user): bool
    {
        if ($user->is_superadmin) {
            return true;
        }

        $tenant = $user->tenant;

        if ($tenant === null) {
            return false;
        }

        // Los permisos son por equipo (team_id = cliente): se consultan en el cliente del usuario, sin relaciones de otro.
        return app(TenantContext::class)->runAs($tenant, function () use ($user): bool {
            $user->unsetRelation('roles')->unsetRelation('permissions');

            return $user->isOwner() || $user->checkPermissionTo('roles.manage');
        });
    }

    /**
     * ¿La petición viene con el token que solo sirve para configurar la verificación? Un token normal tiene `*`; sin
     * token (pruebas con Sanctum::actingAs sin habilidades) tokenCan devuelve false y no cuenta como de configuración.
     */
    public static function hasSetupOnlyToken(User $user): bool
    {
        return $user->tokenCan(self::SETUP_ABILITY) && ! $user->tokenCan('*');
    }
}
```

- [ ] **Step 9: Códigos de error y eventos de auditoría**

En `api/app/Support/Api/ErrorCode.php`, añadir antes de `case HttpError = 'HTTP_ERROR';`:

```php
    case TwoFactorRequired = 'TWO_FACTOR_REQUIRED';
    case TwoFactorChallengeExpired = 'TWO_FACTOR_CHALLENGE_EXPIRED';
```

En `api/config/gesfar/audit.php`, sustituir

```php
        'user.password_changed' => 'Contraseña cambiada',
```

por

```php
        'user.password_changed' => 'Contraseña cambiada',
        'user.two_factor_enabled' => 'Verificación en dos pasos activada',
        'user.two_factor_disabled' => 'Verificación en dos pasos desactivada',
        'user.two_factor_reset' => 'Verificación en dos pasos restablecida',
```

y sustituir

```php
        'auth.login_failed' => 'Inicio de sesión fallido',
```

por

```php
        'auth.login_failed' => 'Inicio de sesión fallido',
        'auth.two_factor_failed' => 'Código de verificación incorrecto',
```

En `api/tests/Feature/Audit/AuditLogModelTest.php`, en la prueba «el catálogo de eventos de la especificación tiene una etiqueta para cada evento», sustituir

```php
        'user.activated', 'user.deactivated', 'user.deleted', 'user.invitation_resent', 'user.password_changed',
```

por

```php
        'user.activated', 'user.deactivated', 'user.deleted', 'user.invitation_resent', 'user.password_changed',
        'user.two_factor_enabled', 'user.two_factor_disabled', 'user.two_factor_reset',
```

y

```php
        'auth.login', 'auth.login_failed',
    ];
```

por

```php
        'auth.login', 'auth.login_failed', 'auth.two_factor_failed',
    ];
```

- [ ] **Step 10: Ejecutar las pruebas y ver que pasan**

Run: `./vendor/bin/pest tests/Feature/Auth/TwoFactorAuthenticatorTest.php tests/Feature/Audit/AuditLogModelTest.php tests/Feature/Users/UserModelTest.php`
Expected: PASS.

Run: `composer analyse`
Expected: `[OK] No errors`.

- [ ] **Step 11: Commit**

```bash
git add composer.json composer.lock database/migrations/2026_10_14_000100_add_two_factor_to_users_table.php app/Models/TwoFactorChallenge.php app/Models/User.php app/Services/Auth/TwoFactorAuthenticator.php app/Support/Auth/TwoFactorPolicy.php app/Support/Api/ErrorCode.php config/gesfar/audit.php tests/Pest.php tests/Feature/Auth/TwoFactorAuthenticatorTest.php tests/Feature/Audit/AuditLogModelTest.php
git commit -m "$(cat <<'MSG'
feat(api): núcleo de la verificación en dos pasos (TOTP y códigos de recuperación)

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 4: Configurar la verificación desde la propia cuenta y `two_factor` en la sesión

**Files:**
- Create: `api/app/Http/Controllers/Auth/TwoFactorController.php`
- Create: `api/app/Http/Requests/Auth/ConfirmTwoFactorRequest.php`
- Create: `api/app/Http/Requests/Auth/TwoFactorPasswordRequest.php`
- Modify: `api/app/Services/Auth/SessionPayload.php`
- Modify: `api/routes/api.php`
- Modify: `api/app/Providers/AppServiceProvider.php` (limitador `two-factor-manage`)
- Modify: `api/tests/Feature/Security/RouteAuditTest.php` (`ACCOUNT_ROUTES`)
- Test: `api/tests/Feature/Auth/TwoFactorSetupTest.php`

**Interfaces:**
- Consumes: `TwoFactorAuthenticator` (`startSetup`, `otpauthUrl`, `confirm`, `regenerateRecoveryCodes`, `disable`), `TwoFactorPolicy::required()`, `TwoFactorPolicy::hasSetupOnlyToken()`, `Audit::recordForUserTenant()`, middleware `EnsureTenantActive` (cuenta activa vía `AccountAccess`).
- Produces:
  - rutas `POST /me/two-factor`, `POST /me/two-factor/confirm`, `POST /me/two-factor/recovery-codes`, `DELETE /me/two-factor` (`auth:sanctum`, `EnsureTenantActive`, `throttle:two-factor-manage`);
  - `SessionPayload::for()` añade `two_factor: {enabled: bool, required: bool}` (también al Super-administrador);
  - `RouteAuditTest`: constante `ACCOUNT_ROUTES` (la usa la tarea 5).

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Auth/TwoFactorSetupTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Auth\TwoFactorAuthenticator;
use App\Support\Auth\TwoFactorPolicy;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

function tfSetupTechnician(): User
{
    return makeTenantUser(makeTenant(), role: BaseRole::TECHNICIAN, attributes: ['email' => 'ana@farmacia.com', 'password' => 'secreto123']);
}

it('genera un secreto sin confirmar con su URI otpauth para el QR', function () {
    config(['app.name' => 'Gesfar']);
    $tech = tfSetupTechnician();
    Sanctum::actingAs($tech);

    $response = $this->postJson('/api/me/two-factor')->assertOk();
    $secret = $response->json('data.secret');

    expect($secret)->toMatch('/^[A-Z2-7]{32}$/')
        ->and($response->json('data.otpauth_url'))
        ->toBe("otpauth://totp/Gesfar:ana%40farmacia.com?secret={$secret}&issuer=Gesfar&algorithm=SHA1&digits=6&period=30")
        ->and($tech->fresh()->two_factor_secret)->toBe($secret)
        ->and($tech->fresh()->hasTwoFactorEnabled())->toBeFalse();
});

it('confirmar con el código correcto la activa, devuelve 10 códigos de recuperación y lo audita', function () {
    $tech = tfSetupTechnician();
    Sanctum::actingAs($tech);
    $secret = $this->postJson('/api/me/two-factor')->json('data.secret');

    $this->postJson('/api/me/two-factor/confirm', ['code' => wrongTotp($secret)])
        ->assertStatus(422)->assertJsonValidationErrors('code');
    expect($tech->fresh()->hasTwoFactorEnabled())->toBeFalse();

    $response = $this->postJson('/api/me/two-factor/confirm', ['code' => totp($secret)])->assertOk();
    $codes = $response->json('data.recovery_codes');
    $fresh = $tech->fresh();

    expect($codes)->toHaveCount(10)
        ->and($response->json('data.token'))->toBeNull()
        ->and($fresh->hasTwoFactorEnabled())->toBeTrue()
        ->and(Hash::check($codes[0], $fresh->two_factor_recovery_codes[0]))->toBeTrue();

    $log = auditEntries($tech->tenant, 'user.two_factor_enabled');
    expect($log)->toHaveCount(1)
        ->and($log[0]->actor_id)->toBe($tech->id)
        ->and($log[0]->subject_id)->toBe($tech->id);
});

it('confirmar sin secreto o con la verificación ya activa responde 422 INVALID_TRANSITION', function () {
    $tech = tfSetupTechnician();
    Sanctum::actingAs($tech);

    $this->postJson('/api/me/two-factor/confirm', ['code' => '123456'])
        ->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');

    enableTwoFactor($tech);

    $this->postJson('/api/me/two-factor')->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
    $this->postJson('/api/me/two-factor/confirm', ['code' => '123456'])->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
});

it('regenerar los códigos pide la contraseña y anula los anteriores', function () {
    $tech = tfSetupTechnician();
    ['recovery_codes' => $old] = enableTwoFactor($tech);
    Sanctum::actingAs($tech);

    $this->postJson('/api/me/two-factor/recovery-codes', ['password' => 'mala'])
        ->assertStatus(422)->assertJsonValidationErrors(['password' => 'La contraseña no es correcta.']);

    $new = $this->postJson('/api/me/two-factor/recovery-codes', ['password' => 'secreto123'])->assertOk()->json('data.recovery_codes');
    $auth = app(TwoFactorAuthenticator::class);

    expect($new)->toHaveCount(10)
        ->and($auth->useRecoveryCode($tech->fresh(), $old[0]))->toBeFalse()
        ->and($auth->useRecoveryCode($tech->fresh(), $new[0]))->toBeTrue();
});

it('desactivarla pide la contraseña, la borra y lo audita', function () {
    $tech = tfSetupTechnician();
    enableTwoFactor($tech);
    Sanctum::actingAs($tech);

    $this->deleteJson('/api/me/two-factor', ['password' => 'mala'])->assertStatus(422)->assertJsonValidationErrors('password');
    $this->deleteJson('/api/me/two-factor', ['password' => 'secreto123'])->assertNoContent();

    expect($tech->fresh()->hasTwoFactorEnabled())->toBeFalse()
        ->and($tech->fresh()->two_factor_secret)->toBeNull()
        ->and(auditEntries($tech->tenant, 'user.two_factor_disabled'))->toHaveCount(1);
});

it('no se puede desactivar si es obligatoria para el rol', function () {
    $owner = makeTenantUser(makeTenant(), role: BaseRole::OWNER, attributes: ['password' => 'secreto123']);
    enableTwoFactor($owner);
    Sanctum::actingAs($owner);

    $this->deleteJson('/api/me/two-factor', ['password' => 'secreto123'])
        ->assertStatus(403)
        ->assertExactJson(['message' => 'La verificación en dos pasos es obligatoria para tu rol.', 'code' => 'FORBIDDEN']);

    expect($owner->fresh()->hasTwoFactorEnabled())->toBeTrue();
});

it('sin la verificación activa, regenerar o desactivar responde 422 INVALID_TRANSITION', function () {
    Sanctum::actingAs(tfSetupTechnician());

    $this->postJson('/api/me/two-factor/recovery-codes', ['password' => 'secreto123'])->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
    $this->deleteJson('/api/me/two-factor', ['password' => 'secreto123'])->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
});

it('el Super-administrador también la configura, sin auditoría porque no tiene cliente', function () {
    $admin = User::factory()->superadmin()->create();
    Sanctum::actingAs($admin);

    $secret = $this->postJson('/api/me/two-factor')->assertOk()->json('data.secret');
    $this->postJson('/api/me/two-factor/confirm', ['code' => totp($secret)])->assertOk();

    expect($admin->fresh()->hasTwoFactorEnabled())->toBeTrue();
});

it('un usuario desactivado recibe 403 USER_DISABLED', function () {
    $tech = tfSetupTechnician();
    $tech->forceFill(['active' => false])->save();
    Sanctum::actingAs($tech);

    $this->postJson('/api/me/two-factor')->assertStatus(403)->assertJsonPath('code', 'USER_DISABLED');
});

it('confirmar con el token de configuración lo sustituye por uno completo con el mismo nombre', function () {
    $owner = makeTenantUser(makeTenant(), role: BaseRole::OWNER);
    $setup = $owner->createToken('movil', [TwoFactorPolicy::SETUP_ABILITY])->plainTextToken;

    $secret = $this->withToken($setup)->postJson('/api/me/two-factor')->assertOk()->json('data.secret');
    $full = $this->withToken($setup)->postJson('/api/me/two-factor/confirm', ['code' => totp($secret)])->assertOk()->json('data.token');

    $token = $owner->tokens()->sole();
    expect($full)->toBeString()
        ->and($token->abilities)->toBe(['*'])
        ->and($token->name)->toBe('movil');
});

it('la sesión dice si la verificación está activa y si es obligatoria', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $tech = makeTenantUser($tenant, role: BaseRole::TECHNICIAN);

    Sanctum::actingAs($owner);
    $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.two_factor', ['enabled' => false, 'required' => true]);

    Sanctum::actingAs($tech);
    $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.two_factor', ['enabled' => false, 'required' => false]);

    enableTwoFactor($tech);
    Sanctum::actingAs($tech->fresh());
    $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.two_factor', ['enabled' => true, 'required' => false]);

    Sanctum::actingAs(User::factory()->superadmin()->create());
    $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.two_factor', ['enabled' => false, 'required' => true]);
});

it('limita la gestión a 10 peticiones por minuto por usuario', function () {
    Sanctum::actingAs(tfSetupTechnician());

    for ($i = 0; $i < 10; $i++) {
        $this->postJson('/api/me/two-factor')->assertOk();
    }

    $this->postJson('/api/me/two-factor')->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});
```

- [ ] **Step 2: Ejecutar la prueba y ver que falla**

Run: `./vendor/bin/pest tests/Feature/Auth/TwoFactorSetupTest.php`
Expected: FAIL (404 en `/api/me/two-factor`; la sesión no trae `two_factor`).

- [ ] **Step 3: FormRequests**

Crear `api/app/Http/Requests/Auth/ConfirmTwoFactorRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

final class ConfirmTwoFactorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['code' => ['required', 'string', 'max:20']];
    }
}
```

Crear `api/app/Http/Requests/Auth/TwoFactorPasswordRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Regenerar los códigos de recuperación o desactivar la verificación exige la contraseña actual (hito 7, §4.1).
 */
final class TwoFactorPasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['password' => ['required', 'string', 'current_password:sanctum']];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['password.current_password' => 'La contraseña no es correcta.'];
    }
}
```

- [ ] **Step 4: Controlador**

Crear `api/app/Http/Controllers/Auth/TwoFactorController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ConfirmTwoFactorRequest;
use App\Http\Requests\Auth\TwoFactorPasswordRequest;
use App\Models\User;
use App\Services\Audit\Audit;
use App\Services\Auth\TwoFactorAuthenticator;
use App\Support\Auth\TwoFactorPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Verificación en dos pasos de la propia cuenta (hito 7, §4.1). Va fuera de los grupos tenant y platform para que
 * funcione con el token de configuración y para el Super-administrador (las rutas exigen cuenta activa).
 */
final class TwoFactorController extends Controller
{
    public function __construct(private readonly TwoFactorAuthenticator $twoFactor) {}

    public function store(Request $request): JsonResponse
    {
        $user = $this->user($request);

        if ($user->hasTwoFactorEnabled()) {
            throw ApiException::invalidTransition('La verificación en dos pasos ya está activada.');
        }

        $secret = $this->twoFactor->startSetup($user);

        return response()->json(['data' => [
            'secret' => $secret,
            'otpauth_url' => $this->twoFactor->otpauthUrl($user, $secret),
        ]]);
    }

    public function confirm(ConfirmTwoFactorRequest $request): JsonResponse
    {
        $user = $this->user($request);

        if ($user->hasTwoFactorEnabled()) {
            throw ApiException::invalidTransition('La verificación en dos pasos ya está activada.');
        }

        if ($user->two_factor_secret === null) {
            throw ApiException::invalidTransition('Primero genera el código QR de la verificación en dos pasos.');
        }

        $data = DB::transaction(
            /** @return array{recovery_codes: list<string>, token: string|null}|null */
            function () use ($user, $request): ?array {
                $codes = $this->twoFactor->confirm($user, (string) $request->validated('code'));

                if ($codes === null) {
                    return null;
                }

                Audit::recordForUserTenant('user.two_factor_enabled', $user, $user);

                return ['recovery_codes' => $codes, 'token' => $this->replaceSetupToken($user)];
            },
        );

        if ($data === null) {
            throw ValidationException::withMessages([
                'code' => ['El código no es correcto. Comprueba que la hora del móvil es correcta y vuelve a intentarlo.'],
            ]);
        }

        return response()->json(['data' => $data]);
    }

    public function recoveryCodes(TwoFactorPasswordRequest $request): JsonResponse
    {
        $user = $this->user($request);

        if (! $user->hasTwoFactorEnabled()) {
            throw ApiException::invalidTransition('No tienes activada la verificación en dos pasos.');
        }

        return response()->json(['data' => ['recovery_codes' => $this->twoFactor->regenerateRecoveryCodes($user)]]);
    }

    public function destroy(TwoFactorPasswordRequest $request): Response
    {
        $user = $this->user($request);

        if (! $user->hasTwoFactorEnabled()) {
            throw ApiException::invalidTransition('No tienes activada la verificación en dos pasos.');
        }

        if (TwoFactorPolicy::required($user)) {
            throw ApiException::forbidden('La verificación en dos pasos es obligatoria para tu rol.');
        }

        DB::transaction(function () use ($user): void {
            $this->twoFactor->disable($user);
            Audit::recordForUserTenant('user.two_factor_disabled', $user, $user);
        });

        return response()->noContent();
    }

    /**
     * Con el token de configuración, al confirmar se cambia por uno completo con el mismo nombre (el viejo se borra).
     */
    private function replaceSetupToken(User $user): ?string
    {
        if (! TwoFactorPolicy::hasSetupOnlyToken($user)) {
            return null;
        }

        $current = $user->currentAccessToken();
        $token = $user->createToken((string) $current->getAttribute('name'))->plainTextToken;
        $current->delete();

        return $token;
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
```

- [ ] **Step 5: `two_factor` en la sesión**

En `api/app/Services/Auth/SessionPayload.php`, añadir `use App\Support\Auth\TwoFactorPolicy;` y sustituir

```php
        $base = [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'last_name' => $user->last_name,
                'email' => $user->email,
                'is_superadmin' => $user->is_superadmin,
            ],
        ];
```

por

```php
        $base = [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'last_name' => $user->last_name,
                'email' => $user->email,
                'is_superadmin' => $user->is_superadmin,
            ],
            // Verificación en dos pasos (hito 7, §4.1): la web obliga a configurarla si required && !enabled.
            'two_factor' => [
                'enabled' => $user->hasTwoFactorEnabled(),
                'required' => TwoFactorPolicy::required($user),
            ],
        ];
```

- [ ] **Step 6: Rutas y limitador**

En `api/routes/api.php`, añadir a los `use`:

```php
use App\Http\Controllers\Auth\TwoFactorController;
use App\Http\Middleware\EnsureTenantActive;
```

y justo después del bloque `Route::prefix('auth')->group(...)` (antes de `Route::middleware(['auth:sanctum', 'tenant'])`), añadir:

```php
// Verificación en dos pasos de la propia cuenta (hito 7, §4.1): también con el token de configuración y para el
// Super-administrador, por eso va fuera de los grupos tenant y platform. EnsureTenantActive = cuenta activa (AccountAccess).
Route::middleware(['auth:sanctum', EnsureTenantActive::class, 'throttle:two-factor-manage'])
    ->prefix('me/two-factor')
    ->controller(TwoFactorController::class)
    ->group(function (): void {
        Route::post('/', 'store');
        Route::post('/confirm', 'confirm');
        Route::post('/recovery-codes', 'recoveryCodes');
        Route::delete('/', 'destroy');
    });
```

En `api/app/Providers/AppServiceProvider.php`, justo después del limitador `health` (tarea 1), añadir:

```php
        // Gestión de la propia verificación en dos pasos (hito 7, §4.1): frena la fuerza bruta del código al confirmar.
        RateLimiter::for('two-factor-manage', function (Request $request): Limit {
            $user = $request->user();

            return Limit::perMinute(10)->by('two-factor-manage|'.($user instanceof User ? 'user:'.$user->id : 'ip:'.$request->ip()));
        });
```

- [ ] **Step 7: `RouteAuditTest` conoce las rutas de la propia cuenta**

En `api/tests/Feature/Security/RouteAuditTest.php`, añadir `use App\Http\Middleware\EnsureTenantActive;` si no está (ya está) y, justo después de la constante `SUBSCRIPTION_EXEMPT_ROUTES`, añadir:

```php
/**
 * Rutas de la propia cuenta fuera de los grupos tenant y platform (hito 7, §4.1): sirven con el token de configuración
 * de la verificación en dos pasos y también al Super-administrador.
 */
const ACCOUNT_ROUTES = [
    'api/me/two-factor',
    'api/me/two-factor/confirm',
    'api/me/two-factor/recovery-codes',
];
```

En la prueba «las rutas de plataforma usan platform y el resto de rutas privadas usan tenant», sustituir

```php
        if (in_array($uri, PUBLIC_API_ROUTES, true) || str_starts_with($uri, 'api/auth/')) {
```

por

```php
        if (in_array($uri, PUBLIC_API_ROUTES, true) || str_starts_with($uri, 'api/auth/') || in_array($uri, ACCOUNT_ROUTES, true)) {
```

y añadir al final del archivo:

```php
it('las rutas de la propia cuenta exigen sesión, cuenta activa y su limitador', function () {
    $found = [];
    foreach (apiRoutes() as $route) {
        if (! in_array($route->uri(), ACCOUNT_ROUTES, true)) {
            continue;
        }
        $found[$route->uri()] = true;
        $middleware = $route->gatherMiddleware();

        expect($middleware)->toContain('auth:sanctum')
            ->and($middleware)->toContain(EnsureTenantActive::class)
            ->and($middleware)->toContain('throttle:two-factor-manage');
    }

    expect(array_keys($found))->toEqualCanonicalizing(ACCOUNT_ROUTES);
});
```

- [ ] **Step 8: Ejecutar las pruebas y ver que pasan**

Run: `./vendor/bin/pest tests/Feature/Auth tests/Feature/Security/RouteAuditTest.php tests/Feature/Billing/SubscriptionAccessTest.php`
Expected: PASS.

- [ ] **Step 9: Commit**

```bash
git add app/Http/Controllers/Auth/TwoFactorController.php app/Http/Requests/Auth/ConfirmTwoFactorRequest.php app/Http/Requests/Auth/TwoFactorPasswordRequest.php app/Services/Auth/SessionPayload.php routes/api.php app/Providers/AppServiceProvider.php tests/Feature/Auth/TwoFactorSetupTest.php tests/Feature/Security/RouteAuditTest.php
git commit -m "$(cat <<'MSG'
feat(api): configurar la verificación en dos pasos desde la propia cuenta

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---
### Task 5: Login en dos pasos y bloqueo del token de configuración

**Files:**
- Create: `api/app/Services/Auth/SessionIssuer.php`
- Create: `api/app/Services/Auth/ChallengeAttempt.php`
- Create: `api/app/Services/Auth/TwoFactorChallenges.php`
- Create: `api/app/Http/Controllers/Auth/TwoFactorChallengeController.php`
- Create: `api/app/Http/Requests/Auth/TwoFactorChallengeRequest.php`
- Create: `api/app/Http/Middleware/EnsureTwoFactor.php`
- Modify: `api/app/Http/Controllers/Auth/AuthController.php`
- Modify: `api/bootstrap/app.php` (grupos `tenant`, `tenant.billing` y `platform`)
- Modify: `api/routes/api.php`
- Modify: `api/app/Providers/AppServiceProvider.php` (limitador `two-factor`)
- Modify: `api/tests/Feature/Security/RouteAuditTest.php`
- Test: `api/tests/Feature/Auth/TwoFactorLoginTest.php`

**Interfaces:**
- Consumes: `TwoFactorAuthenticator::verifyCode()`/`useRecoveryCode()`, `TwoFactorPolicy::required()`/`hasSetupOnlyToken()`/`SETUP_ABILITY`, `TwoFactorChallenge`, `SessionPayload::for()`, `AccountAccess::assertCanAccess()`, `Audit::recordForUserTenant()`, `ACCOUNT_ROUTES` (tarea 4).
- Produces:
  - `App\Services\Auth\SessionIssuer::issue(User $user, string $deviceName): array` (token + sesión; audita `auth.login`; token `['two-factor-setup']` si la verificación es obligatoria y no está activa, `['*']` si no);
  - `App\Services\Auth\TwoFactorChallenges`: `LIFETIME_MINUTES = 5`, `MAX_ATTEMPTS = 5`, `create(User, string $deviceName): string` (token en claro de 64 caracteres), `attempt(string $plain, ?string $code, ?string $recoveryCode): ChallengeAttempt`;
  - `App\Services\Auth\ChallengeAttempt` (`status`: `ok`|`invalid`|`expired`, `user`, `deviceName`);
  - ruta pública `POST /auth/two-factor` (`throttle:two-factor`);
  - middleware `App\Http\Middleware\EnsureTwoFactor` en los grupos `tenant`, `tenant.billing` y `platform` (este pasa de alias a grupo `[EnsurePlatformAdmin, EnsureTwoFactor]`).

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Auth/TwoFactorLoginTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\Auth\TwoFactorPolicy;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

function tfOwner(): User
{
    $tenant = makeTenant(['name' => 'Farmacia Centro']);

    return makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['email' => 'owner@farmacia.com', 'password' => 'secreto123']);
}

function tfLogin(string $email = 'owner@farmacia.com'): TestResponse
{
    return test()->postJson('/api/auth/login', ['email' => $email, 'password' => 'secreto123']);
}

/**
 * @param  array<string, mixed>  $body
 */
function tfChallenge(array $body): TestResponse
{
    return test()->postJson('/api/auth/two-factor', $body);
}

it('con la verificación activada, la contraseña correcta devuelve un reto y no un token', function () {
    $owner = tfOwner();
    enableTwoFactor($owner);

    $response = tfLogin()->assertOk()->assertJsonPath('data.two_factor', true);
    $challenge = $response->json('data.challenge');

    expect(array_keys($response->json('data')))->toBe(['two_factor', 'challenge'])
        ->and(strlen($challenge))->toBe(64)
        ->and($owner->tokens()->count())->toBe(0)
        ->and($owner->fresh()->last_login_at)->toBeNull()
        ->and(auditEntries($owner->tenant, 'auth.login'))->toBe([])
        ->and(DB::table('two_factor_challenges')->where('user_id', $owner->id)->value('token_hash'))->toBe(hash('sha256', $challenge));
});

it('el código de la app completa el inicio de sesión con token completo, sesión y auditoría', function () {
    $owner = tfOwner();
    ['secret' => $secret] = enableTwoFactor($owner);

    $response = tfChallenge(['challenge' => tfLogin()->json('data.challenge'), 'code' => totp($secret)])
        ->assertOk()
        ->assertJsonPath('data.user.id', $owner->id)
        ->assertJsonPath('data.tenant.name', 'Farmacia Centro')
        ->assertJsonPath('data.two_factor', ['enabled' => true, 'required' => true]);

    $token = $owner->tokens()->sole();
    expect($token->abilities)->toBe(['*'])
        ->and($token->name)->toBe('web')
        ->and($owner->fresh()->last_login_at)->not->toBeNull()
        ->and(auditEntries($owner->tenant, 'auth.login'))->toHaveCount(1)
        ->and(DB::table('two_factor_challenges')->count())->toBe(0);

    $this->withToken($response->json('data.token'))->getJson('/api/account')->assertOk();
});

it('conserva el nombre del dispositivo del login', function () {
    $owner = tfOwner();
    ['secret' => $secret] = enableTwoFactor($owner);
    $challenge = $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'secreto123', 'device_name' => 'iPhone de Olga'])
        ->json('data.challenge');

    tfChallenge(['challenge' => $challenge, 'code' => totp($secret)])->assertOk();

    expect($owner->tokens()->sole()->name)->toBe('iPhone de Olga');
});

it('un código de recuperación sirve una sola vez', function () {
    $owner = tfOwner();
    ['recovery_codes' => $codes] = enableTwoFactor($owner);

    tfChallenge(['challenge' => tfLogin()->json('data.challenge'), 'recovery_code' => strtolower($codes[0])])->assertOk();

    tfChallenge(['challenge' => tfLogin()->json('data.challenge'), 'recovery_code' => $codes[0]])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['recovery_code' => 'El código de recuperación no es correcto o ya se ha usado.']);

    expect($owner->fresh()->two_factor_recovery_codes)->toHaveCount(9)
        ->and($owner->tokens()->count())->toBe(1);
});

it('el mismo código de la app no sirve en dos inicios de sesión', function () {
    $owner = tfOwner();
    ['secret' => $secret] = enableTwoFactor($owner);
    $code = totp($secret);

    tfChallenge(['challenge' => tfLogin()->json('data.challenge'), 'code' => $code])->assertOk();
    tfChallenge(['challenge' => tfLogin()->json('data.challenge'), 'code' => $code])
        ->assertStatus(422)->assertJsonValidationErrors(['code' => 'El código no es correcto.']);

    expect($owner->tokens()->count())->toBe(1);
});

it('un código incorrecto responde 422, se audita sin autor y no emite token', function () {
    $owner = tfOwner();
    ['secret' => $secret] = enableTwoFactor($owner);

    tfChallenge(['challenge' => tfLogin()->json('data.challenge'), 'code' => wrongTotp($secret)])
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonValidationErrors(['code' => 'El código no es correcto.']);

    $log = auditEntries($owner->tenant, 'auth.two_factor_failed');
    expect($log)->toHaveCount(1)
        ->and($log[0]->actor_id)->toBeNull()
        ->and($log[0]->actor_name)->toBe('Desconocido')
        ->and($log[0]->subject_id)->toBe($owner->id)
        ->and($owner->tokens()->count())->toBe(0);
});

it('tras 5 códigos incorrectos el reto deja de valer', function () {
    $owner = tfOwner();
    ['secret' => $secret] = enableTwoFactor($owner);
    $challenge = tfLogin()->json('data.challenge');

    for ($i = 0; $i < 5; $i++) {
        tfChallenge(['challenge' => $challenge, 'code' => wrongTotp($secret)])->assertStatus(422);
    }

    $this->travel(61)->seconds();

    tfChallenge(['challenge' => $challenge, 'code' => totp($secret)])
        ->assertStatus(401)->assertJsonPath('code', 'TWO_FACTOR_CHALLENGE_EXPIRED');
    expect($owner->tokens()->count())->toBe(0);
});

it('el reto caduca a los 5 minutos y no se puede usar dos veces', function () {
    $owner = tfOwner();
    ['secret' => $secret, 'recovery_codes' => $codes] = enableTwoFactor($owner);

    $old = tfLogin()->json('data.challenge');
    $this->travel(6)->minutes();
    tfChallenge(['challenge' => $old, 'code' => totp($secret)])
        ->assertStatus(401)
        ->assertExactJson(['message' => 'La verificación ha caducado. Vuelve a iniciar sesión.', 'code' => 'TWO_FACTOR_CHALLENGE_EXPIRED']);

    $challenge = tfLogin()->json('data.challenge');
    tfChallenge(['challenge' => $challenge, 'recovery_code' => $codes[0]])->assertOk();
    tfChallenge(['challenge' => $challenge, 'recovery_code' => $codes[1]])->assertStatus(401)->assertJsonPath('code', 'TWO_FACTOR_CHALLENGE_EXPIRED');
});

it('un reto inventado responde 401 y un cuerpo incompleto o con tipos raros 422', function () {
    tfOwner();

    tfChallenge(['challenge' => Str::random(64), 'code' => '123456'])->assertStatus(401)->assertJsonPath('code', 'TWO_FACTOR_CHALLENGE_EXPIRED');
    tfChallenge(['challenge' => ['x']])->assertStatus(422)->assertJsonValidationErrors(['challenge', 'code', 'recovery_code']);
});

it('un nuevo login anula el reto anterior', function () {
    $owner = tfOwner();
    ['secret' => $secret] = enableTwoFactor($owner);
    $first = tfLogin()->json('data.challenge');
    tfLogin();

    tfChallenge(['challenge' => $first, 'code' => totp($secret)])->assertStatus(401);
});

it('si desactivan al usuario entre el reto y el código responde 403 USER_DISABLED', function () {
    $owner = tfOwner();
    ['secret' => $secret] = enableTwoFactor($owner);
    $challenge = tfLogin()->json('data.challenge');
    $owner->forceFill(['active' => false])->save();

    tfChallenge(['challenge' => $challenge, 'code' => totp($secret)])->assertStatus(403)->assertJsonPath('code', 'USER_DISABLED');
    expect($owner->tokens()->count())->toBe(0);
});

it('limita a 5 intentos por minuto', function () {
    $owner = tfOwner();
    ['secret' => $secret] = enableTwoFactor($owner);
    $challenge = tfLogin()->json('data.challenge');

    for ($i = 0; $i < 5; $i++) {
        tfChallenge(['challenge' => $challenge, 'code' => wrongTotp($secret)]);
    }

    tfChallenge(['challenge' => $challenge, 'code' => totp($secret)])->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});

it('el Titular sin verificación recibe un token que solo sirve para configurarla', function () {
    $owner = tfOwner();

    $token = tfLogin()->assertOk()
        ->assertJsonPath('data.two_factor', ['enabled' => false, 'required' => true])
        ->json('data.token');

    expect($owner->tokens()->sole()->abilities)->toBe([TwoFactorPolicy::SETUP_ABILITY]);

    $this->withToken($token)->getJson('/api/account')
        ->assertStatus(403)
        ->assertExactJson(['message' => 'Activa la verificación en dos pasos para continuar.', 'code' => 'TWO_FACTOR_REQUIRED']);
    $this->withToken($token)->getJson('/api/notifications')->assertStatus(403)->assertJsonPath('code', 'TWO_FACTOR_REQUIRED');
    $this->withToken($token)->getJson('/api/billing')->assertStatus(403)->assertJsonPath('code', 'TWO_FACTOR_REQUIRED');
    $this->withToken($token)->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.user.id', $owner->id);
    $this->withToken($token)->postJson('/api/me/two-factor')->assertOk();
    $this->withToken($token)->postJson('/api/auth/logout')->assertOk();
});

it('tras confirmar con el token de configuración, el nuevo token abre la aplicación y el viejo ya no existe', function () {
    $owner = tfOwner();
    $setup = tfLogin()->json('data.token');

    $secret = $this->withToken($setup)->postJson('/api/me/two-factor')->json('data.secret');
    $full = $this->withToken($setup)->postJson('/api/me/two-factor/confirm', ['code' => totp($secret)])->assertOk()->json('data.token');

    app('auth')->forgetGuards();
    $this->withToken($full)->getJson('/api/account')->assertOk();

    app('auth')->forgetGuards();
    $this->withToken($setup)->getJson('/api/auth/me')->assertStatus(401);
    expect($owner->tokens()->sole()->abilities)->toBe(['*']);
});

it('un técnico sin verificación recibe un token completo', function () {
    $tenant = makeTenant();
    $tech = makeTenantUser($tenant, role: BaseRole::TECHNICIAN, attributes: ['email' => 'tec@farmacia.com', 'password' => 'secreto123']);

    $token = tfLogin('tec@farmacia.com')->assertOk()->assertJsonPath('data.two_factor', ['enabled' => false, 'required' => false])->json('data.token');

    expect($tech->tokens()->sole()->abilities)->toBe(['*']);
    $this->withToken($token)->getJson('/api/account')->assertOk();
});

it('el Super-administrador sin verificación no entra en la plataforma hasta configurarla', function () {
    User::factory()->superadmin()->create(['email' => 'admin@gesfar.es', 'password' => 'secreto123']);

    $token = tfLogin('admin@gesfar.es')->assertOk()->assertJsonPath('data.two_factor.required', true)->json('data.token');

    $this->withToken($token)->getJson('/api/platform/tenants')->assertStatus(403)->assertJsonPath('code', 'TWO_FACTOR_REQUIRED');
});
```

- [ ] **Step 2: Ejecutar la prueba y ver que falla**

Run: `./vendor/bin/pest tests/Feature/Auth/TwoFactorLoginTest.php`
Expected: FAIL (el login no devuelve reto; `/api/auth/two-factor` no existe; el token del Titular abre `/api/account`).

- [ ] **Step 3: Emisión de la sesión**

Crear `api/app/Services/Auth/SessionIssuer.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Audit\Audit;
use App\Support\Auth\TwoFactorPolicy;

/**
 * Cierra un login correcto (contraseña y, si está activa, el código): token de Sanctum, último acceso, `auth.login` y
 * la sesión. Si la verificación es obligatoria y aún no está activa, el token solo sirve para configurarla (hito 7, §4.1).
 */
final class SessionIssuer
{
    public function __construct(private readonly SessionPayload $payload) {}

    /**
     * @return array<string, mixed>
     */
    public function issue(User $user, string $deviceName): array
    {
        $abilities = ! $user->hasTwoFactorEnabled() && TwoFactorPolicy::required($user)
            ? [TwoFactorPolicy::SETUP_ABILITY]
            : ['*'];

        $token = $user->createToken($deviceName, $abilities)->plainTextToken;
        $user->forceFill(['last_login_at' => now()])->save();
        Audit::recordForUserTenant('auth.login', $user, $user);

        return ['token' => $token] + $this->payload->for($user);
    }
}
```

- [ ] **Step 4: Retos del login en dos pasos**

Crear `api/app/Services/Auth/ChallengeAttempt.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;

/**
 * Resultado de canjear un reto: ok (con usuario y dispositivo), invalid (código incorrecto) o expired (reto inexistente,
 * caducado, agotado, ya usado o de un usuario que ya no tiene la verificación).
 */
final readonly class ChallengeAttempt
{
    public const OK = 'ok';

    public const INVALID = 'invalid';

    public const EXPIRED = 'expired';

    private function __construct(
        public string $status,
        public ?User $user = null,
        public ?string $deviceName = null,
    ) {}

    public static function ok(User $user, string $deviceName): self
    {
        return new self(self::OK, $user, $deviceName);
    }

    public static function invalid(User $user): self
    {
        return new self(self::INVALID, $user);
    }

    public static function expired(): self
    {
        return new self(self::EXPIRED);
    }
}
```

Crear `api/app/Services/Auth/TwoFactorChallenges.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\TwoFactorChallenge;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reto del login en dos pasos (hito 7, §4.1): token opaco aleatorio, guardado como hash SHA-256, 5 minutos, un solo uso
 * y ligado al usuario. Un reto vivo por usuario. Tras MAX_ATTEMPTS códigos incorrectos deja de valer. Canjearlo bloquea
 * el reto y el usuario (lockForUpdate): dos peticiones a la vez no gastan dos veces el mismo código de recuperación.
 */
final class TwoFactorChallenges
{
    public const LIFETIME_MINUTES = 5;

    public const MAX_ATTEMPTS = 5;

    public function __construct(private readonly TwoFactorAuthenticator $twoFactor) {}

    /**
     * @return string token en claro (64 caracteres): solo sale en la respuesta del login
     */
    public function create(User $user, string $deviceName): string
    {
        $plain = Str::random(64);

        DB::transaction(function () use ($user, $deviceName, $plain): void {
            TwoFactorChallenge::query()->where('user_id', $user->id)->delete();

            (new TwoFactorChallenge)->forceFill([
                'user_id' => $user->id,
                'token_hash' => hash('sha256', $plain),
                'device_name' => $deviceName,
                'attempts' => 0,
                'expires_at' => now()->addMinutes(self::LIFETIME_MINUTES),
            ])->save();
        });

        return $plain;
    }

    /**
     * Con $code se comprueba el TOTP; si no, $recoveryCode. Los intentos fallidos se guardan (la transacción se confirma).
     */
    public function attempt(string $plain, ?string $code, ?string $recoveryCode): ChallengeAttempt
    {
        return DB::transaction(function () use ($plain, $code, $recoveryCode): ChallengeAttempt {
            $challenge = TwoFactorChallenge::query()->where('token_hash', hash('sha256', $plain))->lockForUpdate()->first();

            if ($challenge === null) {
                return ChallengeAttempt::expired();
            }

            if ($challenge->expires_at->isPast() || $challenge->attempts >= self::MAX_ATTEMPTS) {
                $challenge->delete();

                return ChallengeAttempt::expired();
            }

            $user = User::query()->whereKey($challenge->user_id)->lockForUpdate()->first();

            if ($user === null || ! $user->hasTwoFactorEnabled()) {
                $challenge->delete();

                return ChallengeAttempt::expired();
            }

            $valid = $code !== null
                ? $this->twoFactor->verifyCode($user, $code)
                : $this->twoFactor->useRecoveryCode($user, (string) $recoveryCode);

            if (! $valid) {
                $challenge->forceFill(['attempts' => $challenge->attempts + 1])->save();

                return ChallengeAttempt::invalid($user);
            }

            $challenge->delete();

            return ChallengeAttempt::ok($user, $challenge->device_name);
        });
    }
}
```

- [ ] **Step 5: Petición y controlador de `POST /auth/two-factor`**

Crear `api/app/Http/Requests/Auth/TwoFactorChallengeRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

final class TwoFactorChallengeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'challenge' => ['required', 'string', 'size:64'],
            'code' => ['nullable', 'required_without:recovery_code', 'string', 'max:20'],
            'recovery_code' => ['nullable', 'required_without:code', 'string', 'max:40'],
        ];
    }
}
```

Crear `api/app/Http/Controllers/Auth/TwoFactorChallengeController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\TwoFactorChallengeRequest;
use App\Services\Audit\Audit;
use App\Services\Auth\AccountAccess;
use App\Services\Auth\ChallengeAttempt;
use App\Services\Auth\SessionIssuer;
use App\Services\Auth\TwoFactorChallenges;
use App\Support\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * Segundo paso del login (hito 7, §4.1): canjea el reto con el código de la app o uno de recuperación y emite la sesión,
 * con la misma forma que POST /auth/login.
 */
final class TwoFactorChallengeController extends Controller
{
    public function __construct(
        private readonly TwoFactorChallenges $challenges,
        private readonly AccountAccess $access,
        private readonly SessionIssuer $sessions,
    ) {}

    public function store(TwoFactorChallengeRequest $request): JsonResponse
    {
        $code = $request->validated('code');
        $recovery = $request->validated('recovery_code');
        $code = is_string($code) && $code !== '' ? $code : null;
        $recovery = $code === null && is_string($recovery) ? $recovery : null;

        $attempt = $this->challenges->attempt((string) $request->validated('challenge'), $code, $recovery);
        $user = $attempt->user;

        if ($attempt->status === ChallengeAttempt::EXPIRED || $user === null) {
            throw new ApiException(ErrorCode::TwoFactorChallengeExpired, 'La verificación ha caducado. Vuelve a iniciar sesión.', 401);
        }

        if ($attempt->status === ChallengeAttempt::INVALID) {
            // Como el login fallido: en su cliente, sin autor (quien tiene la contraseña puede no ser el usuario).
            Audit::recordForUserTenant('auth.two_factor_failed', $user, null, Audit::UNKNOWN_ACTOR);

            throw ValidationException::withMessages($code !== null
                ? ['code' => ['El código no es correcto.']]
                : ['recovery_code' => ['El código de recuperación no es correcto o ya se ha usado.']]);
        }

        $this->access->assertCanAccess($user);

        return response()->json(['data' => $this->sessions->issue($user, (string) $attempt->deviceName)]);
    }
}
```

- [ ] **Step 6: El login devuelve el reto**

Sustituir el contenido de `api/app/Http/Controllers/Auth/AuthController.php` por:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Services\Audit\Audit;
use App\Services\Auth\AccountAccess;
use App\Services\Auth\SessionIssuer;
use App\Services\Auth\SessionPayload;
use App\Services\Auth\TwoFactorChallenges;
use App\Support\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    private const DUMMY_HASH = '$2y$12$YqIO0V2Z//f4ZF7Zbmn1E.oJDfeAT32Hj8C.bVHeq1SssxsFaCO4W';

    public function __construct(
        private readonly AccountAccess $access,
        private readonly SessionPayload $payload,
        private readonly SessionIssuer $sessions,
        private readonly TwoFactorChallenges $challenges,
    ) {}

    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::query()->where('email', $request->string('email')->toString())->first();

        // Se comprueba siempre un hash para que el tiempo no revele si el email existe.
        $hash = $user === null ? self::DUMMY_HASH : $user->password;

        if (! Hash::check($request->string('password')->toString(), $hash) || $user === null) {
            $this->recordFailedLogin($user);

            throw new ApiException(ErrorCode::InvalidCredentials, 'Email o contraseña incorrectos.', 401);
        }

        try {
            $this->access->assertCanAccess($user);
        } catch (ApiException $e) {
            $this->recordFailedLogin($user);

            throw $e;
        }

        $device = $this->deviceName($request);

        // Con la verificación activada, la contraseña no basta (hito 7, §4.1): reto de un solo uso y POST /auth/two-factor.
        if ($user->hasTwoFactorEnabled()) {
            return response()->json(['data' => ['two_factor' => true, 'challenge' => $this->challenges->create($user, $device)]]);
        }

        return response()->json(['data' => $this->sessions->issue($user, $device)]);
    }

    /**
     * Login fallido de un usuario existente (hito 6C, §3.3): en su cliente, sin autor («Desconocido») y con la IP. Un
     * email que no existe no se registra, y recordForUserTenant ignora a los usuarios sin cliente (Super-administrador).
     * La respuesta no cambia: se registra justo antes de lanzar la misma excepción.
     */
    private function recordFailedLogin(?User $user): void
    {
        if ($user !== null) {
            Audit::recordForUserTenant('auth.login_failed', $user, null, Audit::UNKNOWN_ACTOR);
        }
    }

    private function deviceName(LoginRequest $request): string
    {
        $name = $request->input('device_name');

        return is_string($name) && $name !== '' ? $name : 'web';
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->access->assertCanAccess($user);

        return response()->json(['data' => $this->payload->for($user)]);
    }

    public function logout(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $token = $user->currentAccessToken();

        // @phpstan-ignore instanceof.alwaysTrue (Sanctum::actingAs usa un mock de PersonalAccessToken; TransientToken solo aparece en auth con cookie/stateful)
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->json(['data' => ['message' => 'Sesión cerrada.']]);
    }
}
```

- [ ] **Step 7: Middleware `EnsureTwoFactor`**

Crear `api/app/Http/Middleware/EnsureTwoFactor.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Support\Api\ErrorCode;
use App\Support\Auth\TwoFactorPolicy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hito 7, §4.1: el token emitido a quien debe tener la verificación en dos pasos y aún no la tiene solo sirve para
 * configurarla. Va en los grupos tenant, tenant.billing y platform; /auth/me, /auth/logout y /me/two-factor* quedan fuera.
 */
final class EnsureTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && TwoFactorPolicy::hasSetupOnlyToken($user)) {
            throw new ApiException(ErrorCode::TwoFactorRequired, 'Activa la verificación en dos pasos para continuar.', 403);
        }

        return $next($request);
    }
}
```

- [ ] **Step 8: Grupos de middleware**

En `api/bootstrap/app.php`, añadir `use App\Http\Middleware\EnsureTwoFactor;` a los `use` y sustituir

```php
        $middleware->alias(['platform' => EnsurePlatformAdmin::class]);
        $middleware->group('tenant', [
            ResolveTenant::class,
            EnsureTenantActive::class,
            EnsureSubscriptionActive::class,
        ]);
        // Facturación: accesible aunque la suscripción haya caducado, para poder pagar.
        $middleware->group('tenant.billing', [
            ResolveTenant::class,
            EnsureTenantActive::class,
        ]);
        // El cliente y el acceso se resuelven antes del route binding: si no, los modelos de cliente
        // se buscarían sin contexto (500) y un cliente suspendido o un usuario ajeno vería 404 en vez de 403.
        $middleware->prependToPriorityList(SubstituteBindings::class, ResolveTenant::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureTenantActive::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureSubscriptionActive::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsurePlatformAdmin::class);
```

por

```php
        // EnsureTwoFactor (hito 7, §4.1): el token de solo configuración de la verificación en dos pasos no entra aquí.
        $middleware->group('tenant', [
            ResolveTenant::class,
            EnsureTenantActive::class,
            EnsureTwoFactor::class,
            EnsureSubscriptionActive::class,
        ]);
        // Facturación: accesible aunque la suscripción haya caducado, para poder pagar.
        $middleware->group('tenant.billing', [
            ResolveTenant::class,
            EnsureTenantActive::class,
            EnsureTwoFactor::class,
        ]);
        // Plataforma: grupo (antes alias de EnsurePlatformAdmin) para añadir EnsureTwoFactor.
        $middleware->group('platform', [
            EnsurePlatformAdmin::class,
            EnsureTwoFactor::class,
        ]);
        // El cliente y el acceso se resuelven antes del route binding: si no, los modelos de cliente
        // se buscarían sin contexto (500) y un cliente suspendido o un usuario ajeno vería 404 en vez de 403.
        $middleware->prependToPriorityList(SubstituteBindings::class, ResolveTenant::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureTenantActive::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureTwoFactor::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureSubscriptionActive::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsurePlatformAdmin::class);
```

- [ ] **Step 9: Ruta y limitador**

En `api/routes/api.php`, añadir `use App\Http\Controllers\Auth\TwoFactorChallengeController;` y, dentro de `Route::prefix('auth')->group(...)`, justo después de la ruta de `/login`, añadir:

```php
    Route::post('/two-factor', [TwoFactorChallengeController::class, 'store'])->middleware('throttle:two-factor');
```

En `api/app/Providers/AppServiceProvider.php`, justo después del limitador `two-factor-manage` (tarea 4), añadir:

```php
        // Segundo paso del login (hito 7, §4.1): 5 por minuto por reto y por IP.
        RateLimiter::for('two-factor', fn (Request $request) => [
            Limit::perMinute(5)->by('two-factor-challenge|'.hash('sha256', self::stringInput($request, 'challenge'))),
            Limit::perMinute(5)->by('two-factor-ip|'.$request->ip()),
        ]);
```

y al final de la clase, junto a `loginKey()`:

```php
    private static function stringInput(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? $value : '';
    }
```

- [ ] **Step 10: `RouteAuditTest` exige `EnsureTwoFactor`**

En `api/tests/Feature/Security/RouteAuditTest.php`, añadir `use App\Http\Middleware\EnsureTwoFactor;` a los `use`; en `PUBLIC_API_ROUTES`, justo después de `'api/auth/login',`, añadir `'api/auth/two-factor',`; y al final del archivo:

```php
it('toda ruta autenticada pasa por EnsureTwoFactor antes del route binding, salvo la sesión y la propia verificación', function () {
    $exempt = ['api/auth/me', 'api/auth/logout', ...ACCOUNT_ROUTES];
    $checked = 0;

    foreach (apiRoutes() as $route) {
        if (! in_array('auth:sanctum', $route->gatherMiddleware(), true)) {
            continue;
        }

        $sorted = array_map(fn (string $m) => explode(':', $m, 2)[0], app('router')->gatherRouteMiddleware($route));
        $position = array_search(EnsureTwoFactor::class, $sorted, true);

        if (in_array($route->uri(), $exempt, true)) {
            expect($position)->toBeFalse("La ruta {$route->uri()} no debería pasar por EnsureTwoFactor");

            continue;
        }

        expect($position)->not->toBeFalse("La ruta {$route->uri()} no pasa por EnsureTwoFactor")
            ->and($position)->toBeGreaterThan(array_search(Authenticate::class, $sorted, true))
            ->and($position)->toBeLessThan(array_search(SubstituteBindings::class, $sorted, true));
        $checked++;
    }

    expect($checked)->toBeGreaterThan(80);
});
```

- [ ] **Step 11: Ejecutar las pruebas y ver que pasan**

Run: `./vendor/bin/pest tests/Feature/Auth tests/Feature/Security tests/Feature/Audit/AccessAuditTest.php tests/Feature/Platform`
Expected: PASS.

Run: `composer test`
Expected: PASS (las pruebas con `Sanctum::actingAs` no llevan la habilidad de configuración y no cambian).

- [ ] **Step 12: Commit**

```bash
git add app/Services/Auth/SessionIssuer.php app/Services/Auth/ChallengeAttempt.php app/Services/Auth/TwoFactorChallenges.php app/Http/Controllers/Auth/TwoFactorChallengeController.php app/Http/Requests/Auth/TwoFactorChallengeRequest.php app/Http/Middleware/EnsureTwoFactor.php app/Http/Controllers/Auth/AuthController.php bootstrap/app.php routes/api.php app/Providers/AppServiceProvider.php tests/Feature/Auth/TwoFactorLoginTest.php tests/Feature/Security/RouteAuditTest.php
git commit -m "$(cat <<'MSG'
feat(api): login en dos pasos y token de solo configuración

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 6: Restablecer la verificación de otro usuario (Titular y soporte)

**Files:**
- Create: `api/app/Http/Controllers/UserTwoFactorController.php`
- Create: `api/app/Console/Commands/ResetTwoFactor.php`
- Modify: `api/app/Policies/UserPolicy.php`
- Modify: `api/app/Http/Resources/UserResource.php`
- Modify: `api/app/Services/Audit/Audit.php` (`SYSTEM_ACTOR`)
- Modify: `api/routes/api.php`
- Test: `api/tests/Feature/Auth/TwoFactorResetTest.php`

**Interfaces:**
- Consumes: `TwoFactorAuthenticator::reset()`, `TwoFactorChallenges::create()`, `RoleCeiling::manageDenial()` (vía `UserPolicy::managesWithinCeiling`), `Audit::record()`, `Audit::recordForUserTenant()`, helpers `incidentScenario()`, `assertTenantIsolation()`.
- Produces:
  - ruta `DELETE /users/{user}/two-factor` con `->can('resetTwoFactor', 'user')` (204);
  - `UserPolicy::resetTwoFactor(User $actor, User $target): Response`;
  - `UserResource`: campo `two_factor_enabled: bool`;
  - comando `gesfar:reset-two-factor {email}`;
  - `Audit::SYSTEM_ACTOR = 'Sistema'` (lo usa también la tarea 8).

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Auth/TwoFactorResetTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Auth\TwoFactorChallenges;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

it('el Titular restablece la verificación de un técnico: la borra, cierra sus sesiones y retos y lo audita', function () {
    $s = incidentScenario();
    enableTwoFactor($s['technician']);
    $s['technician']->createToken('web');
    app(TwoFactorChallenges::class)->create($s['technician'], 'web');
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/users/{$s['technician']->id}/two-factor")->assertNoContent();

    $tech = $s['technician']->fresh();
    expect($tech->hasTwoFactorEnabled())->toBeFalse()
        ->and($tech->two_factor_secret)->toBeNull()
        ->and($tech->two_factor_recovery_codes)->toBeNull()
        ->and($tech->tokens()->count())->toBe(0)
        ->and(DB::table('two_factor_challenges')->count())->toBe(0);

    $log = auditEntries($s['tenant'], 'user.two_factor_reset');
    expect($log)->toHaveCount(1)
        ->and($log[0]->actor_id)->toBe($s['owner']->id)
        ->and($log[0]->subject_id)->toBe($s['technician']->id);
});

it('un Titular restablece la de otro Titular', function () {
    $s = incidentScenario();
    $other = makeTenantUser($s['tenant'], role: BaseRole::OWNER);
    enableTwoFactor($other);
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/users/{$other->id}/two-factor")->assertNoContent();

    expect($other->fresh()->hasTwoFactorEnabled())->toBeFalse();
});

it('solo un Titular puede restablecerla', function () {
    $s = incidentScenario();
    enableTwoFactor($s['technician']);
    $manager = makeTenantUser($s['tenant'], ['users.view', 'users.update', 'pharmacies.access_all'], BaseRole::PHARMACIST);
    Sanctum::actingAs($manager);

    $this->deleteJson("/api/users/{$s['technician']->id}/two-factor")
        ->assertStatus(403)
        ->assertExactJson(['message' => 'Solo un Titular puede restablecer la verificación en dos pasos.', 'code' => 'FORBIDDEN']);

    expect($s['technician']->fresh()->hasTwoFactorEnabled())->toBeTrue();
});

it('la propia se gestiona desde el perfil', function () {
    $s = incidentScenario();
    enableTwoFactor($s['owner']);
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/users/{$s['owner']->id}/two-factor")
        ->assertStatus(403)
        ->assertJsonPath('message', 'Tu propia verificación en dos pasos se gestiona desde tu perfil.');
});

it('un usuario sin verificación activa responde 422 INVALID_TRANSITION', function () {
    $s = incidentScenario();
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/users/{$s['technician']->id}/two-factor")->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
});

it('un Titular de otro cliente recibe 404', function () {
    $victim = incidentScenario();
    enableTwoFactor($victim['technician']);
    $intruder = makeTenantUser(makeTenant(), role: BaseRole::OWNER);

    assertTenantIsolation($this, $intruder, $victim['technician']->id, ['delete' => '/api/users/{id}/two-factor']);

    expect($victim['technician']->fresh()->hasTwoFactorEnabled())->toBeTrue();
});

it('la ficha y el listado de usuarios dicen si tiene la verificación activada', function () {
    $s = incidentScenario();
    enableTwoFactor($s['technician']);
    Sanctum::actingAs($s['owner']);

    $this->getJson("/api/users/{$s['technician']->id}")->assertOk()->assertJsonPath('data.two_factor_enabled', true);
    $this->getJson("/api/users/{$s['pharmacist']->id}")->assertOk()->assertJsonPath('data.two_factor_enabled', false);

    $listed = collect($this->getJson('/api/users')->assertOk()->json('data'))->firstWhere('id', $s['technician']->id);
    expect($listed['two_factor_enabled'])->toBeTrue();
});

it('gesfar:reset-two-factor la restablece por email, cierra sesiones y audita con autor Sistema', function () {
    $s = incidentScenario();
    enableTwoFactor($s['technician']);
    $s['technician']->createToken('web');

    $this->artisan('gesfar:reset-two-factor', ['email' => '  '.strtoupper($s['technician']->email).' '])
        ->expectsOutputToContain('restablecida')
        ->assertSuccessful();

    $log = auditEntries($s['tenant'], 'user.two_factor_reset');
    expect($s['technician']->fresh()->hasTwoFactorEnabled())->toBeFalse()
        ->and($s['technician']->tokens()->count())->toBe(0)
        ->and($log)->toHaveCount(1)
        ->and($log[0]->actor_id)->toBeNull()
        ->and($log[0]->actor_name)->toBe('Sistema');
});

it('gesfar:reset-two-factor sirve para el Super-administrador y falla con un email desconocido', function () {
    $admin = User::factory()->superadmin()->create(['email' => 'admin@gesfar.es']);
    enableTwoFactor($admin);

    $this->artisan('gesfar:reset-two-factor', ['email' => 'admin@gesfar.es'])->assertSuccessful();
    $this->artisan('gesfar:reset-two-factor', ['email' => 'nadie@gesfar.es'])
        ->expectsOutputToContain('No existe ningún usuario')
        ->assertFailed();

    expect($admin->fresh()->hasTwoFactorEnabled())->toBeFalse();
});
```

- [ ] **Step 2: Ejecutar la prueba y ver que falla**

Run: `./vendor/bin/pest tests/Feature/Auth/TwoFactorResetTest.php`
Expected: FAIL (404 en `DELETE /api/users/{id}/two-factor`; no existe el comando; `two_factor_enabled` ausente).

- [ ] **Step 3: Autor «Sistema»**

En `api/app/Services/Audit/Audit.php`, justo después de `public const UNKNOWN_ACTOR = 'Desconocido';`, añadir:

```php

    /** Acciones de soporte o automáticas sin usuario (comandos de consola: restablecer la verificación, exportar). */
    public const SYSTEM_ACTOR = 'Sistema';
```

- [ ] **Step 4: Policy**

En `api/app/Policies/UserPolicy.php`, añadir justo antes del método privado `authorizeOn()`:

```php
    /**
     * Restablecer la verificación en dos pasos de otro usuario (hito 7, §4.1): solo un Titular, sobre alguien a quien ve
     * y puede gestionar (techo de privilegios). La propia se desactiva o regenera desde /me/two-factor.
     */
    public function resetTwoFactor(User $actor, User $target): Response
    {
        if (! User::query()->visibleTo($actor)->whereKey($target->id)->exists()) {
            return Response::denyAsNotFound();
        }

        if (! $actor->isOwner()) {
            return Response::deny('Solo un Titular puede restablecer la verificación en dos pasos.', ErrorCode::Forbidden->value);
        }

        if ($actor->is($target)) {
            return Response::deny('Tu propia verificación en dos pasos se gestiona desde tu perfil.', ErrorCode::Forbidden->value);
        }

        return $this->managesWithinCeiling($actor, $target);
    }
```

- [ ] **Step 5: Controlador y ruta**

Crear `api/app/Http/Controllers/UserTwoFactorController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Services\Audit\Audit;
use App\Services\Auth\TwoFactorAuthenticator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * DELETE /users/{user}/two-factor (hito 7, §4.1): el Titular restablece la verificación de alguien que perdió el móvil
 * y sus códigos. Borra secreto y códigos, cierra sus sesiones y retos y lo audita. La autorización es UserPolicy::resetTwoFactor.
 */
final class UserTwoFactorController extends Controller
{
    public function __construct(private readonly TwoFactorAuthenticator $twoFactor) {}

    public function destroy(Request $request, User $user): Response
    {
        /** @var User $actor */
        $actor = $request->user();

        if (! $user->hasTwoFactorEnabled()) {
            throw ApiException::invalidTransition('Este usuario no tiene activada la verificación en dos pasos.');
        }

        DB::transaction(function () use ($user, $actor): void {
            $this->twoFactor->reset($user);
            Audit::record('user.two_factor_reset', $user, [], $actor);
        });

        return response()->noContent();
    }
}
```

En `api/routes/api.php`, añadir `use App\Http\Controllers\UserTwoFactorController;` y, justo después de la ruta `Route::post('/users/{user}/resend-invite', ...)`, añadir:

```php
    Route::delete('/users/{user}/two-factor', [UserTwoFactorController::class, 'destroy'])->can('resetTwoFactor', 'user');
```

- [ ] **Step 6: `two_factor_enabled` en la ficha y el listado**

En `api/app/Http/Resources/UserResource.php`, sustituir

```php
            'has_password' => $this->hasPassword(),
```

por

```php
            'has_password' => $this->hasPassword(),
            // Hito 7, §4.1: la web muestra «Restablecer verificación en dos pasos» solo si está activada.
            'two_factor_enabled' => $this->hasTwoFactorEnabled(),
```

- [ ] **Step 7: Comando de soporte**

Crear `api/app/Console/Commands/ResetTwoFactor.php`:

```php
<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Audit\Audit;
use App\Services\Auth\TwoFactorAuthenticator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Soporte (hito 7, §4.1): restablece la verificación en dos pasos de cualquier usuario, también del Super-administrador.
 * En los usuarios de cliente queda en su auditoría con autor «Sistema».
 */
class ResetTwoFactor extends Command
{
    protected $signature = 'gesfar:reset-two-factor {email : email del usuario}';

    protected $description = 'Restablece la verificación en dos pasos de un usuario y cierra sus sesiones';

    public function handle(TwoFactorAuthenticator $twoFactor): int
    {
        $email = Str::lower(trim((string) $this->argument('email')));
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->error("No existe ningún usuario con el email {$email}.");

            return self::FAILURE;
        }

        DB::transaction(function () use ($user, $twoFactor): void {
            $twoFactor->reset($user);
            Audit::recordForUserTenant('user.two_factor_reset', $user, null, Audit::SYSTEM_ACTOR);
        });

        $this->info("Verificación en dos pasos restablecida para {$email}. Sus sesiones se han cerrado.");

        return self::SUCCESS;
    }
}
```

- [ ] **Step 8: Ejecutar las pruebas y ver que pasan**

Run: `./vendor/bin/pest tests/Feature/Auth/TwoFactorResetTest.php tests/Feature/Users tests/Feature/Security/RouteAuditTest.php tests/Feature/Audit`
Expected: PASS.

- [ ] **Step 9: Commit**

```bash
git add app/Http/Controllers/UserTwoFactorController.php app/Console/Commands/ResetTwoFactor.php app/Policies/UserPolicy.php app/Http/Resources/UserResource.php app/Services/Audit/Audit.php routes/api.php tests/Feature/Auth/TwoFactorResetTest.php
git commit -m "$(cat <<'MSG'
feat(api): restablecer la verificación en dos pasos (Titular y comando de soporte)

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---
### Task 7: Límite de login por IP y CAPTCHA de Cloudflare Turnstile

**Files:**
- Create: `api/app/Contracts/CaptchaVerifier.php`
- Create: `api/app/Services/Captcha/CaptchaUnavailable.php`
- Create: `api/app/Services/Captcha/TurnstileVerifier.php`
- Create: `api/app/Rules/ValidCaptcha.php`
- Create: `api/app/Http/Middleware/EnsureCaptchaConfigured.php`
- Create: `api/tests/Support/FakeCaptchaVerifier.php`
- Modify: `api/config/services.php`
- Modify: `api/app/Providers/AppServiceProvider.php` (enlace del contrato y limitador `login`)
- Modify: `api/bootstrap/app.php` (alias `captcha`)
- Modify: `api/routes/api.php`
- Modify: `api/app/Support/Api/ErrorCode.php`
- Modify: `api/app/Http/Requests/Public/SignupRequest.php`, `api/app/Http/Requests/Public/StoreDemoRequestRequest.php`, `api/app/Http/Requests/Centers/SubmitCenterInvitationRequest.php`
- Modify: `api/app/Http/Controllers/Public/DemoRequestController.php`
- Modify: `api/tests/TestCase.php`, `api/tests/Pest.php` (helper `captcha()`)
- Modify: `api/tests/Feature/Billing/SignupTest.php`, `api/tests/Feature/Platform/DemoRequestsTest.php`, `api/tests/Feature/Centers/PublicCenterSubmissionTest.php`, `api/tests/Feature/Audit/CenterAuditTest.php` (cuerpos con `captcha_token`)
- Modify: `api/.env.example`
- Test: `api/tests/Feature/Auth/LoginRateLimitTest.php`, `api/tests/Feature/Security/CaptchaTest.php`, `api/tests/Feature/Security/TurnstileVerifierTest.php`

**Interfaces:**
- Consumes: `ApiException`, `ErrorCode`, `Http` (cliente HTTP de Laravel).
- Produces:
  - `App\Contracts\CaptchaVerifier::verify(string $token, ?string $ip): bool` (lanza `App\Services\Captcha\CaptchaUnavailable`);
  - `App\Services\Captcha\TurnstileVerifier` (enlazado en `AppServiceProvider`);
  - `App\Rules\ValidCaptcha` (`FIELD = 'captcha_token'`, `static rules(): array`, `static messages(): array`, invocable en `after()`);
  - middleware alias `captcha` (`EnsureCaptchaConfigured`): 500 sin `TURNSTILE_SECRET_KEY` fuera de local/testing;
  - `ErrorCode::CaptchaUnavailable` (`CAPTCHA_UNAVAILABLE`);
  - `config('services.turnstile.secret_key'|'url'|'timeout')`;
  - `Tests\Support\FakeCaptchaVerifier` (`INVALID_TOKEN = 'captcha-invalido'`, `bool $unavailable`, `list<array{token: string, ip: string|null}> $checks`) y helper `captcha(): FakeCaptchaVerifier`;
  - limitador `login` con tres límites (email+IP 5/min, IP 30/min, IP 200/h).

- [ ] **Step 1: Escribir las pruebas que fallan**

Crear `api/tests/Feature/Auth/LoginRateLimitTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

it('el limitador de login suma a email+IP un límite por IP de 30 por minuto y 200 por hora', function () {
    $request = Request::create('/api/auth/login', 'POST', ['email' => ' Ana@F.es '], server: ['REMOTE_ADDR' => '83.45.10.2']);

    $limits = RateLimiter::limiter('login')($request);

    expect(array_map(fn (Limit $limit): array => [$limit->key, $limit->maxAttempts, $limit->decaySeconds], $limits))->toBe([
        ['ana@f.es|83.45.10.2', 5, 60],
        ['login-ip|83.45.10.2', 30, 60],
        ['login-ip-hour|83.45.10.2', 200, 3600],
    ]);
});

it('a partir del intento 31 en un minuto desde la misma IP responde 429 aunque cambie el email', function () {
    $users = User::factory()->for(makeTenant())->count(31)->create();

    foreach ($users->take(30) as $user) {
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'mala'])->assertStatus(401);
    }

    $this->postJson('/api/auth/login', ['email' => $users->last()->email, 'password' => 'password'])
        ->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});
```

Crear `api/tests/Feature/Security/CaptchaTest.php`:

```php
<?php

declare(strict_types=1);

use App\Services\Captcha\CaptchaUnavailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Tests\Support\FakeCaptchaVerifier;

/**
 * @return array<string, mixed>
 */
function captchaSignupBody(): array
{
    return [
        'plan' => ['pharmacies' => 1, 'centers' => 1, 'users' => 2],
        'tenant' => ['name' => 'Farmacia Luna', 'cif' => 'B22222222'],
        'pharmacy' => ['name' => 'Farmacia Luna Centro'],
        'owner' => ['name' => 'Eva', 'last_name' => 'Luna', 'email' => 'eva@farmacialuna.es'],
        'accept_terms' => true,
        'accept_privacy' => true,
        'captcha_token' => 'captcha-ok',
    ];
}

/**
 * @return array<string, mixed>
 */
function captchaDemoBody(): array
{
    return [
        'contact_name' => 'Lucía Pérez',
        'pharmacy_name' => 'Farmacia Pérez',
        'email' => 'lucia@farmaciaperez.es',
        'phone' => '600111222',
        'privacy_accepted' => true,
        'captcha_token' => 'captcha-ok',
    ];
}

function captchaStoredRows(): int
{
    return DB::table('demo_requests')->count() + DB::table('tenants')->count();
}

dataset('formularios públicos con captcha', [
    'alta' => ['/api/public/signup', fn (): array => captchaSignupBody()],
    'solicitud de demostración' => ['/api/public/demo-requests', fn (): array => captchaDemoBody()],
]);

beforeEach(fn () => Notification::fake());

it('sin captcha_token responde 422 y no consulta a Cloudflare', function (string $url, array $body) {
    unset($body['captcha_token']);

    $this->postJson($url, $body)->assertStatus(422)
        ->assertJsonValidationErrors(['captcha_token' => 'Completa la comprobación de seguridad.']);

    expect(captcha()->checks)->toBe([])->and(captchaStoredRows())->toBe(0);
})->with('formularios públicos con captcha');

it('con un token que Cloudflare rechaza responde 422 en captcha_token y no guarda nada', function (string $url, array $body) {
    $this->postJson($url, [...$body, 'captcha_token' => FakeCaptchaVerifier::INVALID_TOKEN])->assertStatus(422)
        ->assertJsonValidationErrors(['captcha_token' => 'La comprobación de seguridad ha caducado o no es válida. Vuelve a intentarlo.']);

    expect(captchaStoredRows())->toBe(0);
})->with('formularios públicos con captcha');

it('si Cloudflare no responde, 503 CAPTCHA_UNAVAILABLE y no guarda nada', function (string $url, array $body) {
    Exceptions::fake();
    captcha()->unavailable = true;

    $this->postJson($url, $body)->assertStatus(503)->assertJsonPath('code', 'CAPTCHA_UNAVAILABLE');

    expect(captchaStoredRows())->toBe(0);
    Exceptions::assertReported(CaptchaUnavailable::class);
})->with('formularios públicos con captcha');

it('con otro error en el formulario no gasta el token en Cloudflare', function (string $url, array $body) {
    $body['email'] = 'no-es-email';
    $body['owner']['email'] = 'no-es-email';

    $this->postJson($url, $body)->assertStatus(422);

    expect(captcha()->checks)->toBe([]);
})->with('formularios públicos con captcha');

it('con un token válido guarda y envía a Cloudflare el token y la IP', function (string $url, array $body) {
    $this->postJson($url, $body)->assertCreated();

    expect(captcha()->checks)->toBe([['token' => 'captcha-ok', 'ip' => '127.0.0.1']])
        ->and(captchaStoredRows())->toBeGreaterThan(0);
})->with('formularios públicos con captcha');

it('fuera de local y pruebas, sin TURNSTILE_SECRET_KEY responde 500 y no guarda nada', function (string $url, array $body) {
    Exceptions::fake();
    app()->detectEnvironment(fn () => 'production');
    config(['services.turnstile.secret_key' => null]);

    $this->postJson($url, $body)->assertStatus(500)->assertJsonPath('code', 'SERVER_ERROR');

    expect(captchaStoredRows())->toBe(0)->and(captcha()->checks)->toBe([]);
    Exceptions::assertReported(RuntimeException::class);
})->with('formularios públicos con captcha');
```

Crear `api/tests/Feature/Security/TurnstileVerifierTest.php`:

```php
<?php

declare(strict_types=1);

use App\Services\Captcha\CaptchaUnavailable;
use App\Services\Captcha\TurnstileVerifier;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

beforeEach(fn () => config(['services.turnstile.secret_key' => 'secreto-turnstile']));

it('envía secreto, token e IP por formulario a siteverify y devuelve success', function () {
    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);

    expect((new TurnstileVerifier)->verify('tok', '83.45.10.2'))->toBeTrue();

    Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
        && $request->isForm()
        && $request['secret'] === 'secreto-turnstile'
        && $request['response'] === 'tok'
        && $request['remoteip'] === '83.45.10.2');
});

it('un token rechazado devuelve false', function () {
    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => false, 'error-codes' => ['timeout-or-duplicate']])]);

    expect((new TurnstileVerifier)->verify('tok', null))->toBeFalse();
});

it('un 5xx de Cloudflare lanza CaptchaUnavailable', function () {
    Http::fake(['challenges.cloudflare.com/*' => Http::response('caído', 502)]);

    expect(fn () => (new TurnstileVerifier)->verify('tok', null))->toThrow(CaptchaUnavailable::class);
});

it('sin conexión lanza CaptchaUnavailable', function () {
    Http::fake(['challenges.cloudflare.com/*' => Http::failedConnection()]);

    expect(fn () => (new TurnstileVerifier)->verify('tok', null))->toThrow(CaptchaUnavailable::class);
});

it('sin secreto en local o en pruebas acepta sin llamar a Cloudflare', function () {
    config(['services.turnstile.secret_key' => null]);
    Http::fake();

    expect((new TurnstileVerifier)->verify('tok', null))->toBeTrue();

    Http::assertNothingSent();
});
```

Añadir al final de `api/tests/Feature/Centers/PublicCenterSubmissionTest.php` (y `use Illuminate\Support\Facades\Exceptions;` y `use Tests\Support\FakeCaptchaVerifier;` a los `use`):

```php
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
```

- [ ] **Step 2: Cuerpos de las pruebas existentes con `captcha_token`**

- `api/tests/Feature/Billing/SignupTest.php`, en `signupPayload()`, sustituir

```php
        'accept_privacy' => true,
    ], $overrides);
```

  por

```php
        'accept_privacy' => true,
        'captcha_token' => 'captcha-ok',
    ], $overrides);
```

- `api/tests/Feature/Platform/DemoRequestsTest.php`, en `validDemo()`, sustituir

```php
        'privacy_accepted' => true,
    ], $overrides);
```

  por

```php
        'privacy_accepted' => true,
        'captcha_token' => 'captcha-ok',
    ], $overrides);
```

- `api/tests/Feature/Centers/PublicCenterSubmissionTest.php`, en `publicCenterBody()`: sustituir `['nombre_centro' => 'Residencia Los Olivos', 'consentimiento' => true],` por `['nombre_centro' => 'Residencia Los Olivos', 'consentimiento' => true, 'captcha_token' => 'captcha-ok'],`.
- `api/tests/Feature/Audit/CenterAuditTest.php`, en «el centro creado por invitación pública queda sin autor»: sustituir `['nombre_centro' => 'Residencia Invitada', 'consentimiento' => true]` por `['nombre_centro' => 'Residencia Invitada', 'consentimiento' => true, 'captcha_token' => 'captcha-ok']`.

- [ ] **Step 3: Doble de pruebas y enlace en `TestCase`**

Crear `api/tests/Support/FakeCaptchaVerifier.php`:

```php
<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\CaptchaVerifier;
use App\Services\Captcha\CaptchaUnavailable;

/**
 * CAPTCHA de las pruebas (enlazado en TestCase): nunca sale a Internet. Acepta cualquier token salvo INVALID_TOKEN.
 */
final class FakeCaptchaVerifier implements CaptchaVerifier
{
    public const INVALID_TOKEN = 'captcha-invalido';

    /** Si es true, simula que Cloudflare no responde. */
    public bool $unavailable = false;

    /** @var list<array{token: string, ip: string|null}> comprobaciones recibidas */
    public array $checks = [];

    public function verify(string $token, ?string $ip): bool
    {
        $this->checks[] = ['token' => $token, 'ip' => $ip];

        if ($this->unavailable) {
            throw new CaptchaUnavailable('Fallo simulado de Turnstile.');
        }

        return $token !== self::INVALID_TOKEN;
    }
}
```

En `api/tests/TestCase.php`, añadir `use App\Contracts\CaptchaVerifier;` y `use Tests\Support\FakeCaptchaVerifier;` y, justo después de `$this->app->instance(Geocoder::class, new FakeGeocoder);`, añadir:

```php

        // Ninguna prueba llama a Cloudflare Turnstile.
        $this->app->instance(CaptchaVerifier::class, new FakeCaptchaVerifier);
```

En `api/tests/Pest.php`, añadir `use App\Contracts\CaptchaVerifier;` y `use Tests\Support\FakeCaptchaVerifier;` y, justo después de la función `geocoder()`:

```php
function captcha(): FakeCaptchaVerifier
{
    /** @var FakeCaptchaVerifier */
    return app(CaptchaVerifier::class);
}
```

- [ ] **Step 4: Ejecutar las pruebas y ver que fallan**

Run: `./vendor/bin/pest tests/Feature/Auth/LoginRateLimitTest.php tests/Feature/Security/CaptchaTest.php tests/Feature/Security/TurnstileVerifierTest.php`
Expected: FAIL (`Interface "App\Contracts\CaptchaVerifier" not found`).

- [ ] **Step 5: Contrato, excepción y verificador real**

Crear `api/app/Contracts/CaptchaVerifier.php`:

```php
<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Services\Captcha\CaptchaUnavailable;

/**
 * CAPTCHA de los formularios públicos (hito 7, §4.2). Real: TurnstileVerifier; pruebas: Tests\Support\FakeCaptchaVerifier.
 */
interface CaptchaVerifier
{
    /**
     * @throws CaptchaUnavailable si el proveedor no responde o falla
     */
    public function verify(string $token, ?string $ip): bool;
}
```

Crear `api/app/Services/Captcha/CaptchaUnavailable.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Captcha;

use RuntimeException;

final class CaptchaUnavailable extends RuntimeException {}
```

Crear `api/app/Services/Captcha/TurnstileVerifier.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Captcha;

use App\Contracts\CaptchaVerifier;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Cloudflare Turnstile (hito 7, §4.2): valida el token del widget contra siteverify. Sin TURNSTILE_SECRET_KEY solo se
 * llega aquí en local o en pruebas (el middleware `captcha` responde 500 en el resto): entonces acepta sin llamar.
 */
final class TurnstileVerifier implements CaptchaVerifier
{
    public function verify(string $token, ?string $ip): bool
    {
        $secret = (string) config('services.turnstile.secret_key');

        if ($secret === '') {
            return true;
        }

        try {
            $response = Http::asForm()
                ->timeout((int) config('services.turnstile.timeout', 5))
                ->post((string) config('services.turnstile.url'), array_filter([
                    'secret' => $secret,
                    'response' => $token,
                    'remoteip' => $ip,
                ], fn (?string $value): bool => $value !== null && $value !== ''));
        } catch (ConnectionException $e) {
            throw new CaptchaUnavailable($e->getMessage(), 0, $e);
        }

        if (! $response->successful()) {
            throw new CaptchaUnavailable('Turnstile ha respondido '.$response->status().'.');
        }

        return $response->json('success') === true;
    }
}
```

En `api/config/services.php`, añadir antes del cierre `];`:

```php

    // Cloudflare Turnstile (hito 7, §4.2): CAPTCHA del alta, la solicitud de demostración y la invitación pública.
    'turnstile' => [
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
        'url' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
        'timeout' => 5,
    ],
```

- [ ] **Step 6: Regla y middleware**

Crear `api/app/Rules/ValidCaptcha.php`:

```php
<?php

declare(strict_types=1);

namespace App\Rules;

use App\Contracts\CaptchaVerifier;
use App\Exceptions\ApiException;
use App\Services\Captcha\CaptchaUnavailable;
use App\Support\Api\ErrorCode;
use Illuminate\Contracts\Validation\Validator;

/**
 * Comprobación de Turnstile (hito 7, §4.2) en el after() de las FormRequest públicas. Solo consulta a Cloudflare si el
 * resto del formulario es válido: el token es de un solo uso y no se gasta en un envío que iba a fallar igualmente.
 * Cloudflare caído → 503 CAPTCHA_UNAVAILABLE; token rechazado → 422 en captcha_token.
 */
final class ValidCaptcha
{
    public const FIELD = 'captcha_token';

    public function __construct(
        private readonly mixed $token,
        private readonly ?string $ip,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [self::FIELD => ['required', 'string', 'max:2048']];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [self::FIELD.'.required' => 'Completa la comprobación de seguridad.'];
    }

    public function __invoke(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty() || ! is_string($this->token)) {
            return;
        }

        try {
            $valid = app(CaptchaVerifier::class)->verify($this->token, $this->ip);
        } catch (CaptchaUnavailable $e) {
            report($e);

            throw new ApiException(ErrorCode::CaptchaUnavailable, 'No se ha podido comprobar que no eres un robot. Inténtalo de nuevo en unos minutos.', 503);
        }

        if (! $valid) {
            $validator->errors()->add(self::FIELD, 'La comprobación de seguridad ha caducado o no es válida. Vuelve a intentarlo.');
        }
    }
}
```

Crear `api/app/Http/Middleware/EnsureCaptchaConfigured.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Api\ErrorCode;
use Closure;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hito 7, §4.2: fuera de local y pruebas, un formulario público con CAPTCHA no se acepta sin TURNSTILE_SECRET_KEY
 * (como el webhook de Stripe sin su secreto): 500 y aviso, antes de validar nada.
 */
final class EnsureCaptchaConfigured
{
    public function handle(Request $request, Closure $next): Response
    {
        if ((string) config('services.turnstile.secret_key') === '' && ! app()->environment(['local', 'testing'])) {
            report(new RuntimeException('TURNSTILE_SECRET_KEY no configurada: formulario público rechazado.'));

            return response()->json(['message' => 'Error interno del servidor.', 'code' => ErrorCode::ServerError->value], 500);
        }

        return $next($request);
    }
}
```

En `api/app/Support/Api/ErrorCode.php`, añadir antes de `case HttpError = 'HTTP_ERROR';`:

```php
    case CaptchaUnavailable = 'CAPTCHA_UNAVAILABLE';
```

- [ ] **Step 7: FormRequests públicas**

En `api/app/Http/Requests/Public/SignupRequest.php`, añadir `use App\Rules\ValidCaptcha;`; en `rules()`, sustituir

```php
            'website' => ['nullable', 'string', 'max:255'],
        ];
```

por

```php
            'website' => ['nullable', 'string', 'max:255'],
            ...ValidCaptcha::rules(),
        ];
```

en `messages()`, sustituir

```php
        return [
            'owner.email.unique'
```

por

```php
        return [
            ...ValidCaptcha::messages(),
            'owner.email.unique'
```

y añadir al final de la clase:

```php

    /**
     * @return list<ValidCaptcha>
     */
    public function after(): array
    {
        return [new ValidCaptcha($this->input(ValidCaptcha::FIELD), $this->ip())];
    }
```

En `api/app/Http/Requests/Public/StoreDemoRequestRequest.php`, añadir `use App\Rules\ValidCaptcha;`; en `rules()`, sustituir

```php
            'website' => ['nullable', 'string', 'max:255'],
        ];
```

por

```php
            'website' => ['nullable', 'string', 'max:255'],
            ...ValidCaptcha::rules(),
        ];
```

y añadir al final de la clase:

```php

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ValidCaptcha::messages();
    }

    /**
     * @return list<ValidCaptcha>
     */
    public function after(): array
    {
        return [new ValidCaptcha($this->input(ValidCaptcha::FIELD), $this->ip())];
    }
```

En `api/app/Http/Requests/Centers/SubmitCenterInvitationRequest.php`, añadir `use App\Rules\ValidCaptcha;`; sustituir

```php
            'consentimiento' => ['required', 'accepted'],
        ];
```

por

```php
            'consentimiento' => ['required', 'accepted'],
            ...ValidCaptcha::rules(),
        ];
```

sustituir

```php
        return [
            'consentimiento.required' => self::CONSENT_MESSAGE,
```

por

```php
        return [
            ...ValidCaptcha::messages(),
            'consentimiento.required' => self::CONSENT_MESSAGE,
```

y añadir antes del método `centerAttributes()`:

```php
    /**
     * @return list<ValidCaptcha>
     */
    public function after(): array
    {
        return [new ValidCaptcha($this->input(ValidCaptcha::FIELD), $this->ip())];
    }

```

(`centerAttributes()` no cambia: `normalizeAll()` solo toma las columnas de los pasos y descarta `captcha_token`.)

En `api/app/Http/Controllers/Public/DemoRequestController.php`, sustituir

```php
        $demo = new DemoRequest($request->safe()->except(['privacy_accepted', 'website']));
```

por

```php
        $demo = new DemoRequest($request->safe()->except(['privacy_accepted', 'website', 'captcha_token']));
```

- [ ] **Step 8: Rutas, alias, enlace del contrato y limitador de login**

En `api/bootstrap/app.php`, añadir `use App\Http\Middleware\EnsureCaptchaConfigured;` y sustituir

```php
        $middleware->redirectGuestsTo(fn () => null);
```

por

```php
        $middleware->redirectGuestsTo(fn () => null);
        // Formularios públicos con Turnstile (hito 7, §4.2): sin secreto fuera de local/testing, 500.
        $middleware->alias(['captcha' => EnsureCaptchaConfigured::class]);
```

En `api/routes/api.php`, sustituir

```php
Route::post('/public/demo-requests', [PublicDemoRequestController::class, 'store'])->middleware('throttle:demo');
Route::post('/public/signup', [SignupController::class, 'store'])->middleware('throttle:signup');
```

por

```php
Route::post('/public/demo-requests', [PublicDemoRequestController::class, 'store'])->middleware(['throttle:demo', 'captcha']);
Route::post('/public/signup', [SignupController::class, 'store'])->middleware(['throttle:signup', 'captcha']);
```

y

```php
        Route::post('/{token}', 'store')->where('token', '[A-Za-z0-9]{64}');
```

por

```php
        Route::post('/{token}', 'store')->where('token', '[A-Za-z0-9]{64}')->middleware('captcha');
```

En `api/app/Providers/AppServiceProvider.php`, añadir `use App\Contracts\CaptchaVerifier;` y `use App\Services\Captcha\TurnstileVerifier;`; en `register()`, justo después de `$this->app->bind(Geocoder::class, NominatimGeocoder::class);`, añadir:

```php
        $this->app->bind(CaptchaVerifier::class, TurnstileVerifier::class);
```

y en `boot()` sustituir

```php
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)
            ->by(self::loginKey($request->input('email')).'|'.$request->ip()));
```

por

```php
        // Login (hito 7, §4.2): 5 por minuto por email+IP y, sumando todos los emails, 30 por minuto y 200 por hora por IP.
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by(self::loginKey($request->input('email')).'|'.$request->ip()),
            Limit::perMinute(30)->by('login-ip|'.$request->ip()),
            Limit::perHour(200)->by('login-ip-hour|'.$request->ip()),
        ]);
```

En `api/.env.example`, justo después de `CORS_ALLOWED_ORIGINS=http://localhost:3000`, añadir:

```
# Cloudflare Turnstile (hito 7, §4.2). Obligatoria fuera de local: sin ella el alta, la demo y la invitación responden 500.
TURNSTILE_SECRET_KEY=
```

- [ ] **Step 9: Ejecutar las pruebas y ver que pasan**

Run: `./vendor/bin/pest tests/Feature/Auth tests/Feature/Security tests/Feature/Billing/SignupTest.php tests/Feature/Platform/DemoRequestsTest.php tests/Feature/Centers/PublicCenterSubmissionTest.php tests/Feature/Centers/PublicCenterInvitationTest.php tests/Feature/Audit/CenterAuditTest.php`
Expected: PASS.

- [ ] **Step 10: Commit**

```bash
git add app/Contracts/CaptchaVerifier.php app/Services/Captcha app/Rules/ValidCaptcha.php app/Http/Middleware/EnsureCaptchaConfigured.php config/services.php app/Providers/AppServiceProvider.php bootstrap/app.php routes/api.php app/Support/Api/ErrorCode.php app/Http/Requests/Public/SignupRequest.php app/Http/Requests/Public/StoreDemoRequestRequest.php app/Http/Requests/Centers/SubmitCenterInvitationRequest.php app/Http/Controllers/Public/DemoRequestController.php .env.example tests/Support/FakeCaptchaVerifier.php tests/TestCase.php tests/Pest.php tests/Feature/Auth/LoginRateLimitTest.php tests/Feature/Security/CaptchaTest.php tests/Feature/Security/TurnstileVerifierTest.php tests/Feature/Billing/SignupTest.php tests/Feature/Platform/DemoRequestsTest.php tests/Feature/Centers/PublicCenterSubmissionTest.php tests/Feature/Audit/CenterAuditTest.php
git commit -m "$(cat <<'MSG'
feat(api): límite de login por IP y CAPTCHA de Turnstile en los formularios públicos

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---
### Task 8: Exportación cifrada de un cliente (`gesfar:export-tenant`) y exportar antes de purgar

**Files:**
- Create: `api/config/gesfar/export.php`
- Create: `api/app/Services/Export/ExportFailed.php`
- Create: `api/app/Services/Export/TenantExporter.php`
- Create: `api/app/Console/Commands/ExportTenant.php`
- Modify: `api/config/filesystems.php` (disco `exports`)
- Modify: `api/app/Services/Purge/TenantPurger.php`
- Modify: `api/app/Models/AuditLog.php`, `api/app/Services/Audit/Audit.php`, `api/config/gesfar/audit.php` (tipo de ficha `tenant` y evento `tenant.exported`)
- Modify: `api/tests/Pest.php` (se mueven `fullTenant()` y `tablesWith()` desde `PurgeTenantsTest`; nuevo `fakeAgeEncryption()`)
- Modify: `api/tests/Feature/Billing/PurgeTenantsTest.php`
- Modify: `api/tests/Feature/Audit/AuditLogModelTest.php`
- Modify: `api/.env.example`
- Test: `api/tests/Feature/Console/ExportTenantTest.php`

**Interfaces:**
- Consumes: `FileStorage::DISK`, `TenantContext::runAs()`, `Audit::record()`, `Audit::SYSTEM_ACTOR` (tarea 6), `BillingStatus::Expired`, facades `Process`, `Storage`, `Crypt`.
- Produces:
  - `App\Services\Export\TenantExporter`: `TENANT_TABLES` (`list<string>`), `OMITTED_COLUMNS`, `ENCRYPTED_COLUMNS` (`array<string, list<string>>`), `ARCHIVE_PREFIX = 'exports/'`, `export(Tenant $tenant, ?string $outputDirectory = null, ?string $recipient = null): string` (lanza `ExportFailed`);
  - comando `gesfar:export-tenant {tenant} {--output=} {--recipient=}`;
  - `config('gesfar.export.age_binary'|'age_recipient'|'disk'|'before_purge'|'timeout')`, disco `exports` (`EXPORTS_DISK=local|s3`);
  - `TenantPurger::purge()` exporta antes de borrar con `gesfar.export.before_purge`;
  - `AuditLog::SUBJECT_TYPES` con `tenant`; evento `tenant.exported`;
  - helpers de prueba `fullTenant(array $attributes = []): Tenant`, `tablesWith(string $column): array`, `fakeAgeEncryption(): void` (cifrado simulado: copia el ZIP tal cual).

- [ ] **Step 1: Mover los helpers de `PurgeTenantsTest` a `tests/Pest.php`**

Cortar de `api/tests/Feature/Billing/PurgeTenantsTest.php` las funciones `fullTenant()` y `tablesWith()` completas (sin cambiar una línea) y pegarlas al final de `api/tests/Pest.php`. En `PurgeTenantsTest.php`, dejar exactamente estos `use`:

```php
use App\Contracts\BillingGateway;
use App\Exceptions\TenantHasLiveSubscription;
use App\Models\PlatformEvent;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Export\ExportFailed;
use App\Services\Purge\AuditPurger;
use App\Services\Purge\CentersPurger;
use App\Services\Purge\CoreTenantPurger;
use App\Services\Purge\IncidentsPurger;
use App\Services\Purge\PurgeResult;
use App\Services\Purge\TenantPurger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeBillingGateway;
```

En `api/tests/Pest.php`, añadir a los `use` los que necesitan las funciones movidas y el helper nuevo:

```php
use App\Models\CenterInvitation;
use App\Models\File;
use App\Models\IncidentMention;
use App\Models\ShipmentStatusHistory;
use App\Models\TenantConsent;
use App\Models\TenantSequence;
use App\Services\Audit\Audit;
use App\Services\Files\FileStorage;
use App\Services\Shipments\ShipmentEvidence;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
```

y, después de `tablesWith()`:

```php
/**
 * Cifrado con age simulado para las exportaciones: fija una clave pública de ejemplo y copia el ZIP tal cual en el
 * archivo de salida (así las pruebas pueden abrirlo). TenantExporter llama a
 * [age, --encrypt, -r, <clave>, -o, <salida>, <entrada>].
 */
function fakeAgeEncryption(): void
{
    config(['gesfar.export.age_recipient' => 'age1'.str_repeat('q', 58)]);

    Process::fake([
        '*age*' => function (PendingProcess $process) {
            /** @var list<string> $command */
            $command = $process->command;
            copy($command[6], $command[5]);

            return Process::result();
        },
    ]);
}
```

Run: `./vendor/bin/pest tests/Feature/Billing/PurgeTenantsTest.php`
Expected: PASS (mismo comportamiento: solo se han movido los helpers).

- [ ] **Step 2: Escribir las pruebas que fallan**

Crear `api/tests/Feature/Console/ExportTenantTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\User;
use App\Services\Export\TenantExporter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\ExecutableFinder;

beforeEach(fn () => Storage::fake('exports'));

/** Abre la única exportación del disco exports (con el cifrado simulado es el ZIP tal cual). */
function exportOpenZip(): ZipArchive
{
    $files = Storage::disk('exports')->files('exports');
    expect($files)->toHaveCount(1);

    $zip = new ZipArchive;
    expect($zip->open(Storage::disk('exports')->path($files[0])))->toBeTrue();

    return $zip;
}

/**
 * @return list<array<string, mixed>>
 */
function exportTable(ZipArchive $zip, string $table): array
{
    $json = $zip->getFromName("tables/{$table}.json");
    expect($json)->toBeString("Falta tables/{$table}.json");

    return json_decode((string) $json, true, flags: JSON_THROW_ON_ERROR);
}

it('exporta todas las tablas con tenant_id del esquema y ninguna fila de otro cliente', function () {
    fakeAgeEncryption();
    $victim = fullTenant();
    fullTenant();

    $this->artisan('gesfar:export-tenant', ['tenant' => $victim->id])->assertSuccessful();
    $zip = exportOpenZip();

    $schemaTables = collect(DB::select(
        "select TABLE_NAME as name from information_schema.COLUMNS where TABLE_SCHEMA = ? and COLUMN_NAME = 'tenant_id'",
        [DB::getDatabaseName()],
    ))->pluck('name')->sort()->values()->all();

    expect(collect(TenantExporter::TENANT_TABLES)->sort()->values()->all())->toBe($schemaTables);

    foreach (TenantExporter::TENANT_TABLES as $table) {
        foreach (exportTable($zip, $table) as $row) {
            expect((int) $row['tenant_id'])->toBe($victim->id, "Fila de otro cliente en {$table}");
        }
    }

    foreach (tablesWith('team_id') as $table) {
        foreach (exportTable($zip, $table) as $row) {
            expect((int) $row['team_id'])->toBe($victim->id, "Fila de otro cliente en {$table}");
        }
    }

    $centers = DB::table('centers')->where('tenant_id', $victim->id)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    foreach (['center_user', 'center_pharmacy'] as $table) {
        foreach (exportTable($zip, $table) as $row) {
            expect(in_array((int) $row['center_id'], $centers, true))->toBeTrue("Fila de otro cliente en {$table}");
        }
    }

    expect(exportTable($zip, 'tenants'))->toHaveCount(1)
        ->and((int) exportTable($zip, 'tenants')[0]['id'])->toBe($victim->id)
        ->and(exportTable($zip, 'users'))->toHaveCount(1)
        ->and(exportTable($zip, 'shipments'))->toHaveCount(2)
        ->and(exportTable($zip, 'incidents'))->toHaveCount(1)
        ->and(exportTable($zip, 'center_user'))->toHaveCount(1)
        ->and(exportTable($zip, 'subscription_items'))->toBe([]);
});

it('descifra los campos cifrados y omite contraseñas, secretos de la verificación y hashes de tokens', function () {
    fakeAgeEncryption();
    $tenant = fullTenant();
    enableTwoFactor(User::query()->where('tenant_id', $tenant->id)->firstOrFail());

    $this->artisan('gesfar:export-tenant', ['tenant' => $tenant->id])->assertSuccessful();
    $zip = exportOpenZip();

    [$incident, $comment] = inTenant($tenant, fn (): array => [Incident::query()->sole(), IncidentComment::query()->sole()]);
    $user = exportTable($zip, 'users')[0];

    expect(exportTable($zip, 'incidents')[0]['description'])->toBe($incident->description)
        ->and(exportTable($zip, 'incident_comments')[0]['body'])->toBe($comment->body)
        ->and($user)->toHaveKey('email')
        ->and($user)->not->toHaveKeys(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_timestep'])
        ->and(exportTable($zip, 'center_invitations')[0])->not->toHaveKey('token_hash');
});

it('descifra todas las columnas con cast encrypted de los modelos que no se omiten', function () {
    foreach (glob(app_path('Models/*.php')) ?: [] as $path) {
        $class = 'App\\Models\\'.basename($path, '.php');

        if (! is_subclass_of($class, Model::class) || (new ReflectionClass($class))->isAbstract()) {
            continue;
        }

        $model = new $class;

        foreach ($model->getCasts() as $column => $cast) {
            if (str_starts_with((string) $cast, 'encrypted') && ! in_array($column, TenantExporter::OMITTED_COLUMNS[$model->getTable()] ?? [], true)) {
                expect(TenantExporter::ENCRYPTED_COLUMNS[$model->getTable()] ?? [])->toContain($column);
            }
        }
    }
});

it('incluye los archivos del cliente y un manifiesto, y anota los que faltan en el disco', function () {
    fakeAgeEncryption();
    $tenant = fullTenant();
    $files = DB::table('files')->where('tenant_id', $tenant->id)->orderBy('id')->get(['path']);
    $lost = (string) $files->last()->path;
    Storage::disk('files')->delete($lost);

    $this->artisan('gesfar:export-tenant', ['tenant' => $tenant->id])->assertSuccessful();
    $zip = exportOpenZip();
    $manifest = json_decode((string) $zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);

    foreach ($files->slice(0, -1) as $file) {
        expect($zip->locateName('files/'.$file->path))->not->toBeFalse();
    }

    expect($manifest['tenant_id'])->toBe($tenant->id)
        ->and($manifest['tenant_name'])->toBe($tenant->name)
        ->and($manifest['files'])->toBe($files->count() - 1)
        ->and($manifest['missing_files'])->toBe([$lost])
        ->and($manifest['tables']['users'])->toBe(1)
        ->and($zip->locateName('files/'.$lost))->toBeFalse();
});

it('cifra con la clave pública indicada y registra la exportación en la auditoría del cliente con autor Sistema', function () {
    fakeAgeEncryption();
    $tenant = fullTenant();
    $recipient = 'age1'.str_repeat('p', 58);

    $this->artisan('gesfar:export-tenant', ['tenant' => $tenant->id, '--recipient' => $recipient])
        ->expectsOutputToContain('exports:exports/tenant-'.$tenant->id.'-')
        ->assertSuccessful();

    Process::assertRan(fn (PendingProcess $process): bool => is_array($process->command)
        && $process->command[0] === 'age'
        && $process->command[1] === '--encrypt'
        && $process->command[3] === $recipient);

    $log = auditEntries($tenant, 'tenant.exported');
    expect($log)->toHaveCount(1)
        ->and($log[0]->actor_id)->toBeNull()
        ->and($log[0]->actor_name)->toBe('Sistema')
        ->and($log[0]->subject_type)->toBe('tenant')
        ->and($log[0]->subject_id)->toBe($tenant->id)
        ->and($log[0]->subject_label)->toBe($tenant->name);
});

it('--output deja el archivo en una carpeta local y no en el disco de copias', function () {
    fakeAgeEncryption();
    $tenant = fullTenant();
    $dir = sys_get_temp_dir().'/gesfar-export-test-'.Str::random(8);

    $this->artisan('gesfar:export-tenant', ['tenant' => $tenant->id, '--output' => $dir])->assertSuccessful();

    expect(glob("{$dir}/tenant-{$tenant->id}-*.zip.age"))->toHaveCount(1)
        ->and(Storage::disk('exports')->allFiles())->toBe([]);

    File::deleteDirectory($dir);
});

it('sin clave pública de age falla sin cifrar, guardar ni auditar nada', function () {
    Process::fake();
    config(['gesfar.export.age_recipient' => null]);
    $tenant = fullTenant();

    $this->artisan('gesfar:export-tenant', ['tenant' => $tenant->id])
        ->expectsOutputToContain('Falta la clave pública de age')
        ->assertFailed();

    Process::assertNothingRan();
    expect(Storage::disk('exports')->allFiles())->toBe([])
        ->and(auditEntries($tenant, 'tenant.exported'))->toBe([]);
});

it('si age falla no guarda ni audita nada', function () {
    config(['gesfar.export.age_recipient' => 'age1'.str_repeat('q', 58)]);
    Process::fake(['*' => Process::result(errorOutput: 'age: error: unknown recipient type', exitCode: 1)]);
    $tenant = fullTenant();

    $this->artisan('gesfar:export-tenant', ['tenant' => $tenant->id])
        ->expectsOutputToContain('No se ha podido cifrar')
        ->assertFailed();

    expect(Storage::disk('exports')->allFiles())->toBe([])
        ->and(auditEntries($tenant, 'tenant.exported'))->toBe([]);
});

it('un cliente que no existe falla', function () {
    $this->artisan('gesfar:export-tenant', ['tenant' => 999999])->expectsOutputToContain('No existe el cliente 999999')->assertFailed();
});

it('con age real, el archivo se descifra con la clave privada y contiene el manifiesto', function () {
    $dir = sys_get_temp_dir().'/gesfar-age-'.Str::random(8);
    File::ensureDirectoryExists($dir);
    $key = "{$dir}/clave.txt";
    Process::run(['age-keygen', '-o', $key])->throw();
    $recipient = trim(Process::run(['age-keygen', '-y', $key])->throw()->output());
    $tenant = fullTenant();

    $this->artisan('gesfar:export-tenant', ['tenant' => $tenant->id, '--recipient' => $recipient, '--output' => $dir])->assertSuccessful();

    $encrypted = (glob("{$dir}/tenant-{$tenant->id}-*.zip.age") ?: [])[0];
    expect(file_get_contents($encrypted, length: 21))->toBe('age-encryption.org/v1');

    Process::run(['age', '--decrypt', '-i', $key, '-o', "{$dir}/export.zip", $encrypted])->throw();
    $zip = new ZipArchive;
    expect($zip->open("{$dir}/export.zip"))->toBeTrue()
        ->and(json_decode((string) $zip->getFromName('manifest.json'), true)['tenant_id'])->toBe($tenant->id);

    File::deleteDirectory($dir);
})->skip(fn () => (new ExecutableFinder)->find('age') === null || (new ExecutableFinder)->find('age-keygen') === null, 'age no está instalado (en CI sí).');
```

Añadir al final de `api/tests/Feature/Billing/PurgeTenantsTest.php`:

```php
it('con EXPORT_BEFORE_PURGE exporta el cliente cifrado antes de borrarlo', function () {
    Storage::fake('files');
    Storage::fake('exports');
    fakeAgeEncryption();
    config(['gesfar.export.before_purge' => true]);
    $tenant = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);

    $this->artisan('gesfar:purge-tenants')->assertSuccessful();

    $exports = Storage::disk('exports')->files('exports');
    expect(Tenant::query()->find($tenant->id))->toBeNull()
        ->and($exports)->toHaveCount(1)
        ->and($exports[0])->toStartWith("exports/tenant-{$tenant->id}-");
});

it('si la exportación previa falla no borra nada', function () {
    Storage::fake('files');
    Storage::fake('exports');
    Exceptions::fake();
    config(['gesfar.export.before_purge' => true, 'gesfar.export.age_recipient' => 'age1'.str_repeat('q', 58)]);
    Process::fake(['*' => Process::result(errorOutput: 'age: error', exitCode: 1)]);
    $tenant = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);

    $this->artisan('gesfar:purge-tenants')->assertSuccessful();

    expect(Tenant::query()->find($tenant->id))->not->toBeNull()
        ->and(User::query()->where('tenant_id', $tenant->id)->count())->toBe(1)
        ->and(Storage::disk('exports')->allFiles())->toBe([])
        ->and(billing()->preparedTenants)->toBe([]);
    Exceptions::assertReported(ExportFailed::class);
});

it('no exporta un cliente que ya no toca borrar, ni ninguno sin EXPORT_BEFORE_PURGE', function () {
    Storage::fake('files');
    Storage::fake('exports');
    fakeAgeEncryption();
    config(['gesfar.export.before_purge' => true]);
    $active = fullTenant(['billing_status' => 'active']);

    expect(app(TenantPurger::class)->purge($active, force: true))->toBe(PurgeResult::StateChanged);
    Process::assertNothingRan();

    config(['gesfar.export.before_purge' => false]);
    $expired = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);

    expect(app(TenantPurger::class)->purge($expired))->toBe(PurgeResult::Purged);
    Process::assertNothingRan();
});

it('EXPORT_BEFORE_PURGE vale false salvo en producción', function () {
    expect(config('gesfar.export.before_purge'))->toBeFalse();
});
```

En `api/tests/Feature/Audit/AuditLogModelTest.php`:
- en el catálogo, sustituir

```php
        'auth.login', 'auth.login_failed', 'auth.two_factor_failed',
```

  por

```php
        'auth.login', 'auth.login_failed', 'auth.two_factor_failed',
        'tenant.exported',
```

- en «los tipos de ficha y la retención salen de la configuración», sustituir `['pharmacy', 'user', 'role', 'center', 'shipment', 'incident', 'auth']` por `['pharmacy', 'user', 'role', 'center', 'shipment', 'incident', 'auth', 'tenant']`.

- [ ] **Step 3: Ejecutar las pruebas y ver que fallan**

Run: `./vendor/bin/pest tests/Feature/Console/ExportTenantTest.php tests/Feature/Billing/PurgeTenantsTest.php tests/Feature/Audit/AuditLogModelTest.php`
Expected: FAIL (`Command "gesfar:export-tenant" is not defined`; `TenantExporter` no existe; el catálogo no tiene `tenant.exported`).

- [ ] **Step 4: Configuración y disco de copias**

Crear `api/config/gesfar/export.php`:

```php
<?php

declare(strict_types=1);

return [
    // Exportación de un cliente (hito 7, §4.4): ZIP cifrado con age, para portabilidad (RGPD) y antes de purgarlo.
    'age_binary' => env('AGE_BINARY', 'age'),
    // Clave pública de age (age1…). La privada nunca está en el servidor (runbook de claves).
    'age_recipient' => env('EXPORT_AGE_RECIPIENT'),
    // Disco de destino (config/filesystems.php): en producción, el bucket de copias, bajo exports/.
    'disk' => 'exports',
    // gesfar:purge-tenants (y el borrado forzado de la plataforma) exportan antes de borrar. Por defecto solo en producción.
    'before_purge' => (bool) env('EXPORT_BEFORE_PURGE', env('APP_ENV') === 'production'),
    'timeout' => 900,
];
```

En `api/config/filesystems.php`, añadir dentro de `'disks' => [`, justo después del disco `'files'`:

```php

        // Exportaciones cifradas de clientes (hito 7, §4.4). En producción, EXPORTS_DISK=s3 con el bucket de copias y su
        // propia clave (solo PutObject); en local, storage/app/private/exports.
        'exports' => env('EXPORTS_DISK', 'local') === 's3' ? [
            'driver' => 's3',
            'key' => env('EXPORTS_AWS_ACCESS_KEY_ID'),
            'secret' => env('EXPORTS_AWS_SECRET_ACCESS_KEY'),
            'region' => env('EXPORTS_AWS_DEFAULT_REGION', env('AWS_DEFAULT_REGION')),
            'bucket' => env('EXPORTS_AWS_BUCKET'),
            'endpoint' => env('EXPORTS_AWS_ENDPOINT'),
            'use_path_style_endpoint' => (bool) env('EXPORTS_AWS_USE_PATH_STYLE_ENDPOINT', false),
            'visibility' => 'private',
            'throw' => true,
            'report' => false,
        ] : [
            'driver' => 'local',
            'root' => storage_path('app/private/exports'),
            'visibility' => 'private',
            'throw' => true,
            'report' => false,
        ],
```

En `api/.env.example`, justo después de `AWS_USE_PATH_STYLE_ENDPOINT=false`, añadir:

```
# Exportación de clientes (hito 7, §4.4): clave pública de age y destino (bucket de copias en producción).
EXPORT_AGE_RECIPIENT=
EXPORT_BEFORE_PURGE=false
EXPORTS_DISK=local
EXPORTS_AWS_ACCESS_KEY_ID=
EXPORTS_AWS_SECRET_ACCESS_KEY=
EXPORTS_AWS_DEFAULT_REGION=eu-south-2
EXPORTS_AWS_BUCKET=
```

- [ ] **Step 5: Tipo de ficha `tenant` y evento `tenant.exported`**

En `api/app/Models/AuditLog.php`, sustituir

```php
    public const SUBJECT_TYPES = ['pharmacy', 'user', 'role', 'center', 'shipment', 'incident', 'auth'];
```

por

```php
    public const SUBJECT_TYPES = ['pharmacy', 'user', 'role', 'center', 'shipment', 'incident', 'auth', 'tenant'];
```

En `api/config/gesfar/audit.php`, al final de `subject_types`, sustituir

```php
        'auth' => 'Acceso',
    ],
```

por

```php
        'auth' => 'Acceso',
        'tenant' => 'Cliente',
    ],
```

y

```php
        'auth.two_factor_failed' => 'Código de verificación incorrecto',
```

por

```php
        'auth.two_factor_failed' => 'Código de verificación incorrecto',
        'tenant.exported' => 'Datos del cliente exportados',
```

En `api/app/Services/Audit/Audit.php`, en `labelOf()`, sustituir

```php
            $subject instanceof Incident => $subject->code,
```

por

```php
            $subject instanceof Incident => $subject->code,
            $subject instanceof Tenant => $subject->name,
```

(`Tenant` ya está importado en `Audit.php`.)

- [ ] **Step 6: Exportador**

Crear `api/app/Services/Export/ExportFailed.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Export;

use RuntimeException;

final class ExportFailed extends RuntimeException {}
```

Crear `api/app/Services/Export/TenantExporter.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Models\Tenant;
use App\Services\Audit\Audit;
use App\Services\Files\FileStorage;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Exportación completa de un cliente (hito 7, §4.4): un ZIP con un JSON por tabla (tables/{tabla}.json), los archivos
 * de su disco (files/{ruta}) y manifest.json, cifrado con la clave pública de age y guardado en exports/ del disco de
 * copias o en una carpeta local. Los campos cifrados salen en claro; contraseñas, secretos de la verificación en dos
 * pasos y hashes de tokens no salen. Se lee con DB::table (sin scopes) filtrando siempre por el cliente.
 */
final class TenantExporter
{
    /** Todas las tablas con tenant_id del esquema (ExportTenantTest lo comprueba contra information_schema). */
    public const TENANT_TABLES = [
        'pharmacies', 'users', 'demo_requests', 'tenant_consents', 'tenant_notices', 'subscriptions', 'files',
        'centers', 'center_invitations', 'tenant_sequences', 'shipments', 'shipment_items', 'shipment_temperature_logs',
        'shipment_signatures', 'shipment_status_history', 'shipment_locations', 'notifications', 'incidents',
        'incident_comments', 'incident_mentions', 'audit_logs',
    ];

    /** Columnas que nunca salen: secretos, no datos del cliente. */
    public const OMITTED_COLUMNS = [
        'users' => ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_timestep'],
        'center_invitations' => ['token_hash'],
    ];

    /** Columnas con cast `encrypted` en su modelo: se exportan descifradas. */
    public const ENCRYPTED_COLUMNS = [
        'incidents' => ['description', 'resolution_notes'],
        'incident_comments' => ['body'],
    ];

    public const ARCHIVE_PREFIX = 'exports/';

    public function __construct(private readonly TenantContext $context) {}

    /**
     * @return string dónde ha quedado: la ruta local (con $outputDirectory) o «{disco}:exports/…»
     *
     * @throws ExportFailed
     */
    public function export(Tenant $tenant, ?string $outputDirectory = null, ?string $recipient = null): string
    {
        $recipient = $this->recipient($recipient);
        $workDir = rtrim(sys_get_temp_dir(), '/').'/gesfar-export-'.Str::uuid()->toString();
        File::ensureDirectoryExists($workDir.'/tables');

        try {
            $zipPath = $this->buildZip($tenant, $workDir);
            $name = sprintf('tenant-%d-%s.zip.age', $tenant->id, now()->format('Ymd-His'));
            $encrypted = $workDir.'/'.$name;
            $this->encrypt($zipPath, $encrypted, $recipient);
            $location = $this->store($encrypted, $name, $outputDirectory);

            $this->context->runAs($tenant, fn () => Audit::record('tenant.exported', $tenant, [], null, null, Audit::SYSTEM_ACTOR));

            return $location;
        } finally {
            File::deleteDirectory($workDir);
        }
    }

    private function recipient(?string $recipient): string
    {
        $recipient ??= config('gesfar.export.age_recipient');

        if (! is_string($recipient) || preg_match('/^age1[02-9ac-hj-np-z]{58}$/', $recipient) !== 1) {
            throw new ExportFailed('Falta la clave pública de age (--recipient o EXPORT_AGE_RECIPIENT) o no es válida.');
        }

        return $recipient;
    }

    private function buildZip(Tenant $tenant, string $workDir): string
    {
        $zipPath = $workDir.'/export.zip';
        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new ExportFailed('No se ha podido crear el ZIP de la exportación.');
        }

        $counts = [];

        foreach ($this->queries($tenant->id) as $table => $query) {
            $file = "{$workDir}/tables/{$table}.json";
            $counts[$table] = $this->writeTable($table, $query, $file);
            $zip->addFile($file, "tables/{$table}.json");
        }

        [$files, $missing] = $this->addFiles($tenant->id, $zip, $workDir);

        $zip->addFromString('manifest.json', json_encode([
            'format' => 1,
            'tenant_id' => $tenant->id,
            'tenant_name' => $tenant->name,
            'exported_at' => now()->toIso8601String(),
            'tables' => $counts,
            'files' => $files,
            'missing_files' => $missing,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        if ($zip->close() !== true) {
            throw new ExportFailed('No se ha podido cerrar el ZIP de la exportación.');
        }

        return $zipPath;
    }

    /**
     * La fila del cliente, sus tablas con tenant_id y las que cuelgan de él sin esa columna (roles y pivotes).
     *
     * @return array<string, Builder>
     */
    private function queries(int $tenantId): array
    {
        $centers = DB::table('centers')->where('tenant_id', $tenantId)->select('id');
        $pharmacies = DB::table('pharmacies')->where('tenant_id', $tenantId)->select('id');
        $roles = DB::table('roles')->where('team_id', $tenantId)->select('id');
        $subscriptions = DB::table('subscriptions')->where('tenant_id', $tenantId)->select('id');

        $queries = ['tenants' => DB::table('tenants')->where('id', $tenantId)];

        foreach (self::TENANT_TABLES as $table) {
            $queries[$table] = DB::table($table)->where('tenant_id', $tenantId);
        }

        return $queries + [
            'roles' => DB::table('roles')->where('team_id', $tenantId),
            'role_has_permissions' => DB::table('role_has_permissions')->whereIn('role_id', $roles),
            // Catálogo global: da nombre a los permission_id de los roles.
            'permissions' => DB::table('permissions'),
            'model_has_roles' => DB::table('model_has_roles')->where('team_id', $tenantId),
            'model_has_permissions' => DB::table('model_has_permissions')->where('team_id', $tenantId),
            'pharmacy_user' => DB::table('pharmacy_user')->whereIn('pharmacy_id', $pharmacies),
            'center_user' => DB::table('center_user')->whereIn('center_id', $centers),
            'center_pharmacy' => DB::table('center_pharmacy')->whereIn('center_id', $centers),
            'subscription_items' => DB::table('subscription_items')->whereIn('subscription_id', $subscriptions),
        ];
    }

    private function writeTable(string $table, Builder $query, string $path): int
    {
        $handle = fopen($path, 'wb');

        if ($handle === false) {
            throw new ExportFailed("No se ha podido escribir {$table}.json.");
        }

        $count = 0;
        fwrite($handle, '[');

        foreach ($query->cursor() as $row) {
            $json = json_encode(
                $this->presentRow($table, (array) $row),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
            );
            fwrite($handle, ($count === 0 ? "\n" : ",\n").$json);
            $count++;
        }

        fwrite($handle, "\n]\n");
        fclose($handle);

        return $count;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function presentRow(string $table, array $row): array
    {
        foreach (self::OMITTED_COLUMNS[$table] ?? [] as $column) {
            unset($row[$column]);
        }

        foreach (self::ENCRYPTED_COLUMNS[$table] ?? [] as $column) {
            if (is_string($row[$column] ?? null)) {
                $row[$column] = Crypt::decryptString($row[$column]);
            }
        }

        return $row;
    }

    /**
     * Copia al ZIP cada archivo del cliente (filas de `files`) con su ruta del disco. Uno que ya no está en el disco no
     * para la exportación: queda en missing_files del manifiesto.
     *
     * @return array{0: int, 1: list<string>}
     */
    private function addFiles(int $tenantId, ZipArchive $zip, string $workDir): array
    {
        $disk = Storage::disk(FileStorage::DISK);
        $count = 0;
        $missing = [];

        foreach (DB::table('files')->where('tenant_id', $tenantId)->orderBy('id')->get(['id', 'path']) as $file) {
            $path = (string) $file->path;

            if (! $disk->exists($path)) {
                $missing[] = $path;

                continue;
            }

            $local = "{$workDir}/files/{$file->id}";
            File::ensureDirectoryExists(dirname($local));
            $in = $disk->readStream($path);
            $out = fopen($local, 'wb');

            if (! is_resource($in) || $out === false) {
                throw new ExportFailed("No se ha podido copiar el archivo {$path}.");
            }

            stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);
            $zip->addFile($local, 'files/'.$path);
            $count++;
        }

        return [$count, $missing];
    }

    private function encrypt(string $input, string $output, string $recipient): void
    {
        $result = Process::timeout((int) config('gesfar.export.timeout', 900))
            ->run([(string) config('gesfar.export.age_binary', 'age'), '--encrypt', '-r', $recipient, '-o', $output, $input]);

        if ($result->failed() || ! is_file($output)) {
            throw new ExportFailed('No se ha podido cifrar la exportación con age: '.trim($result->errorOutput()));
        }
    }

    private function store(string $encrypted, string $name, ?string $outputDirectory): string
    {
        if ($outputDirectory !== null) {
            File::ensureDirectoryExists($outputDirectory);
            $target = rtrim($outputDirectory, '/').'/'.$name;

            if (! File::copy($encrypted, $target)) {
                throw new ExportFailed("No se ha podido copiar la exportación a {$target}.");
            }

            return $target;
        }

        $disk = (string) config('gesfar.export.disk', 'exports');
        $stream = fopen($encrypted, 'rb');

        if ($stream === false) {
            throw new ExportFailed('No se ha podido leer la exportación cifrada.');
        }

        try {
            Storage::disk($disk)->writeStream(self::ARCHIVE_PREFIX.$name, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $disk.':'.self::ARCHIVE_PREFIX.$name;
    }
}
```

- [ ] **Step 7: Comando**

Crear `api/app/Console/Commands/ExportTenant.php`:

```php
<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Export\ExportFailed;
use App\Services\Export\TenantExporter;
use Illuminate\Console\Command;

/**
 * Exportación de un cliente (hito 7, §4.4): portabilidad del RGPD o copia previa a un borrado. Procedimiento en
 * docs/superpowers/runbooks/recuperar-cliente.md (plan 7B).
 */
class ExportTenant extends Command
{
    protected $signature = 'gesfar:export-tenant
        {tenant : id del cliente}
        {--output= : carpeta local donde dejar el archivo (por defecto, exports/ del disco de copias)}
        {--recipient= : clave pública de age (por defecto, EXPORT_AGE_RECIPIENT)}';

    protected $description = 'Exporta todos los datos y archivos de un cliente en un ZIP cifrado con age';

    public function handle(TenantExporter $exporter): int
    {
        $id = (string) $this->argument('tenant');
        $tenant = ctype_digit($id) ? Tenant::query()->find((int) $id) : null;

        if ($tenant === null) {
            $this->error("No existe el cliente {$id}.");

            return self::FAILURE;
        }

        $output = $this->option('output');
        $recipient = $this->option('recipient');

        try {
            $location = $exporter->export(
                $tenant,
                is_string($output) && $output !== '' ? $output : null,
                is_string($recipient) && $recipient !== '' ? $recipient : null,
            );
        } catch (ExportFailed $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Exportación cifrada del cliente {$tenant->id} guardada en {$location}.");

        return self::SUCCESS;
    }
}
```

- [ ] **Step 8: Exportar antes de purgar**

En `api/app/Services/Purge/TenantPurger.php`, añadir `use App\Services\Export\TenantExporter;`; sustituir el constructor por

```php
    /**
     * @param  iterable<TenantDataPurger>  $purgers
     */
    public function __construct(
        private readonly BillingGateway $gateway,
        private readonly TenantFilesPurger $files,
        private readonly TenantExporter $exporter,
        private readonly iterable $purgers,
    ) {}
```

sustituir

```php
    public function purge(Tenant $tenant, bool $force = false): PurgeResult
    {
        $id = $tenant->id;

        try {
```

por

```php
    public function purge(Tenant $tenant, bool $force = false): PurgeResult
    {
        $id = $tenant->id;

        // Hito 7, §4.4: copia cifrada antes de borrar, solo si de verdad toca borrar. Si falla, lanza y no se borra nada.
        if ((bool) config('gesfar.export.before_purge')) {
            $current = Tenant::query()->find($id);

            if ($current === null || ! self::isDue($current, $force)) {
                return PurgeResult::StateChanged;
            }

            $this->exporter->export($current);
        }

        try {
```

sustituir

```php
                $locked = Tenant::query()->lockForUpdate()->find($id);
                if ($locked === null
                    || $locked->billing_status !== BillingStatus::Expired
                    || (! $force && $locked->purge_scheduled_at?->isPast() !== true)) {
                    return false;
                }
```

por

```php
                $locked = Tenant::query()->lockForUpdate()->find($id);
                if ($locked === null || ! self::isDue($locked, $force)) {
                    return false;
                }
```

y añadir al final de la clase:

```php

    /**
     * Toca borrarlo: bloqueado (Expired) y con la fecha de borrado vencida; `$force` omite solo la fecha.
     */
    private static function isDue(Tenant $tenant, bool $force): bool
    {
        return $tenant->billing_status === BillingStatus::Expired
            && ($force || $tenant->purge_scheduled_at?->isPast() === true);
    }
```

- [ ] **Step 9: Ejecutar las pruebas y ver que pasan**

Run: `./vendor/bin/pest tests/Feature/Console/ExportTenantTest.php tests/Feature/Billing/PurgeTenantsTest.php tests/Feature/Audit tests/Feature/Platform/TenantBillingTest.php`
Expected: PASS (la prueba con `age` real aparece como `skipped` si `age` no está instalado en local).

Run: `composer analyse`
Expected: `[OK] No errors`.

- [ ] **Step 10: Commit**

```bash
git add config/gesfar/export.php config/filesystems.php app/Services/Export app/Console/Commands/ExportTenant.php app/Services/Purge/TenantPurger.php app/Models/AuditLog.php app/Services/Audit/Audit.php config/gesfar/audit.php .env.example tests/Pest.php tests/Feature/Console/ExportTenantTest.php tests/Feature/Billing/PurgeTenantsTest.php tests/Feature/Audit/AuditLogModelTest.php
git commit -m "$(cat <<'MSG'
feat(api): exportación cifrada de un cliente y copia antes de purgarlo

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---
### Task 9: Stripe: errores de la pasarela y eventos fuera de orden

**Files:**
- Create: `api/database/migrations/2026_10_14_000200_add_stripe_event_at_to_subscriptions_table.php`
- Modify: `api/app/Services/Billing/StripeBillingGateway.php`
- Modify: `api/app/Services/Billing/TenantBillingSync.php`
- Modify: `api/app/Http/Controllers/Billing/StripeWebhookController.php`
- Modify: `api/app/Support/Api/ErrorCode.php`
- Modify: `api/tests/Support/StripeWebhooks.php` (`postStripeEvent` con `created`)
- Modify: `api/tests/Feature/Billing/StripeWebhookTest.php`
- Test: `api/tests/Feature/Billing/StripeGatewayErrorsTest.php`

**Interfaces:**
- Consumes: `Laravel\Cashier\Cashier::stripe()`, `Stripe\ApiRequestor::setHttpClient()` (solo pruebas), `Stripe\Exception\{ApiErrorException,ApiConnectionException,RateLimitException}`, `customerTenant()` y `stripeSubscription()` de las pruebas de webhooks.
- Produces:
  - `ErrorCode::PaymentProviderError` (`PAYMENT_PROVIDER_ERROR`, 502) y `ErrorCode::PaymentProviderUnavailable` (`PAYMENT_PROVIDER_UNAVAILABLE`, 503), lanzados por todos los métodos de `StripeBillingGateway`;
  - columna `subscriptions.stripe_event_at` (timestamp, nullable);
  - `TenantBillingSync::isStaleSubscriptionEvent(array $payload): bool` y `TenantBillingSync::rememberSubscriptionEvent(array $payload): void`;
  - `postStripeEvent(string $type, array $object, string $eventId = 'evt_1', ?string $secret = null, ?int $created = null)` (por defecto `created = time()`, reloj real: no le afecta `travelTo`).

- [ ] **Step 1: `created` en los eventos de prueba**

En `api/tests/Support/StripeWebhooks.php`, sustituir

```php
function postStripeEvent(string $type, array $object, string $eventId = 'evt_1', ?string $secret = null): TestResponse
{
    $payload = json_encode(['id' => $eventId, 'object' => 'event', 'type' => $type, 'data' => ['object' => $object]], JSON_THROW_ON_ERROR);
```

por

```php
function postStripeEvent(string $type, array $object, string $eventId = 'evt_1', ?string $secret = null, ?int $created = null): TestResponse
{
    // `created` del evento (Stripe lo envía siempre): por defecto el reloj real, que no mueve travelTo, para que los
    // eventos de una misma prueba sigan en orden.
    $payload = json_encode([
        'id' => $eventId,
        'object' => 'event',
        'type' => $type,
        'created' => $created ?? time(),
        'data' => ['object' => $object],
    ], JSON_THROW_ON_ERROR);
```

- [ ] **Step 2: Escribir las pruebas que fallan**

Crear `api/tests/Feature/Billing/StripeGatewayErrorsTest.php`:

```php
<?php

declare(strict_types=1);

use App\Contracts\BillingGateway;
use App\Exceptions\ApiException;
use App\Exceptions\TenantHasLiveSubscription;
use App\Services\Billing\StripeBillingGateway;
use App\Support\Api\ErrorCode;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Sanctum\Sanctum;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\InvalidRequestException;
use Stripe\HttpClient\ClientInterface;
use Stripe\Util\CaseInsensitiveArray;

/**
 * Sustituye el cliente HTTP de stripe-php: ninguna prueba sale a Internet.
 *
 * @param  Closure(string, string): array{0: string, 1: int, 2: CaseInsensitiveArray}  $handler  (método, URL) → respuesta
 */
function stripeHttpFake(Closure $handler): void
{
    ApiRequestor::setHttpClient(new class($handler) implements ClientInterface
    {
        public function __construct(private readonly Closure $handler) {}

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
        {
            return ($this->handler)($method, $absUrl);
        }
    });
}

/**
 * @param  array<string, mixed>  $body
 * @return array{0: string, 1: int, 2: CaseInsensitiveArray}
 */
function stripeHttpJson(int $status, array $body): array
{
    return [json_encode($body, JSON_THROW_ON_ERROR), $status, new CaseInsensitiveArray([])];
}

beforeEach(function () {
    config(['cashier.secret' => 'sk_test_gesfar']);
    Exceptions::fake();
});

afterEach(fn () => ApiRequestor::setHttpClient(null));

it('sin conexión con Stripe lanza 503 PAYMENT_PROVIDER_UNAVAILABLE y lo registra', function () {
    stripeHttpFake(fn () => throw new ApiConnectionException('Could not connect to Stripe'));

    expect(fn () => app(StripeBillingGateway::class)->prices())->toThrow(function (ApiException $e): void {
        expect($e->status)->toBe(503)->and($e->errorCode)->toBe(ErrorCode::PaymentProviderUnavailable);
    });
    Exceptions::assertReported(ApiConnectionException::class);
});

it('el límite de uso de Stripe también es 503', function () {
    stripeHttpFake(fn () => stripeHttpJson(429, ['error' => ['type' => 'invalid_request_error', 'code' => 'rate_limit', 'message' => 'Too many requests']]));

    expect(fn () => app(StripeBillingGateway::class)->prices())->toThrow(function (ApiException $e): void {
        expect($e->status)->toBe(503)->and($e->errorCode)->toBe(ErrorCode::PaymentProviderUnavailable);
    });
});

it('un error de la API de Stripe lanza 502 PAYMENT_PROVIDER_ERROR', function () {
    stripeHttpFake(fn () => stripeHttpJson(400, ['error' => ['type' => 'invalid_request_error', 'message' => 'No such price: price_pharmacy']]));

    expect(fn () => app(StripeBillingGateway::class)->prices())->toThrow(function (ApiException $e): void {
        expect($e->status)->toBe(502)->and($e->errorCode)->toBe(ErrorCode::PaymentProviderError);
    });
    Exceptions::assertReported(InvalidRequestException::class);
});

it('el portal de facturación responde 502 en JSON sin el mensaje de Stripe', function () {
    stripeHttpFake(fn () => stripeHttpJson(400, ['error' => ['type' => 'invalid_request_error', 'message' => 'No configuration provided']]));
    $this->app->instance(BillingGateway::class, app(StripeBillingGateway::class));
    $tenant = makeTenant(['billing_status' => 'active']);
    $tenant->forceFill(['stripe_id' => 'cus_A'])->save();
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::OWNER));

    $this->postJson('/api/billing/portal')
        ->assertStatus(502)
        ->assertExactJson([
            'message' => 'El servicio de pagos ha rechazado la operación. Inténtalo de nuevo o contacta con soporte.',
            'code' => 'PAYMENT_PROVIDER_ERROR',
        ]);
});

it('una suscripción viva al preparar la purga sigue siendo TenantHasLiveSubscription', function () {
    stripeHttpFake(fn (string $method, string $url): array => str_contains($url, '/v1/subscriptions')
        ? stripeHttpJson(200, ['object' => 'list', 'url' => '/v1/subscriptions', 'has_more' => false, 'data' => [['id' => 'sub_1', 'object' => 'subscription', 'status' => 'active']]])
        : stripeHttpJson(200, ['object' => 'list', 'url' => '/v1/checkout/sessions', 'has_more' => false, 'data' => []]));
    $tenant = makeTenant();
    $tenant->forceFill(['stripe_id' => 'cus_A'])->save();

    expect(fn () => app(StripeBillingGateway::class)->prepareForPurge($tenant))->toThrow(TenantHasLiveSubscription::class);
});
```

Añadir al final de `api/tests/Feature/Billing/StripeWebhookTest.php` (y `use Illuminate\Support\Carbon;` y `use Illuminate\Support\Facades\DB;` a los `use`):

```php
it('un evento de suscripción anterior al último aplicado se ignora y responde 200', function () {
    $tenant = customerTenant(['billing_status' => 'active']);
    $q = ['pharmacies' => 1, 'users' => 1];
    $t = 1_760_000_000;
    postStripeEvent('customer.subscription.created', stripeSubscription('cus_A', 'active', $q), 'evt_1', null, $t);
    postStripeEvent('customer.subscription.updated', stripeSubscription('cus_A', 'past_due', $q), 'evt_2', null, $t + 200)->assertOk();

    postStripeEvent('customer.subscription.updated', stripeSubscription('cus_A', 'active', $q), 'evt_3', null, $t + 100)->assertOk();

    $row = DB::table('subscriptions')->where('stripe_id', 'sub_test')->first();
    expect($tenant->refresh()->billing_status)->toBe(BillingStatus::PastDue)
        ->and($row->stripe_status)->toBe('past_due')
        ->and($row->stripe_event_at)->toBe(Carbon::createFromTimestampUTC($t + 200)->toDateTimeString())
        ->and(StripeEvent::query()->whereKey('evt_3')->exists())->toBeTrue();
});

it('dos eventos del mismo segundo se aplican los dos', function () {
    $tenant = customerTenant(['billing_status' => 'active']);
    $q = ['pharmacies' => 1, 'users' => 1];
    $t = 1_760_000_000;

    postStripeEvent('customer.subscription.created', stripeSubscription('cus_A', 'active', $q), 'evt_1', null, $t)->assertOk();
    postStripeEvent('customer.subscription.updated', stripeSubscription('cus_A', 'past_due', $q), 'evt_2', null, $t)->assertOk();

    expect($tenant->refresh()->billing_status)->toBe(BillingStatus::PastDue);
});

it('un deleted anterior al último updated aplicado no bloquea la cuenta', function () {
    $tenant = customerTenant(['billing_status' => 'active']);
    $q = ['pharmacies' => 1, 'users' => 1];
    $t = 1_760_000_000;
    postStripeEvent('customer.subscription.created', stripeSubscription('cus_A', 'active', $q), 'evt_1', null, $t);
    postStripeEvent('customer.subscription.updated', stripeSubscription('cus_A', 'active', ['pharmacies' => 2, 'users' => 1]), 'evt_2', null, $t + 200);

    postStripeEvent('customer.subscription.deleted', stripeSubscription('cus_A', 'canceled', $q), 'evt_3', null, $t + 100)->assertOk();

    expect($tenant->refresh()->billing_status)->toBe(BillingStatus::Active)
        ->and($tenant->max_pharmacies)->toBe(2);
});

it('un created que llega después de un updated más nuevo no pisa la suscripción', function () {
    $tenant = customerTenant();
    $q = ['pharmacies' => 1, 'users' => 1];
    $t = 1_760_000_000;

    postStripeEvent('customer.subscription.updated', stripeSubscription('cus_A', 'active', $q), 'evt_2', null, $t + 100)->assertOk();
    postStripeEvent('customer.subscription.created', stripeSubscription('cus_A', 'incomplete', $q), 'evt_1', null, $t)->assertOk();

    expect($tenant->refresh()->billing_status)->toBe(BillingStatus::Active)
        ->and(DB::table('subscriptions')->where('stripe_id', 'sub_test')->value('stripe_status'))->toBe('active');
});
```

- [ ] **Step 3: Ejecutar las pruebas y ver que fallan**

Run: `./vendor/bin/pest tests/Feature/Billing/StripeGatewayErrorsTest.php tests/Feature/Billing/StripeWebhookTest.php`
Expected: FAIL (las excepciones de Stripe salen tal cual; `subscriptions.stripe_event_at` no existe; el `updated` viejo vuelve a activar la cuenta y el `deleted` viejo la bloquea).

- [ ] **Step 4: Migración**

Crear `api/database/migrations/2026_10_14_000200_add_stripe_event_at_to_subscriptions_table.php`:

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Eventos de Stripe fuera de orden (hito 7, §4.5): `created` del último evento aplicado a cada suscripción.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->timestamp('stripe_event_at')->nullable()->after('stripe_status');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->dropColumn('stripe_event_at');
        });
    }
};
```

- [ ] **Step 5: Códigos de error**

En `api/app/Support/Api/ErrorCode.php`, añadir antes de `case HttpError = 'HTTP_ERROR';`:

```php
    case PaymentProviderError = 'PAYMENT_PROVIDER_ERROR';
    case PaymentProviderUnavailable = 'PAYMENT_PROVIDER_UNAVAILABLE';
```

- [ ] **Step 6: La pasarela traduce los errores de Stripe**

En `api/app/Services/Billing/StripeBillingGateway.php`, añadir a los `use`:

```php
use App\Exceptions\ApiException;
use App\Support\Api\ErrorCode;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\RateLimitException;
```

y envolver el cuerpo de cada método público en `$this->guarded(...)`:

```php
    public function prices(): PriceList
    {
        return $this->guarded(function (): PriceList {
            $stripe = Cashier::stripe();
            $amount = fn (string $resource): int => (int) $stripe->prices->retrieve($this->priceId($resource))->unit_amount;

            return new PriceList($amount('pharmacies'), $amount('centers'), $amount('users'), (string) config('gesfar.billing.currency'));
        });
    }

    public function checkoutUrl(Tenant $tenant, PlanQuantities $plan, ?CarbonInterface $trialEnd, string $successUrl, string $cancelUrl): string
    {
        if (empty(config('gesfar.billing.tax_rate_id'))) {
            throw new \RuntimeException('STRIPE_TAX_RATE_ID no está configurado: no se puede crear el Checkout sin IVA.');
        }

        return $this->guarded(function () use ($tenant, $plan, $trialEnd, $successUrl, $cancelUrl): string {
            $items = [];
            foreach (PlanQuantities::RESOURCES as $resource) {
                if ($plan->get($resource) > 0) {
                    $items[$this->priceId($resource)] = $plan->get($resource);
                }
            }

            $this->expireOpenCheckouts($tenant);

            $builder = $tenant->newSubscription('default', array_keys($items));
            foreach ($items as $price => $quantity) {
                $builder->quantity($quantity, $price);
            }
            if ($trialEnd !== null) {
                $builder->trialUntil($trialEnd);
            }

            $checkout = $builder->checkout([
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
                'locale' => 'es',
                'billing_address_collection' => 'required',
                'tax_id_collection' => ['enabled' => true],
                'customer_update' => ['name' => 'auto', 'address' => 'auto'],
            ]);

            return (string) $checkout->asStripeCheckoutSession()->url;
        });
    }

    public function changePlan(Tenant $tenant, PlanQuantities $plan): PlanQuantities
    {
        return $this->guarded(function () use ($tenant, $plan): PlanQuantities {
            /** @var Subscription $subscription */
            $subscription = $tenant->subscription('default');

            foreach (PlanQuantities::RESOURCES as $resource) {
                $price = $this->priceId($resource);
                $quantity = $plan->get($resource);

                if ($subscription->hasPrice($price)) {
                    $subscription->updateQuantity($quantity, $price);
                } elseif ($quantity > 0) {
                    $subscription->addPrice($price, $quantity);
                }
            }

            return $this->quantitiesOf($subscription->refresh());
        });
    }

    public function portalUrl(Tenant $tenant, string $returnUrl): string
    {
        return $this->guarded(fn (): string => $tenant->billingPortalUrl($returnUrl));
    }

    public function upcomingInvoice(Tenant $tenant): ?array
    {
        return $this->guarded(
            /** @return array{amount: int, currency: string, date: string}|null */
            function () use ($tenant): ?array {
                $invoice = $tenant->upcomingInvoice();

                return $invoice === null ? null : [
                    'amount' => (int) $invoice->rawTotal(),
                    'currency' => (string) config('gesfar.billing.currency'),
                    'date' => $invoice->date()->toIso8601String(),
                ];
            },
        );
    }

    public function prepareForPurge(Tenant $tenant): void
    {
        if ($tenant->stripe_id === null) {
            return;
        }

        $this->guarded(function () use ($tenant): void {
            $this->expireOpenCheckouts($tenant);

            $stripe = Cashier::stripe();
            $subscriptions = [];
            foreach ($stripe->subscriptions->all(['customer' => $tenant->stripe_id, 'status' => 'all', 'limit' => 100])->autoPagingIterator() as $item) {
                $subscriptions[] = $item;
            }

            foreach ($subscriptions as $subscription) {
                if (in_array($subscription->status, ['active', 'trialing', 'past_due', 'incomplete'], true)) {
                    throw new TenantHasLiveSubscription($tenant->id);
                }
            }

            foreach ($subscriptions as $subscription) {
                if (in_array($subscription->status, ['unpaid', 'paused'], true)) {
                    $stripe->subscriptions->cancel($subscription->id, ['prorate' => false]);
                }
            }
        });
    }
```

y añadir, justo antes de `private function expireOpenCheckouts(Tenant $tenant): void`:

```php
    /**
     * Errores de Stripe (hito 7, §4.5): sin conexión o con límite de uso → 503 PAYMENT_PROVIDER_UNAVAILABLE; cualquier
     * otro error de su API → 502 PAYMENT_PROVIDER_ERROR. Se registran con report(); al usuario no le llega el mensaje de
     * Stripe. TenantHasLiveSubscription y el resto de excepciones pasan tal cual.
     *
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     */
    private function guarded(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (ApiConnectionException|RateLimitException $e) {
            report($e);

            throw new ApiException(ErrorCode::PaymentProviderUnavailable, 'El servicio de pagos no responde. Inténtalo de nuevo en unos minutos.', 503);
        } catch (ApiErrorException $e) {
            report($e);

            throw new ApiException(ErrorCode::PaymentProviderError, 'El servicio de pagos ha rechazado la operación. Inténtalo de nuevo o contacta con soporte.', 502);
        }
    }

```

(Actualizar también el comentario de la clase: «Implementación real con Cashier. Sus errores se traducen en `guarded()`; en la suite solo se prueban con un cliente HTTP falso de stripe-php.»)

- [ ] **Step 7: Orden de los eventos en `TenantBillingSync`**

En `api/app/Services/Billing/TenantBillingSync.php`, añadir `use Illuminate\Database\Query\Builder;` y `use Illuminate\Support\Carbon;` y, justo después de `syncFromLocalSubscriptions()`, añadir:

```php
    /**
     * Eventos de suscripción fuera de orden (hito 7, §4.5): Stripe no garantiza el orden de entrega. Un evento cuyo
     * `created` es anterior al último aplicado a esa suscripción se ignora (mismo segundo = se aplica). Se llama desde
     * el webhook, dentro de su transacción y ANTES de que Cashier escriba la suscripción local; bloquea su fila.
     *
     * @param  array<string, mixed>  $payload
     */
    public function isStaleSubscriptionEvent(array $payload): bool
    {
        [$subscriptionId, $createdAt] = $this->eventMoment($payload);

        if ($subscriptionId === null || $createdAt === null) {
            return false;
        }

        $last = DB::table('subscriptions')->where('stripe_id', $subscriptionId)->lockForUpdate()->value('stripe_event_at');

        return is_string($last) && $createdAt->lt(Carbon::parse($last, 'UTC'));
    }

    /**
     * Guarda el `created` del evento recién aplicado (nunca retrocede).
     *
     * @param  array<string, mixed>  $payload
     */
    public function rememberSubscriptionEvent(array $payload): void
    {
        [$subscriptionId, $createdAt] = $this->eventMoment($payload);

        if ($subscriptionId === null || $createdAt === null) {
            return;
        }

        DB::table('subscriptions')
            ->where('stripe_id', $subscriptionId)
            ->where(fn (Builder $query) => $query->whereNull('stripe_event_at')->orWhere('stripe_event_at', '<', $createdAt))
            ->update(['stripe_event_at' => $createdAt]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: string|null, 1: Carbon|null}
     */
    private function eventMoment(array $payload): array
    {
        $object = $payload['data']['object'] ?? null;
        $id = is_array($object) && is_string($object['id'] ?? null) ? $object['id'] : null;
        $created = $payload['created'] ?? null;

        return [$id, is_int($created) ? Carbon::createFromTimestampUTC($created) : null];
    }
```

- [ ] **Step 8: El webhook ignora los eventos viejos y recuerda los aplicados**

En `api/app/Http/Controllers/Billing/StripeWebhookController.php`, sustituir los tres manejadores de suscripción por:

```php
    /**
     * @param  array<string, mixed>  $payload
     */
    protected function handleCustomerSubscriptionCreated(array $payload): Response
    {
        $sync = app(TenantBillingSync::class);

        if ($sync->isStaleSubscriptionEvent($payload)) {
            return $this->successMethod();
        }

        $data = $payload['data']['object'];
        $tenant = $this->tenantFor($data['customer'] ?? null);
        $trialEndsAt = $tenant?->trial_ends_at;

        $response = parent::handleCustomerSubscriptionCreated($payload);
        $sync->rememberSubscriptionEvent($payload);

        // Cashier borra la prueba genérica al crear cualquier suscripción; un Checkout sin pagar no debe quitarla.
        if ($tenant !== null && $trialEndsAt !== null && ! in_array($data['status'] ?? null, ['active', 'trialing', 'past_due'], true)) {
            Tenant::query()->whereKey($tenant->id)->update(['trial_ends_at' => $trialEndsAt]);
        }
        $this->sync($payload);

        return $response;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function handleCustomerSubscriptionUpdated(array $payload): Response
    {
        $sync = app(TenantBillingSync::class);

        if ($sync->isStaleSubscriptionEvent($payload)) {
            return $this->successMethod();
        }

        $data = $payload['data']['object'];
        $tenant = $this->tenantFor($data['customer'] ?? null);
        $local = $tenant?->subscriptions()->where('stripe_id', $data['id'] ?? '')->first();

        if ($local instanceof Subscription && (in_array($local->stripe_status, ['canceled', 'incomplete_expired'], true) || $local->ended())) {
            return $this->successMethod();
        }

        $response = parent::handleCustomerSubscriptionUpdated($payload);
        $sync->rememberSubscriptionEvent($payload);
        $this->sync($payload);

        return $response ?? $this->successMethod();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function handleCustomerSubscriptionDeleted(array $payload): Response
    {
        $sync = app(TenantBillingSync::class);

        if ($sync->isStaleSubscriptionEvent($payload)) {
            return $this->successMethod();
        }

        $response = parent::handleCustomerSubscriptionDeleted($payload);
        $sync->rememberSubscriptionEvent($payload);
        $this->sync($payload);

        return $response;
    }
```

- [ ] **Step 9: Ejecutar las pruebas y ver que pasan**

Run: `./vendor/bin/pest tests/Feature/Billing tests/Feature/Notifications/BillingNoticesTest.php`
Expected: PASS (también las pruebas de webhooks que ya existían, incluida la que viaja en el tiempo con `travelTo`).

Run: `composer analyse`
Expected: `[OK] No errors`.

- [ ] **Step 10: Commit**

```bash
git add database/migrations/2026_10_14_000200_add_stripe_event_at_to_subscriptions_table.php app/Services/Billing/StripeBillingGateway.php app/Services/Billing/TenantBillingSync.php app/Http/Controllers/Billing/StripeWebhookController.php app/Support/Api/ErrorCode.php tests/Support/StripeWebhooks.php tests/Feature/Billing/StripeGatewayErrorsTest.php tests/Feature/Billing/StripeWebhookTest.php
git commit -m "$(cat <<'MSG'
feat(api): errores de Stripe como 502/503 e ignorar eventos de suscripción fuera de orden

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 10: CI con MariaDB y `composer audit`, `CLAUDE.md` y comprobaciones finales

**Files:**
- Modify: `.github/workflows/api.yml` (raíz del repositorio)
- Modify: `CLAUDE.md` (raíz del repositorio)

**Interfaces:**
- Consumes: todo lo anterior.
- Produces: CI de la API contra `mariadb:11.4` (la base de producción) con `composer audit` y `age` instalado (la prueba de exportación con `age` real no se salta en CI); reglas del hito para 7A-2, 7B y el resto del proyecto.

- [ ] **Step 1: Workflow de la API**

Sustituir el contenido de `.github/workflows/api.yml` por:

```yaml
name: API

on:
  push:
    branches: [main, develop]
    paths: ['api/**', '.github/workflows/api.yml']
  pull_request:
    paths: ['api/**', '.github/workflows/api.yml']

permissions:
  contents: read

concurrency:
  group: ${{ github.workflow }}-${{ github.ref }}
  cancel-in-progress: true

jobs:
  test:
    runs-on: ubuntu-latest
    defaults:
      run:
        working-directory: api
    services:
      # La misma base que producción (hito 7, §3.1): las FK y los CHECK de integridad se prueban contra ella.
      mariadb:
        image: mariadb:11.4
        env:
          MARIADB_DATABASE: gesfar_test
          MARIADB_USER: gesfar
          MARIADB_PASSWORD: gesfar
          MARIADB_ROOT_PASSWORD: root
        ports: ['3306:3306']
        options: >-
          --health-cmd="healthcheck.sh --connect --innodb_initialized"
          --health-interval=10s --health-timeout=5s --health-retries=10
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.4'
          extensions: pdo_mysql, intl, gd, zip, bcmath
          coverage: none
      # age cifra las exportaciones de clientes (gesfar:export-tenant): con él, su prueba real no se salta.
      - run: sudo apt-get update && sudo apt-get install -y age
      - run: composer install --no-interaction --prefer-dist --no-progress
      - run: composer audit --no-interaction
      - run: cp .env.example .env && php artisan key:generate
      - run: vendor/bin/pint --test
      - run: vendor/bin/phpstan analyse --memory-limit=1G --no-progress
      - run: vendor/bin/pest
```

Run (desde la raíz del repositorio): `ruby -ryaml -e 'YAML.load_file(".github/workflows/api.yml"); puts "ok"'`
Expected: `ok`.

Run: `composer audit`
Expected: `No security vulnerability advisories found.`

- [ ] **Step 2: Comandos nuevos en `CLAUDE.md`**

En `CLAUDE.md`, sustituir

```
php artisan gesfar:create-superadmin   # usuario de plataforma
```

por

```
php artisan gesfar:create-superadmin   # usuario de plataforma
php artisan gesfar:reset-two-factor {email}   # soporte: restablece la verificación en dos pasos y cierra sus sesiones
php artisan gesfar:export-tenant {id} [--output=carpeta] [--recipient=age1…]   # exportación cifrada de un cliente (RGPD); necesita `age`
```

- [ ] **Step 3: Helpers de prueba**

En `CLAUDE.md`, sustituir

```
`makeAuditLog($tenant, $atributos, $creado)` (registro de auditoría ya guardado) y `auditEntries($tenant, $evento)` (registros del cliente por orden de creación). El aislamiento
```

por

```
`makeAuditLog($tenant, $atributos, $creado)` (registro de auditoría ya guardado), `auditEntries($tenant, $evento)` (registros del cliente por orden de creación), `enableTwoFactor($usuario)` (verificación en dos pasos activa; devuelve `secret` y `recovery_codes`), `totp($secreto)`/`wrongTotp($secreto)` (código válido o inválido ahora), `captcha()` (el `FakeCaptchaVerifier`: `unavailable`, `checks`, token `FakeCaptchaVerifier::INVALID_TOKEN`), `fullTenant($atributos)` (cliente con fila en cada tabla de cliente, para purga y exportación), `tablesWith($columna)` y `fakeAgeEncryption()` (cifrado de `age` simulado: el archivo es el ZIP tal cual). El aislamiento
```

y sustituir

```
`TestCase` falsea el disco `files` y enlaza `FakeGeocoder` en todas las pruebas.
```

por

```
`TestCase` falsea el disco `files` y enlaza `FakeGeocoder` y `FakeCaptchaVerifier` en todas las pruebas.
```

- [ ] **Step 4: Reglas del hito**

En `CLAUDE.md`, justo después de la línea que empieza por `- **Panel de inicio (hito 6C):**` (la última de «Reglas de arquitectura»), añadir:

```markdown
- **Producción (hito 7A-1):** especificación `docs/superpowers/specs/2026-10-14-gesfar-hito7-despliegue-design.md`. Detrás de Traefik, `TRUSTED_PROXIES` (`config/trustedproxy.php`, CIDR de la red Docker) decide de quién se aceptan las cabeceras `X-Forwarded-*`; sin ella los limitadores ven la IP del proxy. `GET /up` (`HealthController`, `throttle:health`, en `PUBLIC_API_ROUTES`) responde 200 `{"status":"up"}` o 503 `{"status":"down"}` (base caída o trabajo de la cola con `available_at` de hace más de 15 min) y nunca lleva datos de clientes. `DB_CONNECTION=mysql` (MariaDB 11.4) es obligatorio: `roles.team_id` es NOT NULL con FK a `tenants` y el CHECK `users_superadmin_tenant_check` exige super-administrador sin cliente y el resto con cliente (la factoría de usuarios crea un cliente si no se usa `for()` o `superadmin()`).
- **Verificación en dos pasos:** columnas `two_factor_*` de `users` (fuera de `$fillable`; el secreto con cast `encrypted`, los códigos como hashes) que solo escribe `App\Services\Auth\TwoFactorAuthenticator` (TOTP ±1 intervalo, un código no vale dos veces por `two_factor_last_timestep`; 10 códigos de recuperación de un solo uso). Es obligatoria según `App\Support\Auth\TwoFactorPolicy::required()` (Super-administrador, Titular o `roles.manage`). Login: con la verificación activa, `POST /auth/login` devuelve `{two_factor: true, challenge}` (`TwoFactorChallenges`: hash SHA-256, 5 min, un uso, 5 fallos) y `POST /auth/two-factor` emite la sesión con `SessionIssuer`; si es obligatoria y no está activa, el token lleva solo la habilidad `two-factor-setup` y `EnsureTwoFactor` (en los grupos `tenant`, `tenant.billing` y `platform`, que ahora es un grupo) responde 403 `TWO_FACTOR_REQUIRED`. Solo `/auth/me`, `/auth/logout` y `/me/two-factor*` (`ACCOUNT_ROUTES` de `RouteAuditTest`: `auth:sanctum` + `EnsureTenantActive` + `throttle:two-factor-manage`) funcionan con ese token; confirmar lo sustituye por uno completo (`data.token`). La sesión trae `two_factor: {enabled, required}` y `UserResource` `two_factor_enabled`. Restablecer: `DELETE /users/{user}/two-factor` (`UserPolicy::resetTwoFactor`: solo Titular, nunca uno mismo, con techo) o `gesfar:reset-two-factor`. Toda ruta autenticada nueva pasa por `EnsureTwoFactor` (lo exige `RouteAuditTest`) salvo que sea de la propia cuenta.
- **CAPTCHA:** los formularios públicos (`POST /public/signup`, `/public/demo-requests`, `/public/center-invitations/{token}`) llevan el middleware `captcha` (500 sin `TURNSTILE_SECRET_KEY` fuera de local/testing), `...ValidCaptcha::rules()`/`messages()` y `after()` con `new ValidCaptcha($this->input(ValidCaptcha::FIELD), $this->ip())`, que solo consulta `App\Contracts\CaptchaVerifier` (real `TurnstileVerifier`) si el resto es válido: rechazo → 422 `captcha_token`, Cloudflare caído → 503 `CAPTCHA_UNAVAILABLE`. Un formulario público nuevo hace lo mismo y nunca guarda `captcha_token`. El limitador `login` suma 30/min y 200/h por IP al de email+IP.
- **Exportación de clientes:** `App\Services\Export\TenantExporter` (comando `gesfar:export-tenant`): ZIP con `tables/{tabla}.json`, `files/{ruta}` y `manifest.json`, cifrado con `age` (`EXPORT_AGE_RECIPIENT` o `--recipient`) al disco `exports` (`exports/` del bucket de copias) o a `--output`; audita `tenant.exported` (tipo de ficha `tenant`, autor `Audit::SYSTEM_ACTOR`). Una tabla nueva con `tenant_id` va en `TenantExporter::TENANT_TABLES` (y en su purgador); una columna con cast `encrypted`, en `ENCRYPTED_COLUMNS` (u `OMITTED_COLUMNS` si es un secreto): `ExportTenantTest` lo comprueba contra `information_schema` y los modelos. Con `EXPORT_BEFORE_PURGE` (por defecto solo en producción), `TenantPurger::purge()` exporta antes de borrar y, si falla, no borra.
- **Stripe en producción:** `StripeBillingGateway` envuelve cada llamada en `guarded()`: sin conexión o límite de uso → 503 `PAYMENT_PROVIDER_UNAVAILABLE`, otro error de su API → 502 `PAYMENT_PROVIDER_ERROR` (con `report()`). El webhook ignora un evento de suscripción con `created` anterior a `subscriptions.stripe_event_at` (`TenantBillingSync::isStaleSubscriptionEvent`, antes de Cashier) y lo guarda tras aplicarlo (`rememberSubscriptionEvent`); en pruebas, `postStripeEvent(..., created: $t)`.
```

- [ ] **Step 5: Formato, estilo, análisis y pruebas completas**

Run (desde `api/`): `composer format`
Expected: Pint termina sin errores (puede reformatear archivos de este hito).

Run: `composer lint`
Expected: PASS (sin infracciones).

Run: `composer analyse`
Expected: `[OK] No errors` (Larastan nivel 6).

Run: `composer test`
Expected: PASS (toda la batería; la prueba de `age` real, `skipped` si `age` no está instalado en local; ninguna prueba toca la base `gesfar` ni sale a Internet).

- [ ] **Step 6: Commit**

```bash
git add ../.github/workflows/api.yml ../CLAUDE.md app config database routes tests bootstrap .env.example
git commit -m "$(cat <<'MSG'
docs: reglas de producción de la API (hito 7A-1) en CLAUDE.md y CI con MariaDB y composer audit

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---
## Cobertura de la especificación

| Requisito | Tarea |
|---|---|
| §3.3 `trustProxies` restringido a la red de Traefik (`TRUSTED_PROXIES`), `X-Forwarded-For/-Host/-Port/-Proto` | 1 |
| §3.4 `GET /up`: base de datos y cola (> 15 min) → 200/503, sin datos de clientes, limitador, `PUBLIC_API_ROUTES` | 1 |
| §4.1 columnas `two_factor_*` (secreto `encrypted`, hashes, confirmación), fuera de `$fillable`; `pragmarx/google2fa` ±1 | 3 |
| §4.1 10 códigos de recuperación de 10 caracteres con `Hash::make`, un solo uso | 3, 5 |
| §4.1 `POST /me/two-factor`, `/confirm`, `/recovery-codes` (contraseña), `DELETE /me/two-factor` (contraseña; no si es obligatoria) | 4 |
| §4.1 login en dos pasos: reto opaco (hash, 5 min, un uso, ligado al usuario), `POST /auth/two-factor`, `throttle:two-factor` 5/min por reto e IP, auditoría | 5 |
| §4.1 obligatoria (`TwoFactorPolicy::required`), token `two-factor-setup`, `EnsureTwoFactor` en `tenant`, `tenant.billing` y `platform`, 403 `TWO_FACTOR_REQUIRED`, excepciones | 3, 5 |
| §4.1 sesión `two_factor: {enabled, required}` | 4 |
| §4.1 `DELETE /users/{user}/two-factor` (Titular, mismo cliente, techo, revoca tokens, audita) y `gesfar:reset-two-factor` | 6 |
| §4.1 eventos `user.two_factor_enabled|disabled|reset`, `auth.two_factor_failed` | 3, 4, 5, 6 |
| §4.2 login: 30/min y 200/h por IP además de email+IP | 7 |
| §4.2 `CaptchaVerifier`, `TurnstileVerifier`, `FakeCaptchaVerifier` en `TestCase`, `ValidCaptcha` en las tres rutas, 500 sin secreto, 503 `CAPTCHA_UNAVAILABLE` | 7 |
| §4.3 `roles.team_id` NOT NULL + FK restrict con comprobación previa; CHECK de `users` y su inversa; `DB_CONNECTION=mysql` documentado | 2 |
| §4.4 `gesfar:export-tenant {tenant} {--output=}`: JSON por tabla, descifrado, `files/`, `age`, disco de copias `exports/`, auditoría `tenant.exported` | 8 |
| §4.4 prueba: todas las tablas con `tenant_id` (`information_schema`) y ninguna fila de otro cliente | 8 |
| §4.4 `gesfar:purge-tenants` exporta antes de purgar con `EXPORT_BEFORE_PURGE` | 8 |
| §4.5 `afterCommit()` en `BillingNotification` | ya en 6A (desviación 12) |
| §4.5 errores de Stripe → 502 `PAYMENT_PROVIDER_ERROR` / 503 `PAYMENT_PROVIDER_UNAVAILABLE` | 9 |
| §4.5 eventos fuera de orden con `subscriptions.stripe_event_at` | 9 |
| §4.7 `api.yml`: servicio MariaDB y `composer audit` (Pint, Larastan y Pest ya estaban) | 10 |
| §7 pruebas de API: 2FA, limitador por IP, CAPTCHA en las tres rutas, restricciones, exportación, Stripe, `/up`, `RouteAuditTest` | 1–9 |

## Variables de entorno nuevas (para 7B)

| Variable | Dónde | Valor en producción |
|---|---|---|
| `TRUSTED_PROXIES` | `api`, `worker`, `scheduler` | CIDR de la red Docker de Traefik (p. ej. `172.18.0.0/16`) |
| `TURNSTILE_SECRET_KEY` | `api` | clave secreta de Turnstile (staging: la suya) |
| `EXPORT_AGE_RECIPIENT` | `api`, `scheduler` | clave pública `age1…` (la privada, fuera del servidor) |
| `EXPORT_BEFORE_PURGE` | `scheduler` | `true` (por defecto ya lo es con `APP_ENV=production`) |
| `EXPORTS_DISK`, `EXPORTS_AWS_ACCESS_KEY_ID`, `EXPORTS_AWS_SECRET_ACCESS_KEY`, `EXPORTS_AWS_DEFAULT_REGION`, `EXPORTS_AWS_BUCKET` | `api`, `scheduler` | `s3`, usuario IAM de copias (solo `PutObject` en `exports/`), `eu-south-2`, bucket de copias |
| `AGE_BINARY` | `api`, `scheduler` | `age` (la imagen de la API debe llevar el binario `age`) |

La imagen de la API (7B) necesita el binario `age` y la extensión `zip` (ya prevista) para `gesfar:export-tenant`. El healthcheck usa `GET /up` (200/503, JSON).

## Autorrevisión

- **Cobertura:** cada requisito de §3.3, §3.4 y §4.1–§4.5 y la parte `api.yml` de §4.7 tiene tarea (tabla anterior); `afterCommit()` ya existía (desviación 12). Nada de web, Docker ni copias (planes 7A-2 y 7B).
- **Marcadores:** ningún «TBD», «TODO» ni paso sin código; cada paso de prueba lleva el comando y la salida esperada.
- **Consistencia de nombres:** `TwoFactorAuthenticator::{startSetup, confirm, verifyCode, useRecoveryCode, regenerateRecoveryCodes, disable, reset, generateRecoveryCodes, otpauthUrl}`, `TwoFactorPolicy::{required, hasSetupOnlyToken, SETUP_ABILITY}`, `TwoFactorChallenges::{create, attempt, LIFETIME_MINUTES, MAX_ATTEMPTS}`, `ChallengeAttempt::{ok, invalid, expired}`, `SessionIssuer::issue`, `ValidCaptcha::{FIELD, rules, messages}`, `TenantExporter::{export, TENANT_TABLES, OMITTED_COLUMNS, ENCRYPTED_COLUMNS, ARCHIVE_PREFIX}`, `TenantBillingSync::{isStaleSubscriptionEvent, rememberSubscriptionEvent}`, `Audit::SYSTEM_ACTOR`, `ACCOUNT_ROUTES` y los helpers `enableTwoFactor`, `totp`, `wrongTotp`, `captcha`, `fullTenant`, `tablesWith`, `fakeAgeEncryption` se usan con la misma firma en todas las tareas.
- **Review Focus:** las cinco líneas tienen su prueba en la tarea dueña del código (5 y 4; 3 y 5; 7; 8; 9).

---

## Contrato para la web (7A-2)

Todas las respuestas de error tienen la forma de siempre: `{"message": string, "code": string, "errors"?: {campo: string[]}}`. Fechas en ISO 8601 UTC.

### Sesión (`POST /auth/login` sin verificación, `POST /auth/two-factor`, `GET /auth/me`)

`two_factor` es nuevo y llega siempre (también al Super-administrador):

```json
{
  "data": {
    "token": "15|Xy…",
    "user": { "id": 3, "name": "Olga", "last_name": "Pérez", "email": "olga@farmacia.es", "is_superadmin": false },
    "two_factor": { "enabled": false, "required": true },
    "tenant": { "id": 1, "name": "Farmacia Centro", "status": "active" },
    "roles": ["Titular"],
    "permissions": ["…"],
    "pharmacies": [{ "id": 1, "name": "Farmacia Centro" }],
    "billing": { "status": "active", "trial_ends_at": null, "purge_scheduled_at": null, "limits": {}, "usage": {} }
  }
}
```

- `GET /auth/me` devuelve lo mismo sin `token`.
- Si `two_factor.required && !two_factor.enabled`, el `token` es **de solo configuración**: con él, toda ruta de cliente (`/account`, `/me`, `/notifications*`, `/billing*`, `/dashboard`…) y de plataforma responde **403** `{"message": "Activa la verificación en dos pasos para continuar.", "code": "TWO_FACTOR_REQUIRED"}`. Solo funcionan `GET /auth/me`, `POST /auth/logout` y `/me/two-factor*`. La web debe llevar a `/configurar-verificacion` sin montar la campana ni pedir avisos.

### Login en dos pasos

`POST /auth/login` `{email, password, device_name?}` con la verificación activada → **200**:

```json
{ "data": { "two_factor": true, "challenge": "<64 caracteres alfanuméricos>" } }
```

(sin `token` ni sesión; los errores de credenciales, `USER_DISABLED`, `TENANT_SUSPENDED` y el 429 no cambian; el limitador suma 30/min y 200/h por IP).

`POST /auth/two-factor` `{challenge, code}` (6 cifras de la app; se admiten espacios) o `{challenge, recovery_code}` (10 caracteres; se admiten minúsculas, espacios y guiones):

- **200**: la sesión completa con `token` (forma de arriba; `two_factor.enabled: true`).
- **422** `VALIDATION_FAILED` con `errors.code: ["El código no es correcto."]` o `errors.recovery_code: ["El código de recuperación no es correcto o ya se ha usado."]` (el reto sigue valiendo hasta 5 fallos); también `errors.challenge`/`errors.code`/`errors.recovery_code` si falta el cuerpo.
- **401** `{"message": "La verificación ha caducado. Vuelve a iniciar sesión.", "code": "TWO_FACTOR_CHALLENGE_EXPIRED"}`: reto inexistente, de más de 5 minutos, ya usado, con 5 fallos o anulado por un login posterior. La web vuelve al formulario de email y contraseña.
- **403** `USER_DISABLED` / `TENANT_SUSPENDED` si la cuenta dejó de estar activa entre los dos pasos.
- **429** `TOO_MANY_REQUESTS`: más de 5 intentos por minuto con el mismo reto o desde la misma IP.

### Verificación de la propia cuenta (`/me/two-factor*`)

Funcionan con el token normal y con el de solo configuración, para usuarios de cliente y Super-administrador. Limitador: 10 peticiones por minuto por usuario (429). Cuenta desactivada o cliente suspendido: 403 `USER_DISABLED`/`TENANT_SUSPENDED`.

| Petición | Respuesta correcta | Errores |
|---|---|---|
| `POST /me/two-factor` (sin cuerpo) | 200 `{"data": {"secret": "JBSWY3DPEHPK3PXP…" (32 caracteres base32), "otpauth_url": "otpauth://totp/Gesfar:olga%40farmacia.es?secret=…&issuer=Gesfar&algorithm=SHA1&digits=6&period=30"}}`. Llamarla otra vez genera un secreto nuevo (el anterior deja de valer). | 422 `INVALID_TRANSITION` «La verificación en dos pasos ya está activada.» |
| `POST /me/two-factor/confirm` `{code}` | 200 `{"data": {"recovery_codes": ["K7MXQ2RT9P", … 10], "token": string \| null}}`. Única vez que salen los códigos. `token` solo viene (no `null`) si la petición se hizo con el token de solo configuración: ese token se ha borrado y la web debe usar el nuevo (y refrescar la sesión). | 422 `VALIDATION_FAILED` `errors.code` («El código no es correcto. Comprueba que la hora del móvil es correcta y vuelve a intentarlo.»); 422 `INVALID_TRANSITION` si ya está activada o no se generó el secreto («Primero genera el código QR de la verificación en dos pasos.») |
| `POST /me/two-factor/recovery-codes` `{password}` | 200 `{"data": {"recovery_codes": [… 10]}}` (los anteriores dejan de valer) | 422 `errors.password` («La contraseña no es correcta.»); 422 `INVALID_TRANSITION` si no está activada |
| `DELETE /me/two-factor` `{password}` (cuerpo JSON) | 204 sin cuerpo | 403 `{"message": "La verificación en dos pasos es obligatoria para tu rol.", "code": "FORBIDDEN"}`; 422 `errors.password`; 422 `INVALID_TRANSITION` si no está activada |

### Restablecer la de otro usuario (ficha de usuario, solo Titular)

- `GET /users` y `GET /users/{id}` traen `two_factor_enabled: boolean` (mostrar «Restablecer verificación en dos pasos» solo si es `true` y quien mira es Titular: `roles` de la sesión contiene «Titular»).
- `DELETE /users/{id}/two-factor` → **204**. Cierra todas las sesiones del usuario.
- **403** `FORBIDDEN` con mensaje: «Solo un Titular puede restablecer la verificación en dos pasos.», «Tu propia verificación en dos pasos se gestiona desde tu perfil.» o el del techo de privilegios; **404** si no es visible o es de otro cliente; **422** `INVALID_TRANSITION` «Este usuario no tiene activada la verificación en dos pasos.».

### CAPTCHA (Turnstile)

- Campo nuevo y obligatorio `captcha_token` (string, hasta 2048) en `POST /public/signup`, `POST /public/demo-requests` y `POST /public/center-invitations/{token}` (el `GET` de la invitación no lo pide).
- Sin él: **422** `errors.captcha_token: ["Completa la comprobación de seguridad."]`. Rechazado o caducado: **422** `errors.captcha_token: ["La comprobación de seguridad ha caducado o no es válida. Vuelve a intentarlo."]`. Cloudflare no responde: **503** `{"message": "No se ha podido comprobar que no eres un robot. Inténtalo de nuevo en unos minutos.", "code": "CAPTCHA_UNAVAILABLE"}`. API sin secreto configurado: **500** `SERVER_ERROR`.
- La API solo consulta a Cloudflare si el resto del formulario es válido, pero el token es de un solo uso: tras **cualquier** respuesta de error la web debe reiniciar el widget y pedir un token nuevo.

### Facturación

`/billing/checkout`, `/billing/plan`, `/billing/portal` y `GET /billing` pueden responder **502** `{"message": "El servicio de pagos ha rechazado la operación. Inténtalo de nuevo o contacta con soporte.", "code": "PAYMENT_PROVIDER_ERROR"}` o **503** `{"message": "El servicio de pagos no responde. Inténtalo de nuevo en unos minutos.", "code": "PAYMENT_PROVIDER_UNAVAILABLE"}`. Mostrar el mensaje de la API como aviso.

### Auditoría (panel del 6C)

- Eventos nuevos (con `event_label` de la API): `user.two_factor_enabled` «Verificación en dos pasos activada», `user.two_factor_disabled` «Verificación en dos pasos desactivada», `user.two_factor_reset` «Verificación en dos pasos restablecida», `auth.two_factor_failed` «Código de verificación incorrecto» (ficha `auth`, autor «Desconocido»), `tenant.exported` «Datos del cliente exportados».
- Tipo de ficha nuevo **`tenant`** (etiqueta «Cliente», sin página que enlazar): añadirlo a las etiquetas del filtro `filter[subject_type]` de la web. Autor «Sistema» (`actor.id: null`) en `tenant.exported` y en los restablecimientos hechos por soporte.

### Códigos de error nuevos

| Código | Estado | Cuándo |
|---|---|---|
| `TWO_FACTOR_REQUIRED` | 403 | Token de solo configuración en una ruta de cliente o de plataforma |
| `TWO_FACTOR_CHALLENGE_EXPIRED` | 401 | Reto del login en dos pasos inexistente, caducado, usado o agotado |
| `CAPTCHA_UNAVAILABLE` | 503 | Cloudflare Turnstile no responde |
| `PAYMENT_PROVIDER_ERROR` | 502 | Stripe rechaza la operación |
| `PAYMENT_PROVIDER_UNAVAILABLE` | 503 | Stripe no responde o limita el uso |
