# Hito 1A: Plan de implementación de los cimientos de la API

> **Para agentes que ejecuten este plan:** usad obligatoriamente la sub-skill superpowers:subagent-driven-development (recomendada) o superpowers:executing-plans para ir tarea por tarea. Los pasos usan casillas (`- [ ]`) para el seguimiento.

**Objetivo:** dejar lista la API Laravel 12 de Gesfar con:
- aislamiento entre clientes (fail-closed);
- login con Sanctum;
- roles y permisos por cliente;
- formato de errores unificado;
- recuperación y alta de contraseña;
- la plataforma del Super-administrador (clientes y solicitudes de demo);
- CI en verde.

**Arquitectura:**
- Base de datos compartida, con `tenant_id` en cada tabla de cliente.
- El cliente actual vive en `TenantContext`. Lo rellena el middleware `tenant` a partir del usuario autenticado, y lo leen el scope global `TenantScope` y Spatie (modo teams, `team_id = tenant_id`).
- Organización del código: Controller fino → FormRequest → Service → Model → Resource.
- Todos los errores pasan por `ApiErrorRenderer` y salen con el formato `{message, code, errors?}`.

**Stack técnico:** PHP 8.4, Laravel 12, Sanctum 4, spatie/laravel-permission 6 (teams), Pest, Pint, Larastan. MariaDB 12 en local y MySQL 8 en CI.

**Especificación:** `docs/superpowers/specs/2026-10-06-gesfar-fase1-design.md`. Este plan cubre la parte de la API del hito 1 (§10.1). La web va en `2026-10-06-hito1b-cimientos-web.md`.

## Restricciones globales

- PHP `^8.4` y `laravel/framework` `^12.0`. No subir a Laravel 13 en este hito.
- `declare(strict_types=1);` en todos los archivos PHP nuevos de `app/`.
- Todo error de `/api/*` responde `{ "message": string, "code": string }`, y añade `"errors": {campo: [..]}` solo en los 422.
  - Códigos: `UNAUTHENTICATED`, `FORBIDDEN`, `NOT_FOUND`, `VALIDATION_FAILED`, `INVALID_TRANSITION`, `TENANT_SUSPENDED`, `USER_DISABLED`, `INVALID_CREDENTIALS`, `LAST_OWNER`, `RESOURCE_IN_USE`, `TOO_MANY_REQUESTS`, `HTTP_ERROR` y `SERVER_ERROR`.
- Respuestas correctas: `{ "data": ... }`. Los listados paginados añaden `{ "meta": { "current_page", "per_page", "total", "last_page" } }`. `per_page` máximo 100.
- Los textos visibles para el usuario van en español. El código y los identificadores, en inglés.
- **`tenant_id` nunca va en `$fillable`** y nunca se acepta desde la petición.
- El cliente actual **solo** se obtiene de `auth()->user()->tenant_id`.
- `User` no usa `BelongsToTenant`. Para consultar usuarios de un cliente se usa `User::inCurrentTenant()`.
- Los emails se guardan en minúsculas y sin espacios.
- Guard de Spatie: `web` en todos los roles y permisos.
- No hay credenciales en seeders ni en el código.
- BD local: MariaDB (`brew services`) en `127.0.0.1:3306`, bases `gesfar` y `gesfar_test`, usuario y contraseña `gesfar`/`gesfar`.
- Commits convencionales en español (`feat(api): …`, `test(api): …`, `chore(api): …`), terminados en:
  ```
  Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
  ```
- Todos los comandos se ejecutan desde `/Users/pomo/Documents/App/farmacias/api` salvo que se diga otra cosa.

## Puntos de atención en la revisión

Cosas que la especificación implica pero que es fácil romper. Cada una tiene su prueba en la tarea indicada:

1. **Mayúsculas y espacios en el email.** `OWNER@Farmacia.com ` debe autenticarse igual que `owner@farmacia.com`, y no se puede crear un Titular con un email que solo cambie en mayúsculas (tareas 5 y 9).
2. **Token vivo de un cliente suspendido.** Si el cliente se suspende a mitad de una sesión, la siguiente petición no puede devolver datos: el token queda revocado, y aunque no lo estuviera, el middleware responde `TENANT_SUSPENDED` (tareas 5 y 9).
3. **Cruce de mundos.** Un usuario de plataforma que llama a una ruta de cliente, o un usuario de cliente que llama a `/platform`, recibe 403 `FORBIDDEN` y nunca datos (tareas 5 y 9).
4. **Clientes sin `Accept: application/json`.** Una ruta protegida sin token responde un 401 en JSON, no un 500 por redirigir a una ruta `login` que no existe (tarea 5).
5. **Reutilizar tokens de contraseña.** Un token ya usado no vale otra vez, y un token de recuperación no sirve como token de alta ni al revés (tarea 6).

---

### Tarea 1: Esqueleto de la API, herramientas de calidad y CI

**Archivos:**
- Crear: `api/` (Laravel 12), `api/phpstan.neon`, `api/routes/api.php` (lo genera `install:api`), `.github/workflows/api.yml`
- Modificar: `api/phpunit.xml`, `api/.env.example`, `api/composer.json` (scripts), `api/tests/Pest.php`
- Borrar: `api/tests/Feature/ExampleTest.php`, `api/tests/Unit/ExampleTest.php`, `api/package.json`, `api/vite.config.js`, `api/resources/js`, `api/resources/css`
- Test: `api/tests/Feature/HealthTest.php`

**Interfaces:**
- Produce: `GET /api/health` → `{"data":{"status":"ok"}}`. Comandos: `composer test`, `composer lint`, `composer analyse`.

- [ ] **Paso 1: Crear el proyecto y las bases de datos**

```bash
cd /Users/pomo/Documents/App/farmacias
composer create-project laravel/laravel:^12.0 api
mysql -uactivadosis -pactivadosis -h127.0.0.1 -e "
CREATE DATABASE IF NOT EXISTS gesfar CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE IF NOT EXISTS gesfar_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'gesfar'@'localhost' IDENTIFIED BY 'gesfar';
CREATE USER IF NOT EXISTS 'gesfar'@'127.0.0.1' IDENTIFIED BY 'gesfar';
GRANT ALL PRIVILEGES ON gesfar.* TO 'gesfar'@'localhost';
GRANT ALL PRIVILEGES ON gesfar.* TO 'gesfar'@'127.0.0.1';
GRANT ALL PRIVILEGES ON gesfar_test.* TO 'gesfar'@'localhost';
GRANT ALL PRIVILEGES ON gesfar_test.* TO 'gesfar'@'127.0.0.1';
FLUSH PRIVILEGES;"
```

- [ ] **Paso 2: Instalar Sanctum, Pest, Larastan y el idioma español**

```bash
cd api
php artisan install:api --without-migration-prompt
composer require pestphp/pest pestphp/pest-plugin-laravel --dev --with-all-dependencies
./vendor/bin/pest --init
composer require larastan/larastan --dev
composer require laravel-lang/common --dev
php artisan lang:add es
rm -rf tests/Feature/ExampleTest.php tests/Unit/ExampleTest.php package.json vite.config.js resources/js resources/css
```

- [ ] **Paso 3: Configurar el entorno**

En `api/.env.example` y en `api/.env`, sustituir el bloque de BD e idioma por:

```dotenv
APP_NAME=Gesfar
APP_LOCALE=es
APP_FALLBACK_LOCALE=es
APP_FAKER_LOCALE=es_ES

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=gesfar
DB_USERNAME=gesfar
DB_PASSWORD=gesfar

FRONT_URL=http://localhost:3000
CORS_ALLOWED_ORIGINS=http://localhost:3000
DEMO_NOTIFY_EMAIL=
SUPERADMIN_EMAIL=
SUPERADMIN_NAME=
SUPERADMIN_PASSWORD=

MAIL_MAILER=log
QUEUE_CONNECTION=database
```

En `api/phpunit.xml`, dentro de `<php>`, sustituir las líneas `DB_CONNECTION` y `DB_DATABASE` (sqlite) por:

```xml
<env name="DB_CONNECTION" value="mysql"/>
<env name="DB_HOST" value="127.0.0.1"/>
<env name="DB_DATABASE" value="gesfar_test"/>
<env name="DB_USERNAME" value="gesfar"/>
<env name="DB_PASSWORD" value="gesfar"/>
<env name="APP_LOCALE" value="es"/>
```

Crear `api/phpstan.neon`:

```neon
includes:
    - vendor/larastan/larastan/extension.neon

parameters:
    paths:
        - app
    level: 6
```

En `api/composer.json`, sección `"scripts"`, añadir:

```json
"test": "pest",
"lint": "pint --test",
"format": "pint",
"analyse": "phpstan analyse --memory-limit=1G"
```

(Si ya existe un script `test`, sustituirlo.)

Sustituir `api/tests/Pest.php` por:

```php
<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');
```

- [ ] **Paso 4: Escribir la prueba que falla**

`api/tests/Feature/HealthTest.php`:

```php
<?php

declare(strict_types=1);

it('responde ok en /api/health', function () {
    $this->getJson('/api/health')
        ->assertOk()
        ->assertExactJson(['data' => ['status' => 'ok']]);
});
```

- [ ] **Paso 5: Ejecutar la prueba y comprobar que falla**

Ejecutar: `composer test`
Resultado esperado: FAIL con 404 en `/api/health`.

- [ ] **Paso 6: Implementar**

Sustituir el contenido de `api/routes/api.php` por:

```php
<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => response()->json(['data' => ['status' => 'ok']]));
```

- [ ] **Paso 7: Ejecutar las pruebas, Pint y Larastan**

Ejecutar: `composer test && composer format && composer lint && composer analyse`
Resultado esperado: 1 prueba pasada, Pint sin cambios pendientes y Larastan con `[OK] No errors`.

- [ ] **Paso 8: Workflow de CI**

Crear `.github/workflows/api.yml` (en la raíz del repositorio):

```yaml
name: API

on:
  push:
    branches: [main, develop]
    paths: ['api/**', '.github/workflows/api.yml']
  pull_request:
    paths: ['api/**', '.github/workflows/api.yml']

jobs:
  test:
    runs-on: ubuntu-latest
    defaults:
      run:
        working-directory: api
    services:
      mysql:
        image: mysql:8.0
        env:
          MYSQL_DATABASE: gesfar_test
          MYSQL_USER: gesfar
          MYSQL_PASSWORD: gesfar
          MYSQL_ROOT_PASSWORD: root
        ports: ['3306:3306']
        options: >-
          --health-cmd="mysqladmin ping -h 127.0.0.1 -proot"
          --health-interval=10s --health-timeout=5s --health-retries=10
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.4'
          extensions: pdo_mysql, intl, gd, zip, bcmath
          coverage: none
      - run: composer install --no-interaction --prefer-dist --no-progress
      - run: cp .env.example .env && php artisan key:generate
      - run: vendor/bin/pint --test
      - run: vendor/bin/phpstan analyse --memory-limit=1G --no-progress
      - run: vendor/bin/pest
```

- [ ] **Paso 9: Commit**

```bash
cd /Users/pomo/Documents/App/farmacias
git add api .github/workflows/api.yml
git commit -m "chore(api): esqueleto Laravel 12 con Sanctum, Pest, Larastan y CI

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 2: Formato de errores unificado

**Archivos:**
- Crear: `api/app/Support/Api/ErrorCode.php`, `api/app/Exceptions/ApiException.php`, `api/app/Support/Api/ApiErrorRenderer.php`
- Modificar: `api/bootstrap/app.php` (`withExceptions`, `withMiddleware`)
- Test: `api/tests/Feature/ErrorFormatTest.php`

**Interfaces:**
- Produce:
  - `enum App\Support\Api\ErrorCode: string`, con los casos `Unauthenticated`, `Forbidden`, `NotFound`, `ValidationFailed`, `InvalidTransition`, `TenantSuspended`, `UserDisabled`, `InvalidCredentials`, `LastOwner`, `ResourceInUse`, `TooManyRequests`, `HttpError` y `ServerError`.
  - `App\Exceptions\ApiException(ErrorCode $errorCode, string $message, int $status = 400)`.
  - `ApiException::forbidden(string $message = 'No tienes permiso para realizar esta acción.'): self`.
  - `ApiException::invalidTransition(string $message): self` (422).

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/ErrorFormatTest.php`:

```php
<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Models\User;
use App\Support\Api\ErrorCode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::middleware('api')->prefix('api/_test')->group(function () {
        Route::get('/api-exception', fn () => throw new ApiException(ErrorCode::LastOwner, 'Debe quedar al menos un Titular.', 409));
        Route::post('/validation', fn (Request $request) => $request->validate(['name' => 'required']));
        Route::get('/model', fn () => User::query()->findOrFail(999999));
        Route::get('/forbidden', fn () => throw new AuthorizationException());
        Route::get('/auth', fn () => throw new AuthenticationException());
        Route::get('/boom', fn () => throw new RuntimeException('secreto interno'));
    });
});

it('renderiza ApiException con su código y estado', function () {
    $this->getJson('/api/_test/api-exception')
        ->assertStatus(409)
        ->assertExactJson(['message' => 'Debe quedar al menos un Titular.', 'code' => 'LAST_OWNER']);
});

it('renderiza la validación con errors por campo', function () {
    $this->postJson('/api/_test/validation', [])
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonPath('message', 'Los datos enviados no son válidos.')
        ->assertJsonStructure(['message', 'code', 'errors' => ['name']]);
});

it('renderiza modelo no encontrado y ruta inexistente como NOT_FOUND', function () {
    $this->getJson('/api/_test/model')->assertStatus(404)
        ->assertExactJson(['message' => 'Recurso no encontrado.', 'code' => 'NOT_FOUND']);
    $this->getJson('/api/no-existe')->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
});

it('renderiza falta de permiso como FORBIDDEN', function () {
    $this->getJson('/api/_test/forbidden')->assertStatus(403)
        ->assertExactJson(['message' => 'No tienes permiso para realizar esta acción.', 'code' => 'FORBIDDEN']);
});

it('renderiza no autenticado como UNAUTHENTICATED', function () {
    $this->getJson('/api/_test/auth')->assertStatus(401)
        ->assertExactJson(['message' => 'No autenticado.', 'code' => 'UNAUTHENTICATED']);
});

it('oculta los detalles de un error interno cuando debug está desactivado', function () {
    config(['app.debug' => false]);

    $this->getJson('/api/_test/boom')->assertStatus(500)
        ->assertExactJson(['message' => 'Error interno del servidor.', 'code' => 'SERVER_ERROR']);
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/ErrorFormatTest.php`
Resultado esperado: FAIL con `Class "App\Exceptions\ApiException" not found`.

- [ ] **Paso 3: Implementar**

`api/app/Support/Api/ErrorCode.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Api;

enum ErrorCode: string
{
    case Unauthenticated = 'UNAUTHENTICATED';
    case Forbidden = 'FORBIDDEN';
    case NotFound = 'NOT_FOUND';
    case ValidationFailed = 'VALIDATION_FAILED';
    case InvalidTransition = 'INVALID_TRANSITION';
    case TenantSuspended = 'TENANT_SUSPENDED';
    case UserDisabled = 'USER_DISABLED';
    case InvalidCredentials = 'INVALID_CREDENTIALS';
    case LastOwner = 'LAST_OWNER';
    case ResourceInUse = 'RESOURCE_IN_USE';
    case TooManyRequests = 'TOO_MANY_REQUESTS';
    case HttpError = 'HTTP_ERROR';
    case ServerError = 'SERVER_ERROR';
}
```

`api/app/Exceptions/ApiException.php`:

```php
<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Support\Api\ErrorCode;
use RuntimeException;

class ApiException extends RuntimeException
{
    public function __construct(
        public readonly ErrorCode $errorCode,
        string $message,
        public readonly int $status = 400,
    ) {
        parent::__construct($message);
    }

    public static function forbidden(string $message = 'No tienes permiso para realizar esta acción.'): self
    {
        return new self(ErrorCode::Forbidden, $message, 403);
    }

    public static function invalidTransition(string $message): self
    {
        return new self(ErrorCode::InvalidTransition, $message, 422);
    }
}
```

`api/app/Support/Api/ApiErrorRenderer.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Exceptions\ApiException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

final class ApiErrorRenderer
{
    public static function render(Throwable $e): ?JsonResponse
    {
        return match (true) {
            $e instanceof ApiException => self::json($e->getMessage(), $e->errorCode, $e->status),
            $e instanceof ValidationException => self::json('Los datos enviados no son válidos.', ErrorCode::ValidationFailed, 422, $e->errors()),
            $e instanceof AuthenticationException => self::json('No autenticado.', ErrorCode::Unauthenticated, 401),
            $e instanceof AuthorizationException, $e instanceof AccessDeniedHttpException => self::json('No tienes permiso para realizar esta acción.', ErrorCode::Forbidden, 403),
            $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException => self::json('Recurso no encontrado.', ErrorCode::NotFound, 404),
            $e instanceof ThrottleRequestsException => self::json('Demasiadas peticiones. Inténtalo de nuevo en un momento.', ErrorCode::TooManyRequests, 429),
            $e instanceof HttpExceptionInterface => self::json($e->getMessage() !== '' ? $e->getMessage() : 'Error en la petición.', ErrorCode::HttpError, $e->getStatusCode()),
            default => config('app.debug') ? null : self::json('Error interno del servidor.', ErrorCode::ServerError, 500),
        };
    }

    /**
     * @param  array<string, array<int, string>>|null  $errors
     */
    private static function json(string $message, ErrorCode $code, int $status, ?array $errors = null): JsonResponse
    {
        $body = ['message' => $message, 'code' => $code->value];

        if ($errors !== null) {
            $body['errors'] = $errors;
        }

        return response()->json($body, $status);
    }
}
```

En `api/bootstrap/app.php`, sustituir el bloque `->withExceptions(...)` por:

```php
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        $exceptions->render(fn (Throwable $e, Request $request) => $request->is('api/*') ? ApiErrorRenderer::render($e) : null);
    })
```

y añadir arriba los `use`:

```php
use App\Support\Api\ApiErrorRenderer;
use Illuminate\Http\Request;
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `composer test`
Resultado esperado: todas pasan (7 pruebas).

- [ ] **Paso 5: Lint, análisis y commit**

```bash
composer format && composer analyse
cd .. && git add api && git commit -m "feat(api): formato de errores unificado {message, code, errors}

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 3: Núcleo multi-cliente (Tenant, TenantContext, BelongsToTenant, Pharmacy)

**Archivos:**
- Crear:
  - Migraciones: `api/database/migrations/2026_10_06_000000_create_tenants_table.php`, `api/database/migrations/2026_10_06_000001_add_tenant_fields_to_users_table.php`, `api/database/migrations/2026_10_06_000002_create_pharmacies_table.php`
  - `api/app/Enums/TenantStatus.php`, `api/app/Models/Tenant.php`, `api/app/Models/Pharmacy.php`
  - `api/app/Support/Tenancy/TenantContext.php`, `api/app/Support/Tenancy/TenantScope.php`, `api/app/Support/Tenancy/BelongsToTenant.php`, `api/app/Support/Tenancy/MissingTenantContextException.php`
  - Factories: `api/database/factories/TenantFactory.php`, `api/database/factories/PharmacyFactory.php`
- Modificar: `api/app/Models/User.php`, `api/database/factories/UserFactory.php`, `api/app/Providers/AppServiceProvider.php`
- Test: `api/tests/Feature/Tenancy/BelongsToTenantTest.php`

**Interfaces:**
- Produce:
  - `enum App\Enums\TenantStatus: string` con `Active='active'`, `Suspended='suspended'` y `Cancelled='cancelled'`.
  - `App\Models\Tenant`: `status: TenantStatus`; relaciones `pharmacies(): HasMany` (sin scope global) y `users(): HasMany`.
  - `App\Support\Tenancy\TenantContext` (scoped singleton):
    - `set(?Tenant): void`, `clear(): void`, `has(): bool`, `tenant(): Tenant`, `id(): int`
    - `runAs(Tenant, callable): mixed`, que restaura el contexto anterior.
  - Trait `App\Support\Tenancy\BelongsToTenant`, que aporta el scope global `TenantScope`, el autorrelleno de `tenant_id` y la relación `tenant()`.
  - `App\Models\Pharmacy` (usa `BelongsToTenant`); relación `users(): BelongsToMany`.
  - `App\Models\User`:
    - relaciones `tenant(): BelongsTo` y `pharmacies(): BelongsToMany`;
    - scope `inCurrentTenant()`;
    - casts `active` y `is_superadmin` como bool, `last_login_at` como datetime;
    - el email se normaliza a minúsculas.
  - `UserFactory`, con el estado `superadmin()`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Tenancy/BelongsToTenantTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\MissingTenantContextException;
use App\Support\Tenancy\TenantContext;

beforeEach(fn () => app(TenantContext::class)->clear());

it('filtra las consultas por el cliente del contexto', function () {
    [$a, $b] = Tenant::factory()->count(2)->create();
    $context = app(TenantContext::class);

    $context->runAs($a, fn () => Pharmacy::factory()->count(2)->create());
    $context->runAs($b, fn () => Pharmacy::factory()->create());

    expect($context->runAs($a, fn () => Pharmacy::query()->count()))->toBe(2)
        ->and($context->runAs($b, fn () => Pharmacy::query()->count()))->toBe(1);
});

it('asigna el tenant_id del contexto e ignora cualquier otro valor', function () {
    [$a, $b] = Tenant::factory()->count(2)->create();

    $pharmacy = app(TenantContext::class)->runAs($a, function () use ($b) {
        $pharmacy = Pharmacy::factory()->make();
        $pharmacy->forceFill(['tenant_id' => $b->id])->save();

        return $pharmacy;
    });

    expect($pharmacy->tenant_id)->toBe($a->id);
});

it('no encuentra registros de otro cliente por ID', function () {
    [$a, $b] = Tenant::factory()->count(2)->create();
    $context = app(TenantContext::class);
    $foreign = $context->runAs($b, fn () => Pharmacy::factory()->create());

    expect($context->runAs($a, fn () => Pharmacy::query()->find($foreign->id)))->toBeNull();
});

it('falla cerrado al consultar sin contexto', function () {
    expect(fn () => Pharmacy::query()->count())->toThrow(MissingTenantContextException::class);
});

it('falla cerrado al crear sin contexto', function () {
    expect(fn () => Pharmacy::factory()->create())->toThrow(MissingTenantContextException::class);
});

it('runAs restaura el contexto anterior incluso si hay excepción', function () {
    [$a, $b] = Tenant::factory()->count(2)->create();
    $context = app(TenantContext::class);
    $context->set($a);

    try {
        $context->runAs($b, fn () => throw new RuntimeException('x'));
    } catch (RuntimeException) {
    }

    expect($context->id())->toBe($a->id);
});

it('normaliza el email del usuario a minúsculas sin espacios', function () {
    $user = User::factory()->create(['email' => '  Ana@Farmacia.COM ']);

    expect($user->email)->toBe('ana@farmacia.com');
});

it('inCurrentTenant limita los usuarios al cliente del contexto', function () {
    [$a, $b] = Tenant::factory()->count(2)->create();
    User::factory()->for($a)->count(2)->create();
    User::factory()->for($b)->create();
    User::factory()->superadmin()->create();

    expect(app(TenantContext::class)->runAs($a, fn () => User::query()->inCurrentTenant()->count()))->toBe(2);
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Tenancy`
Resultado esperado: FAIL con `Class "App\Models\Pharmacy" not found`.

- [ ] **Paso 3: Migraciones**

`api/database/migrations/2026_10_06_000000_create_tenants_table.php`:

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
        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('cif', 20)->nullable();
            $table->string('contact_email');
            $table->string('contact_phone', 30)->nullable();
            $table->string('status', 20)->default('active')->index();
            $table->text('notes')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
```

`api/database/migrations/2026_10_06_000001_add_tenant_fields_to_users_table.php`:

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
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('tenant_id')->nullable()->after('id')->constrained()->restrictOnDelete();
            $table->string('last_name')->nullable()->after('name');
            $table->string('dni', 20)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('address')->nullable();
            $table->string('city', 100)->nullable();
            $table->string('province', 100)->nullable();
            $table->string('zip_code', 10)->nullable();
            $table->string('avatar_path')->nullable();
            $table->boolean('active')->default(true);
            $table->boolean('is_superadmin')->default(false);
            $table->timestamp('last_login_at')->nullable();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tenant_id');
            $table->dropColumn(['last_name', 'dni', 'phone', 'address', 'city', 'province', 'zip_code', 'avatar_path', 'active', 'is_superadmin', 'last_login_at', 'deleted_at']);
        });
    }
};
```

`api/database/migrations/2026_10_06_000002_create_pharmacies_table.php` (campos de la especificación §5.1):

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
        Schema::create('pharmacies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('nif', 20)->nullable();
            $table->string('pharmacy_number', 50)->nullable();
            $table->string('address')->nullable();
            $table->string('city', 100)->nullable();
            $table->string('province', 100)->nullable();
            $table->string('zip_code', 10)->nullable();
            $table->string('country', 100)->nullable()->default('España');
            $table->string('phone', 30)->nullable();
            $table->string('website')->nullable();
            $table->string('iban', 34)->nullable();
            $table->string('owner_name')->nullable();
            $table->string('owner_last_name')->nullable();
            $table->string('professional_college')->nullable();
            $table->string('collegiate_number', 50)->nullable();
            $table->string('owner_phone', 30)->nullable();
            $table->string('owner_email')->nullable();
            foreach (['order_manager', 'order_manager_2', 'robot_manager', 'robot_manager_2'] as $prefix) {
                $table->string($prefix)->nullable();
                $table->string($prefix.'_phone', 30)->nullable();
                $table->string($prefix.'_email')->nullable();
            }
            $table->boolean('has_robot')->default(false);
            $table->boolean('has_robot_space')->default(false);
            $table->decimal('robot_space_area', 8, 2)->nullable();
            $table->unsignedSmallInteger('num_technicians')->nullable();
            $table->unsignedSmallInteger('num_pharmacists')->nullable();
            $table->boolean('has_spd_experience')->default(false);
            $table->unsignedInteger('num_spd_patients')->nullable();
            $table->string('current_system')->nullable();
            $table->json('pharmacy_systems')->nullable();
            $table->boolean('has_center_management_experience')->default(false);
            $table->timestamps();
            $table->softDeletes();
            $table->index(['tenant_id', 'name']);
        });

        Schema::create('pharmacy_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pharmacy_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['pharmacy_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pharmacy_user');
        Schema::dropIfExists('pharmacies');
    }
};
```

- [ ] **Paso 4: Núcleo de tenancy**

`api/app/Enums/TenantStatus.php`:

```php
<?php

declare(strict_types=1);

namespace App\Enums;

enum TenantStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
    case Cancelled = 'cancelled';
}
```

`api/app/Support/Tenancy/MissingTenantContextException.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use LogicException;

final class MissingTenantContextException extends LogicException
{
    public function __construct()
    {
        parent::__construct('No hay un cliente activo en el contexto: la operación se bloquea por seguridad.');
    }
}
```

`api/app/Support/Tenancy/TenantContext.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use App\Models\Tenant;

final class TenantContext
{
    private ?Tenant $tenant = null;

    public function set(?Tenant $tenant): void
    {
        $this->tenant = $tenant;
    }

    public function clear(): void
    {
        $this->set(null);
    }

    public function has(): bool
    {
        return $this->tenant !== null;
    }

    public function tenant(): Tenant
    {
        return $this->tenant ?? throw new MissingTenantContextException();
    }

    public function id(): int
    {
        return $this->tenant()->id;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function runAs(Tenant $tenant, callable $callback): mixed
    {
        $previous = $this->tenant;
        $this->set($tenant);

        try {
            return $callback();
        } finally {
            $this->set($previous);
        }
    }
}
```

`api/app/Support/Tenancy/TenantScope.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

final class TenantScope implements Scope
{
    /**
     * @param  Builder<Model>  $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        $builder->where($model->qualifyColumn('tenant_id'), app(TenantContext::class)->id());
    }
}
```

`api/app/Support/Tenancy/BelongsToTenant.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use App\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Aísla el modelo por cliente: scope global fail-closed y tenant_id autorrellenado desde TenantContext.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope());

        static::creating(function (Model $model): void {
            $model->setAttribute('tenant_id', app(TenantContext::class)->id());
        });
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
```

En `api/app/Providers/AppServiceProvider.php`, método `register()`:

```php
$this->app->scoped(\App\Support\Tenancy\TenantContext::class);
```

- [ ] **Paso 5: Modelos y factories**

`api/app/Models/Tenant.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TenantStatus;
use App\Support\Tenancy\TenantScope;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tenant extends Model
{
    /** @use HasFactory<TenantFactory> */
    use HasFactory;

    protected $fillable = ['name', 'cif', 'contact_email', 'contact_phone', 'notes'];

    protected function casts(): array
    {
        return [
            'status' => TenantStatus::class,
            'suspended_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === TenantStatus::Active;
    }

    /**
     * Uso exclusivo de la plataforma: quita el scope de cliente porque la FK ya limita los resultados.
     *
     * @return HasMany<Pharmacy, $this>
     */
    public function pharmacies(): HasMany
    {
        return $this->hasMany(Pharmacy::class)->withoutGlobalScope(TenantScope::class);
    }

    /**
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
```

`api/app/Models/Pharmacy.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Database\Factories\PharmacyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Pharmacy extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<PharmacyFactory> */
    use HasFactory;

    use SoftDeletes;

    protected $fillable = [
        'name', 'nif', 'pharmacy_number', 'address', 'city', 'province', 'zip_code', 'country', 'phone', 'website', 'iban',
        'owner_name', 'owner_last_name', 'professional_college', 'collegiate_number', 'owner_phone', 'owner_email',
        'order_manager', 'order_manager_phone', 'order_manager_email',
        'order_manager_2', 'order_manager_2_phone', 'order_manager_2_email',
        'robot_manager', 'robot_manager_phone', 'robot_manager_email',
        'robot_manager_2', 'robot_manager_2_phone', 'robot_manager_2_email',
        'has_robot', 'has_robot_space', 'robot_space_area', 'num_technicians', 'num_pharmacists',
        'has_spd_experience', 'num_spd_patients', 'current_system', 'pharmacy_systems', 'has_center_management_experience',
    ];

    protected function casts(): array
    {
        return [
            'has_robot' => 'boolean',
            'has_robot_space' => 'boolean',
            'robot_space_area' => 'decimal:2',
            'has_spd_experience' => 'boolean',
            'pharmacy_systems' => 'array',
            'has_center_management_experience' => 'boolean',
        ];
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }
}
```

Sustituir `api/app/Models/User.php` por:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\TenantContext;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use Notifiable;
    use SoftDeletes;

    protected $fillable = ['name', 'last_name', 'email', 'dni', 'phone', 'address', 'city', 'province', 'zip_code', 'active'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'active' => 'boolean',
            'is_superadmin' => 'boolean',
        ];
    }

    /**
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (string $value) => Str::lower(trim($value)));
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * @return BelongsToMany<Pharmacy, $this>
     */
    public function pharmacies(): BelongsToMany
    {
        return $this->belongsToMany(Pharmacy::class)->withTimestamps();
    }

    /**
     * @param  Builder<User>  $query
     */
    public function scopeInCurrentTenant(Builder $query): void
    {
        $query->where($this->qualifyColumn('tenant_id'), app(TenantContext::class)->id());
    }
}
```

`api/database/factories/TenantFactory.php`:

```php
<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\TenantStatus;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Tenant>
 */
class TenantFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => 'Farmacia '.fake()->lastName(),
            'cif' => fake()->bothify('B########'),
            'contact_email' => fake()->unique()->safeEmail(),
            'contact_phone' => fake()->numerify('6########'),
            'status' => TenantStatus::Active,
        ];
    }

    public function suspended(): static
    {
        return $this->state(['status' => TenantStatus::Suspended, 'suspended_at' => now()]);
    }

    public function cancelled(): static
    {
        return $this->state(['status' => TenantStatus::Cancelled, 'cancelled_at' => now()]);
    }
}
```

`api/database/factories/PharmacyFactory.php`:

```php
<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Pharmacy;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Pharmacy>
 */
class PharmacyFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => 'Farmacia '.fake()->lastName(),
            'nif' => fake()->bothify('########?'),
            'address' => fake()->streetAddress(),
            'city' => 'Valencia',
            'province' => 'Valencia',
            'zip_code' => fake()->numerify('46###'),
            'phone' => fake()->numerify('96#######'),
        ];
    }
}
```

En `api/database/factories/UserFactory.php`, dentro de `definition()`, añadir `'last_name' => fake()->lastName(),` y `'active' => true,`. Añadir también el método:

```php
    public function superadmin(): static
    {
        return $this->state(['is_superadmin' => true, 'tenant_id' => null]);
    }
```

y el estado `inactive()`:

```php
    public function inactive(): static
    {
        return $this->state(['active' => false]);
    }
```

- [ ] **Paso 6: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `composer test`
Resultado esperado: todas pasan.

- [ ] **Paso 7: Lint, análisis y commit**

```bash
composer format && composer analyse
cd .. && git add api && git commit -m "feat(api): núcleo multi-cliente con TenantContext y scope fail-closed

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 4: Roles y permisos por cliente (Spatie teams)

**Archivos:**
- Crear:
  - `api/config/gesfar/permissions.php`, `api/config/gesfar/default_roles.php`
  - `api/app/Models/Role.php`, `api/app/Support/Permissions/BaseRole.php`
  - `api/app/Support/Permissions/PermissionCatalog.php`, `api/app/Support/Permissions/TenantRoleProvisioner.php`
  - `api/app/Console/Commands/SyncPermissions.php`
- Modificar:
  - `api/config/permission.php`, que publica Spatie.
  - La migración `create_permission_tables` que publica Spatie: añadir dos columnas a `roles`.
  - `api/app/Models/User.php` (trait `HasRoles`).
  - `api/app/Support/Tenancy/TenantContext.php`: sincronizar el team de Spatie.
  - `api/tests/TestCase.php`, `api/tests/Pest.php` (helpers).
- Test: `api/tests/Feature/Permissions/PermissionCatalogTest.php`, `api/tests/Feature/Permissions/TenantRoleProvisionerTest.php`

**Interfaces:**
- Consume: `TenantContext`, `Tenant` y `User` (tarea 3).
- Produce:
  - `App\Support\Permissions\PermissionCatalog`: `all(): list<string>`, `groups(): array<string, array{label: string, permissions: array<string, string>}>` y `sync(): void`.
  - `App\Support\Permissions\TenantRoleProvisioner::provision(Tenant $tenant): void`.
  - Constantes de `App\Support\Permissions\BaseRole`: `OWNER = 'Titular'`, `PHARMACIST = 'Farmacéutico'`, `TECHNICIAN = 'Técnico'` y `DRIVER = 'Conductor'`.
  - `App\Models\Role` (extiende el rol de Spatie), con los booleanos `is_protected` e `is_base`.
  - Comando `php artisan gesfar:sync-permissions`.
  - `TenantContext::set()` también llama a `setPermissionsTeamId()`.
  - Helpers de Pest:
    - `makeTenant(array $attributes = []): Tenant` crea el cliente con sus roles base.
    - `makeTenantUser(Tenant $tenant, array $permissions = [], ?string $role = null, array $attributes = []): User`.
    - `inTenant(Tenant $tenant, callable $callback): mixed`.

- [ ] **Paso 1: Instalar Spatie**

```bash
composer require spatie/laravel-permission
php artisan vendor:publish --provider="Spatie\Permission\PermissionServiceProvider"
```

En `api/config/permission.php`:
- poner `'teams' => true,`
- y en `'models'` poner `'role' => App\Models\Role::class,`

En la migración publicada `database/migrations/*_create_permission_tables.php`, dentro de `Schema::create($tableNames['roles'], ...)`, justo después de la columna `guard_name`, añadir:

```php
            $table->boolean('is_protected')->default(false);
            $table->boolean('is_base')->default(false);
```

- [ ] **Paso 2: Escribir las pruebas que fallan**

`api/tests/Feature/Permissions/PermissionCatalogTest.php`:

```php
<?php

declare(strict_types=1);

use App\Support\Permissions\BaseRole;
use App\Support\Permissions\PermissionCatalog;
use Spatie\Permission\Models\Permission;

it('crea todos los permisos del catálogo y es idempotente', function () {
    $catalog = app(PermissionCatalog::class);
    $catalog->sync();
    $catalog->sync();

    expect(Permission::query()->count())->toBe(count($catalog->all()))
        ->and($catalog->all())->toContain('shipments.deliver', 'pharmacies.access_all', 'centers.view_assigned_only');
});

it('los roles por defecto solo usan permisos que existen en el catálogo', function () {
    $all = app(PermissionCatalog::class)->all();

    foreach (config('gesfar.default_roles') as $name => $definition) {
        if ($definition['permissions'] === '*') {
            continue;
        }
        expect(array_diff($definition['permissions'], $all))->toBe([], "El rol {$name} usa permisos inexistentes");
    }
});

it('al sincronizar, el Titular recibe los permisos nuevos del catálogo', function () {
    $tenant = makeTenant();
    config(['gesfar.permissions.extra' => ['label' => 'Extra', 'permissions' => ['extra.do' => 'Hacer']]]);

    app(PermissionCatalog::class)->sync();

    $owner = inTenant($tenant, fn () => \App\Models\Role::findByName(BaseRole::OWNER, 'web'));
    expect($owner->hasPermissionTo('extra.do'))->toBeTrue();
});
```

`api/tests/Feature/Permissions/TenantRoleProvisionerTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Role;
use App\Support\Permissions\BaseRole;
use App\Support\Permissions\PermissionCatalog;

it('crea los cuatro roles base del cliente', function () {
    $tenant = makeTenant();

    $roles = Role::query()->where('team_id', $tenant->id)->pluck('name')->sort()->values()->all();

    expect($roles)->toBe(['Conductor', 'Farmacéutico', 'Titular', 'Técnico']);
});

it('el Titular está protegido y tiene todos los permisos', function () {
    $tenant = makeTenant();
    $owner = Role::query()->where('team_id', $tenant->id)->where('name', BaseRole::OWNER)->firstOrFail();

    expect($owner->is_protected)->toBeTrue()
        ->and($owner->is_base)->toBeTrue()
        ->and($owner->permissions->pluck('name')->sort()->values()->all())
        ->toBe(collect(app(PermissionCatalog::class)->all())->sort()->values()->all());
});

it('el Conductor solo ve sus albaranes asignados', function () {
    $tenant = makeTenant();
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER);

    inTenant($tenant, function () use ($driver) {
        expect($driver->hasPermissionTo('shipments.view_assigned_only'))->toBeTrue()
            ->and($driver->hasPermissionTo('pharmacies.access_all'))->toBeFalse();
    });
});

it('los roles de un cliente no dan permisos en otro cliente', function () {
    $a = makeTenant();
    $b = makeTenant();
    $user = makeTenantUser($a, role: BaseRole::OWNER);

    expect(inTenant($a, fn () => $user->fresh()->hasPermissionTo('users.create')))->toBeTrue()
        ->and(inTenant($b, fn () => $user->fresh()->getAllPermissions()->count()))->toBe(0);
});

it('provisionar dos veces no duplica roles', function () {
    $tenant = makeTenant();
    app(\App\Support\Permissions\TenantRoleProvisioner::class)->provision($tenant);

    expect(Role::query()->where('team_id', $tenant->id)->count())->toBe(4);
});
```

- [ ] **Paso 3: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Permissions`
Resultado esperado: FAIL con `Call to undefined function makeTenant()`.

- [ ] **Paso 4: Configuración del catálogo y de los roles por defecto**

`api/config/gesfar/permissions.php`:

```php
<?php

declare(strict_types=1);

return [
    'pharmacies' => ['label' => 'Farmacias', 'permissions' => [
        'pharmacies.view' => 'Ver farmacias',
        'pharmacies.create' => 'Crear farmacias',
        'pharmacies.update' => 'Editar farmacias',
        'pharmacies.delete' => 'Eliminar farmacias',
        'pharmacies.access_all' => 'Acceso a todas las farmacias de la cuenta',
    ]],
    'users' => ['label' => 'Usuarios', 'permissions' => [
        'users.view' => 'Ver usuarios',
        'users.create' => 'Crear usuarios',
        'users.update' => 'Editar usuarios',
        'users.delete' => 'Eliminar usuarios',
    ]],
    'roles' => ['label' => 'Roles', 'permissions' => [
        'roles.manage' => 'Gestionar roles y permisos',
    ]],
    'centers' => ['label' => 'Centros', 'permissions' => [
        'centers.view' => 'Ver centros',
        'centers.view_assigned_only' => 'Solo centros asignados',
        'centers.create' => 'Crear centros',
        'centers.update' => 'Editar centros',
        'centers.delete' => 'Eliminar centros',
        'centers.manage_documents' => 'Gestionar documentos de centros',
        'centers.download_report' => 'Descargar informe del centro',
    ]],
    'shipments' => ['label' => 'Albaranes', 'permissions' => [
        'shipments.view' => 'Ver albaranes',
        'shipments.view_assigned_only' => 'Solo albaranes asignados',
        'shipments.create' => 'Crear albaranes',
        'shipments.update' => 'Editar albaranes',
        'shipments.delete' => 'Enviar albaranes a la papelera',
        'shipments.restore' => 'Restaurar albaranes',
        'shipments.force_delete' => 'Eliminar albaranes definitivamente',
        'shipments.publish' => 'Publicar albaranes',
        'shipments.depart' => 'Iniciar ruta',
        'shipments.deliver' => 'Confirmar entrega',
        'shipments.cancel' => 'Cancelar albaranes',
        'shipments.fail' => 'Marcar entrega fallida',
        'shipments.return' => 'Registrar devolución',
        'shipments.add_photo' => 'Añadir fotos',
        'shipments.add_temperature' => 'Registrar temperaturas',
        'shipments.download_pdf' => 'Descargar PDF',
    ]],
    'incidents' => ['label' => 'Incidencias', 'permissions' => [
        'incidents.view' => 'Ver incidencias',
        'incidents.create' => 'Crear incidencias',
        'incidents.update' => 'Editar incidencias',
        'incidents.delete' => 'Eliminar incidencias',
        'incidents.resolve' => 'Resolver incidencias',
        'incidents.comment' => 'Comentar incidencias',
    ]],
    'audit' => ['label' => 'Auditoría', 'permissions' => [
        'audit.view' => 'Ver registro de auditoría',
    ]],
    'dashboard' => ['label' => 'Panel', 'permissions' => [
        'dashboard.view' => 'Ver panel de inicio',
    ]],
];
```

`api/config/gesfar/default_roles.php`:

```php
<?php

declare(strict_types=1);

return [
    'Titular' => ['protected' => true, 'permissions' => '*'],
    'Farmacéutico' => ['protected' => false, 'permissions' => [
        'dashboard.view', 'pharmacies.view', 'users.view',
        'centers.view', 'centers.create', 'centers.update', 'centers.manage_documents', 'centers.download_report',
        'shipments.view', 'shipments.create', 'shipments.update', 'shipments.delete', 'shipments.restore',
        'shipments.publish', 'shipments.depart', 'shipments.deliver', 'shipments.cancel', 'shipments.fail', 'shipments.return',
        'shipments.add_photo', 'shipments.add_temperature', 'shipments.download_pdf',
        'incidents.view', 'incidents.create', 'incidents.update', 'incidents.resolve', 'incidents.comment',
    ]],
    'Técnico' => ['protected' => false, 'permissions' => [
        'dashboard.view',
        'centers.view', 'centers.view_assigned_only', 'centers.manage_documents', 'centers.download_report',
        'incidents.view', 'incidents.create', 'incidents.comment',
    ]],
    'Conductor' => ['protected' => false, 'permissions' => [
        'dashboard.view',
        'shipments.view', 'shipments.view_assigned_only', 'shipments.depart', 'shipments.deliver',
        'shipments.fail', 'shipments.return', 'shipments.add_photo', 'shipments.add_temperature', 'shipments.download_pdf',
    ]],
];
```

- [ ] **Paso 5: Implementar**

`api/app/Models/Role.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use Spatie\Permission\Models\Role as SpatieRole;

class Role extends SpatieRole
{
    protected function casts(): array
    {
        return ['is_protected' => 'boolean', 'is_base' => 'boolean'];
    }
}
```

`api/app/Support/Permissions/BaseRole.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Permissions;

final class BaseRole
{
    public const OWNER = 'Titular';

    public const PHARMACIST = 'Farmacéutico';

    public const TECHNICIAN = 'Técnico';

    public const DRIVER = 'Conductor';
}
```

`api/app/Support/Permissions/PermissionCatalog.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Models\Role;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

final class PermissionCatalog
{
    public const GUARD = 'web';

    /**
     * @return array<string, array{label: string, permissions: array<string, string>}>
     */
    public function groups(): array
    {
        return config('gesfar.permissions');
    }

    /**
     * @return list<string>
     */
    public function all(): array
    {
        return collect($this->groups())
            ->flatMap(fn (array $group) => array_keys($group['permissions']))
            ->values()
            ->all();
    }

    public function sync(): void
    {
        foreach ($this->all() as $name) {
            Permission::findOrCreate($name, self::GUARD);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Role::query()->where('is_protected', true)->each(function (Role $role): void {
            $role->syncPermissions($this->all());
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
```

`api/app/Support/Permissions/TenantRoleProvisioner.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Models\Role;
use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;

final class TenantRoleProvisioner
{
    public function __construct(
        private readonly PermissionCatalog $catalog,
        private readonly TenantContext $context,
    ) {}

    public function provision(Tenant $tenant): void
    {
        $this->context->runAs($tenant, function () use ($tenant): void {
            /** @var array<string, array{protected: bool, permissions: '*'|list<string>}> $roles */
            $roles = config('gesfar.default_roles');

            foreach ($roles as $name => $definition) {
                $role = Role::query()->firstOrCreate(
                    ['name' => $name, 'guard_name' => PermissionCatalog::GUARD, 'team_id' => $tenant->id],
                    ['is_protected' => $definition['protected'], 'is_base' => true],
                );

                $role->syncPermissions($definition['permissions'] === '*' ? $this->catalog->all() : $definition['permissions']);
            }
        });
    }
}
```

`api/app/Console/Commands/SyncPermissions.php`:

```php
<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Permissions\PermissionCatalog;
use Illuminate\Console\Command;

class SyncPermissions extends Command
{
    protected $signature = 'gesfar:sync-permissions';

    protected $description = 'Sincroniza el catálogo de permisos con la base de datos y actualiza los roles protegidos';

    public function handle(PermissionCatalog $catalog): int
    {
        $catalog->sync();
        $this->info(count($catalog->all()).' permisos sincronizados.');

        return self::SUCCESS;
    }
}
```

En `api/app/Support/Tenancy/TenantContext.php`, sustituir el método `set()` por:

```php
    public function set(?Tenant $tenant): void
    {
        $this->tenant = $tenant;
        setPermissionsTeamId($tenant?->id);
    }
```

En `api/app/Models/User.php`, añadir `use Spatie\Permission\Traits\HasRoles;`, el trait `use HasRoles;` y la propiedad:

```php
    protected string $guard_name = 'web';
```

Sustituir `api/tests/TestCase.php` por:

```php
<?php

declare(strict_types=1);

namespace Tests;

use App\Support\Permissions\PermissionCatalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (in_array(RefreshDatabase::class, class_uses_recursive(static::class), true)) {
            $this->app->make(PermissionCatalog::class)->sync();
        }

        $this->app->make(TenantContext::class)->clear();
    }
}
```

Añadir al final de `api/tests/Pest.php`:

```php
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\TenantRoleProvisioner;
use App\Support\Tenancy\TenantContext;

/**
 * @param  array<string, mixed>  $attributes
 */
function makeTenant(array $attributes = []): Tenant
{
    $tenant = Tenant::factory()->create($attributes);
    app(TenantRoleProvisioner::class)->provision($tenant);

    return $tenant;
}

/**
 * @param  list<string>  $permissions
 * @param  array<string, mixed>  $attributes
 */
function makeTenantUser(Tenant $tenant, array $permissions = [], ?string $role = null, array $attributes = []): User
{
    $user = User::factory()->for($tenant)->create($attributes);

    inTenant($tenant, function () use ($user, $permissions, $role): void {
        if ($role !== null) {
            $user->assignRole($role);
        }
        if ($permissions !== []) {
            $user->givePermissionTo($permissions);
        }
    });

    return $user->fresh();
}

/**
 * @template T
 *
 * @param  callable(): T  $callback
 * @return T
 */
function inTenant(Tenant $tenant, callable $callback): mixed
{
    return app(TenantContext::class)->runAs($tenant, $callback);
}
```

(Los `use` van arriba del archivo, junto a los que ya existen.)

- [ ] **Paso 6: Migrar y ejecutar las pruebas**

Ejecutar: `php artisan migrate:fresh && composer test`
Resultado esperado: todas pasan.

- [ ] **Paso 7: Lint, análisis y commit**

```bash
composer format && composer analyse
cd .. && git add api && git commit -m "feat(api): roles y permisos por cliente con Spatie teams y catálogo en código

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 5: Login con Sanctum y middlewares `tenant` y `platform`

**Archivos:**
- Crear:
  - `api/app/Services/Auth/AccountAccess.php`, `api/app/Services/Auth/SessionPayload.php`
  - `api/app/Http/Requests/Auth/LoginRequest.php`
  - `api/app/Http/Controllers/Auth/AuthController.php`, `api/app/Http/Controllers/AccountController.php`
  - `api/app/Http/Middleware/ResolveTenant.php`, `api/app/Http/Middleware/EnsureTenantActive.php`, `api/app/Http/Middleware/EnsurePlatformAdmin.php`
- Modificar: `api/bootstrap/app.php`, `api/routes/api.php`, `api/app/Providers/AppServiceProvider.php` (rate limiters)
- Test: `api/tests/Feature/Auth/LoginTest.php`, `api/tests/Feature/Auth/TenantMiddlewareTest.php`

**Interfaces:**
- Consume: `TenantContext`, `BaseRole`, `makeTenant`, `makeTenantUser` e `inTenant`.
- Produce:
  - `POST /api/auth/login` `{email, password, device_name?}` → 200 `{data: {token, user, tenant, roles, permissions, pharmacies}}`.
  - `GET /api/auth/me` → 200 `{data: {user, tenant, roles, permissions, pharmacies}}`.
  - `POST /api/auth/logout` → 200 `{data: {message}}`.
  - `GET /api/account` (grupo `tenant`) → `{data: {id, name, cif, contact_email, contact_phone, status}}`.
  - Forma de cada parte:
    - `user` = `{id, name, last_name, email, is_superadmin}`
    - `tenant` = `{id, name, status}` o `null`
    - `pharmacies` = `[{id, name}]`
  - Grupo de middleware `tenant` y alias `platform`.
  - `App\Services\Auth\AccountAccess::assertCanAccess(User $user): void` lanza `ApiException` con `USER_DISABLED` o `TENANT_SUSPENDED`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Auth/LoginTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\User;
use App\Support\Permissions\BaseRole;

function ownerWithPharmacies(int $assigned = 1, int $others = 0): array
{
    $tenant = makeTenant(['name' => 'Farmacia Centro']);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['email' => 'owner@farmacia.com', 'password' => 'secreto123']);
    $pharmacies = inTenant($tenant, fn () => Pharmacy::factory()->count($assigned + $others)->create());
    $owner->pharmacies()->attach($pharmacies->take($assigned)->pluck('id'));

    return [$tenant, $owner, $pharmacies];
}

it('inicia sesión y devuelve token y sesión completa', function () {
    [$tenant, $owner] = ownerWithPharmacies();

    $response = $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'secreto123'])
        ->assertOk()
        ->assertJsonStructure(['data' => ['token', 'user' => ['id', 'name', 'last_name', 'email', 'is_superadmin'], 'tenant' => ['id', 'name', 'status'], 'roles', 'permissions', 'pharmacies']])
        ->assertJsonPath('data.tenant.id', $tenant->id)
        ->assertJsonPath('data.roles', ['Titular']);

    expect($response->json('data.permissions'))->toContain('users.create', 'pharmacies.access_all')
        ->and($owner->fresh()->last_login_at)->not->toBeNull();
});

it('acepta el email con mayúsculas y espacios', function () {
    ownerWithPharmacies();

    $this->postJson('/api/auth/login', ['email' => '  OWNER@Farmacia.com ', 'password' => 'secreto123'])->assertOk();
});

it('responde INVALID_CREDENTIALS igual si el email no existe o la contraseña es incorrecta', function () {
    ownerWithPharmacies();

    $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'mala'])
        ->assertStatus(401)->assertExactJson(['message' => 'Email o contraseña incorrectos.', 'code' => 'INVALID_CREDENTIALS']);
    $this->postJson('/api/auth/login', ['email' => 'nadie@farmacia.com', 'password' => 'mala'])
        ->assertStatus(401)->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

it('rechaza usuarios desactivados', function () {
    [, $owner] = ownerWithPharmacies();
    $owner->forceFill(['active' => false])->save();

    $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'secreto123'])
        ->assertStatus(403)->assertJsonPath('code', 'USER_DISABLED');
});

it('rechaza usuarios de clientes suspendidos', function () {
    [$tenant] = ownerWithPharmacies();
    $tenant->forceFill(['status' => 'suspended'])->save();

    $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'secreto123'])
        ->assertStatus(403)->assertJsonPath('code', 'TENANT_SUSPENDED');
});

it('limita a 5 intentos por minuto', function () {
    ownerWithPharmacies();

    foreach (range(1, 5) as $i) {
        $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'mala']);
    }

    $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'mala'])
        ->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});

it('sin pharmacies.access_all solo devuelve las farmacias asignadas', function () {
    $tenant = makeTenant();
    $user = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['email' => 'f@farmacia.com', 'password' => 'secreto123']);
    $pharmacies = inTenant($tenant, fn () => Pharmacy::factory()->count(2)->create());
    $user->pharmacies()->attach($pharmacies->first()->id);

    $this->postJson('/api/auth/login', ['email' => 'f@farmacia.com', 'password' => 'secreto123'])
        ->assertOk()->assertJsonCount(1, 'data.pharmacies')
        ->assertJsonPath('data.pharmacies.0.id', $pharmacies->first()->id);
});

it('con pharmacies.access_all devuelve todas las farmacias del cliente', function () {
    ownerWithPharmacies(assigned: 1, others: 2);

    $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'secreto123'])
        ->assertOk()->assertJsonCount(3, 'data.pharmacies');
});

it('un super-administrador inicia sesión sin cliente', function () {
    User::factory()->superadmin()->create(['email' => 'admin@gesfar.es', 'password' => 'secreto123']);

    $this->postJson('/api/auth/login', ['email' => 'admin@gesfar.es', 'password' => 'secreto123'])
        ->assertOk()->assertJsonPath('data.tenant', null)->assertJsonPath('data.user.is_superadmin', true);
});

it('me devuelve la sesión y logout revoca el token', function () {
    [, $owner] = ownerWithPharmacies();
    $token = $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'secreto123'])->json('data.token');

    $this->withToken($token)->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.user.id', $owner->id);
    $this->withToken($token)->postJson('/api/auth/logout')->assertOk();

    app('auth')->forgetGuards();
    expect($owner->tokens()->count())->toBe(0);
    $this->withToken($token)->getJson('/api/auth/me')->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
});
```

`api/tests/Feature/Auth/TenantMiddlewareTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\Permissions\BaseRole;
use Laravel\Sanctum\Sanctum;

it('un usuario de cliente accede a /api/account con su cliente', function () {
    $tenant = makeTenant(['name' => 'Farmacia Norte']);
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::OWNER));

    $this->getJson('/api/account')->assertOk()
        ->assertJsonPath('data.id', $tenant->id)
        ->assertJsonPath('data.name', 'Farmacia Norte');
});

it('un super-administrador no puede usar rutas de cliente', function () {
    Sanctum::actingAs(User::factory()->superadmin()->create());

    $this->getJson('/api/account')->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
});

it('un cliente suspendido recibe TENANT_SUSPENDED aunque tenga token', function () {
    $tenant = makeTenant();
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::OWNER));
    $tenant->forceFill(['status' => 'suspended'])->save();

    $this->getJson('/api/account')->assertStatus(403)->assertJsonPath('code', 'TENANT_SUSPENDED');
});

it('un usuario desactivado recibe USER_DISABLED aunque tenga token', function () {
    $tenant = makeTenant();
    $user = makeTenantUser($tenant, role: BaseRole::OWNER);
    Sanctum::actingAs($user);
    $user->forceFill(['active' => false])->save();

    $this->getJson('/api/account')->assertStatus(403)->assertJsonPath('code', 'USER_DISABLED');
});

it('sin token y sin cabecera Accept responde 401 en JSON', function () {
    $this->get('/api/account')->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Auth`
Resultado esperado: FAIL con 404 en `/api/auth/login`.

- [ ] **Paso 3: Implementar los servicios**

`api/app/Services/Auth/AccountAccess.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Support\Api\ErrorCode;

final class AccountAccess
{
    public function assertCanAccess(User $user): void
    {
        if (! $user->active) {
            throw new ApiException(ErrorCode::UserDisabled, 'Tu usuario está desactivado. Contacta con el responsable de tu farmacia.', 403);
        }

        if ($user->tenant_id !== null && ! $user->tenant?->isActive()) {
            throw new ApiException(ErrorCode::TenantSuspended, 'La cuenta de tu farmacia no está activa. Contacta con soporte.', 403);
        }
    }
}
```

`api/app/Services/Auth/SessionPayload.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\Pharmacy;
use App\Models\User;
use App\Support\Tenancy\TenantContext;

final class SessionPayload
{
    public function __construct(private readonly TenantContext $context) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user): array
    {
        $base = [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'last_name' => $user->last_name,
                'email' => $user->email,
                'is_superadmin' => $user->is_superadmin,
            ],
        ];

        $tenant = $user->tenant;

        if ($tenant === null) {
            return $base + ['tenant' => null, 'roles' => [], 'permissions' => [], 'pharmacies' => []];
        }

        return $this->context->runAs($tenant, function () use ($user, $tenant, $base): array {
            $user->unsetRelation('roles')->unsetRelation('permissions');
            $permissions = $user->getAllPermissions()->pluck('name')->sort()->values()->all();

            $pharmacies = in_array('pharmacies.access_all', $permissions, true)
                ? Pharmacy::query()->orderBy('name')->get()
                : $user->pharmacies()->orderBy('name')->get();

            return $base + [
                'tenant' => ['id' => $tenant->id, 'name' => $tenant->name, 'status' => $tenant->status->value],
                'roles' => $user->getRoleNames()->values()->all(),
                'permissions' => $permissions,
                'pharmacies' => $pharmacies->map(fn (Pharmacy $p) => ['id' => $p->id, 'name' => $p->name])->values()->all(),
            ];
        });
    }
}
```

- [ ] **Paso 4: Implementar el request, los controladores y los middlewares**

`api/app/Http/Requests/Auth/LoginRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['email' => Str::lower(trim((string) $this->input('email')))]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ];
    }
}
```

`api/app/Http/Controllers/Auth/AuthController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Services\Auth\AccountAccess;
use App\Services\Auth\SessionPayload;
use App\Support\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    public function __construct(
        private readonly AccountAccess $access,
        private readonly SessionPayload $payload,
    ) {}

    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::query()->where('email', $request->string('email')->toString())->first();

        if ($user === null || ! Hash::check($request->string('password')->toString(), $user->password)) {
            throw new ApiException(ErrorCode::InvalidCredentials, 'Email o contraseña incorrectos.', 401);
        }

        $this->access->assertCanAccess($user);

        $token = $user->createToken($request->string('device_name', 'web')->toString())->plainTextToken;
        $user->forceFill(['last_login_at' => now()])->save();

        return response()->json(['data' => ['token' => $token] + $this->payload->for($user)]);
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

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->json(['data' => ['message' => 'Sesión cerrada.']]);
    }
}
```

`api/app/Http/Controllers/AccountController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;

class AccountController extends Controller
{
    public function __invoke(TenantContext $context): JsonResponse
    {
        $tenant = $context->tenant();

        return response()->json(['data' => [
            'id' => $tenant->id,
            'name' => $tenant->name,
            'cif' => $tenant->cif,
            'contact_email' => $tenant->contact_email,
            'contact_phone' => $tenant->contact_phone,
            'status' => $tenant->status->value,
        ]]);
    }
}
```

`api/app/Http/Middleware/ResolveTenant.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenant
{
    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || $user->tenant === null) {
            throw ApiException::forbidden();
        }

        $this->context->set($user->tenant);

        return $next($request);
    }
}
```

`api/app/Http/Middleware/EnsureTenantActive.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\AccountAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTenantActive
{
    public function __construct(private readonly AccountAccess $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User $user */
        $user = $request->user();
        $this->access->assertCanAccess($user);

        return $next($request);
    }
}
```

`api/app/Http/Middleware/EnsurePlatformAdmin.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePlatformAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || $user->tenant_id !== null || ! $user->is_superadmin || ! $user->active) {
            throw ApiException::forbidden();
        }

        return $next($request);
    }
}
```

En `api/bootstrap/app.php`, sustituir `->withMiddleware(...)` por:

```php
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn () => null);
        $middleware->alias(['platform' => \App\Http\Middleware\EnsurePlatformAdmin::class]);
        $middleware->group('tenant', [
            \App\Http\Middleware\ResolveTenant::class,
            \App\Http\Middleware\EnsureTenantActive::class,
        ]);
    })
```

En `api/app/Providers/AppServiceProvider.php`, método `boot()`:

```php
        \Illuminate\Support\Facades\RateLimiter::for('login', fn (\Illuminate\Http\Request $request) => \Illuminate\Cache\RateLimiting\Limit::perMinute(5)
            ->by(\Illuminate\Support\Str::lower(trim((string) $request->input('email'))).'|'.$request->ip()));
        \Illuminate\Support\Facades\RateLimiter::for('password', fn (\Illuminate\Http\Request $request) => \Illuminate\Cache\RateLimiting\Limit::perMinute(5)->by((string) $request->ip()));
        \Illuminate\Support\Facades\RateLimiter::for('demo', fn (\Illuminate\Http\Request $request) => \Illuminate\Cache\RateLimiting\Limit::perMinute(5)->by((string) $request->ip()));
```

(Mover los FQCN a `use` arriba del archivo al pasar Pint.)

Sustituir `api/routes/api.php` por:

```php
<?php

declare(strict_types=1);

use App\Http\Controllers\AccountController;
use App\Http\Controllers\Auth\AuthController;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => response()->json(['data' => ['status' => 'ok']]));

Route::prefix('auth')->group(function (): void {
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
    });
});

Route::middleware(['auth:sanctum', 'tenant'])->group(function (): void {
    Route::get('/account', AccountController::class);
});
```

- [ ] **Paso 5: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `composer test`
Resultado esperado: todas pasan.

- [ ] **Paso 6: Lint, análisis y commit**

```bash
composer format && composer analyse
cd .. && git add api && git commit -m "feat(api): login con Sanctum, sesión con permisos y middlewares tenant/platform

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 6: Recuperar contraseña y crear contraseña de alta

**Archivos:**
- Crear:
  - `api/database/migrations/2026_10_06_000003_create_password_set_tokens_table.php`
  - `api/config/gesfar/app.php`
  - `api/app/Notifications/ResetPasswordNotification.php`, `api/app/Notifications/SetPasswordNotification.php`
  - `api/app/Services/Auth/PasswordLinks.php`
  - `api/app/Http/Requests/Auth/ForgotPasswordRequest.php`, `api/app/Http/Requests/Auth/ResetPasswordRequest.php`
  - `api/app/Http/Controllers/Auth/PasswordController.php`
- Modificar: `api/config/auth.php` (`passwords`), `api/app/Models/User.php` (`sendPasswordResetNotification`), `api/routes/api.php`
- Test: `api/tests/Feature/Auth/PasswordTest.php`

**Interfaces:**
- Produce:
  - `POST /api/auth/forgot-password` `{email}` → 200 siempre, con `{data: {message}}`.
  - `POST /api/auth/reset-password` `{token, email, password, password_confirmation, type: 'reset'|'set'}` → 200, o 422 con `errors.token`.
  - `App\Services\Auth\PasswordLinks::sendSetPasswordLink(User $user): void`.
  - `config('gesfar.app.front_url')`.
  - Enlaces de los emails:
    - `{front_url}/reset-password?token=…&email=…`
    - `{front_url}/set-password?token=…&email=…`

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Auth/PasswordTest.php`:

```php
<?php

declare(strict_types=1);

use App\Notifications\ResetPasswordNotification;
use App\Notifications\SetPasswordNotification;
use App\Services\Auth\PasswordLinks;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

beforeEach(fn () => Notification::fake());

function captureToken(object $user, string $notification): string
{
    $token = null;
    Notification::assertSentTo($user, $notification, function ($n) use (&$token) {
        $token = $n->token;

        return true;
    });

    return $token;
}

it('envía el enlace de recuperación y permite cambiar la contraseña una sola vez', function () {
    $user = makeTenantUser(makeTenant(), role: BaseRole::OWNER, attributes: ['email' => 'ana@farmacia.com']);
    $user->createToken('web');

    $this->postJson('/api/auth/forgot-password', ['email' => 'ANA@farmacia.com'])->assertOk();
    $token = captureToken($user, ResetPasswordNotification::class);

    $payload = ['token' => $token, 'email' => 'ana@farmacia.com', 'password' => 'NuevaClave123', 'password_confirmation' => 'NuevaClave123', 'type' => 'reset'];
    $this->postJson('/api/auth/reset-password', $payload)->assertOk();

    expect(Hash::check('NuevaClave123', $user->fresh()->password))->toBeTrue()
        ->and($user->tokens()->count())->toBe(0);

    $this->postJson('/api/auth/reset-password', $payload)->assertStatus(422)->assertJsonValidationErrors('token');
});

it('responde igual si el email no existe y no envía nada', function () {
    $this->postJson('/api/auth/forgot-password', ['email' => 'nadie@farmacia.com'])
        ->assertOk()->assertJsonPath('data.message', 'Si el email está registrado, recibirás un enlace para restablecer la contraseña.');

    Notification::assertNothingSent();
});

it('el enlace de alta permite crear la contraseña y caduca a las 72 horas', function () {
    $user = makeTenantUser(makeTenant(), role: BaseRole::OWNER, attributes: ['email' => 'nuevo@farmacia.com']);
    app(PasswordLinks::class)->sendSetPasswordLink($user);
    $token = captureToken($user, SetPasswordNotification::class);

    $this->travel(71)->hours();
    $this->postJson('/api/auth/reset-password', ['token' => $token, 'email' => 'nuevo@farmacia.com', 'password' => 'Clave12345', 'password_confirmation' => 'Clave12345', 'type' => 'set'])
        ->assertOk();
});

it('un enlace de alta caducado no sirve', function () {
    $user = makeTenantUser(makeTenant(), role: BaseRole::OWNER, attributes: ['email' => 'nuevo@farmacia.com']);
    app(PasswordLinks::class)->sendSetPasswordLink($user);
    $token = captureToken($user, SetPasswordNotification::class);

    $this->travel(73)->hours();
    $this->postJson('/api/auth/reset-password', ['token' => $token, 'email' => 'nuevo@farmacia.com', 'password' => 'Clave12345', 'password_confirmation' => 'Clave12345', 'type' => 'set'])
        ->assertStatus(422)->assertJsonValidationErrors('token');
});

it('un token de recuperación no sirve como token de alta', function () {
    $user = makeTenantUser(makeTenant(), role: BaseRole::OWNER, attributes: ['email' => 'ana@farmacia.com']);
    $this->postJson('/api/auth/forgot-password', ['email' => 'ana@farmacia.com']);
    $token = captureToken($user, ResetPasswordNotification::class);

    $this->postJson('/api/auth/reset-password', ['token' => $token, 'email' => 'ana@farmacia.com', 'password' => 'Clave12345', 'password_confirmation' => 'Clave12345', 'type' => 'set'])
        ->assertStatus(422)->assertJsonValidationErrors('token');
});

it('exige contraseña de al menos 8 caracteres con letras y números', function () {
    $this->postJson('/api/auth/reset-password', ['token' => 'x', 'email' => 'a@b.com', 'password' => 'corta', 'password_confirmation' => 'corta', 'type' => 'reset'])
        ->assertStatus(422)->assertJsonValidationErrors('password');
});

it('el email de recuperación apunta a la web', function () {
    config(['gesfar.app.front_url' => 'https://app.gesfar.es']);
    $user = makeTenantUser(makeTenant(), role: BaseRole::OWNER, attributes: ['email' => 'ana@farmacia.com']);

    $mail = (new ResetPasswordNotification('abc'))->toMail($user);

    expect($mail->actionUrl)->toBe('https://app.gesfar.es/reset-password?token=abc&email=ana%40farmacia.com');
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Auth/PasswordTest.php`
Resultado esperado: FAIL con `Class "App\Notifications\ResetPasswordNotification" not found`.

- [ ] **Paso 3: Implementar**

`api/database/migrations/2026_10_06_000003_create_password_set_tokens_table.php`:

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
        Schema::create('password_set_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('password_set_tokens');
    }
};
```

En `api/config/auth.php`, sustituir el array `'passwords'` por:

```php
    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table' => 'password_reset_tokens',
            'expire' => 60,
            'throttle' => 60,
        ],
        'new_users' => [
            'provider' => 'users',
            'table' => 'password_set_tokens',
            'expire' => 4320,
            'throttle' => 0,
        ],
    ],
```

`api/config/gesfar/app.php`:

```php
<?php

declare(strict_types=1);

return [
    'front_url' => rtrim((string) env('FRONT_URL', 'http://localhost:3000'), '/'),
    'demo_notify_email' => env('DEMO_NOTIFY_EMAIL'),
    'superadmin' => [
        'email' => env('SUPERADMIN_EMAIL'),
        'name' => env('SUPERADMIN_NAME'),
        'password' => env('SUPERADMIN_PASSWORD'),
    ],
];
```

`api/app/Notifications/ResetPasswordNotification.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ResetPasswordNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $token)
    {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $url = config('gesfar.app.front_url').'/reset-password?'.http_build_query(['token' => $this->token, 'email' => $notifiable->email]);

        return (new MailMessage)
            ->subject('Restablece tu contraseña de Gesfar')
            ->greeting('Hola, '.$notifiable->name)
            ->line('Hemos recibido una solicitud para restablecer la contraseña de tu cuenta.')
            ->action('Restablecer contraseña', $url)
            ->line('El enlace caduca en 60 minutos. Si no has sido tú, ignora este correo.');
    }
}
```

`api/app/Notifications/SetPasswordNotification.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SetPasswordNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $token)
    {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $url = config('gesfar.app.front_url').'/set-password?'.http_build_query(['token' => $this->token, 'email' => $notifiable->email]);

        return (new MailMessage)
            ->subject('Bienvenido a Gesfar: crea tu contraseña')
            ->greeting('Hola, '.$notifiable->name)
            ->line('Se ha creado tu usuario en Gesfar. Para empezar, crea tu contraseña.')
            ->action('Crear contraseña', $url)
            ->line('El enlace caduca en 72 horas. Si caduca, usa "¿Has olvidado tu contraseña?" en la pantalla de acceso.');
    }
}
```

`api/app/Services/Auth/PasswordLinks.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use App\Notifications\SetPasswordNotification;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Support\Facades\Password;

final class PasswordLinks
{
    public function sendSetPasswordLink(User $user): void
    {
        /** @var PasswordBroker $broker */
        $broker = Password::broker('new_users');
        $user->notify(new SetPasswordNotification($broker->createToken($user)));
    }
}
```

En `api/app/Models/User.php`, añadir:

```php
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new \App\Notifications\ResetPasswordNotification($token));
    }
```

`api/app/Http/Requests/Auth/ForgotPasswordRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class ForgotPasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['email' => Str::lower(trim((string) $this->input('email')))]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['email' => ['required', 'email']];
    }
}
```

`api/app/Http/Requests/Auth/ResetPasswordRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;

class ResetPasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['email' => Str::lower(trim((string) $this->input('email')))]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', PasswordRule::min(8)->letters()->numbers()],
            'type' => ['required', 'in:reset,set'],
        ];
    }
}
```

`api/app/Http/Controllers/Auth/PasswordController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PasswordController extends Controller
{
    public function forgot(ForgotPasswordRequest $request): JsonResponse
    {
        Password::broker('users')->sendResetLink(['email' => $request->string('email')->toString()]);

        return response()->json(['data' => ['message' => 'Si el email está registrado, recibirás un enlace para restablecer la contraseña.']]);
    }

    public function reset(ResetPasswordRequest $request): JsonResponse
    {
        $broker = $request->string('type')->toString() === 'set' ? 'new_users' : 'users';

        $status = Password::broker($broker)->reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password): void {
                $user->forceFill(['password' => Hash::make($password), 'remember_token' => Str::random(60)])->save();
                $user->tokens()->delete();
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['token' => ['El enlace no es válido o ha caducado. Solicita uno nuevo.']]);
        }

        return response()->json(['data' => ['message' => 'Contraseña guardada. Ya puedes iniciar sesión.']]);
    }
}
```

En `api/routes/api.php`, dentro de `Route::prefix('auth')`, después de la línea de login:

```php
    Route::post('/forgot-password', [PasswordController::class, 'forgot'])->middleware('throttle:password');
    Route::post('/reset-password', [PasswordController::class, 'reset'])->middleware('throttle:password');
```

(con `use App\Http\Controllers\Auth\PasswordController;`)

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `php artisan migrate && composer test`
Resultado esperado: todas pasan.

- [ ] **Paso 5: Lint, análisis y commit**

```bash
composer format && composer analyse
cd .. && git add api && git commit -m "feat(api): recuperar y crear contraseña con brokers y tablas separadas

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 7: Comando para crear el Super-administrador

**Archivos:**
- Crear: `api/app/Console/Commands/CreateSuperadmin.php`
- Test: `api/tests/Feature/Console/CreateSuperadminTest.php`

**Interfaces:**
- Consume: `config('gesfar.app.superadmin.*')`.
- Produce: `php artisan gesfar:create-superadmin {--email=} {--name=} {--password=}`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Console/CreateSuperadminTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Hash;

it('crea un super-administrador con opciones', function () {
    $this->artisan('gesfar:create-superadmin', ['--email' => 'Admin@Gesfar.es', '--name' => 'Admin', '--password' => 'ClaveSegura123'])
        ->assertSuccessful();

    $user = User::query()->where('email', 'admin@gesfar.es')->firstOrFail();
    expect($user->is_superadmin)->toBeTrue()
        ->and($user->tenant_id)->toBeNull()
        ->and(Hash::check('ClaveSegura123', $user->password))->toBeTrue();
});

it('usa la configuración del entorno si no hay opciones', function () {
    config(['gesfar.app.superadmin' => ['email' => 'env@gesfar.es', 'name' => 'Env', 'password' => 'ClaveSegura123']]);

    $this->artisan('gesfar:create-superadmin')->assertSuccessful();

    expect(User::query()->where('email', 'env@gesfar.es')->exists())->toBeTrue();
});

it('pregunta los datos de forma interactiva', function () {
    config(['gesfar.app.superadmin' => ['email' => null, 'name' => null, 'password' => null]]);

    $this->artisan('gesfar:create-superadmin')
        ->expectsQuestion('Email', 'int@gesfar.es')
        ->expectsQuestion('Nombre', 'Interactivo')
        ->expectsQuestion('Contraseña (mínimo 12 caracteres)', 'ClaveSegura123')
        ->assertSuccessful();

    expect(User::query()->where('email', 'int@gesfar.es')->exists())->toBeTrue();
});

it('rechaza emails repetidos y contraseñas cortas', function () {
    User::factory()->create(['email' => 'admin@gesfar.es']);

    $this->artisan('gesfar:create-superadmin', ['--email' => 'admin@gesfar.es', '--name' => 'A', '--password' => 'ClaveSegura123'])->assertFailed();
    $this->artisan('gesfar:create-superadmin', ['--email' => 'otro@gesfar.es', '--name' => 'A', '--password' => 'corta'])->assertFailed();
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Console`
Resultado esperado: FAIL con `The command "gesfar:create-superadmin" does not exist.`

- [ ] **Paso 3: Implementar**

`api/app/Console/Commands/CreateSuperadmin.php`:

```php
<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class CreateSuperadmin extends Command
{
    protected $signature = 'gesfar:create-superadmin {--email=} {--name=} {--password=}';

    protected $description = 'Crea un usuario Super-administrador de la plataforma';

    public function handle(): int
    {
        // `?:` y no `??`: una variable de entorno vacía llega como '' y debe acabar en la pregunta interactiva.
        $email = Str::lower(trim((string) ($this->option('email') ?: config('gesfar.app.superadmin.email') ?: $this->ask('Email'))));
        $name = (string) ($this->option('name') ?: config('gesfar.app.superadmin.name') ?: $this->ask('Nombre'));
        $password = (string) ($this->option('password') ?: config('gesfar.app.superadmin.password') ?: $this->secret('Contraseña (mínimo 12 caracteres)'));

        $validator = Validator::make(
            compact('email', 'name', 'password'),
            ['email' => ['required', 'email', 'unique:users,email'], 'name' => ['required', 'string', 'max:255'], 'password' => ['required', 'string', 'min:12']],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $user = new User(['name' => $name, 'email' => $email]);
        $user->password = Hash::make($password);
        $user->is_superadmin = true;
        $user->save();

        $this->info("Super-administrador {$email} creado.");

        return self::SUCCESS;
    }
}
```

Nota: en las pruebas `secret()` se responde con `expectsQuestion`. Así lo admite Laravel.

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `composer test`
Resultado esperado: todas pasan.

- [ ] **Paso 5: Lint, análisis y commit**

```bash
composer format && composer analyse
cd .. && git add api && git commit -m "feat(api): comando gesfar:create-superadmin sin credenciales en código

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 8: Solicitudes de demo (endpoint público y gestión en la plataforma)

**Archivos:**
- Crear:
  - `api/database/migrations/2026_10_06_000004_create_demo_requests_table.php`
  - `api/app/Enums/DemoRequestStatus.php`, `api/app/Models/DemoRequest.php`, `api/database/factories/DemoRequestFactory.php`
  - `api/app/Notifications/DemoRequestReceived.php`
  - `api/app/Http/Requests/Public/StoreDemoRequestRequest.php`, `api/app/Http/Requests/Platform/UpdateDemoRequestRequest.php`
  - `api/app/Http/Controllers/Public/DemoRequestController.php`, `api/app/Http/Controllers/Platform/DemoRequestController.php`
  - `api/app/Http/Resources/Platform/DemoRequestResource.php`
  - `api/app/Support/Api/ApiResponse.php`, `api/app/Support/Api/ListQuery.php`
- Modificar: `api/routes/api.php`
- Test: `api/tests/Feature/Platform/DemoRequestsTest.php`

**Interfaces:**
- Produce:
  - `POST /api/public/demo-requests` (sin login, `throttle:demo`) → 201 `{data: {message}}`.
  - `GET /api/platform/demo-requests?status=&search=&sort=&page=&per_page=` → `{data: DemoRequestResource[], meta}`.
  - `GET /api/platform/demo-requests/{demoRequest}` y `PATCH /api/platform/demo-requests/{demoRequest}` `{status?: new|contacted|discarded, internal_notes?}`.
  - `DemoRequestResource` =
    ```
    {id, contact_name, pharmacy_name, email, phone, province, num_pharmacies, message,
     status, internal_notes, tenant_id, created_at}
    ```
  - `enum App\Enums\DemoRequestStatus: string` con `New`, `Contacted`, `Converted` y `Discarded`.
  - `App\Support\Api\ApiResponse::paginated(LengthAwarePaginator $paginator, class-string<JsonResource> $resource): JsonResponse`.
  - `App\Support\Api\ListQuery::perPage(Request): int` y `ListQuery::applySort(Builder, Request, list<string> $allowed, string $default): Builder`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Platform/DemoRequestsTest.php`:

```php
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
    $this->getJson('/api/platform/demo-requests?status=contacted')->assertOk()->assertJsonCount(1, 'data');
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
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Platform/DemoRequestsTest.php`
Resultado esperado: FAIL con `Class "App\Models\DemoRequest" not found`.

- [ ] **Paso 3: Modelo y migración**

`api/database/migrations/2026_10_06_000004_create_demo_requests_table.php`:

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
        Schema::create('demo_requests', function (Blueprint $table) {
            $table->id();
            $table->string('contact_name');
            $table->string('pharmacy_name');
            $table->string('email');
            $table->string('phone', 30);
            $table->string('province', 100)->nullable();
            $table->unsignedSmallInteger('num_pharmacies')->nullable();
            $table->text('message')->nullable();
            $table->timestamp('privacy_accepted_at');
            $table->string('status', 20)->default('new')->index();
            $table->text('internal_notes')->nullable();
            $table->foreignId('tenant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('ip', 45)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('demo_requests');
    }
};
```

`api/app/Enums/DemoRequestStatus.php`:

```php
<?php

declare(strict_types=1);

namespace App\Enums;

enum DemoRequestStatus: string
{
    case New = 'new';
    case Contacted = 'contacted';
    case Converted = 'converted';
    case Discarded = 'discarded';
}
```

`api/app/Models/DemoRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DemoRequestStatus;
use Database\Factories\DemoRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DemoRequest extends Model
{
    /** @use HasFactory<DemoRequestFactory> */
    use HasFactory;

    protected $fillable = ['contact_name', 'pharmacy_name', 'email', 'phone', 'province', 'num_pharmacies', 'message', 'internal_notes'];

    protected function casts(): array
    {
        return [
            'status' => DemoRequestStatus::class,
            'privacy_accepted_at' => 'datetime',
            'num_pharmacies' => 'integer',
        ];
    }
}
```

`api/database/factories/DemoRequestFactory.php`:

```php
<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\DemoRequestStatus;
use App\Models\DemoRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DemoRequest>
 */
class DemoRequestFactory extends Factory
{
    public function definition(): array
    {
        return [
            'contact_name' => fake()->name(),
            'pharmacy_name' => 'Farmacia '.fake()->lastName(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => fake()->numerify('6########'),
            'province' => 'Valencia',
            'num_pharmacies' => 1,
            'message' => fake()->sentence(),
            'privacy_accepted_at' => now(),
            'status' => DemoRequestStatus::New,
        ];
    }
}
```

- [ ] **Paso 4: Utilidades de API, notificación, requests, controladores y rutas**

`api/app/Support/Api/ListQuery.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Api;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

final class ListQuery
{
    public static function perPage(Request $request): int
    {
        return max(1, min(100, $request->integer('per_page', 15)));
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<string>  $allowed
     * @return Builder<TModel>
     */
    public static function applySort(Builder $query, Request $request, array $allowed, string $default): Builder
    {
        $sort = (string) $request->query('sort', $default);
        $column = ltrim($sort, '-');

        if (! in_array($column, $allowed, true)) {
            $sort = $default;
            $column = ltrim($default, '-');
        }

        return $query->orderBy($column, str_starts_with($sort, '-') ? 'desc' : 'asc');
    }
}
```

`api/app/Support/Api/ApiResponse.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;

final class ApiResponse
{
    /**
     * @param  LengthAwarePaginator<int, mixed>  $paginator
     * @param  class-string<JsonResource>  $resource
     */
    public static function paginated(LengthAwarePaginator $paginator, string $resource): JsonResponse
    {
        return response()->json([
            'data' => $resource::collection($paginator->getCollection())->resolve(request()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }
}
```

`api/app/Notifications/DemoRequestReceived.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\DemoRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class DemoRequestReceived extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly DemoRequest $demoRequest) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $d = $this->demoRequest;

        return (new MailMessage)
            ->subject("Nueva solicitud de demo: {$d->pharmacy_name}")
            ->line("Contacto: {$d->contact_name}")
            ->line("Email: {$d->email} · Teléfono: {$d->phone}")
            ->line('Provincia: '.($d->province ?? '—').' · Farmacias: '.($d->num_pharmacies ?? '—'))
            ->line('Mensaje: '.($d->message ?? '—'))
            ->action('Ver solicitudes', config('gesfar.app.front_url').'/platform/demo-requests');
    }
}
```

`api/app/Http/Requests/Public/StoreDemoRequestRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Public;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class StoreDemoRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['email' => Str::lower(trim((string) $this->input('email')))]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'contact_name' => ['required', 'string', 'max:255'],
            'pharmacy_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['required', 'string', 'max:30'],
            'province' => ['nullable', 'string', 'max:100'],
            'num_pharmacies' => ['nullable', 'integer', 'min:1', 'max:100'],
            'message' => ['nullable', 'string', 'max:2000'],
            'privacy_accepted' => ['accepted'],
            'website' => ['nullable', 'string', 'max:255'],
        ];
    }
}
```

`api/app/Http/Requests/Platform/UpdateDemoRequestRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Platform;

use Illuminate\Foundation\Http\FormRequest;

class UpdateDemoRequestRequest extends FormRequest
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
            'status' => ['sometimes', 'in:new,contacted,discarded'],
            'internal_notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }
}
```

`api/app/Http/Resources/Platform/DemoRequestResource.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Resources\Platform;

use App\Models\DemoRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DemoRequest
 */
class DemoRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'contact_name' => $this->contact_name,
            'pharmacy_name' => $this->pharmacy_name,
            'email' => $this->email,
            'phone' => $this->phone,
            'province' => $this->province,
            'num_pharmacies' => $this->num_pharmacies,
            'message' => $this->message,
            'status' => $this->status->value,
            'internal_notes' => $this->internal_notes,
            'tenant_id' => $this->tenant_id,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
```

`api/app/Http/Controllers/Public/DemoRequestController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Enums\DemoRequestStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Public\StoreDemoRequestRequest;
use App\Models\DemoRequest;
use App\Notifications\DemoRequestReceived;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Notification;

class DemoRequestController extends Controller
{
    private const THANKS = 'Gracias. Nos pondremos en contacto contigo muy pronto.';

    public function store(StoreDemoRequestRequest $request): JsonResponse
    {
        if (filled($request->input('website'))) {
            return response()->json(['data' => ['message' => self::THANKS]], 201);
        }

        $demo = new DemoRequest($request->safe()->except(['privacy_accepted', 'website']));
        $demo->status = DemoRequestStatus::New;
        $demo->privacy_accepted_at = now();
        $demo->ip = $request->ip();
        $demo->save();

        $notifyTo = config('gesfar.app.demo_notify_email');
        if (is_string($notifyTo) && $notifyTo !== '') {
            Notification::route('mail', $notifyTo)->notify(new DemoRequestReceived($demo));
        }

        return response()->json(['data' => ['message' => self::THANKS]], 201);
    }
}
```

`api/app/Http/Controllers/Platform/DemoRequestController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Platform;

use App\Enums\DemoRequestStatus;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\UpdateDemoRequestRequest;
use App\Http\Resources\Platform\DemoRequestResource;
use App\Models\DemoRequest;
use App\Support\Api\ApiResponse;
use App\Support\Api\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DemoRequestController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = DemoRequest::query()
            ->when($request->filled('status'), fn (Builder $q) => $q->where('status', $request->string('status')->toString()))
            ->when($request->filled('search'), function (Builder $q) use ($request): void {
                $term = '%'.$request->string('search')->toString().'%';
                $q->where(fn (Builder $w) => $w->where('pharmacy_name', 'like', $term)->orWhere('contact_name', 'like', $term)->orWhere('email', 'like', $term));
            });

        ListQuery::applySort($query, $request, ['created_at', 'pharmacy_name', 'status'], '-created_at');

        return ApiResponse::paginated($query->paginate(ListQuery::perPage($request)), DemoRequestResource::class);
    }

    public function show(DemoRequest $demoRequest): DemoRequestResource
    {
        return new DemoRequestResource($demoRequest);
    }

    public function update(UpdateDemoRequestRequest $request, DemoRequest $demoRequest): DemoRequestResource
    {
        if ($demoRequest->status === DemoRequestStatus::Converted && $request->has('status')) {
            throw ApiException::invalidTransition('Una solicitud convertida en cliente no puede cambiar de estado.');
        }

        $demoRequest->fill($request->safe()->only('internal_notes'));
        if ($request->has('status')) {
            $demoRequest->status = DemoRequestStatus::from($request->string('status')->toString());
        }
        $demoRequest->save();

        return new DemoRequestResource($demoRequest);
    }
}
```

En `api/routes/api.php` añadir (con sus `use`):

```php
Route::post('/public/demo-requests', [\App\Http\Controllers\Public\DemoRequestController::class, 'store'])->middleware('throttle:demo');

Route::middleware(['auth:sanctum', 'platform'])->prefix('platform')->group(function (): void {
    Route::get('/demo-requests', [\App\Http\Controllers\Platform\DemoRequestController::class, 'index']);
    Route::get('/demo-requests/{demoRequest}', [\App\Http\Controllers\Platform\DemoRequestController::class, 'show']);
    Route::patch('/demo-requests/{demoRequest}', [\App\Http\Controllers\Platform\DemoRequestController::class, 'update']);
});
```

- [ ] **Paso 5: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `php artisan migrate && composer test`
Resultado esperado: todas pasan.

Nota: si `JsonResource` envuelve en `data` los recursos únicos (`show` y `update`), la respuesta es `{data: {...}}`, que coincide con el contrato.

- [ ] **Paso 6: Lint, análisis y commit**

```bash
composer format && composer analyse
cd .. && git add api && git commit -m "feat(api): solicitudes de demo públicas y su gestión en la plataforma

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 9: Plataforma: alta y ciclo de vida de los clientes

**Archivos:**
- Crear:
  - `api/app/Services/Platform/TenantProvisioningService.php`, `api/app/Services/Platform/TenantLifecycleService.php`
  - `api/app/Http/Requests/Platform/StoreTenantRequest.php`, `api/app/Http/Requests/Platform/UpdateTenantRequest.php`
  - `api/app/Http/Resources/Platform/TenantResource.php`
  - `api/app/Http/Controllers/Platform/TenantController.php`
- Modificar: `api/routes/api.php`
- Test: `api/tests/Feature/Platform/TenantsTest.php`

**Interfaces:**
- Consume: `TenantContext`, `TenantRoleProvisioner`, `PasswordLinks`, `BaseRole`, `DemoRequest`, `ApiResponse` y `ListQuery`.
- Produce:
  - `GET /api/platform/tenants?status=&search=&sort=&page=&per_page=` y `POST /api/platform/tenants`. El cuerpo del POST:
    ```
    {tenant: {name, cif?, contact_email, contact_phone?, notes?},
     pharmacy: {name, nif?, address?, city?, province?, zip_code?, phone?},
     owner: {name, last_name?, email, phone?},
     demo_request_id?}
    ```
    Responde 201.
  - `GET` y `PATCH /api/platform/tenants/{tenant}`.
  - `POST /api/platform/tenants/{tenant}/suspend|reactivate|cancel`.
  - `TenantResource` =
    ```
    {id, name, cif, contact_email, contact_phone, status, notes,
     suspended_at, cancelled_at, created_at, pharmacies_count, users_count}
    ```
  - `TenantProvisioningService::provision(array $data): Tenant`.
  - `TenantLifecycleService`: `suspend(Tenant): Tenant`, `reactivate(Tenant): Tenant` y `cancel(Tenant): Tenant`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Platform/TenantsTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\DemoRequest;
use App\Models\Pharmacy;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\SetPasswordNotification;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

function tenantPayload(array $overrides = []): array
{
    return array_replace_recursive([
        'tenant' => ['name' => 'Farmacia Ruzafa', 'cif' => 'B12345678', 'contact_email' => 'contacto@ruzafa.es', 'contact_phone' => '963000000'],
        'pharmacy' => ['name' => 'Farmacia Ruzafa', 'city' => 'Valencia', 'province' => 'Valencia'],
        'owner' => ['name' => 'Marta', 'last_name' => 'Ruiz', 'email' => 'marta@ruzafa.es'],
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
    User::factory()->create(['email' => 'marta@ruzafa.es']);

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
    $this->getJson('/api/platform/tenants?status=suspended')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Farmacia Beta');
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
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Platform/TenantsTest.php`
Resultado esperado: FAIL con 404 en `/api/platform/tenants`.

- [ ] **Paso 3: Servicios**

`api/app/Services/Platform/TenantProvisioningService.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Platform;

use App\Enums\DemoRequestStatus;
use App\Enums\TenantStatus;
use App\Models\DemoRequest;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Auth\PasswordLinks;
use App\Support\Permissions\BaseRole;
use App\Support\Permissions\TenantRoleProvisioner;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class TenantProvisioningService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly TenantRoleProvisioner $roles,
        private readonly PasswordLinks $passwordLinks,
    ) {}

    /**
     * @param  array{tenant: array<string, mixed>, pharmacy: array<string, mixed>, owner: array<string, mixed>, demo_request_id?: int|null}  $data
     */
    public function provision(array $data): Tenant
    {
        /** @var array{0: Tenant, 1: User} $result */
        $result = DB::transaction(function () use ($data): array {
            $tenant = new Tenant($data['tenant']);
            $tenant->status = TenantStatus::Active;
            $tenant->save();

            $owner = $this->context->runAs($tenant, function () use ($tenant, $data): User {
                $this->roles->provision($tenant);

                $pharmacy = Pharmacy::query()->create($data['pharmacy']);

                $owner = new User($data['owner']);
                $owner->tenant_id = $tenant->id;
                $owner->password = Hash::make(Str::random(64));
                $owner->save();

                $owner->assignRole(BaseRole::OWNER);
                $owner->pharmacies()->attach($pharmacy->id);

                return $owner;
            });

            if (! empty($data['demo_request_id'])) {
                DemoRequest::query()->whereKey($data['demo_request_id'])->update([
                    'status' => DemoRequestStatus::Converted->value,
                    'tenant_id' => $tenant->id,
                ]);
            }

            return [$tenant, $owner];
        });

        [$tenant, $owner] = $result;
        $this->passwordLinks->sendSetPasswordLink($owner);

        return $tenant;
    }
}
```

`api/app/Services/Platform/TenantLifecycleService.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Platform;

use App\Enums\TenantStatus;
use App\Exceptions\ApiException;
use App\Models\Tenant;
use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;

final class TenantLifecycleService
{
    public function suspend(Tenant $tenant): Tenant
    {
        $this->assertFrom($tenant, [TenantStatus::Active], 'Solo se puede suspender un cliente activo.');
        $tenant->forceFill(['status' => TenantStatus::Suspended, 'suspended_at' => now()])->save();
        $this->revokeTokens($tenant);

        return $tenant;
    }

    public function reactivate(Tenant $tenant): Tenant
    {
        $this->assertFrom($tenant, [TenantStatus::Suspended, TenantStatus::Cancelled], 'El cliente ya está activo.');
        $tenant->forceFill(['status' => TenantStatus::Active, 'suspended_at' => null, 'cancelled_at' => null])->save();

        return $tenant;
    }

    public function cancel(Tenant $tenant): Tenant
    {
        $this->assertFrom($tenant, [TenantStatus::Active, TenantStatus::Suspended], 'El cliente ya está dado de baja.');
        $tenant->forceFill(['status' => TenantStatus::Cancelled, 'cancelled_at' => now()])->save();
        $this->revokeTokens($tenant);

        return $tenant;
    }

    /**
     * @param  list<TenantStatus>  $allowed
     */
    private function assertFrom(Tenant $tenant, array $allowed, string $message): void
    {
        if (! in_array($tenant->status, $allowed, true)) {
            throw ApiException::invalidTransition($message);
        }
    }

    private function revokeTokens(Tenant $tenant): void
    {
        PersonalAccessToken::query()
            ->where('tokenable_type', (new User())->getMorphClass())
            ->whereIn('tokenable_id', User::query()->where('tenant_id', $tenant->id)->select('id'))
            ->delete();
    }
}
```

- [ ] **Paso 4: Requests, recurso, controlador y rutas**

`api/app/Http/Requests/Platform/StoreTenantRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Platform;

use App\Enums\DemoRequestStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StoreTenantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $owner = (array) $this->input('owner', []);
        if (isset($owner['email'])) {
            $owner['email'] = Str::lower(trim((string) $owner['email']));
        }
        $this->merge(['owner' => $owner]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'tenant.name' => ['required', 'string', 'max:255'],
            'tenant.cif' => ['nullable', 'string', 'max:20'],
            'tenant.contact_email' => ['required', 'email', 'max:255'],
            'tenant.contact_phone' => ['nullable', 'string', 'max:30'],
            'tenant.notes' => ['nullable', 'string', 'max:5000'],
            'pharmacy.name' => ['required', 'string', 'max:255'],
            'pharmacy.nif' => ['nullable', 'string', 'max:20'],
            'pharmacy.address' => ['nullable', 'string', 'max:255'],
            'pharmacy.city' => ['nullable', 'string', 'max:100'],
            'pharmacy.province' => ['nullable', 'string', 'max:100'],
            'pharmacy.zip_code' => ['nullable', 'string', 'max:10'],
            'pharmacy.phone' => ['nullable', 'string', 'max:30'],
            'owner.name' => ['required', 'string', 'max:255'],
            'owner.last_name' => ['nullable', 'string', 'max:255'],
            'owner.email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'owner.phone' => ['nullable', 'string', 'max:30'],
            'demo_request_id' => ['nullable', 'integer', Rule::exists('demo_requests', 'id')->whereNot('status', DemoRequestStatus::Converted->value)],
        ];
    }
}
```

`api/app/Http/Requests/Platform/UpdateTenantRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Platform;

use Illuminate\Foundation\Http\FormRequest;

class UpdateTenantRequest extends FormRequest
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
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'cif' => ['sometimes', 'nullable', 'string', 'max:20'],
            'contact_email' => ['sometimes', 'required', 'email', 'max:255'],
            'contact_phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }
}
```

`api/app/Http/Resources/Platform/TenantResource.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Resources\Platform;

use App\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Tenant
 */
class TenantResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'cif' => $this->cif,
            'contact_email' => $this->contact_email,
            'contact_phone' => $this->contact_phone,
            'status' => $this->status->value,
            'notes' => $this->notes,
            'suspended_at' => $this->suspended_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'pharmacies_count' => $this->pharmacies_count ?? $this->pharmacies()->count(),
            'users_count' => $this->users_count ?? $this->users()->count(),
        ];
    }
}
```

`api/app/Http/Controllers/Platform/TenantController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\StoreTenantRequest;
use App\Http\Requests\Platform\UpdateTenantRequest;
use App\Http\Resources\Platform\TenantResource;
use App\Models\Tenant;
use App\Services\Platform\TenantLifecycleService;
use App\Services\Platform\TenantProvisioningService;
use App\Support\Api\ApiResponse;
use App\Support\Api\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TenantController extends Controller
{
    public function __construct(private readonly TenantLifecycleService $lifecycle) {}

    public function index(Request $request): JsonResponse
    {
        $query = Tenant::query()->withCount(['pharmacies', 'users'])
            ->when($request->filled('status'), fn (Builder $q) => $q->where('status', $request->string('status')->toString()))
            ->when($request->filled('search'), function (Builder $q) use ($request): void {
                $term = '%'.$request->string('search')->toString().'%';
                $q->where(fn (Builder $w) => $w->where('name', 'like', $term)->orWhere('cif', 'like', $term)->orWhere('contact_email', 'like', $term));
            });

        ListQuery::applySort($query, $request, ['name', 'created_at', 'status'], '-created_at');

        return ApiResponse::paginated($query->paginate(ListQuery::perPage($request)), TenantResource::class);
    }

    public function store(StoreTenantRequest $request, TenantProvisioningService $provisioning): JsonResponse
    {
        /** @var array{tenant: array<string, mixed>, pharmacy: array<string, mixed>, owner: array<string, mixed>, demo_request_id?: int|null} $data */
        $data = $request->validated();
        $tenant = $provisioning->provision($data);

        return (new TenantResource($tenant->loadCount(['pharmacies', 'users'])))->response()->setStatusCode(201);
    }

    public function show(Tenant $tenant): TenantResource
    {
        return new TenantResource($tenant->loadCount(['pharmacies', 'users']));
    }

    public function update(UpdateTenantRequest $request, Tenant $tenant): TenantResource
    {
        $tenant->update($request->validated());

        return new TenantResource($tenant->loadCount(['pharmacies', 'users']));
    }

    public function suspend(Tenant $tenant): TenantResource
    {
        return new TenantResource($this->lifecycle->suspend($tenant)->loadCount(['pharmacies', 'users']));
    }

    public function reactivate(Tenant $tenant): TenantResource
    {
        return new TenantResource($this->lifecycle->reactivate($tenant)->loadCount(['pharmacies', 'users']));
    }

    public function cancel(Tenant $tenant): TenantResource
    {
        return new TenantResource($this->lifecycle->cancel($tenant)->loadCount(['pharmacies', 'users']));
    }
}
```

En `api/routes/api.php`, dentro del grupo `platform` añadir:

```php
    Route::get('/tenants', [\App\Http\Controllers\Platform\TenantController::class, 'index']);
    Route::post('/tenants', [\App\Http\Controllers\Platform\TenantController::class, 'store']);
    Route::get('/tenants/{tenant}', [\App\Http\Controllers\Platform\TenantController::class, 'show']);
    Route::patch('/tenants/{tenant}', [\App\Http\Controllers\Platform\TenantController::class, 'update']);
    Route::post('/tenants/{tenant}/suspend', [\App\Http\Controllers\Platform\TenantController::class, 'suspend']);
    Route::post('/tenants/{tenant}/reactivate', [\App\Http\Controllers\Platform\TenantController::class, 'reactivate']);
    Route::post('/tenants/{tenant}/cancel', [\App\Http\Controllers\Platform\TenantController::class, 'cancel']);
```

- [ ] **Paso 5: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `composer test`
Resultado esperado: todas pasan.

- [ ] **Paso 6: Lint, análisis y commit**

```bash
composer format && composer analyse
cd .. && git add api && git commit -m "feat(api): plataforma de clientes con alta, suspensión, reactivación y baja

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 10: CORS, auditoría de rutas, seeder local y documentación

**Archivos:**
- Crear: `api/config/cors.php` (con `php artisan config:publish cors`), `CLAUDE.md` (raíz del repositorio), `api/database/seeders/LocalDemoSeeder.php`
- Modificar: `api/database/seeders/DatabaseSeeder.php`
- Test: `api/tests/Feature/Security/RouteAuditTest.php`, `api/tests/Feature/Security/CorsTest.php`

**Interfaces:**
- Consume: todas las rutas anteriores.
- Produce:
  - Una prueba de auditoría de rutas: cualquier ruta nueva sin `auth:sanctum` ni `tenant`/`platform` rompe la CI.
  - `php artisan db:seed --class=LocalDemoSeeder`: crea un cliente de prueba solo en el entorno `local`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Security/RouteAuditTest.php`:

```php
<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;

const PUBLIC_API_ROUTES = [
    'api/health',
    'api/auth/login',
    'api/auth/forgot-password',
    'api/auth/reset-password',
    'api/public/demo-requests',
];

/**
 * @return list<RouteDefinition>
 */
function apiRoutes(): array
{
    return array_values(array_filter(Route::getRoutes()->getRoutes(), fn (RouteDefinition $r) => str_starts_with($r->uri(), 'api/')));
}

it('todas las rutas de la API exigen autenticación salvo la lista pública', function () {
    foreach (apiRoutes() as $route) {
        if (in_array($route->uri(), PUBLIC_API_ROUTES, true)) {
            continue;
        }
        expect(in_array('auth:sanctum', $route->gatherMiddleware(), true))->toBeTrue("La ruta {$route->uri()} no exige autenticación");
    }
});

it('las rutas de plataforma usan platform y el resto de rutas privadas usan tenant', function () {
    foreach (apiRoutes() as $route) {
        $uri = $route->uri();
        if (in_array($uri, PUBLIC_API_ROUTES, true) || str_starts_with($uri, 'api/auth/')) {
            continue;
        }
        $middleware = $route->gatherMiddleware();
        $expected = str_starts_with($uri, 'api/platform/') ? 'platform' : 'tenant';
        expect(in_array($expected, $middleware, true))->toBeTrue("La ruta {$uri} debería usar el middleware {$expected}");
    }
});
```

`api/tests/Feature/Security/CorsTest.php`:

```php
<?php

declare(strict_types=1);

it('permite el origen configurado y rechaza otros', function () {
    config(['cors.allowed_origins' => ['https://app.gesfar.es']]);

    $this->withHeaders(['Origin' => 'https://app.gesfar.es', 'Access-Control-Request-Method' => 'POST'])
        ->options('/api/auth/login')
        ->assertHeader('Access-Control-Allow-Origin', 'https://app.gesfar.es');

    $this->withHeaders(['Origin' => 'https://malicioso.example', 'Access-Control-Request-Method' => 'POST'])
        ->options('/api/auth/login')
        ->assertHeaderMissing('Access-Control-Allow-Origin');
});
```

- [ ] **Paso 2: Ejecutar las pruebas**

Ejecutar: `./vendor/bin/pest tests/Feature/Security`
Resultado esperado: `RouteAuditTest` PASA, porque las tareas anteriores ya cumplen la regla y sirve de salvaguarda para el futuro. `CorsTest` FALLA hasta configurar CORS (por defecto `allowed_origins` es `*`).

- [ ] **Paso 3: Configurar CORS**

```bash
php artisan config:publish cors
```

En `api/config/cors.php`:

```php
    'paths' => ['api/*'],
    'allowed_methods' => ['*'],
    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'http://localhost:3000'))))),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => false,
```

- [ ] **Paso 4: Seeder local**

`api/database/seeders/LocalDemoSeeder.php`:

```php
<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Services\Platform\TenantProvisioningService;
use App\Support\Permissions\PermissionCatalog;
use Illuminate\Database\Seeder;
use RuntimeException;

class LocalDemoSeeder extends Seeder
{
    public function run(PermissionCatalog $catalog, TenantProvisioningService $provisioning): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('LocalDemoSeeder solo puede ejecutarse en local.');
        }

        $catalog->sync();

        $provisioning->provision([
            'tenant' => ['name' => 'Farmacia Demo', 'contact_email' => 'demo@gesfar.test'],
            'pharmacy' => ['name' => 'Farmacia Demo Centro', 'city' => 'Valencia', 'province' => 'Valencia'],
            'owner' => ['name' => 'Titular', 'last_name' => 'Demo', 'email' => 'titular@gesfar.test'],
        ]);

        $this->command->info('Cliente demo creado. El enlace para crear la contraseña de titular@gesfar.test está en storage/logs/laravel.log (MAIL_MAILER=log).');
    }
}
```

Sustituir `api/database/seeders/DatabaseSeeder.php` por la versión de abajo. `DatabaseSeeder` solo sincroniza permisos; los datos de demo se piden explícitamente con `LocalDemoSeeder`.

```php
<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Support\Permissions\PermissionCatalog;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(PermissionCatalog $catalog): void
    {
        $catalog->sync();
    }
}
```

- [ ] **Paso 5: CLAUDE.md del repositorio**

Crear `CLAUDE.md` en la raíz con:

````markdown
# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Qué es

**Gesfar**: SaaS multi-cliente para farmacias independientes (centros, farmacias, usuarios, albaranes, incidencias). Producto independiente de Activadosis (`/Users/pomo/Documents/App/Activadosis`), del que se reutiliza el dominio, no el código. Diseño completo y decisiones: `docs/superpowers/specs/2026-10-06-gesfar-fase1-design.md`. Planes por hito: `docs/superpowers/plans/`.

## Estructura

- `api/`: Laravel 12 (PHP 8.4). API pura; se despliega en Dokploy.
- `web/`: Next.js 16 + MUI 7; se despliega en Vercel.
- `mobile/`: Expo (fase 2).

## Comandos (api/)

```bash
php artisan serve                      # http://localhost:8000
composer test                          # Pest (BD gesfar_test en MariaDB local)
./vendor/bin/pest --filter="texto"     # una prueba
composer lint / composer format        # Pint
composer analyse                       # Larastan nivel 6
php artisan gesfar:sync-permissions    # tras cambiar config/gesfar/permissions.php
php artisan gesfar:create-superadmin   # usuario de plataforma
php artisan db:seed --class=LocalDemoSeeder   # cliente de prueba (solo local)
```

## Reglas de arquitectura (no negociables)

- **Multi-cliente con BD compartida.** Todo modelo de cliente usa el trait `App\Support\Tenancy\BelongsToTenant`: scope global fail-closed (sin cliente en el contexto, lanza `MissingTenantContextException`) y `tenant_id` autorrellenado. `tenant_id` nunca va en `$fillable`.
- El cliente actual sale **solo** de `auth()->user()->tenant_id`, a través del grupo de middleware `tenant` (`ResolveTenant` + `EnsureTenantActive`). Nunca de la URL, cabeceras ni body.
- `User` **no** lleva el scope global, porque el login busca por email. Para consultar usuarios de un cliente se usa `User::inCurrentTenant()`.
- Plataforma (Super-administrador, `users.is_superadmin`, `tenant_id = null`): rutas `api/platform/*` con el middleware `platform`. No ve datos operativos de los clientes.
- Fuera del ciclo HTTP (jobs, comandos, seeders) se usa `app(TenantContext::class)->runAs($tenant, fn () => ...)`.
- Permisos: Spatie en modo teams (`team_id = tenant_id`). El catálogo vive en `config/gesfar/permissions.php` y los roles base en `config/gesfar/default_roles.php`. El rol `Titular` está protegido y siempre tiene todos los permisos.
- Organización del código: Controller fino → FormRequest → Policy → Service → Model → Resource. Sin repositorios.
- Errores: lanzar `App\Exceptions\ApiException(ErrorCode::X, 'mensaje', status)`. El renderer produce `{message, code, errors?}`. Respuestas correctas `{data}` y listados `ApiResponse::paginated()` (`{data, meta}`).
- Toda ruta nueva queda cubierta por `tests/Feature/Security/RouteAuditTest.php`. Cada módulo de cliente añade pruebas de aislamiento: un usuario del cliente A no ve, edita, borra ni enlaza recursos del cliente B (404/422).
- Helpers de prueba (`tests/Pest.php`): `makeTenant()`, `makeTenantUser($tenant, $permissions, $role)` e `inTenant($tenant, fn)`.

## Convenciones

- Textos al usuario en español; código en inglés.
- Commits convencionales en español: `feat(api): …`, `fix(web): …`.
- Las ramas `main` (producción) y `develop` (staging) solo reciben PR.
````

- [ ] **Paso 6: Ejecutar la suite completa, Pint y Larastan**

Ejecutar: `composer test && composer lint && composer analyse`
Resultado esperado: todo en verde.

- [ ] **Paso 7: Commit**

```bash
cd /Users/pomo/Documents/App/farmacias
git add api CLAUDE.md
git commit -m "chore(api): CORS por entorno, auditoría de rutas, seeder local y CLAUDE.md

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```
