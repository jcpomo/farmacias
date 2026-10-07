# Hito 2A: Plan de implementación de suscripciones en la API

> **Para agentes que ejecuten este plan:** usad obligatoriamente la sub-skill superpowers:subagent-driven-development (recomendada) o superpowers:executing-plans para ir tarea por tarea. Los pasos usan casillas (`- [ ]`) para el seguimiento.

**Objetivo:** que la API de Gesfar soporte:
- alta autónoma con prueba de 15 días sin tarjeta;
- un plan por cantidades (farmacias, centros y trabajadores) cobrado con Stripe mediante Laravel Cashier;
- bloqueo por impago y borrado de datos a los 30 días;
- las herramientas del Super-administrador para gestionarlo.

**Arquitectura:**
- `Tenant` pasa a ser el modelo facturable de Cashier.
- **Todas las llamadas a Stripe pasan por la interfaz `BillingGateway`.** Su implementación real es `StripeBillingGateway` y en las pruebas se sustituye por `FakeBillingGateway`, así que la suite nunca toca Stripe.
- El estado de cobro (`billing_status`) vive en `tenants` y lo cambian solo dos servicios: `BillingLifecycle` (transiciones, avisos y fechas) y `TenantBillingSync` (traduce las suscripciones de Stripe que llegan por webhook).
- Las rutas de cliente quedan detrás del nuevo middleware `EnsureSubscriptionActive`, salvo las de facturación (grupo `tenant.billing`).

**Stack técnico:** Laravel 12, PHP 8.4, laravel/cashier (Stripe), Spatie Permission (teams), Pest, Larastan nivel 6.

**Especificación:** `docs/superpowers/specs/2026-10-07-gesfar-hito2-suscripciones-design.md`, que se apoya en la base `docs/superpowers/specs/2026-10-06-gesfar-fase1-design.md`. La web se planifica en `2026-10-07-hito2b-suscripciones-web.md`.

## Restricciones globales

- Se mantienen todas las reglas de CLAUDE.md:
  - `declare(strict_types=1)` en todos los archivos PHP;
  - `tenant_id` fuera de `$fillable`;
  - errores con `ApiException`;
  - listados con `ListQuery`;
  - pruebas de aislamiento;
  - commits convencionales en español con el trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- **Nunca se llama a Stripe en las pruebas.** `tests/TestCase.php` enlaza `BillingGateway` con `Tests\Support\FakeBillingGateway` en cada prueba.
- Constantes de negocio, que se leen siempre de `config('gesfar.billing.*')`:
  - `trial_days = 15`, `purge_after_days = 30`;
  - `tax_percent = 21`, `currency = 'eur'`;
  - `trial_reminder_days = [3, 0]`, `purge_reminder_days = [7, 1]`;
  - `checkout_min_trial_hours = 48`;
  - límites: farmacias 1–50, centros 0–200, trabajadores (usuarios) 1–500.
- `billing_status` solo puede valer `trialing`, `active`, `past_due`, `expired` o `complimentary` (enum `App\Enums\BillingStatus`).
- Códigos de error nuevos:
  - `SUBSCRIPTION_REQUIRED` (402);
  - `PLAN_LIMIT_REACHED` (422);
  - `PLAN_BELOW_USAGE` (422).
- **"Trabajadores"** son todos los usuarios no eliminados de la cuenta, incluido el Titular.
- Las tablas de facturación de plataforma (`subscriptions`, `subscription_items`, `stripe_events`, `tenant_consents`, `tenant_notices`, `platform_events`) **no** usan `BelongsToTenant`.
- La fuente de verdad del estado `active`, `past_due` o `expired` por cancelación son los **webhooks de Stripe**, nunca la redirección de éxito de Checkout.
- Todos los comandos desde `api/`, salvo que se indique otra cosa.

## Puntos de atención en la revisión

1. **Webhook de un cliente de Stripe desconocido** (el cliente se borró, o la cuenta de Stripe es de otro entorno). Se responde 200 sin hacer nada, nunca 500, porque si no Stripe reintentaría durante días. Lo prueba la tarea 8.
2. **Activar cuando quedan menos de 48 horas de prueba.** Stripe rechaza un `trial_end` tan cercano, así que el Checkout se crea sin prueba y se cobra ya. Lo prueba la tarea 7.
3. **Reducir el plan por debajo del uso actual.** Da 422 `PLAN_BELOW_USAGE` y el mensaje dice qué sobra. Lo prueba la tarea 7.
4. **Cuenta caducada.** Un usuario que no es Titular recibe 403 en `/billing` y 402 en el resto de rutas, y el Titular sí puede entrar en `/billing`. Lo prueba la tarea 6.
5. **Stripe entrega el mismo webhook dos veces.** Solo se procesa una vez: un único email y una única transición. Lo prueba la tarea 8.

---

### Tarea 1: Configuración de facturación, columnas, Cashier y permiso `billing.manage`

**Archivos:**
- Crear:
  - `api/config/gesfar/billing.php`, `api/app/Enums/BillingStatus.php`
  - `api/database/migrations/2026_10_07_000000_add_billing_to_tenants_table.php`
  - las migraciones de Cashier (publicadas y adaptadas)
- Modificar:
  - `api/composer.json` (laravel/cashier), `api/app/Models/Tenant.php`, `api/database/factories/TenantFactory.php`
  - `api/app/Providers/AppServiceProvider.php`, `api/app/Support/Api/ErrorCode.php`
  - `api/config/gesfar/permissions.php`, `api/.env.example`, `api/phpunit.xml`
- Test: `api/tests/Feature/Billing/TenantBillingModelTest.php`

**Interfaces:**
- Produce:
  - `enum BillingStatus: string` con `Trialing`, `Active`, `PastDue`, `Expired` y `Complimentary`.
  - Columnas nuevas en `tenants`: `billing_status`, `billing_blocked_at`, `purge_scheduled_at`, `max_pharmacies`, `max_centers`, `max_users` y `billing_email`, más las de Cashier (`stripe_id`, `pm_type`, `pm_last_four`, `trial_ends_at`).
  - En `Tenant`:
    - `billingAllowsAccess(): bool`, `hasActiveSubscription(): bool`, `stripeEmail(): ?string`, `stripeName(): ?string`;
    - `taxRates(): array`;
    - `limits(): PlanQuantities`, con la clase definida en la tarea 2. En esta tarea `limits()` todavía no existe: se añade en la tarea 2.
  - Casos nuevos de `ErrorCode`: `SubscriptionRequired`, `PlanLimitReached` y `PlanBelowUsage`.
  - Permiso `billing.manage`, solo para Titular.
  - Estados de factory: `trialing()`, `expired()`, `complimentary()` y `pastDue()`. El estado por defecto es `active`, con límites 10/10/20.

- [ ] **Paso 1: Instalar Cashier y publicar sus migraciones**

```bash
composer require laravel/cashier
php artisan vendor:publish --tag="cashier-migrations"
php artisan vendor:publish --tag="cashier-config"
```

Editar las migraciones publicadas:
1. La que añade columnas de cliente (`*_create_customer_columns.php`): cambiar `Schema::table('users', …)` por `Schema::table('tenants', …)` en `up` y en `down`. Mantener `stripe_id` (índice), `pm_type`, `pm_last_four` y `trial_ends_at`.
2. La de `subscriptions`: sustituir `$table->foreignId('user_id');` por `$table->foreignId('tenant_id')->constrained()->cascadeOnDelete();` y el índice `['user_id', 'stripe_status']` por `['tenant_id', 'stripe_status']`.
3. La de `subscription_items` se deja tal cual.

En `.env.example` y `.env` añadir:

```dotenv
STRIPE_KEY=
STRIPE_SECRET=
STRIPE_WEBHOOK_SECRET=
STRIPE_PRICE_PHARMACY=
STRIPE_PRICE_CENTER=
STRIPE_PRICE_USER=
STRIPE_TAX_RATE_ID=
STRIPE_DASHBOARD_URL=https://dashboard.stripe.com/test
CASHIER_CURRENCY=eur
CASHIER_CURRENCY_LOCALE=es_ES
```

En `phpunit.xml`, dentro de `<php>`:

```xml
<env name="STRIPE_WEBHOOK_SECRET" value="whsec_test_secret"/>
<env name="STRIPE_PRICE_PHARMACY" value="price_pharmacy"/>
<env name="STRIPE_PRICE_CENTER" value="price_center"/>
<env name="STRIPE_PRICE_USER" value="price_user"/>
<env name="STRIPE_TAX_RATE_ID" value="txr_iva21"/>
```

- [ ] **Paso 2: Escribir la prueba que falla**

`api/tests/Feature/Billing/TenantBillingModelTest.php`:

```php
<?php

declare(strict_types=1);

use App\Enums\BillingStatus;
use App\Models\Tenant;
use App\Support\Permissions\BaseRole;

it('castea el estado de cobro y las fechas', function () {
    $tenant = Tenant::factory()->trialing()->create();

    expect($tenant->billing_status)->toBe(BillingStatus::Trialing)
        ->and($tenant->trial_ends_at)->not->toBeNull()
        ->and($tenant->max_pharmacies)->toBe(10);
});

it('decide el acceso según el estado de cobro', function (string $state, bool $allowed) {
    $tenant = Tenant::factory()->{$state}()->create();

    expect($tenant->billingAllowsAccess())->toBe($allowed);
})->with([
    ['trialing', true],
    ['pastDue', true],
    ['complimentary', true],
    ['expired', false],
]);

it('un cliente activo por defecto tiene acceso', function () {
    expect(Tenant::factory()->create()->billingAllowsAccess())->toBeTrue();
});

it('usa el email de facturación o el de contacto para Stripe', function () {
    $tenant = Tenant::factory()->create(['contact_email' => 'contacto@f.es']);
    expect($tenant->stripeEmail())->toBe('contacto@f.es');

    $tenant->forceFill(['billing_email' => 'facturas@f.es'])->save();
    expect($tenant->stripeEmail())->toBe('facturas@f.es');
});

it('aplica el tipo de IVA configurado', function () {
    expect(Tenant::factory()->create()->taxRates())->toBe(['txr_iva21']);
});

it('solo el Titular tiene billing.manage', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);

    inTenant($tenant, function () use ($owner, $pharmacist) {
        expect($owner->hasPermissionTo('billing.manage'))->toBeTrue()
            ->and($pharmacist->hasPermissionTo('billing.manage'))->toBeFalse();
    });
});
```

- [ ] **Paso 3: Ejecutar la prueba y comprobar que falla**

Ejecutar: `./vendor/bin/pest tests/Feature/Billing/TenantBillingModelTest.php`
Resultado esperado: FAIL con `Call to undefined method …trialing()` o `Class "App\Enums\BillingStatus" not found`.

- [ ] **Paso 4: Implementar**

`api/config/gesfar/billing.php`:

```php
<?php

declare(strict_types=1);

return [
    'trial_days' => 15,
    'purge_after_days' => 30,
    'trial_reminder_days' => [3, 0],
    'purge_reminder_days' => [7, 1],
    'checkout_min_trial_hours' => 48,
    'currency' => 'eur',
    'tax_percent' => 21,
    'tax_rate_id' => env('STRIPE_TAX_RATE_ID'),
    'prices' => [
        'pharmacies' => env('STRIPE_PRICE_PHARMACY'),
        'centers' => env('STRIPE_PRICE_CENTER'),
        'users' => env('STRIPE_PRICE_USER'),
    ],
    'limits' => [
        'pharmacies' => ['min' => 1, 'max' => 50],
        'centers' => ['min' => 0, 'max' => 200],
        'users' => ['min' => 1, 'max' => 500],
    ],
    'stripe_dashboard_url' => rtrim((string) env('STRIPE_DASHBOARD_URL', 'https://dashboard.stripe.com/test'), '/'),
];
```

`api/app/Enums/BillingStatus.php`:

```php
<?php

declare(strict_types=1);

namespace App\Enums;

enum BillingStatus: string
{
    case Trialing = 'trialing';
    case Active = 'active';
    case PastDue = 'past_due';
    case Expired = 'expired';
    case Complimentary = 'complimentary';

    public function allowsAccess(): bool
    {
        return $this !== self::Expired;
    }
}
```

`api/database/migrations/2026_10_07_000000_add_billing_to_tenants_table.php`:

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('billing_status', 20)->default('trialing')->index()->after('status');
            $table->timestamp('billing_blocked_at')->nullable();
            $table->timestamp('purge_scheduled_at')->nullable()->index();
            $table->unsignedSmallInteger('max_pharmacies')->default(1);
            $table->unsignedSmallInteger('max_centers')->default(0);
            $table->unsignedSmallInteger('max_users')->default(1);
            $table->string('billing_email')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn(['billing_status', 'billing_blocked_at', 'purge_scheduled_at', 'max_pharmacies', 'max_centers', 'max_users', 'billing_email']);
        });
    }
};
```

En `api/app/Models/Tenant.php`:
- añadir `use Laravel\Cashier\Billable;` y el trait `use Billable;`;
- añadir al docblock `@property BillingStatus $billing_status`, `@property Carbon|null $trial_ends_at`, `@property Carbon|null $billing_blocked_at`, `@property Carbon|null $purge_scheduled_at`, `@property int $max_pharmacies`, `@property int $max_centers` y `@property int $max_users`;
- ampliar `casts()` y añadir los métodos:

```php
    protected function casts(): array
    {
        return [
            'status' => TenantStatus::class,
            'billing_status' => BillingStatus::class,
            'suspended_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'trial_ends_at' => 'datetime',
            'billing_blocked_at' => 'datetime',
            'purge_scheduled_at' => 'datetime',
            'max_pharmacies' => 'integer',
            'max_centers' => 'integer',
            'max_users' => 'integer',
        ];
    }

    public function billingAllowsAccess(): bool
    {
        return $this->billing_status->allowsAccess();
    }

    public function hasActiveSubscription(): bool
    {
        return $this->subscribed('default');
    }

    public function stripeEmail(): ?string
    {
        return $this->billing_email ?? $this->contact_email;
    }

    public function stripeName(): ?string
    {
        return $this->name;
    }

    /**
     * @return list<string>
     */
    public function taxRates(): array
    {
        $rate = config('gesfar.billing.tax_rate_id');

        return is_string($rate) && $rate !== '' ? [$rate] : [];
    }
```

Cambiar `protected $attributes` a `['status' => 'active', 'billing_status' => 'trialing']`.

En `AppServiceProvider::register()`:

```php
        \Laravel\Cashier\Cashier::useCustomerModel(\App\Models\Tenant::class);
        \Laravel\Cashier\Cashier::ignoreRoutes();
```

(Pasar los FQCN a `use` al aplicar Pint.)

En `ErrorCode` añadir:

```php
    case SubscriptionRequired = 'SUBSCRIPTION_REQUIRED';
    case PlanLimitReached = 'PLAN_LIMIT_REACHED';
    case PlanBelowUsage = 'PLAN_BELOW_USAGE';
```

En `config/gesfar/permissions.php` añadir al final el grupo:

```php
    'billing' => ['label' => 'Suscripción', 'permissions' => [
        'billing.manage' => 'Gestionar la suscripción y la facturación',
    ]],
```

(El Titular lo recibe solo, porque su rol tiene `'*'`. Los demás roles no lo incluyen.)

En `TenantFactory::definition()` añadir:

```php
            'billing_status' => BillingStatus::Active,
            'max_pharmacies' => 10,
            'max_centers' => 10,
            'max_users' => 20,
```

y los estados:

```php
    public function trialing(): static
    {
        return $this->state(['billing_status' => BillingStatus::Trialing, 'trial_ends_at' => now()->addDays(15)]);
    }

    public function pastDue(): static
    {
        return $this->state(['billing_status' => BillingStatus::PastDue]);
    }

    public function expired(): static
    {
        return $this->state([
            'billing_status' => BillingStatus::Expired,
            'trial_ends_at' => now()->subDay(),
            'billing_blocked_at' => now()->subDay(),
            'purge_scheduled_at' => now()->addDays(29),
        ]);
    }

    public function complimentary(): static
    {
        return $this->state(['billing_status' => BillingStatus::Complimentary, 'trial_ends_at' => null]);
    }
```

- [ ] **Paso 5: Migrar y ejecutar las pruebas**

Ejecutar: `php artisan migrate:fresh && composer test`
Resultado esperado: toda la suite en verde, incluidas las 6 pruebas nuevas.

Si Larastan se queja del trait `Billable` o de sus tipos, añadir las anotaciones mínimas (`@use Billable`) y documentarlo en el informe, sin añadir `ignoreErrors` globales.

- [ ] **Paso 6: Lint, análisis y commit**

```bash
composer format && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): base de facturación con Cashier en Tenant y estados de cobro

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 2: Plan, precios, calculadora, `BillingGateway` y precios públicos

**Archivos:**
- Crear:
  - `api/app/Support/Billing/PlanQuantities.php`, `api/app/Support/Billing/PriceList.php`, `api/app/Support/Billing/PlanCalculator.php`
  - `api/app/Contracts/BillingGateway.php`
  - `api/tests/Support/FakeBillingGateway.php`
  - `api/app/Http/Controllers/Public/PricingController.php`
- Modificar: `api/app/Models/Tenant.php` (`limits()`), `api/tests/TestCase.php`, `api/tests/Pest.php`, `api/routes/api.php`, `api/tests/Feature/Security/RouteAuditTest.php`
- Test: `api/tests/Unit/PlanCalculatorTest.php`, `api/tests/Feature/Billing/PricingTest.php`

**Interfaces:**
- Produce:
  - `PlanQuantities(int $pharmacies, int $centers, int $users)` con:
    - `fromArray(array): self`, `toArray(): array{pharmacies:int,centers:int,users:int}`, `get(string $resource): int`;
    - `static rules(string $prefix = ''): array` (reglas de validación según la config);
    - `const RESOURCES = ['pharmacies', 'centers', 'users']`.
  - `PriceList(int $pharmacies, int $centers, int $users, string $currency)`, con importes unitarios en céntimos y los métodos `get(string)` y `toArray()`.
  - `PlanCalculator::quote(PlanQuantities, PriceList, int $taxPercent): array`, que devuelve `{currency, lines: list<{resource, quantity, unit_amount, amount}>, subtotal, tax_percent, tax, total}`.
  - Interfaz `BillingGateway` con:
    - `prices(): PriceList`
    - `checkoutUrl(Tenant, PlanQuantities, ?CarbonInterface $trialEnd, string $successUrl, string $cancelUrl): string`
    - `changePlan(Tenant, PlanQuantities): PlanQuantities`
    - `portalUrl(Tenant, string $returnUrl): string`
    - `upcomingInvoice(Tenant): ?array{amount:int, currency:string, date:string}`
    - `cancelSubscriptions(Tenant): void`
  - `Tenant::limits(): PlanQuantities`.
  - Helper de Pest `billing(): FakeBillingGateway`.
  - `GET /api/public/pricing` → `{data: {currency, tax_percent, unit_amounts: {pharmacies, centers, users}, limits: {pharmacies:{min,max},…}}}`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Unit/PlanCalculatorTest.php`:

```php
<?php

declare(strict_types=1);

use App\Support\Billing\PlanCalculator;
use App\Support\Billing\PlanQuantities;
use App\Support\Billing\PriceList;

it('calcula líneas, subtotal, IVA redondeado y total en céntimos', function () {
    $quote = PlanCalculator::quote(new PlanQuantities(2, 2, 4), new PriceList(4900, 2900, 990, 'eur'), 21);

    expect($quote['lines'])->toBe([
        ['resource' => 'pharmacies', 'quantity' => 2, 'unit_amount' => 4900, 'amount' => 9800],
        ['resource' => 'centers', 'quantity' => 2, 'unit_amount' => 2900, 'amount' => 5800],
        ['resource' => 'users', 'quantity' => 4, 'unit_amount' => 990, 'amount' => 3960],
    ])
        ->and($quote['subtotal'])->toBe(19560)
        ->and($quote['tax'])->toBe(4108)
        ->and($quote['total'])->toBe(23668)
        ->and($quote['currency'])->toBe('eur')
        ->and($quote['tax_percent'])->toBe(21);
});

it('redondea el IVA al céntimo más cercano', function () {
    // 21 % de 1050 = 220,5 → 221
    expect(PlanCalculator::quote(new PlanQuantities(1, 0, 1), new PriceList(1000, 0, 50, 'eur'), 21)['tax'])->toBe(221);
});

it('PlanQuantities expone los recursos por nombre', function () {
    $plan = PlanQuantities::fromArray(['pharmacies' => '3', 'centers' => 0, 'users' => 5]);

    expect($plan->get('pharmacies'))->toBe(3)
        ->and($plan->toArray())->toBe(['pharmacies' => 3, 'centers' => 0, 'users' => 5]);
});
```

`api/tests/Feature/Billing/PricingTest.php`:

```php
<?php

declare(strict_types=1);

use App\Support\Billing\PriceList;
use Illuminate\Support\Facades\Cache;

it('devuelve los precios unitarios, el IVA y los límites', function () {
    billing()->prices = new PriceList(4900, 2900, 990, 'eur');

    $this->getJson('/api/public/pricing')->assertOk()->assertExactJson(['data' => [
        'currency' => 'eur',
        'tax_percent' => 21,
        'unit_amounts' => ['pharmacies' => 4900, 'centers' => 2900, 'users' => 990],
        'limits' => [
            'pharmacies' => ['min' => 1, 'max' => 50],
            'centers' => ['min' => 0, 'max' => 200],
            'users' => ['min' => 1, 'max' => 500],
        ],
    ]]);
});

it('guarda los precios en caché una hora', function () {
    $this->getJson('/api/public/pricing')->assertOk();
    $this->getJson('/api/public/pricing')->assertOk();

    expect(billing()->calls['prices'])->toBe(1);
});

it('si Stripe falla usa el último precio conocido', function () {
    $this->getJson('/api/public/pricing')->assertOk();
    Cache::forget('gesfar.pricing');
    billing()->failPrices = true;

    $this->getJson('/api/public/pricing')->assertOk()->assertJsonPath('data.unit_amounts.pharmacies', 4900);
});

it('si Stripe falla y no hay caché responde 503 con mensaje claro', function () {
    billing()->failPrices = true;

    $this->getJson('/api/public/pricing')->assertStatus(503)
        ->assertJsonPath('message', 'Los precios no están disponibles en este momento. Inténtalo de nuevo más tarde.');
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Unit/PlanCalculatorTest.php tests/Feature/Billing/PricingTest.php`
Resultado esperado: FAIL con `Class "App\Support\Billing\PlanCalculator" not found`.

- [ ] **Paso 3: Implementar**

`api/app/Support/Billing/PlanQuantities.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Billing;

use InvalidArgumentException;

final class PlanQuantities
{
    public const RESOURCES = ['pharmacies', 'centers', 'users'];

    public function __construct(
        public readonly int $pharmacies,
        public readonly int $centers,
        public readonly int $users,
    ) {}

    /**
     * @param  array<string, mixed>  $values
     */
    public static function fromArray(array $values): self
    {
        return new self((int) $values['pharmacies'], (int) $values['centers'], (int) $values['users']);
    }

    /**
     * @return array{pharmacies: int, centers: int, users: int}
     */
    public function toArray(): array
    {
        return ['pharmacies' => $this->pharmacies, 'centers' => $this->centers, 'users' => $this->users];
    }

    public function get(string $resource): int
    {
        return match ($resource) {
            'pharmacies' => $this->pharmacies,
            'centers' => $this->centers,
            'users' => $this->users,
            default => throw new InvalidArgumentException("Recurso de plan desconocido: {$resource}"),
        };
    }

    /**
     * @return array<string, list<string>>
     */
    public static function rules(string $prefix = ''): array
    {
        $rules = [];

        foreach (self::RESOURCES as $resource) {
            $limits = config("gesfar.billing.limits.{$resource}");
            $rules[$prefix.$resource] = ['required', 'integer', 'min:'.$limits['min'], 'max:'.$limits['max']];
        }

        return $rules;
    }
}
```

`api/app/Support/Billing/PriceList.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Billing;

final class PriceList
{
    public function __construct(
        public readonly int $pharmacies,
        public readonly int $centers,
        public readonly int $users,
        public readonly string $currency,
    ) {}

    public function get(string $resource): int
    {
        return (new PlanQuantities($this->pharmacies, $this->centers, $this->users))->get($resource);
    }

    /**
     * @return array{pharmacies: int, centers: int, users: int}
     */
    public function toArray(): array
    {
        return ['pharmacies' => $this->pharmacies, 'centers' => $this->centers, 'users' => $this->users];
    }
}
```

`api/app/Support/Billing/PlanCalculator.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Billing;

final class PlanCalculator
{
    /**
     * Importes en céntimos. Es informativo: el importe real lo calcula Stripe.
     *
     * @return array{currency: string, lines: list<array{resource: string, quantity: int, unit_amount: int, amount: int}>, subtotal: int, tax_percent: int, tax: int, total: int}
     */
    public static function quote(PlanQuantities $plan, PriceList $prices, int $taxPercent): array
    {
        $lines = [];
        $subtotal = 0;

        foreach (PlanQuantities::RESOURCES as $resource) {
            $amount = $plan->get($resource) * $prices->get($resource);
            $lines[] = ['resource' => $resource, 'quantity' => $plan->get($resource), 'unit_amount' => $prices->get($resource), 'amount' => $amount];
            $subtotal += $amount;
        }

        $tax = intdiv($subtotal * $taxPercent + 50, 100);

        return [
            'currency' => $prices->currency,
            'lines' => $lines,
            'subtotal' => $subtotal,
            'tax_percent' => $taxPercent,
            'tax' => $tax,
            'total' => $subtotal + $tax,
        ];
    }
}
```

`api/app/Contracts/BillingGateway.php`:

```php
<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\Tenant;
use App\Support\Billing\PlanQuantities;
use App\Support\Billing\PriceList;
use Carbon\CarbonInterface;

/**
 * Única puerta a Stripe. En las pruebas se sustituye por Tests\Support\FakeBillingGateway.
 */
interface BillingGateway
{
    public function prices(): PriceList;

    public function checkoutUrl(Tenant $tenant, PlanQuantities $plan, ?CarbonInterface $trialEnd, string $successUrl, string $cancelUrl): string;

    /**
     * Cambia las cantidades de la suscripción y devuelve las que confirma Stripe.
     */
    public function changePlan(Tenant $tenant, PlanQuantities $plan): PlanQuantities;

    public function portalUrl(Tenant $tenant, string $returnUrl): string;

    /**
     * @return array{amount: int, currency: string, date: string}|null
     */
    public function upcomingInvoice(Tenant $tenant): ?array;

    public function cancelSubscriptions(Tenant $tenant): void;
}
```

`api/tests/Support/FakeBillingGateway.php`:

```php
<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\BillingGateway;
use App\Models\Tenant;
use App\Support\Billing\PlanQuantities;
use App\Support\Billing\PriceList;
use Carbon\CarbonInterface;
use RuntimeException;

// No es final: algunas pruebas la extienden para simular fallos de Stripe.
class FakeBillingGateway implements BillingGateway
{
    public PriceList $prices;

    public bool $failPrices = false;

    /** @var array<string, int> */
    public array $calls = ['prices' => 0, 'checkout' => 0, 'changePlan' => 0, 'portal' => 0, 'cancel' => 0];

    /** @var list<array{tenant_id: int, plan: array<string, int>, trial_end: ?string, success: string, cancel: string}> */
    public array $checkouts = [];

    /** @var list<int> */
    public array $cancelledTenants = [];

    public ?array $upcoming = null;

    public function __construct()
    {
        $this->prices = new PriceList(4900, 2900, 990, 'eur');
    }

    public function prices(): PriceList
    {
        $this->calls['prices']++;

        if ($this->failPrices) {
            throw new RuntimeException('Stripe no disponible');
        }

        return $this->prices;
    }

    public function checkoutUrl(Tenant $tenant, PlanQuantities $plan, ?CarbonInterface $trialEnd, string $successUrl, string $cancelUrl): string
    {
        $this->calls['checkout']++;
        $this->checkouts[] = [
            'tenant_id' => $tenant->id,
            'plan' => $plan->toArray(),
            'trial_end' => $trialEnd?->toIso8601String(),
            'success' => $successUrl,
            'cancel' => $cancelUrl,
        ];

        return 'https://checkout.stripe.test/session/'.$tenant->id;
    }

    public function changePlan(Tenant $tenant, PlanQuantities $plan): PlanQuantities
    {
        $this->calls['changePlan']++;

        return $plan;
    }

    public function portalUrl(Tenant $tenant, string $returnUrl): string
    {
        $this->calls['portal']++;

        return 'https://billing.stripe.test/portal/'.$tenant->id;
    }

    public function upcomingInvoice(Tenant $tenant): ?array
    {
        return $this->upcoming;
    }

    public function cancelSubscriptions(Tenant $tenant): void
    {
        $this->calls['cancel']++;
        $this->cancelledTenants[] = $tenant->id;
    }
}
```

En `Tenant` añadir:

```php
    public function limits(): PlanQuantities
    {
        return new PlanQuantities($this->max_pharmacies, $this->max_centers, $this->max_users);
    }
```

En `tests/TestCase.php`, dentro de `setUp()` y después de `parent::setUp()`:

```php
        $this->app->instance(\App\Contracts\BillingGateway::class, new \Tests\Support\FakeBillingGateway());
```

En `tests/Pest.php` añadir:

```php
function billing(): \Tests\Support\FakeBillingGateway
{
    /** @var \Tests\Support\FakeBillingGateway */
    return app(\App\Contracts\BillingGateway::class);
}
```

`api/app/Http/Controllers/Public/PricingController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Contracts\BillingGateway;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Support\Api\ErrorCode;
use App\Support\Billing\PriceList;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Throwable;

class PricingController extends Controller
{
    public function __invoke(BillingGateway $gateway): JsonResponse
    {
        $prices = $this->prices($gateway);

        return response()->json(['data' => [
            'currency' => $prices->currency,
            'tax_percent' => (int) config('gesfar.billing.tax_percent'),
            'unit_amounts' => $prices->toArray(),
            'limits' => config('gesfar.billing.limits'),
        ]]);
    }

    private function prices(BillingGateway $gateway): PriceList
    {
        $cached = Cache::get('gesfar.pricing');
        if ($cached instanceof PriceList) {
            return $cached;
        }

        try {
            $prices = $gateway->prices();
            Cache::put('gesfar.pricing', $prices, 3600);
            Cache::forever('gesfar.pricing.last', $prices);

            return $prices;
        } catch (Throwable $e) {
            report($e);
            $last = Cache::get('gesfar.pricing.last');

            if ($last instanceof PriceList) {
                return $last;
            }

            throw new ApiException(ErrorCode::HttpError, 'Los precios no están disponibles en este momento. Inténtalo de nuevo más tarde.', 503);
        }
    }
}
```

En `routes/api.php`, junto a la ruta pública de demo:

```php
Route::get('/public/pricing', \App\Http\Controllers\Public\PricingController::class)->middleware('throttle:60,1');
```

En `RouteAuditTest.php`, añadir `'api/public/pricing'` a `PUBLIC_API_ROUTES`.

**Nota:** cada prueba tiene una caché `array` nueva, así que los tests de precios no se contaminan entre sí.

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `composer test`
Resultado esperado: toda la suite en verde.

- [ ] **Paso 5: Lint, análisis y commit**

```bash
composer format && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): plan por cantidades, calculadora, BillingGateway y precios públicos

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 3: Uso y límites del plan (`PlanUsage`, `PlanLimits`)

**Archivos:**
- Crear: `api/app/Support/Billing/PlanUsage.php`, `api/app/Support/Billing/PlanLimits.php`
- Modificar: `api/app/Providers/AppServiceProvider.php` (registro de contadores)
- Test: `api/tests/Feature/Billing/PlanLimitsTest.php`

**Interfaces:**
- Consume: `PlanQuantities`, `Tenant::limits()`, `TenantContext`, `Pharmacy` y `User::inCurrentTenant()`.
- Produce:
  - `PlanUsage::registerCounter(string $resource, Closure(): int $counter): void`, que es estático. Se ejecuta dentro del contexto del cliente. Los recursos sin contador cuentan 0.
  - `PlanUsage->for(Tenant): PlanQuantities`.
  - `PlanLimits->assertCanAdd(Tenant, string $resource, int $count = 1): void`, que lanza 422 `PLAN_LIMIT_REACHED`.
  - `PlanLimits->assertFits(Tenant, PlanQuantities): void`, que lanza 422 `PLAN_BELOW_USAGE`.
  - El hito 4 registrará el contador de `centers`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Billing/PlanLimitsTest.php`:

```php
<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Models\Pharmacy;
use App\Models\User;
use App\Support\Billing\PlanLimits;
use App\Support\Billing\PlanQuantities;
use App\Support\Billing\PlanUsage;
use App\Support\Permissions\BaseRole;

it('cuenta farmacias y usuarios no eliminados del cliente, y 0 centros sin contador', function () {
    $tenant = makeTenant();
    makeTenantUser($tenant, role: BaseRole::OWNER);
    makeTenantUser($tenant)->delete();
    inTenant($tenant, fn () => Pharmacy::factory()->count(2)->create());
    $other = makeTenant();
    makeTenantUser($other);
    inTenant($other, fn () => Pharmacy::factory()->create());

    expect(app(PlanUsage::class)->for($tenant)->toArray())->toBe(['pharmacies' => 2, 'centers' => 0, 'users' => 1]);
});

it('permite añadir mientras quede margen y bloquea al llegar al límite', function () {
    $tenant = makeTenant(['max_pharmacies' => 2]);
    inTenant($tenant, fn () => Pharmacy::factory()->create());
    $limits = app(PlanLimits::class);

    $limits->assertCanAdd($tenant, 'pharmacies');
    inTenant($tenant, fn () => Pharmacy::factory()->create());

    expect(fn () => $limits->assertCanAdd($tenant, 'pharmacies'))
        ->toThrow(fn (ApiException $e) => expect($e->errorCode->value)->toBe('PLAN_LIMIT_REACHED')
            ->and($e->status)->toBe(422)
            ->and($e->getMessage())->toBe('Has alcanzado el máximo de farmacias de tu plan. Amplía tu plan en Mi suscripción.'));
});

it('rechaza un plan por debajo del uso y explica qué sobra', function () {
    $tenant = makeTenant();
    User::factory()->for($tenant)->count(3)->create();
    inTenant($tenant, fn () => Pharmacy::factory()->count(2)->create());

    expect(fn () => app(PlanLimits::class)->assertFits($tenant, new PlanQuantities(1, 0, 2)))
        ->toThrow(fn (ApiException $e) => expect($e->errorCode->value)->toBe('PLAN_BELOW_USAGE')
            ->and($e->getMessage())->toBe('Tu uso actual supera el plan elegido: tienes 2 farmacias (máximo 1) y 3 trabajadores (máximo 2). Elimina lo que sobre antes de reducir el plan.'));
});

it('usa los contadores registrados', function () {
    PlanUsage::registerCounter('centers', fn (): int => 7);
    $tenant = makeTenant();

    expect(app(PlanUsage::class)->for($tenant)->centers)->toBe(7);

    PlanUsage::registerCounter('centers', fn (): int => 0);
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Billing/PlanLimitsTest.php`
Resultado esperado: FAIL con `Class "App\Support\Billing\PlanUsage" not found`.

- [ ] **Paso 3: Implementar**

`api/app/Support/Billing/PlanUsage.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Closure;

final class PlanUsage
{
    /** @var array<string, Closure(): int> */
    private static array $counters = [];

    public function __construct(private readonly TenantContext $context) {}

    /**
     * Cada módulo registra cómo se cuenta su recurso. El contador se ejecuta dentro del contexto del cliente.
     *
     * @param  Closure(): int  $counter
     */
    public static function registerCounter(string $resource, Closure $counter): void
    {
        self::$counters[$resource] = $counter;
    }

    public function for(Tenant $tenant): PlanQuantities
    {
        return $this->context->runAs($tenant, function (): PlanQuantities {
            $count = fn (string $resource): int => isset(self::$counters[$resource]) ? (self::$counters[$resource])() : 0;

            return new PlanQuantities($count('pharmacies'), $count('centers'), $count('users'));
        });
    }
}
```

`api/app/Support/Billing/PlanLimits.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Exceptions\ApiException;
use App\Models\Tenant;
use App\Support\Api\ErrorCode;

final class PlanLimits
{
    private const LABELS = ['pharmacies' => 'farmacias', 'centers' => 'centros', 'users' => 'trabajadores'];

    public function __construct(private readonly PlanUsage $usage) {}

    public function assertCanAdd(Tenant $tenant, string $resource, int $count = 1): void
    {
        if ($this->usage->for($tenant)->get($resource) + $count > $tenant->limits()->get($resource)) {
            throw new ApiException(
                ErrorCode::PlanLimitReached,
                'Has alcanzado el máximo de '.self::LABELS[$resource].' de tu plan. Amplía tu plan en Mi suscripción.',
                422,
            );
        }
    }

    public function assertFits(Tenant $tenant, PlanQuantities $plan): void
    {
        $usage = $this->usage->for($tenant);
        $excess = [];

        foreach (PlanQuantities::RESOURCES as $resource) {
            if ($usage->get($resource) > $plan->get($resource)) {
                $excess[] = sprintf('tienes %d %s (máximo %d)', $usage->get($resource), self::LABELS[$resource], $plan->get($resource));
            }
        }

        if ($excess !== []) {
            $last = array_pop($excess);
            $list = $excess === [] ? $last : implode(', ', $excess).' y '.$last;

            throw new ApiException(
                ErrorCode::PlanBelowUsage,
                "Tu uso actual supera el plan elegido: {$list}. Elimina lo que sobre antes de reducir el plan.",
                422,
            );
        }
    }
}
```

En `AppServiceProvider::boot()`:

```php
        PlanUsage::registerCounter('pharmacies', fn (): int => Pharmacy::query()->count());
        PlanUsage::registerCounter('users', fn (): int => User::query()->inCurrentTenant()->count());
```

(Los `use` van arriba. `User::inCurrentTenant()` ya excluye los eliminados por `SoftDeletes`.)

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `composer test`
Resultado esperado: toda la suite en verde.

- [ ] **Paso 5: Lint, análisis y commit**

```bash
composer format && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): uso y límites del plan por cliente

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 4: El alta incluye el plan y el tipo (prueba o cortesía), y la plataforma muestra el estado de cobro

**Archivos:**
- Modificar:
  - `api/app/Services/Platform/TenantProvisioningService.php`, `api/app/Http/Requests/Platform/StoreTenantRequest.php`
  - `api/app/Http/Controllers/Platform/TenantController.php`, `api/app/Http/Resources/Platform/TenantResource.php`
  - `api/database/seeders/LocalDemoSeeder.php`, `api/tests/Feature/Platform/TenantsTest.php`
- Test: `api/tests/Feature/Platform/TenantsTest.php` (pruebas nuevas y payload actualizado)

**Interfaces:**
- Consume: `BillingStatus`, `PlanQuantities` y `config('gesfar.billing.trial_days')`.
- Produce:
  - `TenantProvisioningService::provision(array $data)`, donde ahora `$data` incluye además `'plan' => array{pharmacies,centers,users}` y `'mode' => 'trial'|'complimentary'`.
  - `POST /platform/tenants` acepta `plan.{pharmacies,centers,users}` y `billing_mode` (`trial|complimentary`), ambos obligatorios.
  - `TenantResource` añade `billing_status`, `trial_ends_at`, `billing_blocked_at`, `purge_scheduled_at`, `limits: {pharmacies, centers, users}`, `has_stripe_customer` y `stripe_customer_url`.
  - `GET /platform/tenants?filter[billing_status]=` y `sort` admite `trial_ends_at`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

En `tests/Feature/Platform/TenantsTest.php`, actualizar `tenantPayload()` para que incluya:

```php
        'plan' => ['pharmacies' => 2, 'centers' => 2, 'users' => 4],
        'billing_mode' => 'trial',
```

y añadir estas pruebas:

```php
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
```

(Añadir `use App\Models\Tenant;` arriba si no está.)

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Platform/TenantsTest.php`
Resultado esperado: FAIL en las 4 pruebas nuevas (`billing_status` ausente o la validación no existe).

- [ ] **Paso 3: Implementar**

En `StoreTenantRequest::rules()` añadir:

```php
            ...PlanQuantities::rules('plan.'),
            'billing_mode' => ['required', 'in:trial,complimentary'],
```

(Con `use App\Support\Billing\PlanQuantities;`.)

En `TenantController::store()`, antes de llamar a `provision`:

```php
        $validated = $request->validated();
        $data = [
            'tenant' => $validated['tenant'],
            'pharmacy' => $validated['pharmacy'],
            'owner' => $validated['owner'],
            'plan' => $validated['plan'],
            'mode' => $validated['billing_mode'],
            'demo_request_id' => $validated['demo_request_id'] ?? null,
        ];
        $tenant = $provisioning->provision($data);
```

En `TenantController::index()`:
- añadir `$billingStatus = ListQuery::filter($request, 'billing_status');` y `->when($billingStatus !== null, fn (Builder $q) => $q->where('billing_status', $billingStatus))`;
- en `applySort`, añadir `'trial_ends_at'` a la lista permitida.

En `TenantProvisioningService::provision()`:
- actualizar el docblock del array con las claves `plan` y `mode`;
- sustituir la creación del tenant por:

```php
            $plan = PlanQuantities::fromArray($data['plan']);
            $complimentary = $data['mode'] === 'complimentary';

            $tenant = new Tenant($data['tenant']);
            $tenant->status = TenantStatus::Active;
            $tenant->forceFill([
                'billing_status' => $complimentary ? BillingStatus::Complimentary : BillingStatus::Trialing,
                'trial_ends_at' => $complimentary ? null : now()->addDays((int) config('gesfar.billing.trial_days')),
                'max_pharmacies' => $plan->pharmacies,
                'max_centers' => $plan->centers,
                'max_users' => $plan->users,
            ]);
            $tenant->save();
```

En `TenantResource::toArray()` añadir:

```php
            'billing_status' => $this->billing_status->value,
            'trial_ends_at' => $this->trial_ends_at?->toIso8601String(),
            'billing_blocked_at' => $this->billing_blocked_at?->toIso8601String(),
            'purge_scheduled_at' => $this->purge_scheduled_at?->toIso8601String(),
            'limits' => $this->limits()->toArray(),
            'has_stripe_customer' => $this->stripe_id !== null,
            'stripe_customer_url' => $this->stripe_id !== null ? config('gesfar.billing.stripe_dashboard_url').'/customers/'.$this->stripe_id : null,
```

En `LocalDemoSeeder`, añadir al array de `provision`:

```php
            'plan' => ['pharmacies' => 2, 'centers' => 2, 'users' => 5],
            'mode' => 'trial',
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `composer test`
Resultado esperado: toda la suite en verde, incluidas las pruebas anteriores de `TenantsTest` con el payload nuevo.

- [ ] **Paso 5: Lint, análisis y commit**

```bash
composer format && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): alta de clientes con plan y tipo (prueba o cortesía) y estado de cobro en la plataforma

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 5: Alta autónoma pública (`POST /public/signup`)

**Archivos:**
- Crear:
  - `api/database/migrations/2026_10_07_000100_create_tenant_consents_table.php`, `api/app/Models/TenantConsent.php`
  - `api/app/Http/Requests/Public/SignupRequest.php`, `api/app/Http/Controllers/Public/SignupController.php`
- Modificar: `api/routes/api.php`, `api/app/Providers/AppServiceProvider.php` (rate limiter `signup`), `api/tests/Feature/Security/RouteAuditTest.php`
- Test: `api/tests/Feature/Billing/SignupTest.php`

**Interfaces:**
- Consume: `TenantProvisioningService::provision()` (tarea 4) y `PlanQuantities::rules()`.
- Produce:
  - `POST /api/public/signup`, con cuerpo:
    ```
    {plan:{pharmacies,centers,users},
     tenant:{name, cif?},
     pharmacy:{name, province?, phone?},
     owner:{name, last_name?, email},
     accept_terms, accept_privacy, website?}
    ```
    Responde 201 `{data:{message}}`.
  - Rate limiter `signup`: 3 por minuto y 10 por hora, por IP.
  - Tabla `tenant_consents`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Billing/SignupTest.php`:

```php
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
    User::factory()->create(['email' => 'ana@farmaciasol.es']);

    $this->postJson('/api/public/signup', signupPayload(['owner' => ['email' => ' ANA@FarmaciaSol.es']]))
        ->assertStatus(422)
        ->assertJsonPath('errors.owner\.email.0', 'Ya existe una cuenta de Gesfar con este email. Inicia sesión o recupera tu contraseña. Si trabajabas para otra farmacia, pídele que te elimine.');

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
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Billing/SignupTest.php`
Resultado esperado: FAIL con 404 en `/api/public/signup`.

- [ ] **Paso 3: Implementar**

Migración `2026_10_07_000100_create_tenant_consents_table.php`:

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->timestamp('terms_accepted_at');
            $table->timestamp('privacy_accepted_at');
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_consents');
    }
};
```

`api/app/Models/TenantConsent.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Tabla de plataforma: consentimiento del alta autónoma (sin scope de cliente).
 */
class TenantConsent extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['terms_accepted_at' => 'datetime', 'privacy_accepted_at' => 'datetime'];
    }
}
```

`api/app/Http/Requests/Public/SignupRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Public;

use App\Support\Billing\PlanQuantities;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SignupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $owner = $this->input('owner');
        if (is_array($owner) && is_string($owner['email'] ?? null)) {
            $owner['email'] = Str::lower(trim($owner['email']));
            $this->merge(['owner' => $owner]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...PlanQuantities::rules('plan.'),
            'tenant.name' => ['required', 'string', 'max:255'],
            'tenant.cif' => ['nullable', 'string', 'max:20'],
            'pharmacy.name' => ['required', 'string', 'max:255'],
            'pharmacy.province' => ['nullable', 'string', 'max:100'],
            'pharmacy.phone' => ['nullable', 'string', 'max:30'],
            'owner.name' => ['required', 'string', 'max:255'],
            'owner.last_name' => ['nullable', 'string', 'max:255'],
            'owner.email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            'accept_terms' => ['accepted'],
            'accept_privacy' => ['accepted'],
            'website' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'owner.email.unique' => 'Ya existe una cuenta de Gesfar con este email. Inicia sesión o recupera tu contraseña. Si trabajabas para otra farmacia, pídele que te elimine.',
        ];
    }
}
```

`api/app/Http/Controllers/Public/SignupController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Http\Requests\Public\SignupRequest;
use App\Models\TenantConsent;
use App\Services\Platform\TenantProvisioningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SignupController extends Controller
{
    private const MESSAGE = 'Cuenta creada. Revisa tu email para crear tu contraseña y empezar tu prueba de 15 días.';

    public function store(SignupRequest $request, TenantProvisioningService $provisioning): JsonResponse
    {
        if (filled($request->input('website'))) {
            return response()->json(['data' => ['message' => self::MESSAGE]], 201);
        }

        $v = $request->validated();

        DB::transaction(function () use ($v, $request, $provisioning): void {
            $tenant = $provisioning->provision([
                'tenant' => [
                    'name' => $v['tenant']['name'],
                    'cif' => $v['tenant']['cif'] ?? null,
                    'contact_email' => $v['owner']['email'],
                    'contact_phone' => $v['pharmacy']['phone'] ?? null,
                ],
                'pharmacy' => $v['pharmacy'],
                'owner' => $v['owner'],
                'plan' => $v['plan'],
                'mode' => 'trial',
            ]);

            TenantConsent::query()->create([
                'tenant_id' => $tenant->id,
                'terms_accepted_at' => now(),
                'privacy_accepted_at' => now(),
                'ip' => $request->ip(),
                'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
            ]);
        });

        return response()->json(['data' => ['message' => self::MESSAGE]], 201);
    }
}
```

**Nota:** `SetPasswordNotification` usa `afterCommit()`, así que el email sale cuando se confirma la transacción exterior.

Rate limiter en `AppServiceProvider::boot()`:

```php
        RateLimiter::for('signup', fn (Request $request) => [
            Limit::perMinute(3)->by('signup-min|'.$request->ip()),
            Limit::perHour(10)->by('signup-hour|'.$request->ip()),
        ]);
```

Ruta, junto a las públicas:

```php
Route::post('/public/signup', [\App\Http\Controllers\Public\SignupController::class, 'store'])->middleware('throttle:signup');
```

En `RouteAuditTest.php` añadir `'api/public/signup'` a `PUBLIC_API_ROUTES`.

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `php artisan migrate && composer test`
Resultado esperado: toda la suite en verde.

- [ ] **Paso 5: Lint, análisis y commit**

```bash
composer format && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): alta autónoma pública con prueba de 15 días y consentimiento

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 6: Acceso según la suscripción, sesión con el bloque de facturación y `GET /billing`

**Archivos:**
- Crear:
  - `api/app/Http/Middleware/EnsureSubscriptionActive.php`
  - `api/app/Services/Billing/BillingSummary.php`
  - `api/app/Http/Requests/Billing/ManageBillingRequest.php`, `api/app/Http/Controllers/Billing/BillingController.php`
- Modificar:
  - `api/bootstrap/app.php` (grupos `tenant` y `tenant.billing`, prioridad)
  - `api/app/Services/Auth/SessionPayload.php`, `api/routes/api.php`
  - `api/tests/Feature/Security/RouteAuditTest.php`, `api/tests/Feature/Auth/LoginTest.php`
- Test: `api/tests/Feature/Billing/SubscriptionAccessTest.php`

**Interfaces:**
- Consume: `Tenant::billingAllowsAccess()`, `PlanUsage`, `BillingGateway::upcomingInvoice()` y `Tenant::hasActiveSubscription()`.
- Produce:
  - El grupo de middleware `tenant` pasa a ser ResolveTenant → EnsureTenantActive → **EnsureSubscriptionActive**.
  - Grupo nuevo `tenant.billing`: ResolveTenant → EnsureTenantActive.
  - `ManageBillingRequest` (FormRequest con `authorize(): $this->user()->can('billing.manage')`).
  - `GET /api/billing`, que devuelve:
    ```
    {data:{
      status, trial_ends_at, billing_blocked_at, purge_scheduled_at,
      limits, usage, has_subscription,
      card:{brand,last4}|null,
      upcoming_invoice:{amount,currency,date}|null
    }}
    ```
  - `BillingSummary->for(Tenant): array`.
  - `SessionPayload` añade `billing: {status, trial_ends_at, purge_scheduled_at, limits}` (o `null` para la plataforma).

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Billing/SubscriptionAccessTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Support\Permissions\BaseRole;
use Laravel\Sanctum\Sanctum;

it('una cuenta caducada puede iniciar sesión y ve su estado de cobro', function () {
    $tenant = makeTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->addDays(20)]);
    makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['email' => 'ana@f.es', 'password' => 'Clave1234']);

    $this->postJson('/api/auth/login', ['email' => 'ana@f.es', 'password' => 'Clave1234'])->assertOk()
        ->assertJsonPath('data.billing.status', 'expired')
        ->assertJsonPath('data.billing.limits', ['pharmacies' => 10, 'centers' => 10, 'users' => 20])
        ->assertJsonStructure(['data' => ['billing' => ['status', 'trial_ends_at', 'purge_scheduled_at', 'limits']]]);
});

it('una cuenta caducada recibe 402 en las rutas de cliente, pero el Titular entra en facturación', function () {
    $tenant = makeTenant(['billing_status' => 'expired']);
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::OWNER));

    $this->getJson('/api/account')->assertStatus(402)
        ->assertExactJson(['message' => 'La suscripción de tu farmacia no está activa. El titular puede activarla en Mi suscripción.', 'code' => 'SUBSCRIPTION_REQUIRED']);
    $this->getJson('/api/billing')->assertOk()->assertJsonPath('data.status', 'expired');
});

it('un usuario que no es Titular no puede ver la facturación', function () {
    $tenant = makeTenant(['billing_status' => 'expired']);
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::PHARMACIST));

    $this->getJson('/api/billing')->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
    $this->getJson('/api/account')->assertStatus(402);
});

it('prueba, impago con reintentos y cortesía tienen acceso normal', function (string $status) {
    $tenant = makeTenant(['billing_status' => $status]);
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::OWNER));

    $this->getJson('/api/account')->assertOk();
})->with(['trialing', 'past_due', 'complimentary', 'active']);

it('el resumen de facturación incluye límites, uso, tarjeta y próxima factura', function () {
    $tenant = makeTenant(['max_pharmacies' => 3]);
    $tenant->forceFill(['stripe_id' => 'cus_1', 'pm_type' => 'visa', 'pm_last_four' => '4242'])->save();
    inTenant($tenant, fn () => Pharmacy::factory()->count(2)->create());
    $tenant->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_1', 'stripe_status' => 'active']);
    billing()->upcoming = ['amount' => 23668, 'currency' => 'eur', 'date' => '2026-11-07T00:00:00+00:00'];
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::OWNER));

    $this->getJson('/api/billing')->assertOk()
        ->assertJsonPath('data.limits.pharmacies', 3)
        ->assertJsonPath('data.usage.pharmacies', 2)
        ->assertJsonPath('data.usage.users', 1)
        ->assertJsonPath('data.has_subscription', true)
        ->assertJsonPath('data.card', ['brand' => 'visa', 'last4' => '4242'])
        ->assertJsonPath('data.upcoming_invoice.amount', 23668);
});

it('un Titular solo ve la facturación de su propio cliente', function () {
    $a = makeTenant(['max_pharmacies' => 2]);
    $b = makeTenant(['max_pharmacies' => 9]);
    Sanctum::actingAs(makeTenantUser($a, role: BaseRole::OWNER));

    $this->getJson('/api/billing')->assertOk()->assertJsonPath('data.limits.pharmacies', 2);
});
```

**Nota:** la columna del tipo de suscripción en Cashier 15 se llama `type`. Si la versión instalada usa `name`, hay que ajustar la prueba y documentarlo.

En `RouteAuditTest.php`:
- la prueba "las rutas de plataforma usan platform…" pasa a esperar `'tenant.billing'` para las URIs que empiezan por `api/billing` y `'tenant'` para el resto;
- en la prueba de orden, el `match` reconoce también `in_array('tenant.billing', $declared, true) => ResolveTenant::class`;
- la comprobación extra sobre `EnsureTenantActive` se mantiene;
- añadir que, cuando el grupo es `tenant`, `EnsureSubscriptionActive` aparece antes de `SubstituteBindings`.

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Billing/SubscriptionAccessTest.php tests/Feature/Security/RouteAuditTest.php`
Resultado esperado: FAIL (`/api/account` responde 200 con la cuenta caducada y `/api/billing` da 404).

- [ ] **Paso 3: Implementar**

`api/app/Http/Middleware/EnsureSubscriptionActive.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Support\Api\ErrorCode;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSubscriptionActive
{
    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->context->tenant()->billingAllowsAccess()) {
            throw new ApiException(
                ErrorCode::SubscriptionRequired,
                'La suscripción de tu farmacia no está activa. El titular puede activarla en Mi suscripción.',
                402,
            );
        }

        return $next($request);
    }
}
```

En `bootstrap/app.php`, dentro de `withMiddleware`:

```php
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
        $middleware->prependToPriorityList(SubstituteBindings::class, ResolveTenant::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureTenantActive::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureSubscriptionActive::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsurePlatformAdmin::class);
```

`api/app/Services/Billing/BillingSummary.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\BillingGateway;
use App\Models\Tenant;
use App\Support\Billing\PlanUsage;
use Throwable;

final class BillingSummary
{
    public function __construct(
        private readonly PlanUsage $usage,
        private readonly BillingGateway $gateway,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(Tenant $tenant): array
    {
        $hasSubscription = $tenant->hasActiveSubscription();

        return [
            'status' => $tenant->billing_status->value,
            'trial_ends_at' => $tenant->trial_ends_at?->toIso8601String(),
            'billing_blocked_at' => $tenant->billing_blocked_at?->toIso8601String(),
            'purge_scheduled_at' => $tenant->purge_scheduled_at?->toIso8601String(),
            'limits' => $tenant->limits()->toArray(),
            'usage' => $this->usage->for($tenant)->toArray(),
            'has_subscription' => $hasSubscription,
            'card' => $tenant->pm_last_four !== null ? ['brand' => $tenant->pm_type, 'last4' => $tenant->pm_last_four] : null,
            'upcoming_invoice' => $hasSubscription ? $this->upcoming($tenant) : null,
        ];
    }

    /**
     * @return array{amount: int, currency: string, date: string}|null
     */
    private function upcoming(Tenant $tenant): ?array
    {
        try {
            return $this->gateway->upcomingInvoice($tenant);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
```

`api/app/Http/Requests/Billing/ManageBillingRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;

class ManageBillingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('billing.manage');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
```

`api/app/Http/Controllers/Billing/BillingController.php`, con solo `show` en esta tarea (la tarea 7 añade el resto):

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\ManageBillingRequest;
use App\Services\Billing\BillingSummary;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;

class BillingController extends Controller
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly BillingSummary $summary,
    ) {}

    public function show(ManageBillingRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->summary->for($this->context->tenant())]);
    }
}
```

Rutas:

```php
Route::middleware(['auth:sanctum', 'tenant.billing'])->prefix('billing')->group(function (): void {
    Route::get('/', [\App\Http\Controllers\Billing\BillingController::class, 'show']);
});
```

En `SessionPayload::for()`:
- para la plataforma, añadir `'billing' => null` al array de retorno;
- para los clientes, añadir:

```php
                'billing' => [
                    'status' => $tenant->billing_status->value,
                    'trial_ends_at' => $tenant->trial_ends_at?->toIso8601String(),
                    'purge_scheduled_at' => $tenant->purge_scheduled_at?->toIso8601String(),
                    'limits' => $tenant->limits()->toArray(),
                ],
```

En `LoginTest.php`, en la prueba "inicia sesión y devuelve token y sesión completa", añadir `'billing'` a la `assertJsonStructure` de `data`. En la del super-administrador, añadir `->assertJsonPath('data.billing', null)`.

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `composer test`
Resultado esperado: toda la suite en verde.

- [ ] **Paso 5: Lint, análisis y commit**

```bash
composer format && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): acceso según suscripción (402), sesión con facturación y resumen de cobro

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 7: Checkout, cambio de plan, portal e implementación real con Stripe

**Archivos:**
- Crear:
  - `api/app/Http/Requests/Billing/PlanRequest.php`
  - `api/app/Services/Billing/StripeBillingGateway.php`
  - `api/app/Services/Billing/TenantBillingSync.php` (solo `applyLimits` en esta tarea; la tarea 8 lo amplía)
- Modificar:
  - `api/app/Http/Controllers/Billing/BillingController.php` (`checkout`, `updatePlan`, `portal`)
  - `api/routes/api.php`
  - `api/app/Providers/AppServiceProvider.php` (enlace `BillingGateway` → `StripeBillingGateway`)
- Test: `api/tests/Feature/Billing/CheckoutAndPlanTest.php`

**Interfaces:**
- Consume: `BillingGateway`, `PlanLimits::assertFits()`, `Tenant::hasActiveSubscription()` y `BillingSummary`.
- Produce:
  - `POST /api/billing/checkout {pharmacies,centers,users}` → `{data:{url}}`.
  - `PUT /api/billing/plan {pharmacies,centers,users}` → `{data: BillingSummary}`.
  - `POST /api/billing/portal` → `{data:{url}}`.
  - `TenantBillingSync->applyLimits(Tenant, PlanQuantities): void`.
  - `StripeBillingGateway`, la implementación real basada en Cashier.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Billing/CheckoutAndPlanTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Laravel\Sanctum\Sanctum;

function actingOwner(array $tenantAttributes = []): \App\Models\Tenant
{
    $tenant = makeTenant($tenantAttributes);
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::OWNER));

    return $tenant;
}

it('crea un Checkout con el plan y mantiene la prueba restante', function () {
    config(['gesfar.app.front_url' => 'https://app.gesfar.es']);
    $tenant = actingOwner(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(10)]);

    $this->postJson('/api/billing/checkout', ['pharmacies' => 2, 'centers' => 1, 'users' => 4])->assertOk()
        ->assertJsonPath('data.url', 'https://checkout.stripe.test/session/'.$tenant->id);

    $checkout = billing()->checkouts[0];
    expect($checkout['plan'])->toBe(['pharmacies' => 2, 'centers' => 1, 'users' => 4])
        ->and($checkout['trial_end'])->toBe($tenant->trial_ends_at->toIso8601String())
        ->and($checkout['success'])->toBe('https://app.gesfar.es/suscripcion?checkout=success')
        ->and($checkout['cancel'])->toBe('https://app.gesfar.es/suscripcion?checkout=cancel');
});

it('si quedan menos de 48 horas de prueba el Checkout cobra ya', function () {
    actingOwner(['billing_status' => 'trialing', 'trial_ends_at' => now()->addHours(47)]);

    $this->postJson('/api/billing/checkout', ['pharmacies' => 1, 'centers' => 0, 'users' => 1])->assertOk();

    expect(billing()->checkouts[0]['trial_end'])->toBeNull();
});

it('una cuenta caducada puede volver a activar sin prueba', function () {
    actingOwner(['billing_status' => 'expired', 'trial_ends_at' => now()->subDays(3)]);

    $this->postJson('/api/billing/checkout', ['pharmacies' => 1, 'centers' => 0, 'users' => 1])->assertOk();

    expect(billing()->checkouts[0]['trial_end'])->toBeNull();
});

it('no permite Checkout en cortesía ni con una suscripción ya activa', function () {
    actingOwner(['billing_status' => 'complimentary']);
    $this->postJson('/api/billing/checkout', ['pharmacies' => 1, 'centers' => 0, 'users' => 1])
        ->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');

    $tenant = actingOwner();
    $tenant->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_9', 'stripe_status' => 'active']);
    $this->postJson('/api/billing/checkout', ['pharmacies' => 1, 'centers' => 0, 'users' => 1])
        ->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
});

it('no permite un Checkout por debajo del uso actual', function () {
    $tenant = actingOwner(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(5)]);
    inTenant($tenant, fn () => Pharmacy::factory()->count(2)->create());

    $this->postJson('/api/billing/checkout', ['pharmacies' => 1, 'centers' => 0, 'users' => 1])
        ->assertStatus(422)->assertJsonPath('code', 'PLAN_BELOW_USAGE');
    expect(billing()->calls['checkout'])->toBe(0);
});

it('cambia el plan de una suscripción activa y actualiza los límites al momento', function () {
    $tenant = actingOwner();
    $tenant->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_1', 'stripe_status' => 'active']);

    $this->putJson('/api/billing/plan', ['pharmacies' => 3, 'centers' => 5, 'users' => 8])->assertOk()
        ->assertJsonPath('data.limits', ['pharmacies' => 3, 'centers' => 5, 'users' => 8]);

    expect($tenant->fresh()->max_centers)->toBe(5);
});

it('no permite reducir el plan por debajo del uso', function () {
    $tenant = actingOwner();
    $tenant->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_1', 'stripe_status' => 'active']);
    User::factory()->for($tenant)->count(3)->create();

    $this->putJson('/api/billing/plan', ['pharmacies' => 1, 'centers' => 0, 'users' => 2])
        ->assertStatus(422)->assertJsonPath('code', 'PLAN_BELOW_USAGE');
    expect(billing()->calls['changePlan'])->toBe(0);
});

it('sin suscripción no se puede cambiar el plan ni abrir el portal', function () {
    actingOwner(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(5)]);

    $this->putJson('/api/billing/plan', ['pharmacies' => 1, 'centers' => 0, 'users' => 1])->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
    $this->postJson('/api/billing/portal')->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
});

it('abre el portal de Stripe cuando hay cliente', function () {
    $tenant = actingOwner();
    $tenant->forceFill(['stripe_id' => 'cus_1'])->save();

    $this->postJson('/api/billing/portal')->assertOk()->assertJsonPath('data.url', 'https://billing.stripe.test/portal/'.$tenant->id);
});

it('un usuario sin billing.manage no puede usar Checkout, plan ni portal', function () {
    $tenant = makeTenant();
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::PHARMACIST));

    $this->postJson('/api/billing/checkout', ['pharmacies' => 1, 'centers' => 0, 'users' => 1])->assertStatus(403);
    $this->putJson('/api/billing/plan', ['pharmacies' => 1, 'centers' => 0, 'users' => 1])->assertStatus(403);
    $this->postJson('/api/billing/portal')->assertStatus(403);
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Billing/CheckoutAndPlanTest.php`
Resultado esperado: FAIL con 404 en `/api/billing/checkout`.

- [ ] **Paso 3: Implementar**

`api/app/Http/Requests/Billing/PlanRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Billing;

use App\Support\Billing\PlanQuantities;

class PlanRequest extends ManageBillingRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return PlanQuantities::rules();
    }

    public function plan(): PlanQuantities
    {
        return PlanQuantities::fromArray($this->validated());
    }
}
```

`api/app/Services/Billing/TenantBillingSync.php` (versión inicial):

```php
<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\Tenant;
use App\Support\Billing\PlanQuantities;

final class TenantBillingSync
{
    public function applyLimits(Tenant $tenant, PlanQuantities $plan): void
    {
        $tenant->forceFill([
            'max_pharmacies' => $plan->pharmacies,
            'max_centers' => $plan->centers,
            'max_users' => $plan->users,
        ])->save();
    }
}
```

Métodos nuevos en `BillingController` (constructor ampliado con `BillingGateway $gateway`, `PlanLimits $limits` y `TenantBillingSync $sync`):

```php
    public function checkout(PlanRequest $request): JsonResponse
    {
        $tenant = $this->context->tenant();

        if ($tenant->billing_status === BillingStatus::Complimentary) {
            throw ApiException::invalidTransition('Tu cuenta es de cortesía y no necesita suscripción.');
        }
        if ($tenant->hasActiveSubscription()) {
            throw ApiException::invalidTransition('Ya tienes una suscripción activa. Usa «Cambiar plan».');
        }

        $plan = $request->plan();
        $this->limits->assertFits($tenant, $plan);

        $minTrialEnd = now()->addHours((int) config('gesfar.billing.checkout_min_trial_hours'));
        $trialEnd = $tenant->trial_ends_at !== null && $tenant->trial_ends_at->greaterThan($minTrialEnd) ? $tenant->trial_ends_at : null;
        $front = config('gesfar.app.front_url');

        $url = $this->gateway->checkoutUrl($tenant, $plan, $trialEnd, $front.'/suscripcion?checkout=success', $front.'/suscripcion?checkout=cancel');

        return response()->json(['data' => ['url' => $url]]);
    }

    public function updatePlan(PlanRequest $request): JsonResponse
    {
        $tenant = $this->context->tenant();

        if (! $tenant->hasActiveSubscription()) {
            throw ApiException::invalidTransition('Activa tu suscripción para poder cambiar el plan.');
        }

        $plan = $request->plan();
        $this->limits->assertFits($tenant, $plan);
        $this->sync->applyLimits($tenant, $this->gateway->changePlan($tenant, $plan));

        return response()->json(['data' => $this->summary->for($tenant->refresh())]);
    }

    public function portal(ManageBillingRequest $request): JsonResponse
    {
        $tenant = $this->context->tenant();

        if ($tenant->stripe_id === null) {
            throw ApiException::invalidTransition('Todavía no tienes datos de facturación. Activa tu suscripción primero.');
        }

        return response()->json(['data' => ['url' => $this->gateway->portalUrl($tenant, config('gesfar.app.front_url').'/suscripcion')]]);
    }
```

(Con los `use` de `ApiException`, `BillingStatus`, `PlanRequest`, `PlanLimits`, `BillingGateway` y `TenantBillingSync`.)

Rutas, dentro del grupo `billing`:

```php
    Route::post('/checkout', [\App\Http\Controllers\Billing\BillingController::class, 'checkout']);
    Route::put('/plan', [\App\Http\Controllers\Billing\BillingController::class, 'updatePlan']);
    Route::post('/portal', [\App\Http\Controllers\Billing\BillingController::class, 'portal']);
```

`api/app/Services/Billing/StripeBillingGateway.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\BillingGateway;
use App\Models\Tenant;
use App\Support\Billing\PlanQuantities;
use App\Support\Billing\PriceList;
use Carbon\CarbonInterface;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Subscription;

/**
 * Implementación real con Cashier. No se ejecuta en la suite; se verifica a mano en modo test de Stripe.
 */
final class StripeBillingGateway implements BillingGateway
{
    public function prices(): PriceList
    {
        $stripe = Cashier::stripe();
        $amount = fn (string $resource): int => (int) $stripe->prices->retrieve($this->priceId($resource))->unit_amount;

        return new PriceList($amount('pharmacies'), $amount('centers'), $amount('users'), (string) config('gesfar.billing.currency'));
    }

    public function checkoutUrl(Tenant $tenant, PlanQuantities $plan, ?CarbonInterface $trialEnd, string $successUrl, string $cancelUrl): string
    {
        $items = [];
        foreach (PlanQuantities::RESOURCES as $resource) {
            if ($plan->get($resource) > 0) {
                $items[$this->priceId($resource)] = $plan->get($resource);
            }
        }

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
    }

    public function changePlan(Tenant $tenant, PlanQuantities $plan): PlanQuantities
    {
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
    }

    public function portalUrl(Tenant $tenant, string $returnUrl): string
    {
        return $tenant->billingPortalUrl($returnUrl);
    }

    public function upcomingInvoice(Tenant $tenant): ?array
    {
        $invoice = $tenant->upcomingInvoice();

        return $invoice === null ? null : [
            'amount' => (int) $invoice->rawTotal(),
            'currency' => (string) config('gesfar.billing.currency'),
            'date' => $invoice->date()->toIso8601String(),
        ];
    }

    public function cancelSubscriptions(Tenant $tenant): void
    {
        foreach ($tenant->subscriptions as $subscription) {
            if (! $subscription->ended()) {
                $subscription->cancelNow();
            }
        }
    }

    private function priceId(string $resource): string
    {
        return (string) config("gesfar.billing.prices.{$resource}");
    }

    private function quantitiesOf(Subscription $subscription): PlanQuantities
    {
        $byPrice = $subscription->items->pluck('quantity', 'stripe_price');
        $quantity = fn (string $resource): int => (int) ($byPrice[$this->priceId($resource)] ?? 0);

        return new PlanQuantities($quantity('pharmacies'), $quantity('centers'), $quantity('users'));
    }
}
```

**Nota:** si la versión instalada de Cashier cambia algún método (por ejemplo `upcomingInvoice` en las API recientes de Stripe), hay que usar el equivalente documentado y anotarlo en el informe. Esta clase no la ejecuta la suite.

En `AppServiceProvider::register()`:

```php
        $this->app->bind(\App\Contracts\BillingGateway::class, \App\Services\Billing\StripeBillingGateway::class);
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `composer test`
Resultado esperado: toda la suite en verde. `RouteAuditTest` acepta las rutas nuevas porque usan `tenant.billing`.

- [ ] **Paso 5: Lint, análisis y commit**

```bash
composer format && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): Checkout, cambio de plan con prorrateo y portal de Stripe

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 8: Webhooks de Stripe, ciclo de cobro y notificaciones

**Archivos:**
- Crear:
  - `api/database/migrations/2026_10_07_000200_create_billing_support_tables.php` (`stripe_events`, `tenant_notices`, `platform_events`)
  - `api/app/Models/StripeEvent.php`, `api/app/Models/PlatformEvent.php`
  - `api/app/Services/Billing/BillingLifecycle.php`, `api/app/Services/Billing/BillingNotifier.php`, `api/app/Support/Billing/TenantOwners.php`
  - Notificaciones: `api/app/Notifications/Billing/AccountBlockedNotification.php`, `PaymentFailedNotification.php`, `TrialEndingNotification.php`, `PurgeWarningNotification.php`
  - `api/app/Http/Controllers/Billing/StripeWebhookController.php`
  - `api/tests/Support/StripeWebhooks.php` (helpers de payload y firma)
- Modificar: `api/app/Services/Billing/TenantBillingSync.php`, `api/routes/api.php`, `api/tests/Feature/Security/RouteAuditTest.php`, `api/composer.json` (autoload-dev `files`)
- Test: `api/tests/Feature/Billing/StripeWebhookTest.php`

**Interfaces:**
- Consume: Cashier `WebhookController` y `TenantBillingSync::applyLimits()`.
- Produce:
  - `BillingLifecycle` con:
    - `transition(Tenant, BillingStatus): void`;
    - `expire(Tenant): void`, que rellena `billing_blocked_at` y `purge_scheduled_at`, y envía el aviso `blocked`.
  - `BillingNotifier->notifyOwners(Tenant, string $type, string $reference, Notification): bool`, deduplicado por `(tenant_id, type, reference)`.
  - `TenantOwners::of(Tenant): Collection<int, User>`, con los Titulares activos.
  - `TenantBillingSync->fromStripeSubscription(Tenant, array $subscription): void` y `quantitiesFrom(array $subscription): PlanQuantities`.
  - `POST /api/stripe/webhook`, que es público y tiene la firma verificada.
  - Helpers de prueba:
    - `stripeSubscription(string $customer, string $status, array $quantities, string $id = 'sub_test'): array`;
    - `postStripeEvent(string $type, array $object, string $eventId = 'evt_1')`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Support/StripeWebhooks.php`:

```php
<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;

/**
 * @param  array<string, int>  $quantities  ['pharmacies' => 2, ...]
 * @return array<string, mixed>
 */
function stripeSubscription(string $customer, string $status, array $quantities, string $id = 'sub_test'): array
{
    $items = [];
    foreach ($quantities as $resource => $quantity) {
        $price = (string) config("gesfar.billing.prices.{$resource}");
        $items[] = ['id' => "si_{$resource}", 'price' => ['id' => $price, 'product' => 'prod_gesfar'], 'quantity' => $quantity];
    }

    return [
        'id' => $id,
        'object' => 'subscription',
        'customer' => $customer,
        'status' => $status,
        'items' => ['object' => 'list', 'data' => $items],
        'metadata' => ['type' => 'default', 'name' => 'default'],
        'trial_end' => null,
        'cancel_at_period_end' => false,
        'current_period_end' => now()->addMonth()->timestamp,
        'quantity' => null,
    ];
}

/**
 * @param  array<string, mixed>  $object
 */
function postStripeEvent(string $type, array $object, string $eventId = 'evt_1', ?string $secret = null): TestResponse
{
    $payload = json_encode(['id' => $eventId, 'object' => 'event', 'type' => $type, 'data' => ['object' => $object]], JSON_THROW_ON_ERROR);
    $timestamp = time();
    $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", $secret ?? (string) config('cashier.webhook.secret'));

    return test()->call('POST', '/api/stripe/webhook', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
    ], $payload);
}
```

Registrar el archivo en `composer.json` → `"autoload-dev": {"files": ["tests/Support/StripeWebhooks.php"]}` y ejecutar `composer dump-autoload`.

`api/tests/Feature/Billing/StripeWebhookTest.php`:

```php
<?php

declare(strict_types=1);

use App\Enums\BillingStatus;
use App\Models\Tenant;
use App\Notifications\Billing\AccountBlockedNotification;
use App\Notifications\Billing\PaymentFailedNotification;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Notification;

function customerTenant(array $attributes = []): Tenant
{
    $tenant = makeTenant($attributes + ['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(5)]);
    $tenant->forceFill(['stripe_id' => 'cus_A'])->save();
    makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['email' => 'owner@a.es']);

    return $tenant;
}

beforeEach(fn () => Notification::fake());

it('una suscripción creada activa el cliente y fija los límites desde Stripe', function () {
    $tenant = customerTenant();

    postStripeEvent('customer.subscription.created', stripeSubscription('cus_A', 'active', ['pharmacies' => 2, 'centers' => 3, 'users' => 6]))->assertOk();

    $tenant->refresh();
    expect($tenant->billing_status)->toBe(BillingStatus::Active)
        ->and($tenant->limits()->toArray())->toBe(['pharmacies' => 2, 'centers' => 3, 'users' => 6])
        ->and($tenant->subscriptions()->count())->toBe(1);
});

it('una suscripción en prueba de Stripe con tarjeta cuenta como activa', function () {
    $tenant = customerTenant();

    postStripeEvent('customer.subscription.created', stripeSubscription('cus_A', 'trialing', ['pharmacies' => 1, 'users' => 2]))->assertOk();

    expect($tenant->refresh()->billing_status)->toBe(BillingStatus::Active)
        ->and($tenant->max_centers)->toBe(0);
});

it('past_due pasa a impago con acceso y unpaid bloquea con fecha de borrado y aviso', function () {
    $tenant = customerTenant(['billing_status' => 'active']);
    postStripeEvent('customer.subscription.created', stripeSubscription('cus_A', 'active', ['pharmacies' => 1, 'users' => 1]), 'evt_0');

    postStripeEvent('customer.subscription.updated', stripeSubscription('cus_A', 'past_due', ['pharmacies' => 1, 'users' => 1]), 'evt_1')->assertOk();
    expect($tenant->refresh()->billing_status)->toBe(BillingStatus::PastDue);

    $this->travelTo(now()->startOfDay());
    postStripeEvent('customer.subscription.updated', stripeSubscription('cus_A', 'unpaid', ['pharmacies' => 1, 'users' => 1]), 'evt_2')->assertOk();
    $tenant->refresh();
    expect($tenant->billing_status)->toBe(BillingStatus::Expired)
        ->and($tenant->purge_scheduled_at->toDateString())->toBe(now()->addDays(30)->toDateString());
    Notification::assertSentTo($tenant->users()->first(), AccountBlockedNotification::class);
});

it('una suscripción cancelada bloquea la cuenta', function () {
    $tenant = customerTenant(['billing_status' => 'active']);
    postStripeEvent('customer.subscription.created', stripeSubscription('cus_A', 'active', ['pharmacies' => 1, 'users' => 1]), 'evt_0');

    postStripeEvent('customer.subscription.deleted', stripeSubscription('cus_A', 'canceled', ['pharmacies' => 1, 'users' => 1]), 'evt_1')->assertOk();

    expect($tenant->refresh()->billing_status)->toBe(BillingStatus::Expired);
});

it('pagar estando bloqueado reactiva la cuenta y anula el borrado', function () {
    $tenant = customerTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->addDays(10), 'billing_blocked_at' => now()->subDays(20)]);

    postStripeEvent('customer.subscription.created', stripeSubscription('cus_A', 'active', ['pharmacies' => 1, 'users' => 1]))->assertOk();

    $tenant->refresh();
    expect($tenant->billing_status)->toBe(BillingStatus::Active)
        ->and($tenant->purge_scheduled_at)->toBeNull()
        ->and($tenant->billing_blocked_at)->toBeNull();
});

it('un evento repetido se procesa una sola vez', function () {
    $tenant = customerTenant(['billing_status' => 'active']);
    postStripeEvent('customer.subscription.created', stripeSubscription('cus_A', 'active', ['pharmacies' => 1, 'users' => 1]), 'evt_0');
    $deleted = stripeSubscription('cus_A', 'canceled', ['pharmacies' => 1, 'users' => 1]);

    postStripeEvent('customer.subscription.deleted', $deleted, 'evt_dup')->assertOk();
    postStripeEvent('customer.subscription.deleted', $deleted, 'evt_dup')->assertOk();

    Notification::assertSentToTimes($tenant->users()->first(), AccountBlockedNotification::class, 1);
});

it('un cliente de Stripe desconocido responde 200 sin hacer nada', function () {
    postStripeEvent('customer.subscription.updated', stripeSubscription('cus_desconocido', 'active', ['pharmacies' => 1, 'users' => 1]))->assertOk();

    expect(Tenant::query()->count())->toBe(0);
});

it('una cuenta de cortesía ignora los cambios de Stripe', function () {
    $tenant = customerTenant(['billing_status' => 'complimentary', 'max_pharmacies' => 9]);

    postStripeEvent('customer.subscription.updated', stripeSubscription('cus_A', 'unpaid', ['pharmacies' => 1, 'users' => 1]))->assertOk();

    expect($tenant->refresh()->billing_status)->toBe(BillingStatus::Complimentary)->and($tenant->max_pharmacies)->toBe(9);
});

it('un cobro fallido avisa al Titular', function () {
    $tenant = customerTenant(['billing_status' => 'active']);

    postStripeEvent('invoice.payment_failed', ['id' => 'in_1', 'object' => 'invoice', 'customer' => 'cus_A', 'amount_due' => 23668])->assertOk();

    Notification::assertSentTo($tenant->users()->first(), PaymentFailedNotification::class);
});

it('rechaza una firma incorrecta', function () {
    postStripeEvent('customer.subscription.created', stripeSubscription('cus_A', 'active', []), 'evt_x', 'whsec_falso')
        ->assertStatus(403);
});
```

En `RouteAuditTest.php`, añadir `'api/stripe/webhook'` a `PUBLIC_API_ROUTES`.

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Billing/StripeWebhookTest.php`
Resultado esperado: FAIL con 404 en `/api/stripe/webhook`.

- [ ] **Paso 3: Implementar**

Migración `2026_10_07_000200_create_billing_support_tables.php`:

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stripe_events', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('type');
            $table->timestamp('processed_at');
        });

        Schema::create('tenant_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('type', 40);
            $table->string('reference', 60);
            $table->timestamp('sent_at');
            $table->unique(['tenant_id', 'type', 'reference']);
        });

        Schema::create('platform_events', function (Blueprint $table) {
            $table->id();
            $table->string('type', 40)->index();
            $table->json('payload')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_events');
        Schema::dropIfExists('tenant_notices');
        Schema::dropIfExists('stripe_events');
    }
};
```

`api/app/Models/StripeEvent.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StripeEvent extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $guarded = [];
}
```

`api/app/Models/PlatformEvent.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Registro de plataforma sin datos personales (p. ej. clientes purgados).
 */
class PlatformEvent extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }
}
```

`api/app/Support/Billing/TenantOwners.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Collection;

final class TenantOwners
{
    /**
     * @return Collection<int, User>
     */
    public static function of(Tenant $tenant): Collection
    {
        return app(TenantContext::class)->runAs($tenant, fn () => User::query()
            ->inCurrentTenant()
            ->where('active', true)
            ->role(BaseRole::OWNER)
            ->get());
    }
}
```

`api/app/Services/Billing/BillingNotifier.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\Tenant;
use App\Support\Billing\TenantOwners;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification as NotificationFacade;

final class BillingNotifier
{
    /**
     * Envía el aviso a los Titulares una sola vez por (cliente, tipo, referencia). Devuelve si se envió.
     */
    public function notifyOwners(Tenant $tenant, string $type, string $reference, Notification $notification): bool
    {
        $inserted = DB::table('tenant_notices')->insertOrIgnore([
            'tenant_id' => $tenant->id,
            'type' => $type,
            'reference' => $reference,
            'sent_at' => now(),
        ]);

        if ($inserted === 0) {
            return false;
        }

        NotificationFacade::send(TenantOwners::of($tenant), $notification);

        return true;
    }
}
```

`api/app/Services/Billing/BillingLifecycle.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\BillingStatus;
use App\Models\Tenant;
use App\Notifications\Billing\AccountBlockedNotification;

final class BillingLifecycle
{
    public function __construct(private readonly BillingNotifier $notifier) {}

    public function transition(Tenant $tenant, BillingStatus $to): void
    {
        if ($to === BillingStatus::Expired) {
            $this->expire($tenant);

            return;
        }

        $tenant->forceFill([
            'billing_status' => $to,
            'billing_blocked_at' => null,
            'purge_scheduled_at' => null,
        ])->save();
    }

    public function expire(Tenant $tenant): void
    {
        if ($tenant->billing_status === BillingStatus::Expired) {
            return;
        }

        $tenant->forceFill([
            'billing_status' => BillingStatus::Expired,
            'billing_blocked_at' => now(),
            'purge_scheduled_at' => now()->addDays((int) config('gesfar.billing.purge_after_days')),
        ])->save();

        $this->notifier->notifyOwners(
            $tenant,
            'blocked',
            $tenant->billing_blocked_at->toDateString(),
            new AccountBlockedNotification($tenant->purge_scheduled_at),
        );
    }
}
```

`TenantBillingSync`, versión completa (sustituye a la de la tarea 7 y mantiene `applyLimits`):

```php
<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\BillingStatus;
use App\Models\Tenant;
use App\Support\Billing\PlanQuantities;

final class TenantBillingSync
{
    public function __construct(private readonly BillingLifecycle $lifecycle) {}

    /**
     * @param  array<string, mixed>  $subscription  objeto `subscription` del webhook de Stripe
     */
    public function fromStripeSubscription(Tenant $tenant, array $subscription): void
    {
        if ($tenant->billing_status === BillingStatus::Complimentary) {
            return;
        }

        $this->applyLimits($tenant, $this->quantitiesFrom($subscription));

        $status = match ($subscription['status'] ?? null) {
            'active', 'trialing' => BillingStatus::Active,
            'past_due' => BillingStatus::PastDue,
            'unpaid', 'canceled', 'incomplete_expired' => BillingStatus::Expired,
            default => null,
        };

        if ($status !== null) {
            $this->lifecycle->transition($tenant, $status);
        }
    }

    public function applyLimits(Tenant $tenant, PlanQuantities $plan): void
    {
        $tenant->forceFill([
            'max_pharmacies' => $plan->pharmacies,
            'max_centers' => $plan->centers,
            'max_users' => $plan->users,
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $subscription
     */
    public function quantitiesFrom(array $subscription): PlanQuantities
    {
        $byPrice = [];
        foreach ($subscription['items']['data'] ?? [] as $item) {
            $byPrice[$item['price']['id'] ?? ''] = (int) ($item['quantity'] ?? 0);
        }

        $quantity = fn (string $resource): int => $byPrice[(string) config("gesfar.billing.prices.{$resource}")] ?? 0;

        return new PlanQuantities($quantity('pharmacies'), $quantity('centers'), $quantity('users'));
    }
}
```

`api/app/Http/Controllers/Billing/StripeWebhookController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Billing;

use App\Models\StripeEvent;
use App\Models\Tenant;
use App\Notifications\Billing\PaymentFailedNotification;
use App\Services\Billing\BillingLifecycle;
use App\Services\Billing\BillingNotifier;
use App\Services\Billing\TenantBillingSync;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Laravel\Cashier\Http\Controllers\WebhookController;
use Symfony\Component\HttpFoundation\Response;

class StripeWebhookController extends WebhookController
{
    public function handleWebhook(Request $request): Response
    {
        $payload = json_decode($request->getContent(), true);
        $eventId = is_array($payload) && is_string($payload['id'] ?? null) ? $payload['id'] : null;

        if ($eventId !== null && StripeEvent::query()->whereKey($eventId)->exists()) {
            return new Response('Webhook ya procesado', 200);
        }

        $response = parent::handleWebhook($request);

        if ($eventId !== null && $response->isSuccessful()) {
            StripeEvent::query()->insertOrIgnore(['id' => $eventId, 'type' => (string) ($payload['type'] ?? ''), 'processed_at' => now()]);
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function handleCustomerSubscriptionCreated(array $payload): Response
    {
        $response = parent::handleCustomerSubscriptionCreated($payload);
        $this->sync($payload);

        return $response;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function handleCustomerSubscriptionUpdated(array $payload): Response
    {
        $response = parent::handleCustomerSubscriptionUpdated($payload);
        $this->sync($payload);

        return $response;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function handleCustomerSubscriptionDeleted(array $payload): Response
    {
        $response = parent::handleCustomerSubscriptionDeleted($payload);
        $this->sync($payload);

        return $response;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function handleInvoicePaymentFailed(array $payload): Response
    {
        $invoice = $payload['data']['object'];
        $tenant = $this->tenantFor($invoice['customer'] ?? null);

        if ($tenant !== null) {
            app(BillingNotifier::class)->notifyOwners($tenant, 'payment_failed', (string) ($invoice['id'] ?? ''), new PaymentFailedNotification());
        }

        return $this->successMethod();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sync(array $payload): void
    {
        $subscription = $payload['data']['object'];
        $tenant = $this->tenantFor($subscription['customer'] ?? null);

        if ($tenant === null) {
            return;
        }

        app(TenantContext::class)->runAs($tenant, fn () => app(TenantBillingSync::class)->fromStripeSubscription($tenant, $subscription));
    }

    private function tenantFor(mixed $customerId): ?Tenant
    {
        return is_string($customerId) ? Tenant::query()->where('stripe_id', $customerId)->first() : null;
    }
}
```

**Nota:** Cashier aplica `VerifyWebhookSignature` en el constructor de `WebhookController` cuando `cashier.webhook.secret` está definido. Con una firma incorrecta, Cashier lanza `AccessDeniedHttpException`, que el renderer convierte en 403 `FORBIDDEN`.

Si en la versión instalada de Cashier el handler de suscripción creada no encuentra al cliente o las columnas difieren, hay que mirar `vendor/laravel/cashier/src/Http/Controllers/WebhookController.php` y adaptar el helper `stripeSubscription()` (los campos que lee Cashier), documentándolo.

Ruta (pública, fuera de `auth:sanctum`):

```php
Route::post('/stripe/webhook', [\App\Http\Controllers\Billing\StripeWebhookController::class, 'handleWebhook']);
```

Notificaciones. Las cuatro implementan `ShouldQueue`, usan `Queueable` y `afterCommit()` en el constructor, y van por el canal `mail`. El texto es en español y el botón lleva a `config('gesfar.app.front_url').'/suscripcion'`.

`api/app/Notifications/Billing/AccountBlockedNotification.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Billing;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

class AccountBlockedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly Carbon $purgeAt)
    {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Tu cuenta de Gesfar está bloqueada')
            ->line('La suscripción de tu farmacia no está activa y el acceso a Gesfar se ha bloqueado.')
            ->line('Si no la activas, todos los datos de tu cuenta se borrarán definitivamente el '.$this->purgeAt->locale('es')->isoFormat('D [de] MMMM [de] YYYY').'.')
            ->action('Activar suscripción', config('gesfar.app.front_url').'/suscripcion');
    }
}
```

`PaymentFailedNotification.php`: igual estructura, sin parámetros. Asunto "No hemos podido cobrar tu suscripción de Gesfar". Línea: "Stripe reintentará el cobro en los próximos días. Revisa o actualiza tu método de pago para no perder el acceso." Botón: "Revisar método de pago".

`TrialEndingNotification.php`: constructor `(public readonly int $daysLeft, public readonly Carbon $trialEndsAt)`.
- Asunto: si `daysLeft === 0`, "Tu prueba de Gesfar termina hoy"; si no, "Te quedan {$daysLeft} días de prueba en Gesfar".
- Línea: "Activa tu suscripción para seguir usando Gesfar sin interrupciones."
- Botón: "Activar suscripción".

`PurgeWarningNotification.php`: constructor `(public readonly int $daysLeft, public readonly Carbon $purgeAt)`.
- Asunto: "Los datos de tu cuenta de Gesfar se borrarán en {$daysLeft} días".
- Línea: "Activa tu suscripción antes del {fecha} para conservar tus datos. Después, el borrado es definitivo."
- Botón: "Activar suscripción".

Escribir las tres siguiendo exactamente la estructura de `AccountBlockedNotification`.

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `php artisan migrate && composer test`
Resultado esperado: toda la suite en verde.

- [ ] **Paso 5: Lint, análisis y commit**

```bash
composer format && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): webhooks de Stripe idempotentes, ciclo de cobro y avisos por email

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 9: Caducidad de pruebas y recordatorios (comandos programados)

**Archivos:**
- Crear: `api/app/Console/Commands/ExpireTrials.php`, `api/app/Console/Commands/BillingReminders.php`
- Modificar: `api/routes/console.php` (programación)
- Test: `api/tests/Feature/Billing/BillingCommandsTest.php`

**Interfaces:**
- Consume: `BillingLifecycle::expire()`, `BillingNotifier::notifyOwners()`, `TrialEndingNotification` y `PurgeWarningNotification`.
- Produce: `gesfar:expire-trials` (cada hora) y `gesfar:billing-reminders` (cada día a las 09:00, hora de Madrid).

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Billing/BillingCommandsTest.php`:

```php
<?php

declare(strict_types=1);

use App\Enums\BillingStatus;
use App\Notifications\Billing\AccountBlockedNotification;
use App\Notifications\Billing\PurgeWarningNotification;
use App\Notifications\Billing\TrialEndingNotification;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Notification;

beforeEach(fn () => Notification::fake());

it('caduca las pruebas vencidas y deja las vigentes', function () {
    $vencida = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->subMinute()]);
    $vigente = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDay()]);
    $owner = makeTenantUser($vencida, role: BaseRole::OWNER);

    $this->artisan('gesfar:expire-trials')->assertSuccessful();

    expect($vencida->refresh()->billing_status)->toBe(BillingStatus::Expired)
        ->and($vencida->purge_scheduled_at)->not->toBeNull()
        ->and($vigente->refresh()->billing_status)->toBe(BillingStatus::Trialing);
    Notification::assertSentTo($owner, AccountBlockedNotification::class);
});

it('avisa a 3 días y el último día de prueba, una sola vez', function () {
    $this->travelTo(now()->setTime(9, 0));
    $tenant = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(3)->setTime(18, 0)]);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);

    $this->artisan('gesfar:billing-reminders')->assertSuccessful();
    $this->artisan('gesfar:billing-reminders')->assertSuccessful();
    Notification::assertSentToTimes($owner, TrialEndingNotification::class, 1);

    $this->travel(3)->days();
    $this->artisan('gesfar:billing-reminders')->assertSuccessful();
    Notification::assertSentToTimes($owner, TrialEndingNotification::class, 2);
});

it('avisa a 7 días y a 1 día del borrado', function () {
    $this->travelTo(now()->setTime(9, 0));
    $tenant = makeTenant(['billing_status' => 'expired', 'billing_blocked_at' => now()->subDays(23), 'purge_scheduled_at' => now()->addDays(7)->setTime(3, 0)]);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);

    $this->artisan('gesfar:billing-reminders')->assertSuccessful();
    $this->travel(6)->days();
    $this->artisan('gesfar:billing-reminders')->assertSuccessful();

    Notification::assertSentToTimes($owner, PurgeWarningNotification::class, 2);
});

it('no avisa a otros días ni a cuentas activas', function () {
    $this->travelTo(now()->setTime(9, 0));
    $tenant = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(8)]);
    makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);

    $this->artisan('gesfar:billing-reminders')->assertSuccessful();

    Notification::assertNotSentTo($owner, TrialEndingNotification::class);
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Billing/BillingCommandsTest.php`
Resultado esperado: FAIL con `The command "gesfar:expire-trials" does not exist.`

- [ ] **Paso 3: Implementar**

`api/app/Console/Commands/ExpireTrials.php`:

```php
<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\BillingStatus;
use App\Models\Tenant;
use App\Services\Billing\BillingLifecycle;
use Illuminate\Console\Command;

class ExpireTrials extends Command
{
    protected $signature = 'gesfar:expire-trials';

    protected $description = 'Bloquea las cuentas cuya prueba ha terminado sin suscripción';

    public function handle(BillingLifecycle $lifecycle): int
    {
        $count = 0;

        Tenant::query()
            ->where('billing_status', BillingStatus::Trialing->value)
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '<', now())
            ->each(function (Tenant $tenant) use ($lifecycle, &$count): void {
                $lifecycle->expire($tenant);
                $count++;
            });

        $this->info("{$count} pruebas caducadas.");

        return self::SUCCESS;
    }
}
```

`api/app/Console/Commands/BillingReminders.php`:

```php
<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\BillingStatus;
use App\Models\Tenant;
use App\Notifications\Billing\PurgeWarningNotification;
use App\Notifications\Billing\TrialEndingNotification;
use App\Services\Billing\BillingNotifier;
use Illuminate\Console\Command;

class BillingReminders extends Command
{
    protected $signature = 'gesfar:billing-reminders';

    protected $description = 'Envía los avisos de fin de prueba y de borrado próximo';

    public function handle(BillingNotifier $notifier): int
    {
        $trialDays = array_map('intval', (array) config('gesfar.billing.trial_reminder_days'));
        $purgeDays = array_map('intval', (array) config('gesfar.billing.purge_reminder_days'));
        $today = now()->startOfDay();

        Tenant::query()->where('billing_status', BillingStatus::Trialing->value)->whereNotNull('trial_ends_at')
            ->each(function (Tenant $tenant) use ($notifier, $trialDays, $today): void {
                $daysLeft = (int) $today->diffInDays($tenant->trial_ends_at->copy()->startOfDay(), false);
                if (in_array($daysLeft, $trialDays, true)) {
                    $notifier->notifyOwners($tenant, "trial_{$daysLeft}d", $tenant->trial_ends_at->toDateString(), new TrialEndingNotification($daysLeft, $tenant->trial_ends_at));
                }
            });

        Tenant::query()->where('billing_status', BillingStatus::Expired->value)->whereNotNull('purge_scheduled_at')
            ->each(function (Tenant $tenant) use ($notifier, $purgeDays, $today): void {
                $daysLeft = (int) $today->diffInDays($tenant->purge_scheduled_at->copy()->startOfDay(), false);
                if (in_array($daysLeft, $purgeDays, true)) {
                    $notifier->notifyOwners($tenant, "purge_{$daysLeft}d", $tenant->purge_scheduled_at->toDateString(), new PurgeWarningNotification($daysLeft, $tenant->purge_scheduled_at));
                }
            });

        return self::SUCCESS;
    }
}
```

En `routes/console.php`:

```php
Schedule::command('gesfar:expire-trials')->hourly();
Schedule::command('gesfar:billing-reminders')->dailyAt('09:00')->timezone('Europe/Madrid');
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `composer test`
Resultado esperado: toda la suite en verde.

- [ ] **Paso 5: Lint, análisis y commit**

```bash
composer format && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): caducidad de pruebas y recordatorios de cobro programados

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 10: Borrado de clientes (`TenantPurger`, `gesfar:purge-tenants`)

**Archivos:**
- Crear:
  - `api/app/Contracts/TenantDataPurger.php`, `api/app/Services/Purge/CoreTenantPurger.php`
  - `api/app/Services/Purge/TenantFilesPurger.php`, `api/app/Services/Purge/TenantPurger.php`
  - `api/app/Console/Commands/PurgeTenants.php`
- Modificar: `api/app/Providers/AppServiceProvider.php` (tag `gesfar.purgers`), `api/config/gesfar/app.php` (`files_disk`), `api/routes/console.php`
- Test: `api/tests/Feature/Billing/PurgeTenantsTest.php`

**Interfaces:**
- Consume: `BillingGateway::cancelSubscriptions()` y `PlatformEvent`.
- Produce:
  - Interfaz `TenantDataPurger::purge(Tenant $tenant): void`.
  - Los purgadores se registran con el tag `gesfar.purgers`. **El orden importa:** los módulos de hitos posteriores se registran **antes** de `CoreTenantPurger`.
  - `TenantPurger->purge(Tenant): void`.
  - `gesfar:purge-tenants`, que se ejecuta cada día a las 03:00.
  - `config('gesfar.app.files_disk')`, `local` por defecto.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Billing/PurgeTenantsTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\PlatformEvent;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantConsent;
use App\Models\User;
use App\Services\Purge\TenantPurger;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

function fullTenant(array $attributes = []): Tenant
{
    $tenant = makeTenant($attributes);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $owner->createToken('web');
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $owner->pharmacies()->attach($pharmacy->id);
    TenantConsent::query()->create(['tenant_id' => $tenant->id, 'terms_accepted_at' => now(), 'privacy_accepted_at' => now()]);
    DB::table('tenant_notices')->insert(['tenant_id' => $tenant->id, 'type' => 'blocked', 'reference' => 'x', 'sent_at' => now()]);
    $tenant->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_'.$tenant->id, 'stripe_status' => 'canceled']);
    Storage::disk('local')->put("tenants/{$tenant->id}/documentos/a.pdf", 'pdf');

    return $tenant;
}

/**
 * @return list<string>
 */
function tablesWith(string $column): array
{
    return collect(Schema::getTables())->pluck('name')->filter(fn (string $t) => Schema::hasColumn($t, $column))->values()->all();
}

it('borra todos los datos del cliente vencido y deja intactos los demás', function () {
    Storage::fake('local');
    $victim = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);
    $other = fullTenant();
    $victimId = $victim->id;

    $this->artisan('gesfar:purge-tenants')->assertSuccessful();

    expect(Tenant::query()->find($victimId))->toBeNull();
    foreach (tablesWith('tenant_id') as $table) {
        expect(DB::table($table)->where('tenant_id', $victimId)->count())->toBe(0, "Quedan filas en {$table}");
    }
    foreach (tablesWith('team_id') as $table) {
        expect(DB::table($table)->where('team_id', $victimId)->count())->toBe(0, "Quedan filas en {$table}");
    }
    expect(DB::table('personal_access_tokens')->count())->toBe(1)
        ->and(Storage::disk('local')->exists("tenants/{$victimId}"))->toBeFalse()
        ->and(Storage::disk('local')->exists("tenants/{$other->id}/documentos/a.pdf"))->toBeTrue()
        ->and(User::query()->where('tenant_id', $other->id)->count())->toBe(1)
        ->and(Role::query()->where('team_id', $other->id)->count())->toBe(4)
        ->and(billing()->cancelledTenants)->toBe([$victimId])
        ->and(PlatformEvent::query()->where('type', 'tenant_purged')->sole()->payload)->toBe(['tenant_id' => $victimId]);
});

it('no borra cuentas cuyo borrado aún no ha llegado ni cuentas no caducadas', function () {
    Storage::fake('local');
    fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->addDay()]);
    fullTenant(['billing_status' => 'active', 'purge_scheduled_at' => now()->subDay()]);

    $this->artisan('gesfar:purge-tenants')->assertSuccessful();

    expect(Tenant::query()->count())->toBe(2);
});

it('si Stripe falla no borra nada para no seguir cobrando a una cuenta sin datos', function () {
    Storage::fake('local');
    $tenant = fullTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->subMinute()]);
    app()->instance(\App\Contracts\BillingGateway::class, new class extends \Tests\Support\FakeBillingGateway
    {
        public function cancelSubscriptions(Tenant $tenant): void
        {
            throw new RuntimeException('Stripe caído');
        }
    });

    expect(fn () => app(TenantPurger::class)->purge($tenant))->toThrow(RuntimeException::class);
    expect(Tenant::query()->find($tenant->id))->not->toBeNull();
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Billing/PurgeTenantsTest.php`
Resultado esperado: FAIL con `The command "gesfar:purge-tenants" does not exist.`

- [ ] **Paso 3: Implementar**

`api/app/Contracts/TenantDataPurger.php`:

```php
<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\Tenant;

/**
 * Cada módulo borra sus propios datos de cliente. Se registran con el tag `gesfar.purgers`;
 * los módulos con FK hacia usuarios o farmacias se registran antes que CoreTenantPurger.
 */
interface TenantDataPurger
{
    public function purge(Tenant $tenant): void;
}
```

`api/app/Services/Purge/CoreTenantPurger.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Purge;

use App\Contracts\TenantDataPurger;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Datos del hito 1/2: usuarios, tokens, roles del team, farmacias, consentimientos, avisos y suscripciones.
 */
final class CoreTenantPurger implements TenantDataPurger
{
    public function purge(Tenant $tenant): void
    {
        $id = $tenant->id;
        $userIds = DB::table('users')->where('tenant_id', $id)->pluck('id');
        $emails = DB::table('users')->whereIn('id', $userIds)->pluck('email');

        DB::table('personal_access_tokens')->where('tokenable_type', (new User())->getMorphClass())->whereIn('tokenable_id', $userIds)->delete();
        DB::table('password_reset_tokens')->whereIn('email', $emails)->delete();
        DB::table('password_set_tokens')->whereIn('email', $emails)->delete();
        DB::table('model_has_roles')->where('team_id', $id)->delete();
        DB::table('model_has_permissions')->where('team_id', $id)->delete();
        DB::table('roles')->where('team_id', $id)->delete();
        DB::table('pharmacy_user')->whereIn('user_id', $userIds)->delete();
        DB::table('pharmacies')->where('tenant_id', $id)->delete();
        DB::table('users')->whereIn('id', $userIds)->delete();
        DB::table('tenant_consents')->where('tenant_id', $id)->delete();
        DB::table('tenant_notices')->where('tenant_id', $id)->delete();

        $subscriptionIds = DB::table('subscriptions')->where('tenant_id', $id)->pluck('id');
        DB::table('subscription_items')->whereIn('subscription_id', $subscriptionIds)->delete();
        DB::table('subscriptions')->whereIn('id', $subscriptionIds)->delete();
    }
}
```

`api/app/Services/Purge/TenantFilesPurger.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Purge;

use App\Models\Tenant;
use Illuminate\Support\Facades\Storage;

final class TenantFilesPurger
{
    public function purge(int $tenantId): void
    {
        Storage::disk((string) config('gesfar.app.files_disk'))->deleteDirectory("tenants/{$tenantId}");
    }
}
```

`api/app/Services/Purge/TenantPurger.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Purge;

use App\Contracts\BillingGateway;
use App\Contracts\TenantDataPurger;
use App\Models\PlatformEvent;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

final class TenantPurger
{
    /**
     * @param  iterable<TenantDataPurger>  $purgers
     */
    public function __construct(
        private readonly BillingGateway $gateway,
        private readonly TenantFilesPurger $files,
        private readonly iterable $purgers,
    ) {}

    public function purge(Tenant $tenant): void
    {
        // Primero Stripe: si falla, no se borra nada (no dejar una suscripción cobrando a una cuenta vacía).
        if ($tenant->stripe_id !== null) {
            $this->gateway->cancelSubscriptions($tenant);
        }

        $id = $tenant->id;

        DB::transaction(function () use ($tenant): void {
            foreach ($this->purgers as $purger) {
                $purger->purge($tenant);
            }
            $tenant->delete();
        });

        $this->files->purge($id);
        PlatformEvent::query()->create(['type' => 'tenant_purged', 'payload' => ['tenant_id' => $id]]);
    }
}
```

En `AppServiceProvider::register()`:

```php
        $this->app->tag([\App\Services\Purge\CoreTenantPurger::class], 'gesfar.purgers');
        $this->app->when(\App\Services\Purge\TenantPurger::class)
            ->needs('$purgers')
            ->giveTagged('gesfar.purgers');
```

En `config/gesfar/app.php`, añadir `'files_disk' => env('GESFAR_FILES_DISK', 'local'),`.

`api/app/Console/Commands/PurgeTenants.php`:

```php
<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\BillingStatus;
use App\Models\Tenant;
use App\Services\Purge\TenantPurger;
use Illuminate\Console\Command;
use Throwable;

class PurgeTenants extends Command
{
    protected $signature = 'gesfar:purge-tenants';

    protected $description = 'Borra definitivamente las cuentas caducadas cuyo plazo de borrado ha vencido';

    public function handle(TenantPurger $purger): int
    {
        $purged = 0;

        Tenant::query()
            ->where('billing_status', BillingStatus::Expired->value)
            ->whereNotNull('purge_scheduled_at')
            ->where('purge_scheduled_at', '<', now())
            ->each(function (Tenant $tenant) use ($purger, &$purged): void {
                try {
                    $purger->purge($tenant);
                    $purged++;
                } catch (Throwable $e) {
                    report($e);
                    $this->error("No se pudo borrar el cliente {$tenant->id}: {$e->getMessage()}");
                }
            });

        $this->info("{$purged} clientes borrados.");

        return self::SUCCESS;
    }
}
```

En `routes/console.php`:

```php
Schedule::command('gesfar:purge-tenants')->dailyAt('03:00')->timezone('Europe/Madrid');
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `composer test`
Resultado esperado: toda la suite en verde.

- [ ] **Paso 5: Lint, análisis y commit**

```bash
composer format && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): borrado definitivo de clientes caducados con purgadores por módulo

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 11: Acciones de facturación del Super-administrador

**Archivos:**
- Crear:
  - `api/app/Http/Controllers/Platform/TenantBillingController.php`
  - `api/app/Http/Requests/Platform/DaysRequest.php`, `api/app/Http/Requests/Platform/PlanLimitsRequest.php`, `api/app/Http/Requests/Platform/ForcePurgeRequest.php`
- Modificar: `api/app/Services/Billing/BillingLifecycle.php`, `api/routes/api.php`
- Test: `api/tests/Feature/Platform/TenantBillingTest.php`

**Interfaces:**
- Consume: `BillingLifecycle`, `TenantBillingSync::applyLimits()`, `TenantPurger` y `TenantResource`.
- Produce: nuevos métodos en `BillingLifecycle`:
  - `extendTrial(Tenant, int $days)`, que solo vale en `trialing` o `expired`, y deja la cuenta en `trialing` con `trial_ends_at = max(now, trial_ends_at) + días`;
  - `makeComplimentary(Tenant, PlanQuantities)`;
  - `restartTrial(Tenant)`, solo desde `complimentary`;
  - `postponePurge(Tenant, int $days)`, solo en `expired`.
- Produce también estas rutas (todas devuelven `TenantResource`):

| Método y ruta | Cuerpo |
|---|---|
| `POST /api/platform/tenants/{tenant}/billing/extend-trial` | `{days: 1..90}` |
| `POST …/billing/complimentary` | `{pharmacies, centers, users}` |
| `POST …/billing/restart-trial` | — |
| `PUT …/billing/limits` | `{pharmacies, centers, users}` (solo `trialing` o `complimentary`) |
| `POST …/billing/postpone-purge` | `{days: 1..90}` |
| `POST …/billing/purge` | `{confirm_name}` (solo `expired`); devuelve 204 |

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Platform/TenantBillingTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Sanctum::actingAs(User::factory()->superadmin()->create()));

it('amplía la prueba de una cuenta caducada y la desbloquea', function () {
    $this->travelTo(now()->startOfDay());
    $tenant = makeTenant(['billing_status' => 'expired', 'trial_ends_at' => now()->subDays(2), 'purge_scheduled_at' => now()->addDays(28), 'billing_blocked_at' => now()->subDays(2)]);

    $this->postJson("/api/platform/tenants/{$tenant->id}/billing/extend-trial", ['days' => 7])->assertOk()
        ->assertJsonPath('data.billing_status', 'trialing')
        ->assertJsonPath('data.purge_scheduled_at', null);

    expect($tenant->refresh()->trial_ends_at->toDateString())->toBe(now()->addDays(7)->toDateString());
});

it('amplía una prueba vigente desde su fecha de fin', function () {
    $this->travelTo(now()->startOfDay());
    $tenant = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(5)]);

    $this->postJson("/api/platform/tenants/{$tenant->id}/billing/extend-trial", ['days' => 10])->assertOk();

    expect($tenant->refresh()->trial_ends_at->toDateString())->toBe(now()->addDays(15)->toDateString());
});

it('no amplía la prueba de una cuenta activa ni acepta días fuera de rango', function () {
    $tenant = makeTenant();

    $this->postJson("/api/platform/tenants/{$tenant->id}/billing/extend-trial", ['days' => 7])->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
    $this->postJson("/api/platform/tenants/{$tenant->id}/billing/extend-trial", ['days' => 91])->assertStatus(422)->assertJsonValidationErrors('days');
});

it('marca y quita la cortesía', function () {
    $tenant = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(3)]);

    $this->postJson("/api/platform/tenants/{$tenant->id}/billing/complimentary", ['pharmacies' => 3, 'centers' => 4, 'users' => 9])->assertOk()
        ->assertJsonPath('data.billing_status', 'complimentary')
        ->assertJsonPath('data.limits', ['pharmacies' => 3, 'centers' => 4, 'users' => 9])
        ->assertJsonPath('data.trial_ends_at', null);

    $this->postJson("/api/platform/tenants/{$tenant->id}/billing/restart-trial")->assertOk()
        ->assertJsonPath('data.billing_status', 'trialing');
});

it('los límites manuales solo valen en prueba o cortesía y respetan el uso', function () {
    $active = makeTenant();
    $this->putJson("/api/platform/tenants/{$active->id}/billing/limits", ['pharmacies' => 2, 'centers' => 0, 'users' => 2])
        ->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');

    $trial = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(3)]);
    User::factory()->for($trial)->count(3)->create();
    $this->putJson("/api/platform/tenants/{$trial->id}/billing/limits", ['pharmacies' => 2, 'centers' => 0, 'users' => 2])
        ->assertStatus(422)->assertJsonPath('code', 'PLAN_BELOW_USAGE');
    $this->putJson("/api/platform/tenants/{$trial->id}/billing/limits", ['pharmacies' => 2, 'centers' => 1, 'users' => 5])
        ->assertOk()->assertJsonPath('data.limits.users', 5);
});

it('pospone el borrado de una cuenta caducada', function () {
    $tenant = makeTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->addDays(2)]);
    $before = $tenant->purge_scheduled_at->copy();

    $this->postJson("/api/platform/tenants/{$tenant->id}/billing/postpone-purge", ['days' => 30])->assertOk();

    expect($tenant->refresh()->purge_scheduled_at->toDateString())->toBe($before->addDays(30)->toDateString());
});

it('fuerza el borrado solo de cuentas caducadas y con el nombre exacto', function () {
    $active = makeTenant(['name' => 'Farmacia Activa']);
    $this->postJson("/api/platform/tenants/{$active->id}/billing/purge", ['confirm_name' => 'Farmacia Activa'])
        ->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');

    $expired = makeTenant(['name' => 'Farmacia Vencida', 'billing_status' => 'expired', 'purge_scheduled_at' => now()->addDays(10)]);
    $this->postJson("/api/platform/tenants/{$expired->id}/billing/purge", ['confirm_name' => 'farmacia vencida'])
        ->assertStatus(422)->assertJsonValidationErrors('confirm_name');
    $this->postJson("/api/platform/tenants/{$expired->id}/billing/purge", ['confirm_name' => 'Farmacia Vencida'])->assertNoContent();

    expect(Tenant::query()->find($expired->id))->toBeNull();
});

it('un usuario de cliente no puede usar las acciones de plataforma', function () {
    $tenant = makeTenant();
    Sanctum::actingAs(makeTenantUser($tenant, role: 'Titular'));

    $this->postJson("/api/platform/tenants/{$tenant->id}/billing/extend-trial", ['days' => 7])->assertStatus(403);
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Platform/TenantBillingTest.php`
Resultado esperado: FAIL con 404.

- [ ] **Paso 3: Implementar**

Añadir a `BillingLifecycle`:

```php
    public function extendTrial(Tenant $tenant, int $days): void
    {
        if (! in_array($tenant->billing_status, [BillingStatus::Trialing, BillingStatus::Expired], true)) {
            throw ApiException::invalidTransition('Solo se puede ampliar la prueba de una cuenta en prueba o bloqueada.');
        }

        $from = $tenant->trial_ends_at !== null && $tenant->trial_ends_at->isFuture() ? $tenant->trial_ends_at : now();

        $tenant->forceFill([
            'billing_status' => BillingStatus::Trialing,
            'trial_ends_at' => $from->copy()->addDays($days),
            'billing_blocked_at' => null,
            'purge_scheduled_at' => null,
        ])->save();
    }

    public function makeComplimentary(Tenant $tenant, PlanQuantities $plan): void
    {
        $tenant->forceFill([
            'billing_status' => BillingStatus::Complimentary,
            'trial_ends_at' => null,
            'billing_blocked_at' => null,
            'purge_scheduled_at' => null,
            'max_pharmacies' => $plan->pharmacies,
            'max_centers' => $plan->centers,
            'max_users' => $plan->users,
        ])->save();
    }

    public function restartTrial(Tenant $tenant): void
    {
        if ($tenant->billing_status !== BillingStatus::Complimentary) {
            throw ApiException::invalidTransition('Solo se puede reiniciar la prueba de una cuenta de cortesía.');
        }

        $tenant->forceFill([
            'billing_status' => BillingStatus::Trialing,
            'trial_ends_at' => now()->addDays((int) config('gesfar.billing.trial_days')),
        ])->save();
    }

    public function postponePurge(Tenant $tenant, int $days): void
    {
        if ($tenant->billing_status !== BillingStatus::Expired || $tenant->purge_scheduled_at === null) {
            throw ApiException::invalidTransition('Solo se puede posponer el borrado de una cuenta bloqueada.');
        }

        $tenant->forceFill(['purge_scheduled_at' => $tenant->purge_scheduled_at->copy()->addDays($days)])->save();
    }
```

(Con los `use` de `ApiException` y `PlanQuantities`.)

`DaysRequest`:
- `authorize()` devuelve `true` (la protección la pone el middleware `platform`);
- reglas `['days' => ['required', 'integer', 'min:1', 'max:90']]`.

`PlanLimitsRequest`:
- `authorize()` devuelve `true`;
- reglas `PlanQuantities::rules()`;
- método `plan(): PlanQuantities`.

`ForcePurgeRequest`:
- `authorize()` devuelve `true`;
- reglas `['confirm_name' => ['required', 'string']]`.

`api/app/Http/Controllers/Platform/TenantBillingController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Platform;

use App\Enums\BillingStatus;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\DaysRequest;
use App\Http\Requests\Platform\ForcePurgeRequest;
use App\Http\Requests\Platform\PlanLimitsRequest;
use App\Http\Resources\Platform\TenantResource;
use App\Models\Tenant;
use App\Services\Billing\BillingLifecycle;
use App\Services\Billing\TenantBillingSync;
use App\Services\Purge\TenantPurger;
use App\Support\Billing\PlanLimits;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class TenantBillingController extends Controller
{
    public function __construct(private readonly BillingLifecycle $lifecycle) {}

    public function extendTrial(DaysRequest $request, Tenant $tenant): TenantResource
    {
        $this->lifecycle->extendTrial($tenant, $request->integer('days'));

        return $this->resource($tenant);
    }

    public function complimentary(PlanLimitsRequest $request, Tenant $tenant, PlanLimits $limits): TenantResource
    {
        $limits->assertFits($tenant, $request->plan());
        $this->lifecycle->makeComplimentary($tenant, $request->plan());

        return $this->resource($tenant);
    }

    public function restartTrial(Tenant $tenant): TenantResource
    {
        $this->lifecycle->restartTrial($tenant);

        return $this->resource($tenant);
    }

    public function limits(PlanLimitsRequest $request, Tenant $tenant, PlanLimits $limits, TenantBillingSync $sync): TenantResource
    {
        if (! in_array($tenant->billing_status, [BillingStatus::Trialing, BillingStatus::Complimentary], true)) {
            throw ApiException::invalidTransition('Los límites de una suscripción de pago vienen de Stripe.');
        }

        $limits->assertFits($tenant, $request->plan());
        $sync->applyLimits($tenant, $request->plan());

        return $this->resource($tenant);
    }

    public function postponePurge(DaysRequest $request, Tenant $tenant): TenantResource
    {
        $this->lifecycle->postponePurge($tenant, $request->integer('days'));

        return $this->resource($tenant);
    }

    public function purge(ForcePurgeRequest $request, Tenant $tenant, TenantPurger $purger): Response
    {
        if ($tenant->billing_status !== BillingStatus::Expired) {
            throw ApiException::invalidTransition('Solo se puede borrar definitivamente una cuenta bloqueada.');
        }
        if ($request->string('confirm_name')->toString() !== $tenant->name) {
            throw ValidationException::withMessages(['confirm_name' => ['Escribe el nombre exacto del cliente para confirmar el borrado.']]);
        }

        $purger->purge($tenant);

        return response()->noContent();
    }

    private function resource(Tenant $tenant): TenantResource
    {
        return new TenantResource($tenant->refresh()->loadCount(['pharmacies', 'users']));
    }
}
```

Rutas, dentro del grupo `platform`:

```php
    Route::prefix('/tenants/{tenant}/billing')->controller(\App\Http\Controllers\Platform\TenantBillingController::class)->group(function (): void {
        Route::post('/extend-trial', 'extendTrial');
        Route::post('/complimentary', 'complimentary');
        Route::post('/restart-trial', 'restartTrial');
        Route::put('/limits', 'limits');
        Route::post('/postpone-purge', 'postponePurge');
        Route::post('/purge', 'purge');
    });
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `composer test`
Resultado esperado: toda la suite en verde.

- [ ] **Paso 5: Lint, análisis y commit**

```bash
composer format && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): acciones de facturación del super-administrador (prueba, cortesía, límites y borrado)

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 12: Documentación y guía de verificación con Stripe en modo test

**Archivos:**
- Crear: `docs/superpowers/runbooks/stripe-modo-test.md`
- Modificar: `CLAUDE.md` (sección de facturación)

- [ ] **Paso 1: Guía de Stripe en modo test**

`docs/superpowers/runbooks/stripe-modo-test.md`:

````markdown
# Stripe en modo test (Gesfar)

## Configuración inicial (una vez)
1. En el dashboard de Stripe, en modo **test**:
   - crear el producto "Gesfar";
   - crear tres precios **recurrentes mensuales, por unidad, en EUR**: "Farmacia", "Centro" y "Trabajador";
   - crear un **Tax Rate** "IVA 21 %" exclusivo (no incluido en el precio).
2. Configurar el **Customer Portal**: habilitar el método de pago, las facturas y la cancelación, y **deshabilitar el cambio de plan**.
3. En `api/.env`, rellenar `STRIPE_KEY`, `STRIPE_SECRET`, `STRIPE_PRICE_PHARMACY`, `STRIPE_PRICE_CENTER`, `STRIPE_PRICE_USER` y `STRIPE_TAX_RATE_ID`.
4. Webhooks en local:
   ```bash
   stripe login
   stripe listen --forward-to localhost:8001/api/stripe/webhook
   ```
   Copiar el `whsec_…` que imprime en `STRIPE_WEBHOOK_SECRET`.

## Verificación manual
| # | Paso | Resultado esperado |
|---|---|---|
| 1 | `GET /api/public/pricing` | Precios reales de Stripe |
| 2 | Alta autónoma en `/registro` | Cuenta en prueba y email de contraseña en el log |
| 3 | "Activar suscripción" con la tarjeta `4242 4242 4242 4242` | Webhook → `billing_status=active` y límites del plan |
| 4 | Cambiar plan (+1 centro) | Prorrateo en Stripe y `max_centers` actualizado |
| 5 | Portal | Se ve la factura con IVA 21 % |
| 6 | Cambiar la tarjeta a `4000 0000 0000 0341` y forzar el cobro (`stripe trigger invoice.payment_failed` o avanzar el reloj con un *test clock*) | `past_due` y email de cobro fallido |
| 7 | Cancelar en el portal (inmediata) | `expired`, fecha de borrado y email |
| 8 | Reactivar desde la pantalla de bloqueo | `active` y borrado anulado |
````

- [ ] **Paso 2: CLAUDE.md**

En "Reglas de arquitectura (no negociables)", añadir:

```markdown
- **Facturación:** toda llamada a Stripe pasa por `App\Contracts\BillingGateway` (real: `StripeBillingGateway`; pruebas: `Tests\Support\FakeBillingGateway`, enlazado en `TestCase`). Nunca llamar a Cashier/Stripe directamente desde controladores.
- `billing_status` solo lo cambian `BillingLifecycle` y `TenantBillingSync`. Las rutas de cliente usan el grupo `tenant` (exige suscripción, 402 `SUBSCRIPTION_REQUIRED`); las de `api/billing/*` usan `tenant.billing`.
- Al crear farmacias, centros o usuarios llamar a `PlanLimits::assertCanAdd($tenant, 'pharmacies'|'centers'|'users')`. Cada recurso nuevo registra su contador con `PlanUsage::registerCounter()`.
- Cada módulo con datos de cliente registra un `TenantDataPurger` (tag `gesfar.purgers`, antes de `CoreTenantPurger`) y debe pasar `PurgeTenantsTest` (no quedan filas con su `tenant_id`).
```

En los comandos de `api/`, añadir:

```bash
php artisan schedule:work              # ejecuta expire-trials, billing-reminders y purge-tenants en local
stripe listen --forward-to localhost:8001/api/stripe/webhook   # webhooks en local (ver docs/superpowers/runbooks/stripe-modo-test.md)
```

- [ ] **Paso 3: Comprobación final y commit**

```bash
cd api && composer test && composer lint && composer analyse
cd .. && git add CLAUDE.md docs/superpowers/runbooks && git commit -m "docs: reglas de facturación y guía de Stripe en modo test

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```
