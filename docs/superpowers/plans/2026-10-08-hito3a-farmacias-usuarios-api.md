# Hito 3A: Plan de implementación de farmacias, usuarios, roles, perfil y archivos en la API

> **Para agentes que ejecuten este plan:** usad obligatoriamente la sub-skill superpowers:subagent-driven-development (recomendada) o superpowers:executing-plans para ir tarea por tarea. Los pasos usan casillas (`- [ ]`) para el seguimiento.

**Objetivo:** que la API de Gesfar permita al cliente gestionar su organización:
- sus farmacias, con sus documentos;
- su personal, con rol, farmacias asignadas y documentos privados;
- los roles y sus permisos;
- su propio perfil, con avatar y cambio de contraseña.

Todo respeta el aislamiento entre clientes, la visibilidad por farmacias y los límites del plan.

**Arquitectura:**
- Cada módulo sigue el patrón del proyecto: Controller fino → FormRequest → Policy → Service → Model → Resource.
- **Toda ruta de cliente declara su autorización en la propia ruta con `->can(...)`**, y `RouteAuditTest` lo exige. Las Policies responden 404 (`Response::denyAsNotFound()`) si el recurso existe pero no es visible para quien pregunta, y 403 si es visible pero falta el permiso.
- La visibilidad vive en dos scopes: `Pharmacy::visibleTo($user)` y `User::visibleTo($user)`.
- Las operaciones que dependen de contadores (límites del plan, última farmacia, último Titular) se ejecutan en una transacción que bloquea la fila del cliente (`TenantLock`).
- Los archivos van a una tabla `files` propia sobre el disco privado `files` (servicio `FileStorage`). Se descargan solo con URL firmada de 5 minutos, después de pasar `FilePolicy`, que delega en la Policy de la ficha dueña.

**Stack técnico:** Laravel 12, PHP 8.4, Sanctum, Spatie Permission (teams), league/flysystem-aws-s3-v3, Pest, Pint y Larastan nivel 6.

**Especificación:** `docs/superpowers/specs/2026-10-08-gesfar-hito3-farmacias-usuarios-design.md` (§3, la parte de API de §5 y §6 «3A»). Se apoya en la base `docs/superpowers/specs/2026-10-06-gesfar-fase1-design.md` (§3–§5). La web se planifica aparte, en `2026-10-08-hito3b-farmacias-usuarios-web.md`, y consume el contrato que fija la sección «Contrato de la API para el plan 3B».

## Restricciones globales

- Se mantienen todas las reglas de CLAUDE.md:
  - `declare(strict_types=1)` en todos los archivos PHP nuevos;
  - `tenant_id` nunca en `$fillable`;
  - errores con `ApiException`;
  - listados con `ListQuery` (`stringParam`, `filter`, `like` y `applySort`);
  - pruebas de aislamiento en cada módulo;
  - commits convencionales en español con el trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Todas las rutas nuevas de cliente van dentro de `Route::middleware(['auth:sanctum', 'tenant'])` y llevan `->can(...)`. Las únicas excepciones son las rutas que solo actúan sobre el propio usuario (`/account`, `/me`, `/me/password` y `/me/avatar`), listadas en `SELF_SCOPED_TENANT_ROUTES` de `RouteAuditTest`.
- Visibilidad:
  - con `pharmacies.access_all` se ve todo lo del cliente;
  - sin él, se ven las farmacias de `pharmacy_user`, uno mismo y los usuarios que comparten al menos una farmacia con uno;
  - lo no visible responde 404.
- Plazas de «trabajadores»: cuentan **solo los usuarios activos**, incluido el Titular. Esto sustituye a la regla del hito 2, que contaba todos los usuarios no eliminados.
- Mensaje exacto (422 en `email`) cuando el email es de otra cuenta, o de un usuario activo de la misma: «Este email no está disponible. Si pertenece a una persona que trabajaba con otra farmacia, pide a su titular que la elimine.»
- Al borrar un usuario, su email pasa a `deleted+{id}@gesfar.invalid`.
- Archivos:
  - disco `files`, privado (local en `storage/app/private/files`, o S3 con `FILES_DISK=s3`);
  - rutas `tenants/{tenant_id}/{tabla del dueño}/{id}/{uuid}.{ext}`;
  - URL firmada de 5 minutos (`config('gesfar.files.url_ttl_minutes')`);
  - tamaño máximo `config('gesfar.files.max_kb')`, 10240 por defecto;
  - avatar: 2048 KB como máximo, y solo JPG, PNG o WEBP;
  - el tipo se comprueba por el contenido (`mimetypes:`), nunca por la extensión.
- Códigos de error nuevos:
  - `USER_EXISTS_INACTIVE` (409, con `errors: {user_id, name}`);
  - `LAST_PHARMACY` (422);
  - `ROLE_PROTECTED` (403).
- Se reutilizan `LAST_OWNER` (422), `RESOURCE_IN_USE` (409), `FORBIDDEN` (403), `PLAN_LIMIT_REACHED` (422), `VALIDATION_FAILED` (422), `NOT_FOUND` (404) y `TOO_MANY_REQUESTS` (429).
- Un `DELETE` correcto responde **204 sin cuerpo**. Un alta (`POST` que crea) responde 201 con `{data}`.
- Política de contraseña única: `Password::defaults()` = mínimo 8 caracteres, con letras y números. La usan el alta, la recuperación y el cambio desde el perfil.
- Pest no admite dos funciones globales con el mismo nombre: cada archivo de prueba nuevo usa nombres de helper propios (los de este plan ya son únicos). No se usan helpers definidos en otro archivo de prueba, salvo los de `tests/Pest.php` y `tests/Support/*`.
- Todos los comandos se ejecutan desde `api/`, salvo que se indique otra cosa.

## Puntos de atención en la revisión

1. **Borrar un usuario con un enlace de contraseña pendiente.** Si otra cuenta da de alta después a alguien con ese mismo email, el enlace antiguo no debe servir para crear la contraseña del nuevo usuario. Al borrar se eliminan las filas de `password_set_tokens` y `password_reset_tokens`. Lo prueba la tarea 9.
2. **Editar un usuario sin `pharmacies.access_all`.** Las farmacias que el usuario editado tiene fuera del alcance de quien edita se conservan: ni se pierden ni se pueden añadir otras ajenas. Lo prueba la tarea 9.
3. **Fichero con la extensión cambiada** (texto o PHP llamado `.pdf`). Se rechaza con 422 porque el tipo se mira en el contenido. Lo prueban las tareas 3 y 6.
4. **Dos Titulares se quitan el rol el uno al otro a la vez.** La segunda operación recibe `LAST_OWNER` gracias al bloqueo del cliente. Lo prueba la tarea 9.
5. **Documento de una farmacia o de un usuario ya borrado.** `GET /files/{id}/url` responde 404, no una URL. Lo prueban las tareas 6 y 10.

## Mapa de archivos

| Archivo | Responsabilidad | Tarea |
|---|---|---|
| `app/Rules/TenantExists.php` | Sustituye a `exists:` con filtro por cliente | 1 |
| `app/Jobs/Middleware/SetTenantContext.php` | Restaura el cliente en jobs y notificaciones en cola | 1 |
| `tests/Support/TenantIsolation.php` | Helper `assertTenantIsolation()` | 2 |
| `config/gesfar/files.php`, disco `files` en `config/filesystems.php` | Configuración de archivos | 3 |
| `app/Models/File.php`, `app/Models/Concerns/HasFiles.php` | Tabla `files` polimórfica | 3 |
| `app/Services/Files/FileStorage.php` | Guardar, borrar, URL firmada y avatar | 3, 13 |
| `app/Http/Requests/Files/StoreFileRequest.php`, `app/Http/Resources/FileResource.php` | Validación y forma JSON de archivos | 3, 6 |
| `app/Services/Purge/FilesPurger.php` | Purga de filas de `files` | 4 |
| `app/Support/Tenancy/TenantLock.php` | Bloqueo de la fila del cliente | 5 |
| `app/Policies/PharmacyPolicy.php`, `app/Services/Pharmacies/PharmacyService.php`, `app/Http/Controllers/PharmacyController.php`, `app/Http/Requests/Pharmacies/SavePharmacyRequest.php`, `app/Http/Resources/PharmacyResource.php` | Farmacias | 5 |
| `app/Policies/FilePolicy.php`, `app/Http/Controllers/Files/*` | Documentos y descarga | 6, 10 |
| `app/Policies/UserPolicy.php`, `app/Services/Users/*`, `app/Http/Controllers/UserController.php`, `app/Http/Requests/Users/SaveUserRequest.php`, `app/Http/Resources/UserResource.php` | Usuarios | 7, 8, 9 |
| `app/Policies/RolePolicy.php`, `app/Services/Roles/RoleService.php`, `app/Http/Controllers/RoleController.php`, `app/Http/Controllers/PermissionController.php`, `app/Http/Requests/Roles/SaveRoleRequest.php`, `app/Http/Resources/RoleResource.php` | Roles y catálogo de permisos | 11 |
| `app/Http/Controllers/ProfileController.php`, `app/Http/Requests/Profile/*` | Perfil | 12, 13 |

## Contrato de la API para el plan 3B

Todas las rutas cuelgan de `/api`, exigen `Authorization: Bearer {token}` y usan el grupo `tenant`. Por tanto, también pueden responder 401 `UNAUTHENTICATED`, 402 `SUBSCRIPTION_REQUIRED`, 403 `TENANT_SUSPENDED` y 403 `USER_DISABLED`.

| Método y ruta | Autorización | Entrada | Respuesta correcta | Errores propios |
|---|---|---|---|---|
| `GET /pharmacies` | `pharmacies.view` | `search`, `sort` (`name`, `city`, `created_at`, con `-` delante para descendente; por defecto `-created_at`), `page`, `per_page` | 200 `{data: Pharmacy[], meta}` | 403 |
| `POST /pharmacies` | `pharmacies.create` | `PharmacyInput` (JSON) | 201 `{data: Pharmacy}` | 403, 422 `VALIDATION_FAILED`, 422 `PLAN_LIMIT_REACHED` |
| `GET /pharmacies/{id}` | `pharmacies.view` y visible | — | 200 `{data: Pharmacy}` | 403, 404 |
| `PUT /pharmacies/{id}` | `pharmacies.update` y visible | `PharmacyInput` | 200 `{data: Pharmacy}` | 403, 404, 422 |
| `DELETE /pharmacies/{id}` | `pharmacies.delete` y visible | — | 204 | 403, 404, 422 `LAST_PHARMACY` |
| `GET /pharmacies/{id}/files` | ver la farmacia | — | 200 `{data: File[]}` (más reciente primero, sin paginar) | 403, 404 |
| `POST /pharmacies/{id}/files` | `pharmacies.update` y visible | multipart, campo `file` | 201 `{data: File}` | 403, 404, 422 (`errors.file`) |
| `GET /users` | `users.view` | `search` (nombre, apellidos, email), `filter[role]` (nombre del rol), `filter[pharmacy]` (id), `filter[active]` (`true`/`false`), `sort` (`name`, `email`, `created_at`, `last_login_at`; por defecto `-created_at`), `page`, `per_page` | 200 `{data: User[], meta}` | 403 |
| `POST /users` | `users.create` | `UserInput` | 201 `{data: User}` | 403 `FORBIDDEN` (reglas de asignación), 409 `USER_EXISTS_INACTIVE`, 422 (`errors.email` con el mensaje de email no disponible; `errors.role`; `errors.pharmacy_ids.N`), 422 `PLAN_LIMIT_REACHED` |
| `GET /users/{id}` | `users.view` y visible | — | 200 `{data: User}` | 403, 404 |
| `PUT /users/{id}` | `users.update` y visible | `UserInput` | 200 `{data: User}` | 403, 404, 422, 422 `LAST_OWNER` |
| `DELETE /users/{id}` | `users.delete` y visible | — | 204 | 403, 404, 422 `VALIDATION_FAILED` (uno mismo), 422 `LAST_OWNER` |
| `POST /users/{id}/activate` | `users.update` y visible | — | 200 `{data: User}` | 403, 404, 422 `PLAN_LIMIT_REACHED` |
| `POST /users/{id}/deactivate` | `users.update` y visible | — | 200 `{data: User}` | 403, 404, 422 `VALIDATION_FAILED` (uno mismo), 422 `LAST_OWNER` |
| `POST /users/{id}/resend-invite` | `users.update` y visible | — | 200 `{data: {message}}` | 403, 404, 422 `VALIDATION_FAILED` (ya tiene contraseña o está desactivado), 429 `TOO_MANY_REQUESTS` (más de 3 por hora y usuario) |
| `GET /users/{id}/files` | uno mismo, o `users.update` y visible | — | 200 `{data: File[]}` | 403, 404 |
| `POST /users/{id}/files` | `users.update` y visible | multipart, campo `file` | 201 `{data: File}` | 403, 404, 422 |
| `GET /files/{id}/url` | Policy de la ficha dueña | — | 200 `{data: {url, expires_at}}` | 403, 404 |
| `DELETE /files/{id}` | Policy de la ficha dueña (los avatares solo se borran desde el perfil) | — | 204 | 403, 404 |
| `GET /roles` | `roles.manage`, `users.create` o `users.update` | — | 200 `{data: Role[]}` (sin paginar; Titular primero y el resto por nombre). Sin `roles.manage` no viene la clave `permissions`. Cada rol trae `assignable` (techo de privilegios, revisión final F5) | 403 |
| `POST /roles` | `roles.manage` | `{name, permissions: string[]}` | 201 `{data: Role}` | 403, 422 |
| `GET /roles/{id}` | `roles.manage` | — | 200 `{data: Role}` | 403, 404 |
| `PUT /roles/{id}` | `roles.manage` | `{name, permissions}` | 200 `{data: Role}` | 403, 403 `ROLE_PROTECTED`, 404, 422 |
| `DELETE /roles/{id}` | `roles.manage` | — | 204 | 403, 403 `ROLE_PROTECTED`, 404, 409 `RESOURCE_IN_USE` |
| `GET /permissions` | `roles.manage` | — | 200 `{data: PermissionModule[]}` | 403 |
| `GET /me` | usuario de cliente | — | 200 `{data: User}` | 403 (super-administrador) |
| `PUT /me` | usuario de cliente | `ProfileInput` | 200 `{data: User}` | 422 |
| `PUT /me/password` | usuario de cliente | `{current_password, password, password_confirmation}` | 200 `{data: {message}}` | 422 (`errors.current_password`, `errors.password`), 429 |
| `POST /me/avatar` | usuario de cliente | multipart, campo `avatar` | 200 `{data: User}` | 422 (`errors.avatar`) |
| `DELETE /me/avatar` | usuario de cliente | — | 200 `{data: User}` | — |

Techo de privilegios (revisión final, regla F1): en todas las rutas de `/users` que modifican un usuario y en sus documentos (`/users/{id}/files` y `/files/{id}` de un documento de usuario), quien no tiene el rol Titular recibe 403 `FORBIDDEN` si el rol del usuario (o el rol que intenta asignar) tiene algún permiso que él no tiene; solo un Titular gestiona a otro Titular. El `message` explica el motivo; la web no necesita cambios.

Formas JSON (las fechas van en ISO 8601; `?` significa que puede ser `null`):

```ts
type Pharmacy = {
  id: number; name: string; nif: string | null; pharmacy_number: string | null;
  address: string | null; city: string | null; province: string | null; zip_code: string | null; country: string | null;
  phone: string | null; website: string | null; iban: string | null;
  owner_name: string | null; owner_last_name: string | null; professional_college: string | null;
  collegiate_number: string | null; owner_phone: string | null; owner_email: string | null;
  order_manager: string | null; order_manager_phone: string | null; order_manager_email: string | null;
  order_manager_2: string | null; order_manager_2_phone: string | null; order_manager_2_email: string | null;
  robot_manager: string | null; robot_manager_phone: string | null; robot_manager_email: string | null;
  robot_manager_2: string | null; robot_manager_2_phone: string | null; robot_manager_2_email: string | null;
  has_robot: boolean; has_robot_space: boolean; robot_space_area: number | null;
  num_technicians: number | null; num_pharmacists: number | null;
  has_spd_experience: boolean; num_spd_patients: number | null; current_system: string | null;
  pharmacy_systems: string[]; has_center_management_experience: boolean;
  users_count: number; created_at: string; updated_at: string;
};
// PharmacyInput: los mismos campos editables (sin id, users_count ni fechas). `name` es obligatorio; los booleanos, si se omiten, no cambian.

type User = {
  id: number; name: string; last_name: string | null; email: string;
  dni: string | null; phone: string | null; address: string | null; city: string | null; province: string | null; zip_code: string | null;
  active: boolean;
  role: string | null;                       // nombre del rol
  pharmacies: { id: number; name: string }[]; // solo las que ve quien consulta, por nombre
  last_login_at: string | null;
  avatar_url: string | null;                 // URL firmada, caduca a los 5 minutos
  has_password: boolean;                     // ya creó su contraseña
  created_at: string;
};
type UserInput = {
  name: string; last_name?: string | null; email: string;
  dni?: string | null; phone?: string | null; address?: string | null; city?: string | null; province?: string | null; zip_code?: string | null;
  role: string;            // nombre de un rol del cliente
  pharmacy_ids: number[];  // obligatorio (puede ser [] solo con pharmacies.access_all)
};
type ProfileInput = { name: string; last_name?: string | null; dni?: string | null; phone?: string | null; address?: string | null; city?: string | null; province?: string | null; zip_code?: string | null };

type Role = { id: number; name: string; protected: boolean; users_count: number; assignable: boolean; permissions?: string[] };
// assignable = quien pide puede dar este rol a un usuario (el rol Titular solo un Titular; el resto, con el techo de privilegios).
type PermissionModule = { module: string; label: string; permissions: { name: string; label: string; restriction: boolean }[] };
// restriction = true en los permisos `*_assigned_only`, que la web muestra como «Solo asignados».

type FileItem = {
  id: number; category: 'document' | 'avatar'; original_name: string; mime: string; size: number;
  uploaded_by: { id: number; name: string } | null; created_at: string;
};
type FileUrl = { url: string; expires_at: string };

// 409 USER_EXISTS_INACTIVE:
// { message: string, code: 'USER_EXISTS_INACTIVE', errors: { user_id: number, name: string } }
```

---

### Tarea 1: Regla `TenantExists`, middleware de jobs `SetTenantContext` y `errors` en `ApiException`

**Archivos:**
- Crear: `api/app/Rules/TenantExists.php`, `api/app/Jobs/Middleware/SetTenantContext.php`
- Modificar: `api/app/Exceptions/ApiException.php`, `api/app/Support/Api/ApiErrorRenderer.php`, `api/app/Notifications/SetPasswordNotification.php`
- Test: `api/tests/Feature/Tenancy/TenantExistsTest.php`, `api/tests/Feature/Tenancy/SetTenantContextTest.php`, `api/tests/Feature/ErrorFormatTest.php`

**Interfaces:**
- Consume: `TenantContext::id()` y `runAs()`, y `ErrorCode`.
- Produce:
  - `new App\Rules\TenantExists(class-string<Model> $model)`, una `ValidationRule`. Acepta un entero o un texto de dígitos que sea la clave de una fila no borrada con `tenant_id` del cliente actual. Si no, falla con `validation.exists`. Sin cliente en el contexto lanza `MissingTenantContextException`.
  - `new App\Jobs\Middleware\SetTenantContext(int $tenantId)`, con propiedad pública `tenantId`. Ejecuta el job dentro de `TenantContext::runAs()`, olvida las relaciones `roles` y `permissions` de los `User` del job y descarta el job si el cliente ya no existe.
  - `SetPasswordNotification::middleware(User $notifiable, string $channel): list<object>`.
  - `new ApiException(ErrorCode $code, string $message, int $status = 400, ?array $errors = null)`. Si `$errors` no es null, el renderer lo devuelve tal cual en `errors`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Tenancy/TenantExistsTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\User;
use App\Rules\TenantExists;
use App\Support\Tenancy\MissingTenantContextException;
use Illuminate\Support\Facades\Validator;

it('acepta ids del cliente actual y rechaza los de otro cliente', function () {
    $a = makeTenant();
    $b = makeTenant();
    $own = inTenant($a, fn () => Pharmacy::factory()->create());
    $foreign = inTenant($b, fn () => Pharmacy::factory()->create());

    $errors = inTenant($a, fn () => Validator::make(
        ['ids' => [$own->id, (string) $own->id, $foreign->id]],
        ['ids.*' => [new TenantExists(Pharmacy::class)]],
    )->errors()->keys());

    expect($errors)->toBe(['ids.2']);
});

it('también filtra por cliente los modelos sin scope global, como User', function () {
    $a = makeTenant();
    $own = makeTenantUser($a);
    $foreign = makeTenantUser(makeTenant());

    $errors = inTenant($a, fn () => Validator::make(
        ['ids' => [$own->id, $foreign->id]],
        ['ids.*' => [new TenantExists(User::class)]],
    )->errors()->keys());

    expect($errors)->toBe(['ids.1']);
});

it('rechaza registros borrados y valores que no son ids', function () {
    $a = makeTenant();
    $deleted = inTenant($a, function () {
        $pharmacy = Pharmacy::factory()->create();
        $pharmacy->delete();

        return $pharmacy;
    });

    $errors = inTenant($a, fn () => Validator::make(
        ['ids' => [$deleted->id, 'abc', ['x'], '1 OR 1=1']],
        ['ids.*' => [new TenantExists(Pharmacy::class)]],
    )->errors()->keys());

    expect($errors)->toBe(['ids.0', 'ids.1', 'ids.2', 'ids.3']);
});

it('usa el mensaje de validación en español', function () {
    $message = inTenant(makeTenant(), fn () => Validator::make(
        ['pharmacy_id' => 999999],
        ['pharmacy_id' => [new TenantExists(Pharmacy::class)]],
    )->errors()->first('pharmacy_id'));

    expect($message)->toContain('no existe');
});

it('sin cliente en el contexto falla cerrado', function () {
    $pharmacy = inTenant(makeTenant(), fn () => Pharmacy::factory()->create());

    expect(fn () => Validator::make(['id' => $pharmacy->id], ['id' => [new TenantExists(Pharmacy::class)]])->passes())
        ->toThrow(MissingTenantContextException::class);
});
```

`api/tests/Feature/Tenancy/SetTenantContextTest.php`:

```php
<?php

declare(strict_types=1);

use App\Jobs\Middleware\SetTenantContext;
use App\Models\User;
use App\Notifications\SetPasswordNotification;
use App\Support\Permissions\BaseRole;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

it('ejecuta el job dentro del cliente indicado y restaura el contexto anterior', function () {
    $tenant = makeTenant();
    $seen = [];

    (new SetTenantContext($tenant->id))->handle(new stdClass, function () use (&$seen): void {
        $seen = [app(TenantContext::class)->id(), getPermissionsTeamId()];
    });

    expect($seen)->toBe([$tenant->id, $tenant->id])
        ->and(app(TenantContext::class)->has())->toBeFalse()
        ->and(getPermissionsTeamId())->toBeNull();
});

it('olvida los roles cargados sin cliente de los usuarios del job', function () {
    $tenant = makeTenant();
    $user = makeTenantUser($tenant, role: BaseRole::OWNER);
    // Así quedan las relaciones cuando el job se deserializa sin team de Spatie.
    $user->setRelation('roles', new EloquentCollection)->setRelation('permissions', new EloquentCollection);
    $job = new class($user)
    {
        public function __construct(public User $user) {}
    };

    $isOwner = null;
    (new SetTenantContext($tenant->id))->handle($job, function (object $job) use (&$isOwner): void {
        $isOwner = $job->user->hasRole(BaseRole::OWNER);
    });

    expect($isOwner)->toBeTrue();
});

it('también olvida las relaciones de los usuarios dentro de colecciones (notificaciones en cola)', function () {
    $tenant = makeTenant();
    $user = makeTenantUser($tenant, role: BaseRole::OWNER);
    $user->setRelation('roles', new EloquentCollection);
    $job = new class(new EloquentCollection([$user]))
    {
        public function __construct(public EloquentCollection $notifiables) {}
    };

    $loaded = null;
    (new SetTenantContext($tenant->id))->handle($job, function (object $job) use (&$loaded): void {
        $loaded = $job->notifiables->first()->relationLoaded('roles');
    });

    expect($loaded)->toBeFalse();
});

it('descarta el job si el cliente ya no existe', function () {
    $ran = false;

    (new SetTenantContext(999999))->handle(new stdClass, function () use (&$ran): void {
        $ran = true;
    });

    expect($ran)->toBeFalse();
});

it('la invitación de un usuario de cliente se ejecuta con su cliente', function () {
    $tenant = makeTenant();
    $middleware = (new SetPasswordNotification('token'))->middleware(makeTenantUser($tenant), 'mail');

    expect($middleware)->toHaveCount(1)
        ->and($middleware[0])->toBeInstanceOf(SetTenantContext::class)
        ->and($middleware[0]->tenantId)->toBe($tenant->id)
        ->and((new SetPasswordNotification('token'))->middleware(User::factory()->superadmin()->create(), 'mail'))->toBe([]);
});
```

En `api/tests/Feature/ErrorFormatTest.php`, dentro del grupo de rutas del `beforeEach`, añadir justo después de la ruta `/api-exception`:

```php
        Route::get('/api-exception-errors', fn () => throw new ApiException(ErrorCode::ResourceInUse, 'En uso.', 409, ['user_id' => 5, 'name' => 'Ana']));
```

Y al final del archivo:

```php
it('devuelve los datos extra de una ApiException en errors', function () {
    $this->getJson('/api/_test/api-exception-errors')->assertStatus(409)
        ->assertExactJson(['message' => 'En uso.', 'code' => 'RESOURCE_IN_USE', 'errors' => ['user_id' => 5, 'name' => 'Ana']]);
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Tenancy/TenantExistsTest.php tests/Feature/Tenancy/SetTenantContextTest.php tests/Feature/ErrorFormatTest.php`
Resultado esperado: FAIL con `Class "App\Rules\TenantExists" not found`, `Class "App\Jobs\Middleware\SetTenantContext" not found` y `Unknown named parameter`/`Too many arguments` en el constructor de `ApiException`.

- [ ] **Paso 3: Implementar**

`api/app/Rules/TenantExists.php`:

```php
<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;

/**
 * Sustituye a `exists:` en los FormRequest de cliente: un id de otro cliente se trata como inexistente.
 * Filtra por `tenant_id` de forma explícita, así que también sirve para modelos sin scope global (User).
 */
final class TenantExists implements ValidationRule
{
    /**
     * @param  class-string<Model>  $model
     */
    public function __construct(private readonly string $model) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $tenantId = app(TenantContext::class)->id();

        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            $fail('validation.exists')->translate();

            return;
        }

        $instance = new $this->model;
        $exists = $instance->newQuery()
            ->where($instance->qualifyColumn('tenant_id'), $tenantId)
            ->whereKey((int) $value)
            ->exists();

        if (! $exists) {
            $fail('validation.exists')->translate();
        }
    }
}
```

`api/app/Jobs/Middleware/SetTenantContext.php`:

```php
<?php

declare(strict_types=1);

namespace App\Jobs\Middleware;

use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Collection;
use ReflectionObject;

/**
 * Middleware de jobs y notificaciones en cola: restaura TenantContext (y el team de Spatie) a partir del id del cliente.
 * Si el cliente ya no existe (purgado), descarta el job sin ejecutarlo.
 */
final class SetTenantContext
{
    public function __construct(public readonly int $tenantId) {}

    public function handle(object $job, Closure $next): mixed
    {
        $tenant = Tenant::query()->find($this->tenantId);

        if ($tenant === null) {
            if (method_exists($job, 'delete')) {
                $job->delete();
            }

            return null;
        }

        return app(TenantContext::class)->runAs($tenant, function () use ($job, $next): mixed {
            $this->forgetPermissionRelations($job);

            return $next($job);
        });
    }

    /**
     * Las relaciones roles/permissions que se cargaron al deserializar el job se leyeron sin team: se descartan.
     */
    private function forgetPermissionRelations(object $job): void
    {
        foreach ((new ReflectionObject($job))->getProperties() as $property) {
            if ($property->isStatic() || ! $property->isInitialized($job)) {
                continue;
            }

            $value = $property->getValue($job);
            $items = match (true) {
                $value instanceof Collection => $value->all(),
                is_array($value) => $value,
                default => [$value],
            };

            foreach ($items as $item) {
                if ($item instanceof User) {
                    $item->unsetRelation('roles')->unsetRelation('permissions');
                }
            }
        }
    }
}
```

`api/app/Exceptions/ApiException.php` (sustituir el constructor; `forbidden()` e `invalidTransition()` no cambian):

```php
    /**
     * @param  array<string, mixed>|null  $errors  datos extra que el renderer devuelve en `errors` (por ejemplo `{user_id, name}`)
     */
    public function __construct(
        public readonly ErrorCode $errorCode,
        string $message,
        public readonly int $status = 400,
        public readonly ?array $errors = null,
    ) {
        parent::__construct($message);
    }
```

`api/app/Support/Api/ApiErrorRenderer.php`:
- En el `match` de `render()`, sustituir la línea de `ApiException` por:

```php
            $e instanceof ApiException => self::json($e->getMessage(), $e->errorCode, $e->status, $e->errors),
```

- En el docblock de `json()`, sustituir `@param  array<string, array<int, string>>|null  $errors` por `@param  array<string, mixed>|null  $errors`.

`api/app/Notifications/SetPasswordNotification.php`: añadir `use App\Jobs\Middleware\SetTenantContext;` y este método después de `via()`:

```php
    /**
     * La invitación de un usuario de cliente se ejecuta en la cola dentro de su cliente.
     *
     * @return list<object>
     */
    public function middleware(User $notifiable, string $channel): array
    {
        return $notifiable->tenant_id !== null ? [new SetTenantContext($notifiable->tenant_id)] : [];
    }
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Tenancy tests/Feature/ErrorFormatTest.php tests/Feature/Auth`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): regla TenantExists, middleware SetTenantContext para jobs y datos extra en ApiException

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 2: Helper `assertTenantIsolation` y auditoría de autorización en las rutas de cliente

**Archivos:**
- Crear: `api/tests/Support/TenantIsolation.php`
- Modificar: `api/composer.json` (`autoload-dev.files`), `api/tests/Feature/Security/RouteAuditTest.php`
- Test: `api/tests/Feature/Security/TenantIsolationHelperTest.php`

**Interfaces:**
- Consume: `TenantExists` (tarea 1), `makeTenant()`, `makeTenantUser()` e `inTenant()`.
- Produce:
  - `assertTenantIsolation(Tests\TestCase $test, User $intruder, int $victimId, array $routes): void`. En `$routes`, `{id}` se sustituye por `$victimId`, y todas las claves son opcionales:
    - `list` (GET): responde 200 y `data.*.id` no contiene `$victimId`;
    - `show` (GET) y `delete` (DELETE): responden 404;
    - `update` (`[url, payload]`, PUT): responde 404;
    - `post` (lista de URL, POST sin cuerpo): responden 404;
    - `link` (lista de `[método, url, payload, campo]`): responde 422 con error de validación en ese campo.
  - En `RouteAuditTest`:
    - constante `SELF_SCOPED_TENANT_ROUTES` (lista de URI sin `can:` permitidas), que vale `['api/account']`. Las tareas 12 y 13 añaden `/me`;
    - función `lacksAuthorization(RouteDefinition $route): bool`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Security/TenantIsolationHelperTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Rules\TenantExists;
use App\Support\Permissions\BaseRole;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\AssertionFailedError;

beforeEach(function () {
    Route::middleware(['api', 'auth:sanctum', 'tenant'])->prefix('api/_iso')->group(function () {
        Route::get('/safe', fn () => response()->json(['data' => Pharmacy::query()->get(['id'])]));
        Route::get('/safe/{pharmacy}', fn (Pharmacy $pharmacy) => response()->json(['data' => ['id' => $pharmacy->id]]));
        Route::put('/safe/{pharmacy}', fn (Pharmacy $pharmacy) => response()->json(['data' => ['id' => $pharmacy->id]]));
        Route::delete('/safe/{pharmacy}', fn (Pharmacy $pharmacy) => response()->noContent());
        Route::post('/safe/{pharmacy}/touch', fn (Pharmacy $pharmacy) => response()->json(['data' => ['id' => $pharmacy->id]]));
        Route::post('/link', fn (Request $request) => response()->json(['data' => $request->validate(['pharmacy_id' => ['required', new TenantExists(Pharmacy::class)]])]));
        Route::get('/leaky', fn () => response()->json(['data' => Pharmacy::query()->withoutGlobalScopes()->get(['id'])]));
        Route::get('/leaky/{id}', fn (string $id) => response()->json(['data' => Pharmacy::query()->withoutGlobalScopes()->findOrFail($id)->only('id')]));
        Route::post('/leaky-link', fn (Request $request) => response()->json(['data' => $request->validate(['pharmacy_id' => ['required', 'exists:pharmacies,id']])]));
    });
});

/**
 * @return array{0: Pharmacy, 1: \App\Models\User}
 */
function isolationHelperScenario(): array
{
    $victim = inTenant(makeTenant(), fn () => Pharmacy::factory()->create());
    $tenant = makeTenant();
    inTenant($tenant, fn () => Pharmacy::factory()->create());

    return [$victim, makeTenantUser($tenant, role: BaseRole::OWNER)];
}

it('pasa cuando las rutas respetan el aislamiento', function () {
    [$victim, $intruder] = isolationHelperScenario();

    assertTenantIsolation($this, $intruder, $victim->id, [
        'list' => '/api/_iso/safe',
        'show' => '/api/_iso/safe/{id}',
        'update' => ['/api/_iso/safe/{id}', ['name' => 'X']],
        'delete' => '/api/_iso/safe/{id}',
        'post' => ['/api/_iso/safe/{id}/touch'],
        'link' => [['POST', '/api/_iso/link', ['pharmacy_id' => $victim->id], 'pharmacy_id']],
    ]);
});

it('falla si la ficha de otro cliente es accesible', function () {
    [$victim, $intruder] = isolationHelperScenario();

    expect(fn () => assertTenantIsolation($this, $intruder, $victim->id, ['show' => '/api/_iso/leaky/{id}']))
        ->toThrow(AssertionFailedError::class);
});

it('falla si el listado incluye recursos de otro cliente', function () {
    [$victim, $intruder] = isolationHelperScenario();

    expect(fn () => assertTenantIsolation($this, $intruder, $victim->id, ['list' => '/api/_iso/leaky']))
        ->toThrow(AssertionFailedError::class);
});

it('falla si se puede enlazar un recurso de otro cliente', function () {
    [$victim, $intruder] = isolationHelperScenario();

    expect(fn () => assertTenantIsolation($this, $intruder, $victim->id, [
        'link' => [['POST', '/api/_iso/leaky-link', ['pharmacy_id' => $victim->id], 'pharmacy_id']],
    ]))->toThrow(AssertionFailedError::class);
});
```

Al final de `api/tests/Feature/Security/RouteAuditTest.php`:

```php
/**
 * Rutas de cliente que no llevan `can:` porque solo actúan sobre el propio usuario o su cliente.
 */
const SELF_SCOPED_TENANT_ROUTES = ['api/account'];

function lacksAuthorization(RouteDefinition $route): bool
{
    $middleware = $route->gatherMiddleware();

    if (! in_array('tenant', $middleware, true) || in_array($route->uri(), SELF_SCOPED_TENANT_ROUTES, true)) {
        return false;
    }

    foreach ($middleware as $item) {
        if (is_string($item) && str_starts_with($item, 'can:')) {
            return false;
        }
    }

    return true;
}

it('toda ruta de cliente declara su autorización con can: (Policy o permiso)', function () {
    $missing = [];
    foreach (apiRoutes() as $route) {
        if (lacksAuthorization($route)) {
            $missing[] = implode('|', $route->methods()).' '.$route->uri();
        }
    }

    expect($missing)->toBe([]);
});

it('la auditoría detecta una ruta de cliente sin can:', function () {
    $bare = Route::middleware(['auth:sanctum', 'tenant'])->get('api/__audit-test/sin-policy', fn () => 'x');
    $authorized = Route::middleware(['auth:sanctum', 'tenant'])->get('api/__audit-test/con-policy', fn () => 'x')->can('roles.manage');

    expect(lacksAuthorization($bare))->toBeTrue()
        ->and(lacksAuthorization($authorized))->toBeFalse();
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Security/TenantIsolationHelperTest.php tests/Feature/Security/RouteAuditTest.php`
Resultado esperado: FAIL en `TenantIsolationHelperTest` con `Call to undefined function assertTenantIsolation()`. Las dos pruebas nuevas de `RouteAuditTest` ya pasan, porque de momento la única ruta de cliente es `/account` y está en la lista. Su meta-prueba garantiza que la auditoría detecta las rutas sin `can:` que añadirán las tareas siguientes.

- [ ] **Paso 3: Implementar**

`api/tests/Support/TenantIsolation.php`:

```php
<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Batería de aislamiento (§3.2.8 de la especificación de fase 1). $intruder, usuario de OTRO cliente (normalmente su
 * Titular, con todos los permisos), no puede listar, ver, editar, borrar, ejecutar acciones ni enlazar el recurso $victimId.
 *
 * En las URL, `{id}` se sustituye por $victimId. Claves de $routes (todas opcionales):
 * - list: GET; responde 200 y `data.*.id` no contiene $victimId.
 * - show / delete: GET / DELETE; responden 404.
 * - update: [URL, payload]; PUT; responde 404.
 * - post: URL de acciones; POST sin cuerpo; responden 404.
 * - link: [método, URL, payload, campo]; responde 422 con error de validación en ese campo.
 *
 * @param  array{list?: string, show?: string, update?: array{0: string, 1: array<string, mixed>}, delete?: string, post?: list<string>, link?: list<array{0: string, 1: string, 2: array<string, mixed>, 3: string}>}  $routes
 */
function assertTenantIsolation(TestCase $test, User $intruder, int $victimId, array $routes): void
{
    Sanctum::actingAs($intruder);
    $url = fn (string $template): string => str_replace('{id}', (string) $victimId, $template);

    if (isset($routes['list'])) {
        $ids = (array) $test->getJson($url($routes['list']))->assertOk()->json('data.*.id');
        expect(in_array($victimId, $ids, true))->toBeFalse("El listado {$routes['list']} incluye un recurso de otro cliente.");
    }

    if (isset($routes['show'])) {
        $test->getJson($url($routes['show']))->assertNotFound();
    }

    if (isset($routes['update'])) {
        [$template, $payload] = $routes['update'];
        $test->putJson($url($template), $payload)->assertNotFound();
    }

    foreach ($routes['post'] ?? [] as $template) {
        $test->postJson($url($template))->assertNotFound();
    }

    if (isset($routes['delete'])) {
        $test->deleteJson($url($routes['delete']))->assertNotFound();
    }

    foreach ($routes['link'] ?? [] as [$method, $template, $payload, $field]) {
        $test->json($method, $url($template), $payload)->assertStatus(422)->assertJsonValidationErrors($field);
    }
}
```

En `api/composer.json`, sustituir el bloque `files` de `autoload-dev`:

```json
        "files": [
            "tests/Support/StripeWebhooks.php",
            "tests/Support/TenantIsolation.php"
        ]
```

Ejecutar `composer dump-autoload`.

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Security`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "test(api): helper assertTenantIsolation y auditoría de autorización en rutas de cliente

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---
### Tarea 3: Almacenamiento de archivos (disco `files`, tabla `files` y `FileStorage`)

**Archivos:**
- Crear:
  - `api/config/gesfar/files.php`
  - `api/database/migrations/2026_10_08_000000_create_files_table.php`
  - `api/app/Models/File.php`, `api/app/Models/Concerns/HasFiles.php`
  - `api/app/Services/Files/FileStorage.php`, `api/app/Http/Requests/Files/StoreFileRequest.php`
- Modificar:
  - `api/composer.json` (league/flysystem-aws-s3-v3), `api/config/filesystems.php`, `api/.env.example`
  - `api/app/Models/Pharmacy.php`, `api/app/Models/User.php`
  - `api/tests/TestCase.php`, `api/tests/Pest.php`
- Test: `api/tests/Feature/Files/FileStorageTest.php`

**Interfaces:**
- Consume: `TenantContext::id()` y `BelongsToTenant`.
- Produce:
  - Disco `files`: privado. Local en `storage/app/private/files`, servido con URL firmada en `/files/{path}`; o S3 si `FILES_DISK=s3`.
  - `config('gesfar.files')`:
    - `max_kb` (10240), `avatar_max_kb` (2048) y `url_ttl_minutes` (5);
    - `mimes`: PDF, JPG, PNG, WEBP, DOC, DOCX, XLS, XLSX, ODT y ODS;
    - `avatar_mimes`: JPG, PNG y WEBP.
  - Tabla `files`: `id`, `tenant_id`, `fileable_type`, `fileable_id`, `category`, `disk`, `path`, `original_name`, `mime`, `size`, `uploaded_by` (nullable) y `timestamps`. La misma migración elimina `users.avatar_path`.
  - Modelo `App\Models\File`:
    - usa `BelongsToTenant`;
    - constantes `CATEGORY_DOCUMENT = 'document'` y `CATEGORY_AVATAR = 'avatar'`;
    - relaciones `fileable(): MorphTo` y `uploader(): BelongsTo<User>` (incluye borrados).
  - Trait `App\Models\Concerns\HasFiles`, con `files(): MorphMany<File>`. Lo usan `Pharmacy` y `User`.
  - `App\Services\Files\FileStorage`:
    - `const DISK = 'files'`;
    - `store(Pharmacy|User $owner, UploadedFile $upload, string $category, ?User $uploader): File`;
    - `delete(File $file): void`;
    - `temporaryUrl(File $file): array{url: string, expires_at: string}`.
  - `App\Http\Requests\Files\StoreFileRequest`: campo `file` y método `upload(): UploadedFile`.
  - En `tests/Pest.php`:
    - `uploadWithContent(string $name, string $content): UploadedFile`, que crea un fichero real cuyo MIME se detecta por su contenido;
    - `pdfUpload(string $name = 'documento.pdf'): UploadedFile`.
  - `TestCase` hace `Storage::fake('files')` en cada prueba.

- [ ] **Paso 1: Dependencia, configuración y helpers de prueba**

```bash
composer require league/flysystem-aws-s3-v3 "^3.0"
```

En `api/.env.example`, justo debajo de `FILESYSTEM_DISK=local`:

```dotenv
FILES_DISK=local
```

`api/config/gesfar/files.php`:

```php
<?php

declare(strict_types=1);

return [
    'max_kb' => (int) env('FILES_MAX_KB', 10240),
    'avatar_max_kb' => 2048,
    'url_ttl_minutes' => 5,
    // Se comparan con el MIME detectado por el CONTENIDO del fichero (finfo), nunca con la extensión.
    'mimes' => [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/webp',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.oasis.opendocument.text',
        'application/vnd.oasis.opendocument.spreadsheet',
    ],
    'avatar_mimes' => ['image/jpeg', 'image/png', 'image/webp'],
];
```

En `api/config/filesystems.php`, dentro de `'disks'`, después del disco `s3`:

```php
        // Archivos de cliente, siempre privados. En local se sirven con URL firmada en /files/*; en producción, FILES_DISK=s3.
        'files' => env('FILES_DISK', 'local') === 's3' ? [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'visibility' => 'private',
            'throw' => true,
            'report' => false,
        ] : [
            'driver' => 'local',
            'root' => storage_path('app/private/files'),
            'url' => rtrim((string) env('APP_URL', 'http://localhost'), '/').'/files',
            'serve' => true,
            'visibility' => 'private',
            'throw' => true,
            'report' => false,
        ],
```

En `api/tests/TestCase.php`, añadir `use Illuminate\Support\Facades\Storage;` y, en `setUp()`, justo después de `$this->app->instance(BillingGateway::class, new FakeBillingGateway);`:

```php
        // Ninguna prueba toca el disco real de archivos: podría borrar ficheros locales de desarrollo.
        Storage::fake('files');
```

Al final de `api/tests/Pest.php`, con `use Illuminate\Http\UploadedFile;` entre los imports:

```php
/**
 * Fichero real (no `UploadedFile::fake()`): su MIME se detecta por el contenido, como en producción.
 */
function uploadWithContent(string $name, string $content): UploadedFile
{
    $path = (string) tempnam(sys_get_temp_dir(), 'gesfar-upload-');
    file_put_contents($path, $content);

    return new UploadedFile($path, $name, null, null, true);
}

function pdfUpload(string $name = 'documento.pdf'): UploadedFile
{
    return uploadWithContent($name, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
}
```

- [ ] **Paso 2: Escribir las pruebas que fallan**

`api/tests/Feature/Files/FileStorageTest.php`:

```php
<?php

declare(strict_types=1);

use App\Http\Requests\Files\StoreFileRequest;
use App\Models\File;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Files\FileStorage;
use App\Support\Permissions\BaseRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

/**
 * @return array{0: Tenant, 1: User, 2: Pharmacy}
 */
function storageScenario(): array
{
    $tenant = makeTenant();

    return [$tenant, makeTenantUser($tenant, role: BaseRole::OWNER), inTenant($tenant, fn () => Pharmacy::factory()->create())];
}

it('guarda el fichero en el disco privado con la ruta del cliente y registra la fila', function () {
    [$tenant, $owner, $pharmacy] = storageScenario();

    $file = inTenant($tenant, fn () => app(FileStorage::class)->store($pharmacy, pdfUpload('Contrato 2026.pdf'), File::CATEGORY_DOCUMENT, $owner));

    expect($file->tenant_id)->toBe($tenant->id)
        ->and($file->fileable_type)->toBe(Pharmacy::class)
        ->and($file->fileable_id)->toBe($pharmacy->id)
        ->and($file->category)->toBe('document')
        ->and($file->disk)->toBe('files')
        ->and($file->original_name)->toBe('Contrato 2026.pdf')
        ->and($file->mime)->toBe('application/pdf')
        ->and($file->size)->toBeGreaterThan(0)
        ->and($file->uploaded_by)->toBe($owner->id)
        ->and($file->path)->toMatch("#^tenants/{$tenant->id}/pharmacies/{$pharmacy->id}/[0-9a-f-]{36}\\.pdf$#");
    Storage::disk('files')->assertExists($file->path);
});

it('genera una URL temporal que caduca a los 5 minutos', function () {
    $this->freezeTime();
    [$tenant, $owner, $pharmacy] = storageScenario();
    $file = inTenant($tenant, fn () => app(FileStorage::class)->store($pharmacy, pdfUpload(), File::CATEGORY_DOCUMENT, $owner));

    $result = app(FileStorage::class)->temporaryUrl($file);

    expect($result['url'])->toContain($file->path)
        ->and($result['expires_at'])->toBe(now()->addMinutes(5)->toIso8601String());
});

it('borra la fila y el fichero', function () {
    [$tenant, $owner, $pharmacy] = storageScenario();
    $file = inTenant($tenant, fn () => app(FileStorage::class)->store($pharmacy, pdfUpload(), File::CATEGORY_DOCUMENT, $owner));

    inTenant($tenant, fn () => app(FileStorage::class)->delete($file));

    Storage::disk('files')->assertMissing($file->path);
    expect(inTenant($tenant, fn () => File::query()->count()))->toBe(0);
});

it('valida el tipo por el contenido real y no por la extensión', function () {
    $rules = (new StoreFileRequest)->rules();

    expect(Validator::make(['file' => pdfUpload()], $rules)->passes())->toBeTrue()
        ->and(Validator::make(['file' => UploadedFile::fake()->image('foto.png')], $rules)->passes())->toBeTrue()
        ->and(Validator::make(['file' => uploadWithContent('factura.pdf', 'texto plano que no es un PDF')], $rules)->passes())->toBeFalse()
        ->and(Validator::make(['file' => uploadWithContent('informe.pdf', "<?php echo 'hola';")], $rules)->passes())->toBeFalse();
});

it('rechaza ficheros que superan el tamaño máximo configurado', function () {
    config(['gesfar.files.max_kb' => 1]);
    $big = uploadWithContent('grande.pdf', "%PDF-1.4\n".str_repeat('0', 4096)."\n%%EOF\n");

    expect(Validator::make(['file' => $big], (new StoreFileRequest)->rules())->errors()->keys())->toBe(['file']);
});

it('en local la URL firmada sirve el fichero y una URL manipulada no', function () {
    config(['filesystems.disks.files.root' => storage_path('framework/testing/disks/files-served')]);
    Storage::forgetDisk('files');
    Storage::disk('files')->put('tenants/1/prueba.txt', 'contenido');

    $url = Storage::disk('files')->temporaryUrl('tenants/1/prueba.txt', now()->addMinutes(5));

    $this->get($url)->assertOk();
    $this->get($url.'0')->assertForbidden();

    Storage::disk('files')->deleteDirectory('tenants');
});
```

- [ ] **Paso 3: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Files/FileStorageTest.php`
Resultado esperado: FAIL con `Class "App\Services\Files\FileStorage" not found` y `Class "App\Http\Requests\Files\StoreFileRequest" not found`.

- [ ] **Paso 4: Implementar**

`api/database/migrations/2026_10_08_000000_create_files_table.php`:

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
        Schema::create('files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->morphs('fileable');
            $table->string('category', 30);
            $table->string('disk', 30);
            $table->string('path', 500);
            $table->string('original_name');
            $table->string('mime', 150);
            $table->unsignedBigInteger('size');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'category']);
        });

        // El avatar pasa a la tabla files (categoría avatar).
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('avatar_path');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('avatar_path')->nullable()->after('zip_code');
        });

        Schema::dropIfExists('files');
    }
};
```

`api/app/Models/File.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $fileable_type
 * @property int $fileable_id
 * @property string $category
 * @property string $disk
 * @property string $path
 * @property string $original_name
 * @property string $mime
 * @property int $size
 * @property int|null $uploaded_by
 */
class File extends Model
{
    use BelongsToTenant;

    public const CATEGORY_DOCUMENT = 'document';

    public const CATEGORY_AVATAR = 'avatar';

    protected $fillable = ['category', 'disk', 'path', 'original_name', 'mime', 'size', 'uploaded_by'];

    protected function casts(): array
    {
        return ['size' => 'integer', 'fileable_id' => 'integer', 'uploaded_by' => 'integer'];
    }

    /**
     * Ficha dueña (Pharmacy o User). Es null si la ficha está borrada: sus archivos ya no se sirven.
     *
     * @return MorphTo<Model, $this>
     */
    public function fileable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by')->withTrashed();
    }
}
```

`api/app/Models/Concerns/HasFiles.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Models\File;
use Illuminate\Database\Eloquent\Relations\MorphMany;

trait HasFiles
{
    /**
     * @return MorphMany<File, $this>
     */
    public function files(): MorphMany
    {
        return $this->morphMany(File::class, 'fileable');
    }
}
```

En `api/app/Models/Pharmacy.php` y `api/app/Models/User.php`, añadir `use App\Models\Concerns\HasFiles;` entre los imports y `use HasFiles;` dentro de la clase, junto a los demás traits.

`api/app/Services/Files/FileStorage.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Models\File;
use App\Models\Pharmacy;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Throwable;

final class FileStorage
{
    public const DISK = 'files';

    public function __construct(private readonly TenantContext $context) {}

    /**
     * Ruta: tenants/{tenant_id}/{tabla del dueño}/{id del dueño}/{uuid}.{ext}. La extensión sale del contenido, no del nombre.
     */
    public function store(Pharmacy|User $owner, UploadedFile $upload, string $category, ?User $uploader): File
    {
        $directory = sprintf('tenants/%d/%s/%d', $this->context->id(), $owner->getTable(), $owner->id);
        $name = Str::uuid()->toString().'.'.($upload->guessExtension() ?? 'bin');
        $path = $directory.'/'.$name;

        $this->disk()->putFileAs($directory, $upload, $name);

        try {
            return $owner->files()->create([
                'category' => $category,
                'disk' => self::DISK,
                'path' => $path,
                'original_name' => self::cleanName($upload->getClientOriginalName()),
                'mime' => (string) $upload->getMimeType(),
                'size' => (int) $upload->getSize(),
                'uploaded_by' => $uploader?->id,
            ]);
        } catch (Throwable $e) {
            $this->disk()->delete($path);

            throw $e;
        }
    }

    public function delete(File $file): void
    {
        $file->delete();
        $this->disk($file->disk)->delete($file->path);
    }

    /**
     * URL firmada de corta duración: `temporaryUrl` en S3 y ruta firmada de Laravel en local.
     *
     * @return array{url: string, expires_at: string}
     */
    public function temporaryUrl(File $file): array
    {
        $expiresAt = now()->addMinutes((int) config('gesfar.files.url_ttl_minutes'));
        $url = $this->disk($file->disk)->temporaryUrl($file->path, $expiresAt, [
            'ResponseContentDisposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_INLINE,
                $file->original_name,
                self::asciiName($file->original_name),
            ),
        ]);

        return ['url' => $url, 'expires_at' => $expiresAt->toIso8601String()];
    }

    private function disk(string $name = self::DISK): FilesystemAdapter
    {
        $disk = Storage::disk($name);
        assert($disk instanceof FilesystemAdapter);

        return $disk;
    }

    private static function cleanName(string $name): string
    {
        $name = trim(str_replace(['/', '\\'], '-', $name));

        return Str::limit($name === '' ? 'archivo' : $name, 255, '');
    }

    private static function asciiName(string $name): string
    {
        $ascii = trim(str_replace(['/', '\\', '%'], '-', Str::ascii($name)));

        return $ascii === '' ? 'archivo' : $ascii;
    }
}
```

`api/app/Http/Requests/Files/StoreFileRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Files;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class StoreFileRequest extends FormRequest
{
    /**
     * La ruta ya autoriza con `can:` sobre la ficha dueña.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var list<string> $mimes */
        $mimes = config('gesfar.files.mimes');

        return [
            'file' => ['required', 'file', 'max:'.(int) config('gesfar.files.max_kb'), 'mimetypes:'.implode(',', $mimes)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.mimetypes' => 'Tipo de archivo no permitido. Sube un PDF, una imagen (JPG, PNG o WEBP) o un documento de Word, Excel u OpenDocument.',
            'file.max' => 'El archivo supera el tamaño máximo permitido (:max KB).',
        ];
    }

    public function upload(): UploadedFile
    {
        $file = $this->file('file');
        assert($file instanceof UploadedFile);

        return $file;
    }
}
```

- [ ] **Paso 5: Migrar y ejecutar las pruebas**

Ejecutar: `php artisan migrate && ./vendor/bin/pest tests/Feature/Files/FileStorageTest.php`
Resultado esperado: PASS.

- [ ] **Paso 6: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): archivos privados por cliente (tabla files, disco files y URL firmada)

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 4: Purgador de archivos (`FilesPurger`)

**Archivos:**
- Crear: `api/app/Services/Purge/FilesPurger.php`
- Modificar: `api/app/Services/Purge/TenantFilesPurger.php`, `api/config/gesfar/app.php`, `api/app/Providers/AppServiceProvider.php`
- Test: `api/tests/Feature/Billing/PurgeTenantsTest.php`

**Interfaces:**
- Consume: `TenantDataPurger`, `FileStorage::DISK` y `FileStorage::store()` (tarea 3), y `pdfUpload()`.
- Produce:
  - `FilesPurger` (`TenantDataPurger`), registrado en `gesfar.purgers` antes de `CoreTenantPurger`. Borra las filas de `files` del cliente dentro de la transacción de purga.
  - `TenantFilesPurger` borra `tenants/{id}/` del disco `files` después del commit, como hasta ahora. Desaparece la clave `gesfar.app.files_disk`.

- [ ] **Paso 1: Adaptar la prueba de purga (falla)**

En `api/tests/Feature/Billing/PurgeTenantsTest.php`:

1. Cambiar todas las apariciones del disco `local` por `files`:

```bash
sed -i '' "s/Storage::fake('local')/Storage::fake('files')/g; s/Storage::disk('local')/Storage::disk('files')/g" tests/Feature/Billing/PurgeTenantsTest.php
```

2. Añadir los imports `use App\Models\File;` y `use App\Services\Files\FileStorage;`.
3. En `fullTenant()`, justo después de la línea `Storage::disk('files')->put("tenants/{$tenant->id}/documentos/a.pdf", 'pdf');`, añadir:

```php
    inTenant($tenant, fn () => app(FileStorage::class)->store($pharmacy, pdfUpload(), File::CATEGORY_DOCUMENT, $owner));
```

4. En la primera prueba («borra todos los datos del cliente vencido…»), añadir a la cadena de `$survivor`, después de `->and($survivor('subscriptions'))->toBe(1)`:

```php
        ->and($survivor('files'))->toBe(1)
```

Ejecutar: `./vendor/bin/pest tests/Feature/Billing/PurgeTenantsTest.php`
Resultado esperado: FAIL. El borrado del cliente choca con la FK `files.tenant_id` (el comando informa «No se pudo borrar el cliente…») y `Tenant::query()->find($victimId)` no es null.

- [ ] **Paso 2: Implementar**

`api/app/Services/Purge/FilesPurger.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Purge;

use App\Contracts\TenantDataPurger;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Borra las filas de `files` del cliente. Los ficheros del disco los borra TenantFilesPurger DESPUÉS del commit,
 * para no perderlos si la transacción de purga se deshace (Stripe falla, cambia el estado…).
 */
final class FilesPurger implements TenantDataPurger
{
    public function purge(Tenant $tenant): void
    {
        DB::table('files')->where('tenant_id', $tenant->id)->delete();
    }
}
```

`api/app/Services/Purge/TenantFilesPurger.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Purge;

use App\Services\Files\FileStorage;
use Illuminate\Support\Facades\Storage;

final class TenantFilesPurger
{
    public function purge(int $tenantId): void
    {
        Storage::disk(FileStorage::DISK)->deleteDirectory("tenants/{$tenantId}");
    }
}
```

En `api/config/gesfar/app.php`, eliminar la línea `'files_disk' => env('GESFAR_FILES_DISK', 'local'),`.

En `api/app/Providers/AppServiceProvider.php`, añadir `use App\Services\Purge\FilesPurger;` y sustituir la línea del tag:

```php
        $this->app->tag([FilesPurger::class, CoreTenantPurger::class], 'gesfar.purgers');
```

- [ ] **Paso 3: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Billing/PurgeTenantsTest.php`
Resultado esperado: PASS.

- [ ] **Paso 4: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): purgador de archivos del cliente en el borrado definitivo

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---
### Tarea 5: Farmacias (`/pharmacies`)

**Archivos:**
- Crear:
  - `api/app/Support/Tenancy/TenantLock.php`
  - `api/app/Policies/PharmacyPolicy.php`
  - `api/app/Services/Pharmacies/PharmacyService.php`
  - `api/app/Http/Controllers/PharmacyController.php`
  - `api/app/Http/Requests/Pharmacies/SavePharmacyRequest.php`
  - `api/app/Http/Resources/PharmacyResource.php`
- Modificar: `api/app/Models/Pharmacy.php`, `api/app/Models/User.php`, `api/app/Support/Api/ErrorCode.php`, `api/routes/api.php`
- Test: `api/tests/Feature/Pharmacies/PharmaciesTest.php`

**Interfaces:**
- Consume:
  - `PlanLimits::assertCanAdd(Tenant $tenant, string $resource)`;
  - `TenantContext`;
  - `assertTenantIsolation()` (tarea 2).
- Produce:
  - `TenantLock::acquire(): Tenant`, que bloquea la fila del cliente actual con `lockForUpdate`. Se llama dentro de `DB::transaction`.
  - `Pharmacy::scopeVisibleTo(Builder $query, User $user)`, que se usa como `Pharmacy::query()->visibleTo($user)`.
  - `User::hasAllPharmacies(): bool`, que equivale a `checkPermissionTo('pharmacies.access_all')`.
  - `PharmacyPolicy`: `viewAny`, `view`, `create`, `update` y `delete`. Si la farmacia no es visible responde 404; si es visible pero falta el permiso, 403.
  - `ErrorCode::LastPharmacy` (`LAST_PHARMACY`).
  - Rutas y JSON `Pharmacy`/`PharmacyInput`: los de la sección «Contrato de la API para el plan 3B». Mensaje de `LAST_PHARMACY`: «No se puede eliminar la única farmacia de la cuenta.»

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Pharmacies/PharmaciesTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * Cliente con dos farmacias (A en Valencia y B en Alicante), su Titular y un farmacéutico asignado solo a A.
 *
 * @param  array<string, mixed>  $tenantAttributes
 * @return array{tenant: Tenant, owner: User, pharmacist: User, a: Pharmacy, b: Pharmacy}
 */
function pharmacyScenario(array $tenantAttributes = []): array
{
    $tenant = makeTenant($tenantAttributes);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A', 'city' => 'Valencia']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B', 'city' => 'Alicante']));
    $pharmacist->pharmacies()->attach($a->id);

    return compact('tenant', 'owner', 'pharmacist', 'a', 'b');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function pharmacyPayload(array $overrides = []): array
{
    return array_replace([
        'name' => 'Farmacia Ruzafa',
        'nif' => 'B12345678',
        'city' => 'Valencia',
        'province' => 'Valencia',
        'owner_email' => 'titular@ruzafa.es',
        'has_robot' => true,
        'robot_space_area' => 12.5,
        'num_technicians' => 2,
        'pharmacy_systems' => ['Nixfarma', 'Farmatic'],
    ], $overrides);
}

it('el titular lista todas las farmacias con su número de usuarios', function () {
    $s = pharmacyScenario();
    Sanctum::actingAs($s['owner']);

    $this->getJson('/api/pharmacies?sort=name')->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.name', 'Farmacia A')
        ->assertJsonPath('data.0.users_count', 1)
        ->assertJsonPath('data.1.name', 'Farmacia B')
        ->assertJsonPath('data.1.users_count', 0);
});

it('busca por nombre o ciudad y ordena por ciudad', function () {
    $s = pharmacyScenario();
    Sanctum::actingAs($s['owner']);

    $this->getJson('/api/pharmacies?search=alicante')->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.name', 'Farmacia B');
    $this->getJson('/api/pharmacies?sort=-city')->assertOk()->assertJsonPath('data.0.city', 'Valencia');
});

it('un farmacéutico sin acceso a todas solo ve sus farmacias y las demás responden 404', function () {
    $s = pharmacyScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->getJson('/api/pharmacies')->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $s['a']->id);
    $this->getJson("/api/pharmacies/{$s['a']->id}")->assertOk()->assertJsonPath('data.name', 'Farmacia A');
    $this->getJson("/api/pharmacies/{$s['b']->id}")->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
});

it('sin pharmacies.view no se puede listar', function () {
    $s = pharmacyScenario();
    Sanctum::actingAs(makeTenantUser($s['tenant'], role: BaseRole::DRIVER));

    $this->getJson('/api/pharmacies')->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
});

it('el titular crea una farmacia con todos sus campos', function () {
    $s = pharmacyScenario();
    Sanctum::actingAs($s['owner']);

    $response = $this->postJson('/api/pharmacies', pharmacyPayload())->assertCreated()
        ->assertJsonPath('data.name', 'Farmacia Ruzafa')
        ->assertJsonPath('data.owner_email', 'titular@ruzafa.es')
        ->assertJsonPath('data.has_robot', true)
        ->assertJsonPath('data.has_robot_space', false)
        ->assertJsonPath('data.robot_space_area', 12.5)
        ->assertJsonPath('data.num_technicians', 2)
        ->assertJsonPath('data.pharmacy_systems', ['Nixfarma', 'Farmatic'])
        ->assertJsonPath('data.country', 'España')
        ->assertJsonPath('data.users_count', 0);

    $pharmacy = inTenant($s['tenant'], fn () => Pharmacy::query()->findOrFail($response->json('data.id')));
    expect($pharmacy->tenant_id)->toBe($s['tenant']->id);
});

it('quien no ve todas las farmacias queda asignado a la que crea', function () {
    $s = pharmacyScenario();
    Sanctum::actingAs(makeTenantUser($s['tenant'], ['pharmacies.view', 'pharmacies.create']));

    $id = $this->postJson('/api/pharmacies', pharmacyPayload())->assertCreated()
        ->assertJsonPath('data.users_count', 1)
        ->json('data.id');

    $this->getJson('/api/pharmacies')->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $id);
});

it('no permite superar las farmacias del plan', function () {
    $s = pharmacyScenario(['max_pharmacies' => 2]);
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/pharmacies', pharmacyPayload())->assertStatus(422)->assertJsonPath('code', 'PLAN_LIMIT_REACHED');
});

it('valida los campos', function () {
    $s = pharmacyScenario();
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/pharmacies', pharmacyPayload([
        'name' => '',
        'owner_email' => 'no-es-email',
        'pharmacy_systems' => 'Nixfarma',
        'num_technicians' => -1,
    ]))->assertStatus(422)->assertJsonValidationErrors(['name', 'owner_email', 'pharmacy_systems', 'num_technicians']);
});

it('edita una farmacia visible y responde 403 sin permiso o 404 si no es visible', function () {
    $s = pharmacyScenario();
    Sanctum::actingAs($s['owner']);
    $this->putJson("/api/pharmacies/{$s['a']->id}", pharmacyPayload(['name' => 'Farmacia A Centro', 'pharmacy_systems' => []]))->assertOk()
        ->assertJsonPath('data.name', 'Farmacia A Centro')
        ->assertJsonPath('data.pharmacy_systems', []);

    Sanctum::actingAs($s['pharmacist']);
    $this->putJson("/api/pharmacies/{$s['a']->id}", pharmacyPayload())->assertForbidden();
    $this->deleteJson("/api/pharmacies/{$s['a']->id}")->assertForbidden();
    $this->putJson("/api/pharmacies/{$s['b']->id}", pharmacyPayload())->assertNotFound();
});

it('borra con borrado lógico, quita las asignaciones y no deja borrar la última farmacia', function () {
    $s = pharmacyScenario();
    $s['pharmacist']->pharmacies()->attach($s['b']->id);
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/pharmacies/{$s['b']->id}")->assertNoContent();

    expect(Pharmacy::query()->withoutGlobalScopes()->find($s['b']->id)?->trashed())->toBeTrue()
        ->and(DB::table('pharmacy_user')->where('pharmacy_id', $s['b']->id)->count())->toBe(0);

    $this->deleteJson("/api/pharmacies/{$s['a']->id}")->assertStatus(422)
        ->assertJsonPath('code', 'LAST_PHARMACY')
        ->assertJsonPath('message', 'No se puede eliminar la única farmacia de la cuenta.');
});

it('aísla las farmacias entre clientes', function () {
    $victim = pharmacyScenario()['a'];
    $intruder = pharmacyScenario()['owner'];

    assertTenantIsolation($this, $intruder, $victim->id, [
        'list' => '/api/pharmacies',
        'show' => '/api/pharmacies/{id}',
        'update' => ['/api/pharmacies/{id}', pharmacyPayload()],
        'delete' => '/api/pharmacies/{id}',
    ]);

    $stored = Pharmacy::query()->withoutGlobalScopes()->findOrFail($victim->id);
    expect($stored->trashed())->toBeFalse()->and($stored->name)->toBe('Farmacia A');
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Pharmacies/PharmaciesTest.php`
Resultado esperado: FAIL con 404 `NOT_FOUND` en `/api/pharmacies` (la ruta no existe).

- [ ] **Paso 3: Implementar**

`api/app/Support/Tenancy/TenantLock.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use App\Models\Tenant;

/**
 * Bloquea la fila del cliente actual (SELECT … FOR UPDATE) para serializar las operaciones que dependen de contadores:
 * límites del plan, última farmacia y último Titular. Debe llamarse dentro de DB::transaction().
 */
final class TenantLock
{
    public function __construct(private readonly TenantContext $context) {}

    public function acquire(): Tenant
    {
        return Tenant::query()->whereKey($this->context->id())->lockForUpdate()->firstOrFail();
    }
}
```

`api/app/Models/Pharmacy.php`:
- añadir los imports `use Illuminate\Database\Eloquent\Builder;` y `use Illuminate\Support\Facades\DB;`;
- en `casts()`, añadir `'num_technicians' => 'integer'`, `'num_pharmacists' => 'integer'` y `'num_spd_patients' => 'integer'`;
- añadir este método al final de la clase:

```php
    /**
     * Visibilidad (§4.5 de fase 1): con pharmacies.access_all, todas las del cliente; si no, solo las asignadas.
     *
     * @param  Builder<Pharmacy>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->hasAllPharmacies()) {
            return;
        }

        $query->whereIn($this->qualifyColumn('id'), DB::table('pharmacy_user')->where('user_id', $user->id)->select('pharmacy_id'));
    }
```

`api/app/Models/User.php`: añadir después de `pharmacies()`:

```php
    public function hasAllPharmacies(): bool
    {
        return $this->checkPermissionTo('pharmacies.access_all');
    }
```

`api/app/Support/Api/ErrorCode.php`: añadir después de `case ResourceInUse = 'RESOURCE_IN_USE';`:

```php
    case LastPharmacy = 'LAST_PHARMACY';
```

`api/app/Policies/PharmacyPolicy.php`:

```php
<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Pharmacy;
use App\Models\User;
use Illuminate\Auth\Access\Response;

final class PharmacyPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->checkPermissionTo('pharmacies.view');
    }

    public function view(User $user, Pharmacy $pharmacy): Response
    {
        return $this->authorizeOn($user, $pharmacy, 'pharmacies.view');
    }

    public function create(User $user): bool
    {
        return $user->checkPermissionTo('pharmacies.create');
    }

    public function update(User $user, Pharmacy $pharmacy): Response
    {
        return $this->authorizeOn($user, $pharmacy, 'pharmacies.update');
    }

    public function delete(User $user, Pharmacy $pharmacy): Response
    {
        return $this->authorizeOn($user, $pharmacy, 'pharmacies.delete');
    }

    /**
     * Una farmacia no visible responde 404 (no se revela que existe); visible pero sin permiso, 403.
     */
    private function authorizeOn(User $user, Pharmacy $pharmacy, string $permission): Response
    {
        if (! Pharmacy::query()->visibleTo($user)->whereKey($pharmacy->id)->exists()) {
            return Response::denyAsNotFound();
        }

        return $user->checkPermissionTo($permission) ? Response::allow() : Response::deny();
    }
}
```

`api/app/Services/Pharmacies/PharmacyService.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Pharmacies;

use App\Exceptions\ApiException;
use App\Models\Pharmacy;
use App\Models\User;
use App\Support\Api\ErrorCode;
use App\Support\Billing\PlanLimits;
use App\Support\Tenancy\TenantLock;
use Illuminate\Support\Facades\DB;

final class PharmacyService
{
    public function __construct(
        private readonly TenantLock $lock,
        private readonly PlanLimits $limits,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $actor): Pharmacy
    {
        return DB::transaction(function () use ($data, $actor): Pharmacy {
            $this->limits->assertCanAdd($this->lock->acquire(), 'pharmacies');

            $pharmacy = Pharmacy::query()->create($data);

            // Si no, crearía una farmacia que luego no podría ver.
            if (! $actor->hasAllPharmacies()) {
                $pharmacy->users()->attach($actor->id);
            }

            return $pharmacy->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Pharmacy $pharmacy, array $data): Pharmacy
    {
        $pharmacy->update($data);

        return $pharmacy->refresh();
    }

    public function delete(Pharmacy $pharmacy): void
    {
        DB::transaction(function () use ($pharmacy): void {
            $this->lock->acquire();

            if (Pharmacy::query()->count() <= 1) {
                throw new ApiException(ErrorCode::LastPharmacy, 'No se puede eliminar la única farmacia de la cuenta.', 422);
            }

            $pharmacy->users()->detach();
            $pharmacy->delete();
        });
    }
}
```

`api/app/Http/Requests/Pharmacies/SavePharmacyRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Pharmacies;

use Illuminate\Foundation\Http\FormRequest;

class SavePharmacyRequest extends FormRequest
{
    /**
     * La ruta ya autoriza con `can:`.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $text = ['nullable', 'string', 'max:255'];
        $phone = ['nullable', 'string', 'max:30'];
        $email = ['nullable', 'email', 'max:255'];
        $flag = ['sometimes', 'boolean'];

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'nif' => ['nullable', 'string', 'max:20'],
            'pharmacy_number' => ['nullable', 'string', 'max:50'],
            'address' => $text,
            'city' => ['nullable', 'string', 'max:100'],
            'province' => ['nullable', 'string', 'max:100'],
            'zip_code' => ['nullable', 'string', 'max:10'],
            'country' => ['nullable', 'string', 'max:100'],
            'phone' => $phone,
            'website' => $text,
            'iban' => ['nullable', 'string', 'max:34'],
            'owner_name' => $text,
            'owner_last_name' => $text,
            'professional_college' => $text,
            'collegiate_number' => ['nullable', 'string', 'max:50'],
            'owner_phone' => $phone,
            'owner_email' => $email,
            'has_robot' => $flag,
            'has_robot_space' => $flag,
            'robot_space_area' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'num_technicians' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'num_pharmacists' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'has_spd_experience' => $flag,
            'num_spd_patients' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'current_system' => $text,
            'pharmacy_systems' => ['nullable', 'array', 'max:20'],
            'pharmacy_systems.*' => ['string', 'max:100', 'distinct'],
            'has_center_management_experience' => $flag,
        ];

        foreach (['order_manager', 'order_manager_2', 'robot_manager', 'robot_manager_2'] as $prefix) {
            $rules[$prefix] = $text;
            $rules[$prefix.'_phone'] = $phone;
            $rules[$prefix.'_email'] = $email;
        }

        return $rules;
    }
}
```

`api/app/Http/Resources/PharmacyResource.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Pharmacy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Pharmacy
 */
class PharmacyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'nif' => $this->nif,
            'pharmacy_number' => $this->pharmacy_number,
            'address' => $this->address,
            'city' => $this->city,
            'province' => $this->province,
            'zip_code' => $this->zip_code,
            'country' => $this->country,
            'phone' => $this->phone,
            'website' => $this->website,
            'iban' => $this->iban,
            'owner_name' => $this->owner_name,
            'owner_last_name' => $this->owner_last_name,
            'professional_college' => $this->professional_college,
            'collegiate_number' => $this->collegiate_number,
            'owner_phone' => $this->owner_phone,
            'owner_email' => $this->owner_email,
            'order_manager' => $this->order_manager,
            'order_manager_phone' => $this->order_manager_phone,
            'order_manager_email' => $this->order_manager_email,
            'order_manager_2' => $this->order_manager_2,
            'order_manager_2_phone' => $this->order_manager_2_phone,
            'order_manager_2_email' => $this->order_manager_2_email,
            'robot_manager' => $this->robot_manager,
            'robot_manager_phone' => $this->robot_manager_phone,
            'robot_manager_email' => $this->robot_manager_email,
            'robot_manager_2' => $this->robot_manager_2,
            'robot_manager_2_phone' => $this->robot_manager_2_phone,
            'robot_manager_2_email' => $this->robot_manager_2_email,
            'has_robot' => (bool) $this->has_robot,
            'has_robot_space' => (bool) $this->has_robot_space,
            'robot_space_area' => $this->robot_space_area === null ? null : (float) $this->robot_space_area,
            'num_technicians' => $this->num_technicians,
            'num_pharmacists' => $this->num_pharmacists,
            'has_spd_experience' => (bool) $this->has_spd_experience,
            'num_spd_patients' => $this->num_spd_patients,
            'current_system' => $this->current_system,
            'pharmacy_systems' => array_values($this->pharmacy_systems ?? []),
            'has_center_management_experience' => (bool) $this->has_center_management_experience,
            'users_count' => (int) ($this->users_count ?? $this->users()->count()),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
```

`api/app/Http/Controllers/PharmacyController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Pharmacies\SavePharmacyRequest;
use App\Http\Resources\PharmacyResource;
use App\Models\Pharmacy;
use App\Models\User;
use App\Services\Pharmacies\PharmacyService;
use App\Support\Api\ApiResponse;
use App\Support\Api\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PharmacyController extends Controller
{
    public function __construct(private readonly PharmacyService $pharmacies) {}

    public function index(Request $request): JsonResponse
    {
        $search = ListQuery::stringParam($request, 'search');
        $query = Pharmacy::query()->visibleTo($this->actor($request))->withCount('users')
            ->when($search !== null, function (Builder $q) use ($search): void {
                $term = ListQuery::like($search);
                $q->where(fn (Builder $w) => $w->where('name', 'like', $term)->orWhere('city', 'like', $term)->orWhere('nif', 'like', $term));
            });

        ListQuery::applySort($query, $request, ['name', 'city', 'created_at'], '-created_at');

        return ApiResponse::paginated($query->paginate(ListQuery::perPage($request)), PharmacyResource::class);
    }

    public function store(SavePharmacyRequest $request): JsonResponse
    {
        $pharmacy = $this->pharmacies->create($request->validated(), $this->actor($request));

        return (new PharmacyResource($pharmacy->loadCount('users')))->response()->setStatusCode(201);
    }

    public function show(Pharmacy $pharmacy): PharmacyResource
    {
        return new PharmacyResource($pharmacy->loadCount('users'));
    }

    public function update(SavePharmacyRequest $request, Pharmacy $pharmacy): PharmacyResource
    {
        return new PharmacyResource($this->pharmacies->update($pharmacy, $request->validated())->loadCount('users'));
    }

    public function destroy(Pharmacy $pharmacy): Response
    {
        $this->pharmacies->delete($pharmacy);

        return response()->noContent();
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
```

`api/routes/api.php`: añadir los imports `use App\Http\Controllers\PharmacyController;` y `use App\Models\Pharmacy;`, y sustituir el grupo de cliente por:

```php
Route::middleware(['auth:sanctum', 'tenant'])->group(function (): void {
    Route::get('/account', AccountController::class);

    Route::get('/pharmacies', [PharmacyController::class, 'index'])->can('viewAny', Pharmacy::class);
    Route::post('/pharmacies', [PharmacyController::class, 'store'])->can('create', Pharmacy::class);
    Route::get('/pharmacies/{pharmacy}', [PharmacyController::class, 'show'])->can('view', 'pharmacy');
    Route::put('/pharmacies/{pharmacy}', [PharmacyController::class, 'update'])->can('update', 'pharmacy');
    Route::delete('/pharmacies/{pharmacy}', [PharmacyController::class, 'destroy'])->can('delete', 'pharmacy');
});
```

Laravel descubre `PharmacyPolicy` sola, porque sigue la convención `App\Policies\{Modelo}Policy`.

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Pharmacies tests/Feature/Security`
Resultado esperado: PASS (la auditoría de rutas acepta las nuevas rutas porque llevan `can:`).

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): farmacias con visibilidad por asignación, límite del plan y protección de la última farmacia

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 6: Documentos de la farmacia, `FilePolicy` y descarga firmada

**Archivos:**
- Crear:
  - `api/app/Policies/FilePolicy.php`
  - `api/app/Http/Resources/FileResource.php`
  - `api/app/Http/Controllers/Files/PharmacyFileController.php`
  - `api/app/Http/Controllers/Files/FileController.php`
- Modificar: `api/routes/api.php`
- Test: `api/tests/Feature/Files/PharmacyFilesTest.php`

**Interfaces:**
- Consume:
  - `FileStorage` y `StoreFileRequest` (tarea 3);
  - `PharmacyPolicy` (tarea 5), a través de `Gate::forUser($user)->inspect(...)`;
  - `assertTenantIsolation()`.
- Produce:
  - `FilePolicy::view(User, File): Response` y `FilePolicy::delete(User, File): Response`. En esta tarea solo conocen la ficha `Pharmacy` (ver la farmacia para ver; `update` de la farmacia para borrar); la tarea 10 añade `User`. Si la ficha dueña es otra o está borrada, responden 404.
  - `FileResource`, con la forma `FileItem` del contrato.
  - Rutas `GET|POST /pharmacies/{pharmacy}/files`, `GET /files/{file}/url` y `DELETE /files/{file}`, con las respuestas del contrato.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Files/PharmacyFilesTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\File;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Files\FileStorage;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/**
 * Titular (Olga Ruiz), farmacéutico asignado solo a A y un documento ya subido a B.
 *
 * @return array{tenant: Tenant, owner: User, pharmacist: User, a: Pharmacy, b: Pharmacy, fileB: File}
 */
function pharmacyFilesScenario(): array
{
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Ruiz']);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $pharmacist->pharmacies()->attach($a->id);
    $fileB = inTenant($tenant, fn () => app(FileStorage::class)->store($b, pdfUpload('Licencia B.pdf'), File::CATEGORY_DOCUMENT, $owner));

    return compact('tenant', 'owner', 'pharmacist', 'a', 'b', 'fileB');
}

it('el titular sube un documento y aparece en la lista', function () {
    $s = pharmacyFilesScenario();
    Sanctum::actingAs($s['owner']);

    $response = $this->post("/api/pharmacies/{$s['a']->id}/files", ['file' => pdfUpload('Contrato.pdf')], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.category', 'document')
        ->assertJsonPath('data.original_name', 'Contrato.pdf')
        ->assertJsonPath('data.mime', 'application/pdf')
        ->assertJsonPath('data.uploaded_by', ['id' => $s['owner']->id, 'name' => 'Olga Ruiz']);

    $path = inTenant($s['tenant'], fn () => File::query()->findOrFail($response->json('data.id'))->path);
    Storage::disk('files')->assertExists($path);
    $this->getJson("/api/pharmacies/{$s['a']->id}/files")->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $response->json('data.id'));
});

it('quien ve la farmacia lista y descarga, pero sin pharmacies.update no sube ni borra', function () {
    $s = pharmacyFilesScenario();
    $fileA = inTenant($s['tenant'], fn () => app(FileStorage::class)->store($s['a'], pdfUpload(), File::CATEGORY_DOCUMENT, $s['owner']));
    Sanctum::actingAs($s['pharmacist']);

    $this->getJson("/api/pharmacies/{$s['a']->id}/files")->assertOk()->assertJsonCount(1, 'data');
    $this->getJson("/api/files/{$fileA->id}/url")->assertOk()->assertJsonStructure(['data' => ['url', 'expires_at']]);
    $this->post("/api/pharmacies/{$s['a']->id}/files", ['file' => pdfUpload()], ['Accept' => 'application/json'])->assertForbidden();
    $this->deleteJson("/api/files/{$fileA->id}")->assertForbidden();
});

it('los documentos de una farmacia no visible responden 404', function () {
    $s = pharmacyFilesScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->getJson("/api/pharmacies/{$s['b']->id}/files")->assertNotFound();
    $this->getJson("/api/files/{$s['fileB']->id}/url")->assertNotFound();
    $this->deleteJson("/api/files/{$s['fileB']->id}")->assertNotFound();
});

it('rechaza un tipo no permitido aunque la extensión lo parezca, y los ficheros demasiado grandes', function () {
    $s = pharmacyFilesScenario();
    Sanctum::actingAs($s['owner']);
    $url = "/api/pharmacies/{$s['a']->id}/files";

    $this->post($url, ['file' => uploadWithContent('factura.pdf', 'no soy un PDF')], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors('file');

    config(['gesfar.files.max_kb' => 1]);
    $this->post($url, ['file' => uploadWithContent('grande.pdf', "%PDF-1.4\n".str_repeat('0', 4096)."\n%%EOF\n")], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('errors.file.0', 'El archivo supera el tamaño máximo permitido (1 KB).');
});

it('la URL de descarga caduca a los 5 minutos', function () {
    $this->freezeTime();
    $s = pharmacyFilesScenario();
    Sanctum::actingAs($s['owner']);

    $this->getJson("/api/files/{$s['fileB']->id}/url")->assertOk()
        ->assertJsonPath('data.expires_at', now()->addMinutes(5)->toIso8601String());
});

it('el titular borra un documento: desaparecen la fila y el fichero', function () {
    $s = pharmacyFilesScenario();
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/files/{$s['fileB']->id}")->assertNoContent();

    Storage::disk('files')->assertMissing($s['fileB']->path);
    expect(inTenant($s['tenant'], fn () => File::query()->find($s['fileB']->id)))->toBeNull();
});

it('los documentos de una farmacia borrada ya no se sirven', function () {
    $s = pharmacyFilesScenario();
    Sanctum::actingAs($s['owner']);
    $this->deleteJson("/api/pharmacies/{$s['b']->id}")->assertNoContent();

    $this->getJson("/api/files/{$s['fileB']->id}/url")->assertNotFound();
});

it('aísla los documentos entre clientes', function () {
    $victim = pharmacyFilesScenario();
    $intruder = pharmacyFilesScenario();

    assertTenantIsolation($this, $intruder['owner'], $victim['fileB']->id, [
        'show' => '/api/files/{id}/url',
        'delete' => '/api/files/{id}',
    ]);
    $this->getJson("/api/pharmacies/{$victim['b']->id}/files")->assertNotFound();
    $this->post("/api/pharmacies/{$victim['b']->id}/files", ['file' => pdfUpload()], ['Accept' => 'application/json'])->assertNotFound();
    Storage::disk('files')->assertExists($victim['fileB']->path);
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Files/PharmacyFilesTest.php`
Resultado esperado: FAIL con 404 en `/api/pharmacies/{id}/files` y `/api/files/{id}/url` (las rutas no existen).

- [ ] **Paso 3: Implementar**

`api/app/Policies/FilePolicy.php`:

```php
<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\File;
use App\Models\Pharmacy;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Un archivo se autoriza con la Policy de su ficha dueña. Si la ficha no existe o está borrada, 404.
 */
final class FilePolicy
{
    public function view(User $user, File $file): Response
    {
        $owner = $file->fileable;

        return match (true) {
            $owner instanceof Pharmacy => Gate::forUser($user)->inspect('view', $owner),
            default => Response::denyAsNotFound(),
        };
    }

    public function delete(User $user, File $file): Response
    {
        $owner = $file->fileable;

        return match (true) {
            $owner instanceof Pharmacy => Gate::forUser($user)->inspect('update', $owner),
            default => Response::denyAsNotFound(),
        };
    }
}
```

`api/app/Http/Resources/FileResource.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\File;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin File
 */
class FileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $uploader = $this->uploader;

        return [
            'id' => $this->id,
            'category' => $this->category,
            'original_name' => $this->original_name,
            'mime' => $this->mime,
            'size' => $this->size,
            'uploaded_by' => $uploader === null ? null : [
                'id' => $uploader->id,
                'name' => trim($uploader->name.' '.$uploader->last_name),
            ],
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
```

`api/app/Http/Controllers/Files/PharmacyFileController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Files;

use App\Http\Controllers\Controller;
use App\Http\Requests\Files\StoreFileRequest;
use App\Http\Resources\FileResource;
use App\Models\File;
use App\Models\Pharmacy;
use App\Models\User;
use App\Services\Files\FileStorage;
use Illuminate\Http\JsonResponse;

class PharmacyFileController extends Controller
{
    public function index(Pharmacy $pharmacy): JsonResponse
    {
        $files = $pharmacy->files()
            ->where('category', File::CATEGORY_DOCUMENT)
            ->with('uploader')
            ->latest()
            ->orderByDesc('id')
            ->get();

        return response()->json(['data' => FileResource::collection($files)->resolve()]);
    }

    public function store(StoreFileRequest $request, Pharmacy $pharmacy, FileStorage $storage): JsonResponse
    {
        $uploader = $request->user();
        assert($uploader instanceof User);

        $file = $storage->store($pharmacy, $request->upload(), File::CATEGORY_DOCUMENT, $uploader);

        return (new FileResource($file->load('uploader')))->response()->setStatusCode(201);
    }
}
```

`api/app/Http/Controllers/Files/FileController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Files;

use App\Http\Controllers\Controller;
use App\Models\File;
use App\Services\Files\FileStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class FileController extends Controller
{
    public function __construct(private readonly FileStorage $storage) {}

    public function url(File $file): JsonResponse
    {
        return response()->json(['data' => $this->storage->temporaryUrl($file)]);
    }

    public function destroy(File $file): Response
    {
        $this->storage->delete($file);

        return response()->noContent();
    }
}
```

`api/routes/api.php`: añadir los imports `use App\Http\Controllers\Files\FileController;` y `use App\Http\Controllers\Files\PharmacyFileController;`, y dentro del grupo de cliente, después de las rutas de farmacias:

```php
    Route::get('/pharmacies/{pharmacy}/files', [PharmacyFileController::class, 'index'])->can('view', 'pharmacy');
    Route::post('/pharmacies/{pharmacy}/files', [PharmacyFileController::class, 'store'])->can('update', 'pharmacy');
    Route::get('/files/{file}/url', [FileController::class, 'url'])->can('view', 'file');
    Route::delete('/files/{file}', [FileController::class, 'destroy'])->can('delete', 'file');
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Files tests/Feature/Security`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): documentos de la farmacia y descarga con URL firmada tras FilePolicy

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---
### Tarea 7: Modelo de usuario (contraseña creada, visibilidad, binding por cliente y plazas solo de activos)

**Archivos:**
- Crear: `api/database/migrations/2026_10_08_000100_add_password_set_at_to_users_table.php`
- Modificar:
  - `api/app/Models/User.php`, `api/database/factories/UserFactory.php`
  - `api/app/Http/Controllers/Auth/PasswordController.php`, `api/app/Providers/AppServiceProvider.php`
  - `api/tests/Feature/Billing/PlanLimitsTest.php`, `api/tests/Feature/Auth/PasswordTest.php`
- Test: `api/tests/Feature/Users/UserModelTest.php`

**Interfaces:**
- Consume: `File`/`HasFiles` (tarea 3) y `User::hasAllPharmacies()` (tarea 5).
- Produce:
  - Columna `users.password_set_at` (timestamp, nullable). Se rellena:
    - al crear la contraseña o restablecerla (`/auth/reset-password`);
    - al cambiarla desde el perfil (tarea 12).

    La migración la rellena con `last_login_at` para quien ya ha iniciado sesión alguna vez.
  - En `User`:
    - `hasPassword(): bool`;
    - `isOwner(): bool`;
    - `avatar(): MorphOne<File>`, con la categoría `avatar`;
    - `scopeVisibleTo(Builder $query, User $viewer)`, que se usa como `User::query()->visibleTo($viewer)` y ya incluye `inCurrentTenant()`;
    - `resolveRouteBinding()`, que solo encuentra usuarios no borrados del cliente actual;
    - `$fillable` sin `active`.
  - `UserFactory`: `password_set_at = now()` por defecto y estado `invited()` (sin contraseña creada).
  - Contador del plan `users`: `User::query()->inCurrentTenant()->where('active', true)->count()`. Afecta a `PLAN_LIMIT_REACHED` y `PLAN_BELOW_USAGE`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Users/UserModelTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Billing\PlanUsage;
use App\Support\Permissions\BaseRole;

/**
 * Farmacias A y B: titular (sin asignar), farmacéutico de A, técnico de A y B, conductor de B.
 *
 * @return array{tenant: Tenant, owner: User, pharmacistA: User, technicianAB: User, driverB: User}
 */
function userModelScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacistA = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $technicianAB = makeTenantUser($tenant, role: BaseRole::TECHNICIAN);
    $driverB = makeTenantUser($tenant, role: BaseRole::DRIVER);
    $pharmacistA->pharmacies()->attach($a->id);
    $technicianAB->pharmacies()->attach([$a->id, $b->id]);
    $driverB->pharmacies()->attach($b->id);

    return compact('tenant', 'owner', 'pharmacistA', 'technicianAB', 'driverB');
}

/**
 * @param  list<User>  $users
 * @return list<int>
 */
function sortedIds(array $users): array
{
    return collect($users)->pluck('id')->sort()->values()->all();
}

it('con pharmacies.access_all se ven todos los usuarios del cliente y ninguno de otro', function () {
    $s = userModelScenario();
    makeTenantUser(makeTenant());

    $ids = inTenant($s['tenant'], fn () => User::query()->visibleTo($s['owner'])->pluck('id')->sort()->values()->all());

    expect($ids)->toBe(sortedIds([$s['owner'], $s['pharmacistA'], $s['technicianAB'], $s['driverB']]));
});

it('sin pharmacies.access_all se ve a uno mismo y a quien comparte alguna farmacia', function () {
    $s = userModelScenario();

    $ids = inTenant($s['tenant'], fn () => User::query()->visibleTo($s['pharmacistA'])->pluck('id')->sort()->values()->all());

    expect($ids)->toBe(sortedIds([$s['pharmacistA'], $s['technicianAB']]));
});

it('el route binding solo encuentra usuarios no borrados del cliente actual', function () {
    $tenant = makeTenant();
    $foreign = makeTenantUser(makeTenant());
    $deleted = makeTenantUser($tenant);
    $deleted->delete();
    $own = makeTenantUser($tenant);

    inTenant($tenant, function () use ($foreign, $deleted, $own): void {
        expect((new User)->resolveRouteBinding($foreign->id))->toBeNull()
            ->and((new User)->resolveRouteBinding($deleted->id))->toBeNull()
            ->and((new User)->resolveRouteBinding($own->id)?->getKey())->toBe($own->id);
    });
});

it('las plazas del plan cuentan solo los usuarios activos', function () {
    $tenant = makeTenant();
    makeTenantUser($tenant, role: BaseRole::OWNER);
    makeTenantUser($tenant, attributes: ['active' => false]);
    makeTenantUser($tenant)->delete();

    expect(app(PlanUsage::class)->for($tenant)->users)->toBe(1);
});

it('sabe si el usuario ya creó su contraseña', function () {
    expect(User::factory()->create()->hasPassword())->toBeTrue()
        ->and(User::factory()->invited()->create()->hasPassword())->toBeFalse();
});

it('active no se puede asignar en bloque', function () {
    expect((new User(['name' => 'Ana', 'active' => false]))->getAttribute('active'))->toBeNull();
});
```

En `api/tests/Feature/Auth/PasswordTest.php`, al final:

```php
it('crear la contraseña desde la invitación marca que el usuario ya la tiene', function () {
    $user = makeTenantUser(makeTenant(), role: BaseRole::OWNER, attributes: ['email' => 'invitado@farmacia.com', 'password_set_at' => null]);
    app(PasswordLinks::class)->sendSetPasswordLink($user);
    $token = captureToken($user, SetPasswordNotification::class);

    $this->postJson('/api/auth/reset-password', ['token' => $token, 'email' => 'invitado@farmacia.com', 'password' => 'Clave12345', 'password_confirmation' => 'Clave12345', 'type' => 'set'])
        ->assertOk();

    expect($user->fresh()->hasPassword())->toBeTrue();
});
```

En `api/tests/Feature/Billing/PlanLimitsTest.php`, sustituir la primera prueba por:

```php
it('cuenta farmacias y usuarios activos no eliminados del cliente, y 0 centros sin contador', function () {
    $tenant = makeTenant();
    makeTenantUser($tenant, role: BaseRole::OWNER);
    makeTenantUser($tenant)->delete();
    makeTenantUser($tenant, attributes: ['active' => false]);
    inTenant($tenant, fn () => Pharmacy::factory()->count(2)->create());
    $other = makeTenant();
    makeTenantUser($other);
    inTenant($other, fn () => Pharmacy::factory()->create());

    expect(app(PlanUsage::class)->for($tenant)->toArray())->toBe(['pharmacies' => 2, 'centers' => 0, 'users' => 1]);
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Users/UserModelTest.php tests/Feature/Billing/PlanLimitsTest.php tests/Feature/Auth/PasswordTest.php`
Resultado esperado: FAIL con `Call to undefined method …visibleTo()`, `Call to undefined method UserFactory::invited()`, `Unknown column 'password_set_at'` y la cuenta de usuarios a 2 en vez de 1.

- [ ] **Paso 3: Implementar**

`api/database/migrations/2026_10_08_000100_add_password_set_at_to_users_table.php`:

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('password_set_at')->nullable()->after('password');
        });

        // Quien ya ha iniciado sesión creó su contraseña en algún momento.
        DB::table('users')->whereNotNull('last_login_at')->update(['password_set_at' => DB::raw('last_login_at')]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('password_set_at');
        });
    }
};
```

`api/app/Models/User.php` (archivo completo):

```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasFiles;
use App\Notifications\ResetPasswordNotification;
use App\Support\Permissions\BaseRole;
use App\Support\Tenancy\TenantContext;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property Carbon|null $password_set_at
 */
class User extends Authenticatable
{
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasFiles;
    use HasRoles;
    use Notifiable;
    use SoftDeletes;

    protected string $guard_name = 'web';

    /**
     * `active`, `tenant_id`, `password` y `password_set_at` se asignan con forceFill desde los servicios, nunca en bloque.
     */
    protected $fillable = ['name', 'last_name', 'email', 'dni', 'phone', 'address', 'city', 'province', 'zip_code'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password_set_at' => 'datetime',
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
     * Un único avatar por usuario (FileStorage::replaceAvatar borra el anterior).
     *
     * @return MorphOne<File, $this>
     */
    public function avatar(): MorphOne
    {
        return $this->morphOne(File::class, 'fileable')->where('category', File::CATEGORY_AVATAR);
    }

    public function hasAllPharmacies(): bool
    {
        return $this->checkPermissionTo('pharmacies.access_all');
    }

    public function isOwner(): bool
    {
        return $this->hasRole(BaseRole::OWNER);
    }

    public function hasPassword(): bool
    {
        return $this->password_set_at !== null;
    }

    /**
     * @param  Builder<User>  $query
     */
    public function scopeInCurrentTenant(Builder $query): void
    {
        $query->where($this->qualifyColumn('tenant_id'), app(TenantContext::class)->id());
    }

    /**
     * Visibilidad de usuarios (§2 del hito 3): con pharmacies.access_all, todos los del cliente; si no, uno mismo
     * y quienes comparten al menos una farmacia con él.
     *
     * @param  Builder<User>  $query
     */
    public function scopeVisibleTo(Builder $query, User $viewer): void
    {
        $this->scopeInCurrentTenant($query);

        if ($viewer->hasAllPharmacies()) {
            return;
        }

        $sharedPharmacies = DB::table('pharmacy_user')->where('user_id', $viewer->id)->select('pharmacy_id');
        $colleagues = DB::table('pharmacy_user')->whereIn('pharmacy_id', $sharedPharmacies)->select('user_id');

        $query->where(fn (Builder $q) => $q->whereKey($viewer->id)->orWhereIn($this->qualifyColumn('id'), $colleagues));
    }

    /**
     * User no lleva el scope global de cliente (el login busca por email): el binding de rutas filtra aquí.
     *
     * @param  mixed  $value
     * @param  string|null  $field
     */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        return $this->newQuery()->inCurrentTenant()->where($field ?? $this->getRouteKeyName(), $value)->first();
    }

    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }
}
```

`api/database/factories/UserFactory.php`:
- en `definition()`, añadir `'password_set_at' => now(),` después de `'password' => …`;
- añadir este estado:

```php
    /**
     * Usuario invitado que todavía no ha creado su contraseña.
     */
    public function invited(): static
    {
        return $this->state(['password_set_at' => null]);
    }
```

`api/app/Http/Controllers/Auth/PasswordController.php`: en el callback de `reset()`, sustituir el `forceFill` por:

```php
                $user->forceFill([
                    'password' => Hash::make($password),
                    'password_set_at' => now(),
                    'remember_token' => Str::random(60),
                ])->save();
```

`api/app/Providers/AppServiceProvider.php`: sustituir el contador de usuarios por:

```php
        // Plazas de «trabajadores»: solo usuarios activos, incluido el Titular (hito 3, §2).
        PlanUsage::registerCounter('users', fn (): int => User::query()->inCurrentTenant()->where('active', true)->count());
```

- [ ] **Paso 4: Migrar y ejecutar las pruebas**

Ejecutar: `php artisan migrate && ./vendor/bin/pest tests/Feature/Users tests/Feature/Billing tests/Feature/Auth`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): visibilidad de usuarios, contraseña creada y plazas del plan solo de usuarios activos

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 8: Usuarios: listado, ficha y alta

**Archivos:**
- Crear:
  - `api/app/Policies/UserPolicy.php`
  - `api/app/Services/Users/UserAssignmentRules.php`, `api/app/Services/Users/UserService.php`
  - `api/app/Http/Requests/Users/SaveUserRequest.php`
  - `api/app/Http/Resources/UserResource.php`
  - `api/app/Http/Controllers/UserController.php`
- Modificar: `api/app/Models/Role.php`, `api/app/Support/Api/ErrorCode.php`, `api/routes/api.php`
- Test: `api/tests/Feature/Users/UsersTest.php`

**Interfaces:**
- Consume:
  - `TenantExists` y la clave `errors` de `ApiException` (tarea 1);
  - `FileStorage::temporaryUrl()` (tarea 3);
  - `TenantLock` y `Pharmacy::visibleTo()` (tarea 5);
  - `User::visibleTo()`, `isOwner()`, `hasPassword()` y `avatar()` (tarea 7);
  - `PlanLimits` y `PasswordLinks::sendSetPasswordLink(User)`.
- Produce:
  - `Role::scopeInCurrentTenant(Builder $query)`, y los `@property` `team_id`, `is_protected` e `is_base` en `Role`.
  - `UserPolicy`: `viewAny`, `view`, `create`, `update` y `delete`. Un usuario no visible responde 404; visible pero sin permiso, 403.
  - `UserAssignmentRules`:
    - `assertRole(User $actor, Role $role, ?User $target): void`;
    - `resolvePharmacies(User $actor, list<int> $requested, ?User $target): list<int>`.
  - `UserService`:
    - `create(array $data, list<int> $pharmacyIds, User $actor): User`;
    - métodos privados `assertEmailAvailable(string $email, ?User $except)`, `findRole(string $name): Role` y `saveOrRejectEmail(User $user)`, que reutiliza la tarea 9;
    - constante `EMAIL_TAKEN`.
  - `SaveUserRequest::pharmacyIds(): list<int>`.
  - `ErrorCode::UserExistsInactive` (`USER_EXISTS_INACTIVE`).
  - `UserController`:
    - `index`, `store` y `show`;
    - métodos privados `resource(User $user, User $actor): UserResource` y `actor(Request $request): User`, que reutilizan las tareas 9 y 13.
  - Rutas `GET /users`, `POST /users` y `GET /users/{user}`. JSON `User`/`UserInput` y errores: los del contrato.
  - Mensajes de las reglas (403 `FORBIDDEN`):
    - «No puedes cambiar tu propio rol.»
    - «Solo un Titular puede asignar o quitar el rol Titular.»
    - «Solo puedes asignar farmacias a las que tienes acceso.»
    - «Asigna al menos una de tus farmacias.»

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Users/UsersTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\SetPasswordNotification;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * Farmacias A y B. Olga (Titular, en A y B), Pablo (farmacéutico de A) y Diego (conductor de B).
 *
 * @param  array<string, mixed>  $tenantAttributes
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, owner: User, pharmacistA: User, driverB: User}
 */
function usersScenario(array $tenantAttributes = []): array
{
    $tenant = makeTenant($tenantAttributes);
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Titular']);
    $pharmacistA = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['name' => 'Pablo', 'last_name' => 'Farmacéutico']);
    $driverB = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Diego', 'last_name' => 'Conductor']);
    $owner->pharmacies()->attach([$a->id, $b->id]);
    $pharmacistA->pharmacies()->attach($a->id);
    $driverB->pharmacies()->attach($b->id);

    return compact('tenant', 'a', 'b', 'owner', 'pharmacistA', 'driverB');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function newUserPayload(array $overrides = []): array
{
    return array_replace([
        'name' => 'Lucía',
        'last_name' => 'Gómez',
        'email' => 'lucia@farmacia.es',
        'phone' => '600000000',
        'role' => BaseRole::TECHNICIAN,
        'pharmacy_ids' => [],
    ], $overrides);
}

it('el titular lista al personal con su rol, sus farmacias y su estado', function () {
    $s = usersScenario();
    Sanctum::actingAs($s['owner']);

    $response = $this->getJson('/api/users?sort=name')->assertOk()->assertJsonPath('meta.total', 3);
    $diego = collect($response->json('data'))->firstWhere('name', 'Diego');

    expect($response->json('data.0.name'))->toBe('Diego')
        ->and($diego)->toMatchArray([
            'last_name' => 'Conductor',
            'role' => BaseRole::DRIVER,
            'active' => true,
            'has_password' => true,
            'avatar_url' => null,
            'last_login_at' => null,
            'pharmacies' => [['id' => $s['b']->id, 'name' => 'Farmacia B']],
        ]);
});

it('un farmacéutico de A ve solo a quien comparte farmacia con él y no al personal de B', function () {
    $s = usersScenario();
    Sanctum::actingAs($s['pharmacistA']);

    $response = $this->getJson('/api/users?sort=name')->assertOk()->assertJsonPath('meta.total', 2);

    expect(collect($response->json('data'))->pluck('name')->all())->toBe(['Olga', 'Pablo'])
        ->and($response->json('data.0.pharmacies'))->toBe([['id' => $s['a']->id, 'name' => 'Farmacia A']]);
    $this->getJson("/api/users/{$s['driverB']->id}")->assertNotFound();
    $this->getJson("/api/users/{$s['owner']->id}")->assertOk()->assertJsonPath('data.name', 'Olga');
});

it('filtra por rol, farmacia, estado y búsqueda', function () {
    $s = usersScenario();
    makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['name' => 'Inés', 'active' => false]);
    Sanctum::actingAs($s['owner']);

    $names = fn (string $query): array => collect($this->getJson('/api/users?sort=name&'.$query)->assertOk()->json('data'))->pluck('name')->all();

    expect($names('filter[role]='.urlencode(BaseRole::DRIVER)))->toBe(['Diego'])
        ->and($names("filter[pharmacy]={$s['a']->id}"))->toBe(['Olga', 'Pablo'])
        ->and($names('filter[active]=false'))->toBe(['Inés'])
        ->and($names('filter[active]=true'))->toBe(['Diego', 'Olga', 'Pablo'])
        ->and($names('search=pab'))->toBe(['Pablo']);
});

it('filtrar por una farmacia que no se ve no revela quién está en ella', function () {
    $s = usersScenario();
    Sanctum::actingAs($s['pharmacistA']);

    $this->getJson("/api/users?filter[pharmacy]={$s['b']->id}")->assertOk()->assertJsonPath('meta.total', 0);
});

it('el titular da de alta un usuario y se le envía la invitación', function () {
    $s = usersScenario();
    Sanctum::actingAs($s['owner']);

    $response = $this->postJson('/api/users', newUserPayload([
        'email' => '  Lucia@Farmacia.ES ',
        'pharmacy_ids' => [$s['b']->id, $s['a']->id],
    ]))->assertCreated()
        ->assertJsonPath('data.email', 'lucia@farmacia.es')
        ->assertJsonPath('data.role', BaseRole::TECHNICIAN)
        ->assertJsonPath('data.active', true)
        ->assertJsonPath('data.has_password', false)
        ->assertJsonPath('data.pharmacies', [
            ['id' => $s['a']->id, 'name' => 'Farmacia A'],
            ['id' => $s['b']->id, 'name' => 'Farmacia B'],
        ]);

    $user = User::query()->findOrFail($response->json('data.id'));
    expect($user->tenant_id)->toBe($s['tenant']->id);
    Notification::assertSentTo($user, SetPasswordNotification::class);
});

it('el email de un usuario desactivado de la misma cuenta responde 409 con sus datos', function () {
    $s = usersScenario();
    $inactive = makeTenantUser($s['tenant'], attributes: ['email' => 'ines@farmacia.es', 'name' => 'Inés', 'last_name' => 'Ruiz', 'active' => false]);
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/users', newUserPayload(['email' => 'INES@farmacia.es']))->assertStatus(409)
        ->assertJsonPath('code', 'USER_EXISTS_INACTIVE')
        ->assertJsonPath('errors', ['user_id' => $inactive->id, 'name' => 'Inés Ruiz']);
});

it('el email de otra cuenta, de un usuario activo o de un super-administrador responde 422 sin revelar de quién es', function () {
    $s = usersScenario();
    makeTenantUser(makeTenant(['name' => 'Farmacia Secreta']), attributes: ['email' => 'ajeno@otra.es']);
    User::factory()->superadmin()->create(['email' => 'root@gesfar.es']);
    Sanctum::actingAs($s['owner']);
    $message = 'Este email no está disponible. Si pertenece a una persona que trabajaba con otra farmacia, pide a su titular que la elimine.';

    foreach (['ajeno@otra.es', $s['pharmacistA']->email, 'root@gesfar.es'] as $email) {
        $response = $this->postJson('/api/users', newUserPayload(['email' => $email]))->assertStatus(422)
            ->assertJsonPath('errors.email.0', $message);
        expect($response->getContent())->not->toContain('Farmacia Secreta');
    }
});

it('el rol tiene que existir en la cuenta', function () {
    $s = usersScenario();
    $other = makeTenant();
    inTenant($other, fn () => Role::query()->create(['name' => 'Repartidor', 'guard_name' => 'web', 'team_id' => $other->id]));
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/users', newUserPayload(['role' => 'Inventado']))->assertStatus(422)->assertJsonValidationErrors('role');
    $this->postJson('/api/users', newUserPayload(['role' => 'Repartidor']))->assertStatus(422)->assertJsonValidationErrors('role');
});

it('solo un Titular puede dar el rol Titular', function () {
    $s = usersScenario();
    Sanctum::actingAs(makeTenantUser($s['tenant'], ['users.view', 'users.create', 'pharmacies.access_all']));

    $this->postJson('/api/users', newUserPayload(['role' => BaseRole::OWNER]))->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN')
        ->assertJsonPath('message', 'Solo un Titular puede asignar o quitar el rol Titular.');

    Sanctum::actingAs($s['owner']);
    $this->postJson('/api/users', newUserPayload(['role' => BaseRole::OWNER]))->assertCreated();
});

it('no se pueden asignar farmacias de otra cuenta', function () {
    $s = usersScenario();
    $foreign = inTenant(makeTenant(), fn () => Pharmacy::factory()->create());
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/users', newUserPayload(['pharmacy_ids' => [$foreign->id]]))->assertStatus(422)
        ->assertJsonValidationErrors('pharmacy_ids.0');
});

it('sin pharmacies.access_all solo se asignan farmacias propias, y al menos una', function () {
    $s = usersScenario();
    $manager = makeTenantUser($s['tenant'], ['users.view', 'users.create']);
    $manager->pharmacies()->attach($s['a']->id);
    Sanctum::actingAs($manager);

    $this->postJson('/api/users', newUserPayload(['pharmacy_ids' => [$s['b']->id]]))->assertForbidden()
        ->assertJsonPath('message', 'Solo puedes asignar farmacias a las que tienes acceso.');
    $this->postJson('/api/users', newUserPayload(['pharmacy_ids' => []]))->assertForbidden()
        ->assertJsonPath('message', 'Asigna al menos una de tus farmacias.');
    $this->postJson('/api/users', newUserPayload(['pharmacy_ids' => [$s['a']->id]]))->assertCreated();
});

it('respeta las plazas del plan, que solo cuentan usuarios activos', function () {
    $s = usersScenario(['max_users' => 3]);
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/users', newUserPayload())->assertStatus(422)->assertJsonPath('code', 'PLAN_LIMIT_REACHED');

    $s['driverB']->forceFill(['active' => false])->save();
    $this->postJson('/api/users', newUserPayload())->assertCreated();
});

it('sin users.create no se puede dar de alta', function () {
    $s = usersScenario();
    Sanctum::actingAs($s['pharmacistA']);

    $this->postJson('/api/users', newUserPayload())->assertForbidden();
});

it('valida los datos del alta', function () {
    $s = usersScenario();
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/users', newUserPayload(['name' => '', 'email' => 'no-es-email', 'pharmacy_ids' => 'x']))->assertStatus(422)
        ->assertJsonValidationErrors(['name', 'email', 'pharmacy_ids']);
});

it('aísla los usuarios entre clientes al listar, ver y enlazar farmacias', function () {
    $victim = usersScenario();
    $intruder = usersScenario();

    assertTenantIsolation($this, $intruder['owner'], $victim['pharmacistA']->id, [
        'list' => '/api/users',
        'show' => '/api/users/{id}',
        'link' => [['POST', '/api/users', newUserPayload(['pharmacy_ids' => [$victim['a']->id]]), 'pharmacy_ids.0']],
    ]);
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Users/UsersTest.php`
Resultado esperado: FAIL con 404 en `/api/users` (la ruta no existe).

- [ ] **Paso 3: Implementar**

`api/app/Models/Role.php` (archivo completo):

```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use LogicException;
use Spatie\Permission\Models\Role as SpatieRole;

/**
 * @property int|null $team_id
 * @property bool $is_protected
 * @property bool $is_base
 */
class Role extends SpatieRole
{
    protected static function booted(): void
    {
        $guard = static function (self $role): void {
            if ($role->getAttribute('team_id') === null) {
                throw new LogicException('Un rol debe pertenecer a un cliente (team_id obligatorio).');
            }
        };

        static::creating($guard);
        static::updating($guard);
    }

    protected function casts(): array
    {
        return ['is_protected' => 'boolean', 'is_base' => 'boolean'];
    }

    /**
     * Los roles no usan BelongsToTenant (Spatie los separa por team_id): este scope filtra por el cliente actual.
     *
     * @param  Builder<Role>  $query
     */
    public function scopeInCurrentTenant(Builder $query): void
    {
        $query->where($this->qualifyColumn('team_id'), app(TenantContext::class)->id());
    }
}
```

`api/app/Support/Api/ErrorCode.php`: añadir después de `case LastPharmacy = 'LAST_PHARMACY';`:

```php
    case UserExistsInactive = 'USER_EXISTS_INACTIVE';
```

`api/app/Policies/UserPolicy.php`:

```php
<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\Response;

final class UserPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->checkPermissionTo('users.view');
    }

    public function view(User $actor, User $target): Response
    {
        return $this->authorizeOn($actor, $target, 'users.view');
    }

    public function create(User $actor): bool
    {
        return $actor->checkPermissionTo('users.create');
    }

    public function update(User $actor, User $target): Response
    {
        return $this->authorizeOn($actor, $target, 'users.update');
    }

    public function delete(User $actor, User $target): Response
    {
        return $this->authorizeOn($actor, $target, 'users.delete');
    }

    /**
     * Un usuario no visible responde 404; visible pero sin permiso, 403.
     */
    private function authorizeOn(User $actor, User $target, string $permission): Response
    {
        if (! User::query()->visibleTo($actor)->whereKey($target->id)->exists()) {
            return Response::denyAsNotFound();
        }

        return $actor->checkPermissionTo($permission) ? Response::allow() : Response::deny();
    }
}
```

`api/app/Services/Users/UserAssignmentRules.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Exceptions\ApiException;
use App\Models\Role;
use App\Models\User;
use App\Support\Permissions\BaseRole;

/**
 * Reglas de asignación de rol y farmacias en el alta y la edición de usuarios (§3.2 del hito 3). Todas responden 403.
 */
final class UserAssignmentRules
{
    public function assertRole(User $actor, Role $role, ?User $target): void
    {
        $current = $target?->getRoleNames()->first();

        if ($target !== null && $current === $role->name) {
            return;
        }

        if ($target !== null && $target->is($actor)) {
            throw ApiException::forbidden('No puedes cambiar tu propio rol.');
        }

        if (($role->name === BaseRole::OWNER || $current === BaseRole::OWNER) && ! $actor->isOwner()) {
            throw ApiException::forbidden('Solo un Titular puede asignar o quitar el rol Titular.');
        }
    }

    /**
     * Devuelve las farmacias finales del usuario. Sin pharmacies.access_all, quien edita solo asigna o quita farmacias
     * propias (y al menos una); las que el usuario ya tenía fuera de su alcance se conservan sin cambios.
     *
     * @param  list<int>  $requested
     * @return list<int>
     */
    public function resolvePharmacies(User $actor, array $requested, ?User $target): array
    {
        $requested = array_values(array_unique($requested));

        if ($actor->hasAllPharmacies()) {
            return $requested;
        }

        $own = self::ids($actor);
        $outOfScope = $target === null ? [] : array_values(array_diff(self::ids($target), $own));

        if (array_diff($requested, $own, $outOfScope) !== []) {
            throw ApiException::forbidden('Solo puedes asignar farmacias a las que tienes acceso.');
        }

        $mine = array_values(array_intersect($requested, $own));

        if ($mine === []) {
            throw ApiException::forbidden('Asigna al menos una de tus farmacias.');
        }

        return array_values(array_unique([...$mine, ...$outOfScope]));
    }

    /**
     * @return list<int>
     */
    private static function ids(User $user): array
    {
        return $user->pharmacies()->pluck('pharmacies.id')->map(fn ($id): int => (int) $id)->values()->all();
    }
}
```

`api/app/Services/Users/UserService.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Exceptions\ApiException;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\PasswordLinks;
use App\Support\Api\ErrorCode;
use App\Support\Billing\PlanLimits;
use App\Support\Permissions\PermissionCatalog;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantLock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class UserService
{
    public const EMAIL_TAKEN = 'Este email no está disponible. Si pertenece a una persona que trabajaba con otra farmacia, pide a su titular que la elimine.';

    private const PROFILE_FIELDS = ['name', 'last_name', 'email', 'dni', 'phone', 'address', 'city', 'province', 'zip_code'];

    public function __construct(
        private readonly TenantContext $context,
        private readonly TenantLock $lock,
        private readonly PlanLimits $limits,
        private readonly UserAssignmentRules $rules,
        private readonly PasswordLinks $passwordLinks,
    ) {}

    /**
     * Alta: email libre → plaza en el plan → reglas de asignación → crear → invitación después del commit.
     *
     * @param  array<string, mixed>  $data  datos validados por SaveUserRequest (email ya normalizado)
     * @param  list<int>  $pharmacyIds
     */
    public function create(array $data, array $pharmacyIds, User $actor): User
    {
        $user = DB::transaction(function () use ($data, $pharmacyIds, $actor): User {
            $tenant = $this->lock->acquire();
            $this->assertEmailAvailable((string) $data['email'], null);
            $this->limits->assertCanAdd($tenant, 'users');
            $role = $this->findRole((string) $data['role']);
            $this->rules->assertRole($actor, $role, null);
            $pharmacies = $this->rules->resolvePharmacies($actor, $pharmacyIds, null);

            $user = new User(Arr::only($data, self::PROFILE_FIELDS));
            $user->forceFill(['tenant_id' => $tenant->id, 'password' => Hash::make(Str::random(64)), 'active' => true]);
            $this->saveOrRejectEmail($user);
            $user->assignRole($role);
            $user->pharmacies()->sync($pharmacies);

            return $user;
        });

        $this->passwordLinks->sendSetPasswordLink($user);

        return $user;
    }

    /**
     * En el alta, el email de un usuario desactivado de la misma cuenta da 409 para ofrecer reactivarlo.
     * En cualquier otro caso (otra cuenta, usuario activo, super-administrador, edición) da 422 sin decir de quién es.
     */
    private function assertEmailAvailable(string $email, ?User $except): void
    {
        $query = User::withTrashed()->where('email', $email);

        if ($except !== null) {
            $query->whereKeyNot($except->id);
        }

        $existing = $query->first();

        if ($existing === null) {
            return;
        }

        $reactivable = $except === null
            && $existing->tenant_id === $this->context->id()
            && ! $existing->trashed()
            && ! $existing->active;

        if ($reactivable) {
            throw new ApiException(
                ErrorCode::UserExistsInactive,
                'Este email pertenece a un usuario desactivado de tu cuenta. Puedes reactivarlo.',
                409,
                ['user_id' => $existing->id, 'name' => trim($existing->name.' '.$existing->last_name)],
            );
        }

        throw ValidationException::withMessages(['email' => [self::EMAIL_TAKEN]]);
    }

    private function findRole(string $name): Role
    {
        return Role::query()->inCurrentTenant()
            ->where('name', $name)
            ->where('guard_name', PermissionCatalog::GUARD)
            ->firstOrFail();
    }

    /**
     * Dos altas simultáneas con el mismo email: la segunda choca con el índice único y recibe el mismo 422.
     */
    private function saveOrRejectEmail(User $user): void
    {
        try {
            $user->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => [self::EMAIL_TAKEN]]);
        }
    }
}
```

`api/app/Http/Requests/Users/SaveUserRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Users;

use App\Models\Pharmacy;
use App\Rules\TenantExists;
use App\Support\Permissions\PermissionCatalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Alta y edición de usuarios. La disponibilidad del email (409/422) la decide UserService, no el validador.
 */
class SaveUserRequest extends FormRequest
{
    /**
     * La ruta ya autoriza con `can:`.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => Str::lower(trim($email))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'dni' => ['nullable', 'string', 'max:20'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'province' => ['nullable', 'string', 'max:100'],
            'zip_code' => ['nullable', 'string', 'max:10'],
            'role' => [
                'required',
                'string',
                Rule::exists('roles', 'name')
                    ->where('team_id', app(TenantContext::class)->id())
                    ->where('guard_name', PermissionCatalog::GUARD),
            ],
            'pharmacy_ids' => ['present', 'array'],
            'pharmacy_ids.*' => ['integer', 'distinct', new TenantExists(Pharmacy::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['role.exists' => 'El rol seleccionado no existe en tu cuenta.'];
    }

    /**
     * @return list<int>
     */
    public function pharmacyIds(): array
    {
        return array_values(array_map('intval', (array) $this->validated('pharmacy_ids', [])));
    }
}
```

`api/app/Http/Resources/UserResource.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Pharmacy;
use App\Models\User;
use App\Services\Files\FileStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $avatar = $this->avatar;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'last_name' => $this->last_name,
            'email' => $this->email,
            'dni' => $this->dni,
            'phone' => $this->phone,
            'address' => $this->address,
            'city' => $this->city,
            'province' => $this->province,
            'zip_code' => $this->zip_code,
            'active' => (bool) $this->active,
            'role' => $this->getRoleNames()->first(),
            'pharmacies' => $this->pharmacies->map(fn (Pharmacy $p): array => ['id' => $p->id, 'name' => $p->name])->values()->all(),
            'last_login_at' => $this->last_login_at?->toIso8601String(),
            'avatar_url' => $avatar === null ? null : app(FileStorage::class)->temporaryUrl($avatar)['url'],
            'has_password' => $this->hasPassword(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
```

`api/app/Http/Controllers/UserController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Users\SaveUserRequest;
use App\Http\Resources\UserResource;
use App\Models\Pharmacy;
use App\Models\User;
use App\Services\Users\UserService;
use App\Support\Api\ApiResponse;
use App\Support\Api\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserController extends Controller
{
    public function __construct(private readonly UserService $users) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $visiblePharmacies = $this->visiblePharmacyIds($actor);
        $search = ListQuery::stringParam($request, 'search');
        $role = ListQuery::filter($request, 'role');
        $pharmacy = ListQuery::filter($request, 'pharmacy');
        $active = ListQuery::filter($request, 'active');

        $query = User::query()->visibleTo($actor)->with($this->relations($visiblePharmacies))
            ->when($search !== null, function (Builder $q) use ($search): void {
                $term = ListQuery::like($search);
                $q->where(fn (Builder $w) => $w->where('name', 'like', $term)->orWhere('last_name', 'like', $term)->orWhere('email', 'like', $term));
            })
            ->when($role !== null, fn (Builder $q) => $q->whereHas('roles', fn (Builder $r) => $r->where('roles.name', $role)))
            // La farmacia del filtro también tiene que ser visible: si no, el filtro revelaría quién está en ella.
            ->when($pharmacy !== null, fn (Builder $q) => $q->whereHas('pharmacies', fn (Builder $p) => $p
                ->where('pharmacies.id', (int) $pharmacy)
                ->whereIn('pharmacies.id', $visiblePharmacies)))
            ->when(in_array($active, ['true', '1', 'false', '0'], true), fn (Builder $q) => $q->where('active', in_array($active, ['true', '1'], true)));

        ListQuery::applySort($query, $request, ['name', 'email', 'created_at', 'last_login_at'], '-created_at');

        return ApiResponse::paginated($query->paginate(ListQuery::perPage($request)), UserResource::class);
    }

    public function store(SaveUserRequest $request): JsonResponse
    {
        $actor = $this->actor($request);
        $user = $this->users->create($request->validated(), $request->pharmacyIds(), $actor);

        return $this->resource($user, $actor)->response()->setStatusCode(201);
    }

    public function show(Request $request, User $user): UserResource
    {
        return $this->resource($user, $this->actor($request));
    }

    private function resource(User $user, User $actor): UserResource
    {
        return new UserResource($user->load($this->relations($this->visiblePharmacyIds($actor))));
    }

    /**
     * @param  list<int>  $visiblePharmacies
     * @return array<int|string, mixed>
     */
    private function relations(array $visiblePharmacies): array
    {
        return [
            'roles',
            'avatar',
            // Solo las farmacias que ve quien consulta.
            'pharmacies' => fn (BelongsToMany $q) => $q->whereIn('pharmacies.id', $visiblePharmacies)->orderBy('pharmacies.name'),
        ];
    }

    /**
     * @return list<int>
     */
    private function visiblePharmacyIds(User $actor): array
    {
        return Pharmacy::query()->visibleTo($actor)->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
```

`api/routes/api.php`: añadir los imports `use App\Http\Controllers\UserController;` y `use App\Models\User;`, y dentro del grupo de cliente, después de las rutas de archivos:

```php
    Route::get('/users', [UserController::class, 'index'])->can('viewAny', User::class);
    Route::post('/users', [UserController::class, 'store'])->can('create', User::class);
    Route::get('/users/{user}', [UserController::class, 'show'])->can('view', 'user');
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Users tests/Feature/Security`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): listado, ficha y alta de usuarios con visibilidad, reglas de asignación y email reutilizable

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---
### Tarea 9: Usuarios: edición, activar, desactivar, borrar y reenviar la invitación

**Archivos:**
- Modificar: `api/app/Services/Users/UserService.php`, `api/app/Http/Controllers/UserController.php`, `api/routes/api.php`
- Test: `api/tests/Feature/Users/UserLifecycleTest.php`

**Interfaces:**
- Consume:
  - todo lo de la tarea 8: `UserService::assertEmailAvailable()`, `findRole()`, `saveOrRejectEmail()`, `UserAssignmentRules` y `UserController::resource()`/`actor()`;
  - `TenantLock`, `PlanLimits`, `PasswordLinks` y `User::isOwner()`/`hasPassword()`.
- Produce:
  - Métodos de `UserService`:
    - `update(User $target, array $data, list<int> $pharmacyIds, User $actor): User`;
    - `deactivate(User $target, User $actor): User`;
    - `activate(User $target): User`;
    - `delete(User $target, User $actor): void`;
    - `resendInvite(User $target): void`.
  - Rutas `PUT /users/{user}` y `DELETE /users/{user}`, y `POST /users/{user}/activate|deactivate|resend-invite`. Respuestas y errores: los del contrato.
  - Mensajes:
    - «No puedes desactivar tu propio usuario.» (422 `VALIDATION_FAILED`);
    - «No puedes eliminar tu propio usuario.» (422 `VALIDATION_FAILED`);
    - «La cuenta debe tener al menos un Titular activo.» (422 `LAST_OWNER`);
    - «Este usuario ya ha creado su contraseña.» (422);
    - «El usuario está desactivado. Reactívalo para enviarle la invitación.» (422);
    - «Ya se han enviado 3 invitaciones a este usuario en la última hora. Inténtalo más tarde.» (429 `TOO_MANY_REQUESTS`);
    - respuesta del reenvío: `{data: {message: 'Invitación enviada.'}}`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Users/UserLifecycleTest.php`:

```php
<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\SetPasswordNotification;
use App\Services\Users\UserService;
use App\Support\Api\ErrorCode;
use App\Support\Billing\PlanUsage;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * Farmacias A y B: Titular (A y B), farmacéutico de A y técnico de A y B.
 *
 * @param  array<string, mixed>  $tenantAttributes
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, owner: User, pharmacistA: User, technicianAB: User}
 */
function lifecycleScenario(array $tenantAttributes = []): array
{
    $tenant = makeTenant($tenantAttributes);
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacistA = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $technicianAB = makeTenantUser($tenant, role: BaseRole::TECHNICIAN);
    $owner->pharmacies()->attach([$a->id, $b->id]);
    $pharmacistA->pharmacies()->attach($a->id);
    $technicianAB->pharmacies()->attach([$a->id, $b->id]);

    return compact('tenant', 'a', 'b', 'owner', 'pharmacistA', 'technicianAB');
}

/**
 * @param  list<int>  $pharmacyIds
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function editUserPayload(User $user, string $role, array $pharmacyIds, array $overrides = []): array
{
    return array_replace([
        'name' => $user->name,
        'last_name' => $user->last_name,
        'email' => $user->email,
        'role' => $role,
        'pharmacy_ids' => $pharmacyIds,
    ], $overrides);
}

function inviteTokenFor(User $user): string
{
    $token = '';
    Notification::assertSentTo($user, SetPasswordNotification::class, function (SetPasswordNotification $notification) use (&$token): bool {
        $token = $notification->token;

        return true;
    });

    return $token;
}

/**
 * @return list<int>
 */
function pharmacyIdsOf(User $user): array
{
    return DB::table('pharmacy_user')->where('user_id', $user->id)->orderBy('pharmacy_id')->pluck('pharmacy_id')
        ->map(fn ($id): int => (int) $id)->all();
}

function roleOf(User $user): ?string
{
    return inTenant($user->tenant, fn () => $user->fresh()?->getRoleNames()->first());
}

it('el titular edita los datos, el rol y las farmacias de un usuario', function () {
    $s = lifecycleScenario();
    Sanctum::actingAs($s['owner']);

    $this->putJson("/api/users/{$s['pharmacistA']->id}", editUserPayload($s['pharmacistA'], BaseRole::TECHNICIAN, [$s['b']->id], ['name' => 'Pablo', 'phone' => '611222333']))
        ->assertOk()
        ->assertJsonPath('data.name', 'Pablo')
        ->assertJsonPath('data.phone', '611222333')
        ->assertJsonPath('data.role', BaseRole::TECHNICIAN)
        ->assertJsonPath('data.pharmacies', [['id' => $s['b']->id, 'name' => 'Farmacia B']]);

    expect(roleOf($s['pharmacistA']))->toBe(BaseRole::TECHNICIAN)
        ->and(pharmacyIdsOf($s['pharmacistA']))->toBe([$s['b']->id]);
});

it('nadie puede cambiar su propio rol, pero sí sus datos', function () {
    $s = lifecycleScenario();
    Sanctum::actingAs($s['owner']);
    $ids = [$s['a']->id, $s['b']->id];

    $this->putJson("/api/users/{$s['owner']->id}", editUserPayload($s['owner'], BaseRole::PHARMACIST, $ids))->assertForbidden()
        ->assertJsonPath('message', 'No puedes cambiar tu propio rol.');
    $this->putJson("/api/users/{$s['owner']->id}", editUserPayload($s['owner'], BaseRole::OWNER, $ids, ['phone' => '699']))->assertOk()
        ->assertJsonPath('data.phone', '699');
});

it('solo un Titular asigna o quita el rol Titular', function () {
    $s = lifecycleScenario();
    $second = makeTenantUser($s['tenant'], role: BaseRole::OWNER);
    Sanctum::actingAs(makeTenantUser($s['tenant'], ['users.view', 'users.update', 'pharmacies.access_all']));

    $this->putJson("/api/users/{$s['pharmacistA']->id}", editUserPayload($s['pharmacistA'], BaseRole::OWNER, [$s['a']->id]))->assertForbidden();
    $this->putJson("/api/users/{$second->id}", editUserPayload($second, BaseRole::PHARMACIST, []))->assertForbidden();

    expect(roleOf($second))->toBe(BaseRole::OWNER)
        ->and(roleOf($s['pharmacistA']))->toBe(BaseRole::PHARMACIST);
});

it('quien no ve todas las farmacias conserva las farmacias ajenas del usuario que edita', function () {
    $s = lifecycleScenario();
    $c = inTenant($s['tenant'], fn () => Pharmacy::factory()->create());
    $manager = makeTenantUser($s['tenant'], ['users.view', 'users.update']);
    $manager->pharmacies()->attach($s['a']->id);
    Sanctum::actingAs($manager);
    $url = "/api/users/{$s['technicianAB']->id}";

    $this->putJson($url, editUserPayload($s['technicianAB'], BaseRole::TECHNICIAN, [$s['a']->id]))->assertOk()
        ->assertJsonPath('data.pharmacies', [['id' => $s['a']->id, 'name' => 'Farmacia A']]);
    expect(pharmacyIdsOf($s['technicianAB']))->toBe([$s['a']->id, $s['b']->id]);

    $this->putJson($url, editUserPayload($s['technicianAB'], BaseRole::TECHNICIAN, [$s['a']->id, $c->id]))->assertForbidden()
        ->assertJsonPath('message', 'Solo puedes asignar farmacias a las que tienes acceso.');
    $this->putJson($url, editUserPayload($s['technicianAB'], BaseRole::TECHNICIAN, [$s['b']->id]))->assertForbidden()
        ->assertJsonPath('message', 'Asigna al menos una de tus farmacias.');
    expect(pharmacyIdsOf($s['technicianAB']))->toBe([$s['a']->id, $s['b']->id]);
});

it('cambiar el email a uno ocupado responde 422 y a uno libre se guarda normalizado', function () {
    $s = lifecycleScenario();
    makeTenantUser(makeTenant(), attributes: ['email' => 'ocupado@otra.es']);
    Sanctum::actingAs($s['owner']);
    $url = "/api/users/{$s['pharmacistA']->id}";

    $this->putJson($url, editUserPayload($s['pharmacistA'], BaseRole::PHARMACIST, [$s['a']->id], ['email' => 'ocupado@otra.es']))->assertStatus(422)
        ->assertJsonPath('errors.email.0', UserService::EMAIL_TAKEN);
    $this->putJson($url, editUserPayload($s['pharmacistA'], BaseRole::PHARMACIST, [$s['a']->id], ['email' => 'Nuevo@Farmacia.es']))->assertOk()
        ->assertJsonPath('data.email', 'nuevo@farmacia.es');
});

it('desactivar revoca los tokens y libera la plaza, y nadie se desactiva a sí mismo', function () {
    $s = lifecycleScenario();
    $s['pharmacistA']->createToken('web');
    Sanctum::actingAs($s['owner']);

    $this->postJson("/api/users/{$s['pharmacistA']->id}/deactivate")->assertOk()->assertJsonPath('data.active', false);

    expect($s['pharmacistA']->tokens()->count())->toBe(0)
        ->and(app(PlanUsage::class)->for($s['tenant'])->users)->toBe(2);
    $this->postJson("/api/users/{$s['owner']->id}/deactivate")->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonPath('message', 'No puedes desactivar tu propio usuario.');
});

it('no se puede desactivar ni borrar al último Titular activo', function () {
    $s = lifecycleScenario();
    Sanctum::actingAs(makeTenantUser($s['tenant'], ['users.view', 'users.update', 'users.delete', 'pharmacies.access_all']));

    $this->postJson("/api/users/{$s['owner']->id}/deactivate")->assertStatus(422)
        ->assertJsonPath('code', 'LAST_OWNER')
        ->assertJsonPath('message', 'La cuenta debe tener al menos un Titular activo.');
    $this->deleteJson("/api/users/{$s['owner']->id}")->assertStatus(422)->assertJsonPath('code', 'LAST_OWNER');

    makeTenantUser($s['tenant'], role: BaseRole::OWNER);
    $this->postJson("/api/users/{$s['owner']->id}/deactivate")->assertOk()->assertJsonPath('data.active', false);
});

it('dos Titulares que se quitan el rol a la vez no dejan la cuenta sin Titular', function () {
    $s = lifecycleScenario();
    $second = makeTenantUser($s['tenant'], role: BaseRole::OWNER);

    inTenant($s['tenant'], function () use ($s, $second): void {
        // El actor leyó sus roles antes de que la otra petición le quitase el Titular: en memoria sigue siéndolo.
        $staleActor = User::query()->findOrFail($s['owner']->id)->load('roles');
        $target = User::query()->findOrFail($second->id)->load('roles');
        User::query()->findOrFail($s['owner']->id)->syncRoles([BaseRole::PHARMACIST]);

        expect(fn () => app(UserService::class)->update(
            $target,
            ['name' => $target->name, 'email' => $target->email, 'role' => BaseRole::PHARMACIST],
            [],
            $staleActor,
        ))->toThrow(fn (ApiException $e) => expect($e->errorCode)->toBe(ErrorCode::LastOwner));
    });

    expect(roleOf($second))->toBe(BaseRole::OWNER);
});

it('reactivar exige plaza libre y reenvía la invitación si aún no tiene contraseña', function () {
    $s = lifecycleScenario(['max_users' => 3]);
    $inactive = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['active' => false, 'password_set_at' => null]);
    Sanctum::actingAs($s['owner']);

    $this->postJson("/api/users/{$inactive->id}/activate")->assertStatus(422)->assertJsonPath('code', 'PLAN_LIMIT_REACHED');
    Notification::assertNothingSent();

    $s['tenant']->forceFill(['max_users' => 4])->save();
    $this->postJson("/api/users/{$inactive->id}/activate")->assertOk()->assertJsonPath('data.active', true);
    Notification::assertSentTo($inactive, SetPasswordNotification::class);
});

it('reactivar a quien ya tiene contraseña no envía invitación', function () {
    $s = lifecycleScenario();
    $inactive = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['active' => false]);
    Sanctum::actingAs($s['owner']);

    $this->postJson("/api/users/{$inactive->id}/activate")->assertOk()->assertJsonPath('data.active', true);
    Notification::assertNothingSent();
});

it('borrar anonimiza el email, quita rol, farmacias, tokens y enlaces, y deja el email libre para otra cuenta', function () {
    $s = lifecycleScenario();
    $target = $s['pharmacistA'];
    $email = $target->email;
    $target->createToken('web');
    DB::table('password_reset_tokens')->insert(['email' => $email, 'token' => 'x', 'created_at' => now()]);
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/users/{$target->id}")->assertNoContent();

    $stored = User::withTrashed()->findOrFail($target->id);
    expect($stored->trashed())->toBeTrue()
        ->and($stored->email)->toBe("deleted+{$target->id}@gesfar.invalid")
        ->and(roleOf($target))->toBeNull()
        ->and(pharmacyIdsOf($target))->toBe([])
        ->and($target->tokens()->count())->toBe(0)
        ->and(DB::table('password_reset_tokens')->where('email', $email)->count())->toBe(0);
    $this->getJson("/api/users/{$target->id}")->assertNotFound();
    $this->getJson('/api/users')->assertOk()->assertJsonPath('meta.total', 2);
    $this->deleteJson("/api/users/{$s['owner']->id}")->assertStatus(422)
        ->assertJsonPath('message', 'No puedes eliminar tu propio usuario.');

    $other = lifecycleScenario();
    Sanctum::actingAs($other['owner']);
    $this->postJson('/api/users', editUserPayload($target, BaseRole::TECHNICIAN, [], ['email' => $email]))->assertCreated();
});

it('un enlace de alta pendiente deja de servir al borrar al usuario aunque otra cuenta reutilice el email', function () {
    $s = lifecycleScenario();
    Sanctum::actingAs($s['owner']);
    $id = $this->postJson('/api/users', editUserPayload($s['pharmacistA'], BaseRole::TECHNICIAN, [$s['a']->id], ['email' => 'reusado@farmacia.es']))
        ->assertCreated()
        ->json('data.id');
    $token = inviteTokenFor(User::query()->findOrFail($id));

    $this->deleteJson("/api/users/{$id}")->assertNoContent();
    makeTenantUser(makeTenant(), attributes: ['email' => 'reusado@farmacia.es', 'password_set_at' => null]);

    $this->postJson('/api/auth/reset-password', [
        'token' => $token,
        'email' => 'reusado@farmacia.es',
        'password' => 'Clave12345',
        'password_confirmation' => 'Clave12345',
        'type' => 'set',
    ])->assertStatus(422)->assertJsonValidationErrors('token');
});

it('reenvía la invitación como máximo 3 veces por hora y solo a quien no tiene contraseña', function () {
    $s = lifecycleScenario();
    $invited = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['password_set_at' => null]);
    $url = "/api/users/{$invited->id}/resend-invite";

    // Un usuario de otra cuenta recibe 404 y no gasta el cupo.
    Sanctum::actingAs(lifecycleScenario()['owner']);
    foreach (range(1, 3) as $attempt) {
        $this->postJson($url)->assertNotFound();
    }

    Sanctum::actingAs($s['owner']);
    foreach (range(1, 3) as $attempt) {
        $this->postJson($url)->assertOk()->assertJsonPath('data.message', 'Invitación enviada.');
    }
    $this->postJson($url)->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
    Notification::assertSentToTimes($invited, SetPasswordNotification::class, 3);

    $this->postJson("/api/users/{$s['pharmacistA']->id}/resend-invite")->assertStatus(422)
        ->assertJsonPath('message', 'Este usuario ya ha creado su contraseña.');
});

it('sin users.update no se edita, desactiva ni reenvía, y sin users.delete no se borra', function () {
    $s = lifecycleScenario();
    Sanctum::actingAs($s['pharmacistA']);
    $id = $s['technicianAB']->id;

    $this->putJson("/api/users/{$id}", editUserPayload($s['technicianAB'], BaseRole::TECHNICIAN, [$s['a']->id]))->assertForbidden();
    $this->postJson("/api/users/{$id}/deactivate")->assertForbidden();
    $this->postJson("/api/users/{$id}/resend-invite")->assertForbidden();
    $this->deleteJson("/api/users/{$id}")->assertForbidden();
});

it('aísla la edición, el borrado y las acciones entre clientes', function () {
    $victim = lifecycleScenario();
    $intruder = lifecycleScenario();
    $target = $victim['pharmacistA'];

    assertTenantIsolation($this, $intruder['owner'], $target->id, [
        'update' => ['/api/users/{id}', editUserPayload($target, BaseRole::TECHNICIAN, [])],
        'post' => ['/api/users/{id}/activate', '/api/users/{id}/deactivate', '/api/users/{id}/resend-invite'],
        'delete' => '/api/users/{id}',
    ]);

    $stored = User::query()->findOrFail($target->id);
    expect($stored->active)->toBeTrue()
        ->and($stored->email)->toBe($target->email)
        ->and(roleOf($target))->toBe(BaseRole::PHARMACIST);
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Users/UserLifecycleTest.php`
Resultado esperado: FAIL con 405 o 404 en `PUT/DELETE /api/users/{id}` y en las acciones (no hay rutas), y `Call to undefined method UserService::update()`.

- [ ] **Paso 3: Implementar**

En `api/app/Services/Users/UserService.php`, añadir los imports `use App\Support\Permissions\BaseRole;` y `use Illuminate\Support\Facades\RateLimiter;`, y estos métodos públicos después de `create()`:

```php
    /**
     * @param  array<string, mixed>  $data  datos validados por SaveUserRequest
     * @param  list<int>  $pharmacyIds
     */
    public function update(User $target, array $data, array $pharmacyIds, User $actor): User
    {
        return DB::transaction(function () use ($target, $data, $pharmacyIds, $actor): User {
            $this->lock->acquire();
            $this->assertEmailAvailable((string) $data['email'], $target);
            $role = $this->findRole((string) $data['role']);
            $this->rules->assertRole($actor, $role, $target);

            if ($role->name !== BaseRole::OWNER) {
                $this->assertNotLastOwner($target);
            }

            $pharmacies = $this->rules->resolvePharmacies($actor, $pharmacyIds, $target);

            $target->fill(Arr::only($data, self::PROFILE_FIELDS));
            $this->saveOrRejectEmail($target);
            $target->syncRoles([$role]);
            $target->pharmacies()->sync($pharmacies);

            return $target;
        });
    }

    public function deactivate(User $target, User $actor): User
    {
        $this->assertNotSelf($target, $actor, 'No puedes desactivar tu propio usuario.');

        return DB::transaction(function () use ($target): User {
            $this->lock->acquire();

            if (! $target->refresh()->active) {
                return $target;
            }

            $this->assertNotLastOwner($target);
            $target->forceFill(['active' => false])->save();
            $target->tokens()->delete();

            return $target;
        });
    }

    /**
     * Reactivar ocupa una plaza del plan. Si el usuario aún no creó su contraseña, se le reenvía la invitación.
     */
    public function activate(User $target): User
    {
        $activated = DB::transaction(function () use ($target): bool {
            $tenant = $this->lock->acquire();

            if ($target->refresh()->active) {
                return false;
            }

            $this->limits->assertCanAdd($tenant, 'users');
            $target->forceFill(['active' => true])->save();

            return true;
        });

        if ($activated && ! $target->hasPassword()) {
            $this->passwordLinks->sendSetPasswordLink($target);
        }

        return $target;
    }

    /**
     * Borrado lógico: el email queda libre para cualquier cuenta. Sus archivos se conservan hasta la purga del cliente.
     */
    public function delete(User $target, User $actor): void
    {
        $this->assertNotSelf($target, $actor, 'No puedes eliminar tu propio usuario.');

        DB::transaction(function () use ($target): void {
            $this->lock->acquire();
            $this->assertNotLastOwner($target);

            $target->tokens()->delete();
            $target->syncRoles([]);
            $target->pharmacies()->detach();
            // Un enlace pendiente no debe servir para quien reciba este email en otra cuenta.
            DB::table('password_set_tokens')->where('email', $target->email)->delete();
            DB::table('password_reset_tokens')->where('email', $target->email)->delete();
            $target->forceFill(['email' => "deleted+{$target->id}@gesfar.invalid", 'active' => false])->save();
            $target->delete();
        });
    }

    public function resendInvite(User $target): void
    {
        if ($target->hasPassword()) {
            throw new ApiException(ErrorCode::ValidationFailed, 'Este usuario ya ha creado su contraseña.', 422);
        }

        if (! $target->active) {
            throw new ApiException(ErrorCode::ValidationFailed, 'El usuario está desactivado. Reactívalo para enviarle la invitación.', 422);
        }

        // Se cuenta por usuario y solo tras autorizar: alguien de otra cuenta (404) no puede agotar el cupo.
        $key = 'resend-invite:'.$target->id;

        if (RateLimiter::tooManyAttempts($key, 3)) {
            throw new ApiException(ErrorCode::TooManyRequests, 'Ya se han enviado 3 invitaciones a este usuario en la última hora. Inténtalo más tarde.', 429);
        }

        RateLimiter::hit($key, 3600);
        $this->passwordLinks->sendSetPasswordLink($target);
    }
```

Y estos métodos privados al final de la clase:

```php
    private function assertNotSelf(User $target, User $actor, string $message): void
    {
        if ($target->is($actor)) {
            throw new ApiException(ErrorCode::ValidationFailed, $message, 422);
        }
    }

    /**
     * Se llama con el cliente bloqueado (TenantLock): dos cambios simultáneos no pueden dejar la cuenta sin Titular.
     */
    private function assertNotLastOwner(User $target): void
    {
        if (! $target->active || ! $target->isOwner()) {
            return;
        }

        $activeOwners = User::query()->inCurrentTenant()->where('active', true)->role(BaseRole::OWNER)->count();

        if ($activeOwners <= 1) {
            throw new ApiException(ErrorCode::LastOwner, 'La cuenta debe tener al menos un Titular activo.', 422);
        }
    }
```

En `api/app/Http/Controllers/UserController.php`, añadir el import `use Illuminate\Http\Response;` y estos métodos después de `show()`:

```php
    public function update(SaveUserRequest $request, User $user): UserResource
    {
        $actor = $this->actor($request);

        return $this->resource($this->users->update($user, $request->validated(), $request->pharmacyIds(), $actor), $actor);
    }

    public function destroy(Request $request, User $user): Response
    {
        $this->users->delete($user, $this->actor($request));

        return response()->noContent();
    }

    public function activate(Request $request, User $user): UserResource
    {
        return $this->resource($this->users->activate($user), $this->actor($request));
    }

    public function deactivate(Request $request, User $user): UserResource
    {
        $actor = $this->actor($request);

        return $this->resource($this->users->deactivate($user, $actor), $actor);
    }

    public function resendInvite(User $user): JsonResponse
    {
        $this->users->resendInvite($user);

        return response()->json(['data' => ['message' => 'Invitación enviada.']]);
    }
```

`api/routes/api.php`: dentro del grupo de cliente, después de `Route::get('/users/{user}', …)`:

```php
    Route::put('/users/{user}', [UserController::class, 'update'])->can('update', 'user');
    Route::delete('/users/{user}', [UserController::class, 'destroy'])->can('delete', 'user');
    Route::post('/users/{user}/activate', [UserController::class, 'activate'])->can('update', 'user');
    Route::post('/users/{user}/deactivate', [UserController::class, 'deactivate'])->can('update', 'user');
    Route::post('/users/{user}/resend-invite', [UserController::class, 'resendInvite'])->can('update', 'user');
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Users tests/Feature/Security`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): edición, activación, borrado con email anonimizado y reenvío de invitación de usuarios

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 10: Documentos privados de usuario

**Archivos:**
- Crear: `api/app/Http/Controllers/Files/UserFileController.php`
- Modificar: `api/app/Policies/UserPolicy.php`, `api/app/Policies/FilePolicy.php`, `api/routes/api.php`
- Test: `api/tests/Feature/Files/UserFilesTest.php`

**Interfaces:**
- Consume:
  - `FileStorage`, `StoreFileRequest` y `FileResource` (tareas 3 y 6);
  - `UserPolicy` (tarea 8);
  - el borrado de usuarios (tarea 9).
- Produce:
  - `UserPolicy::viewFiles(User $actor, User $target): Response`. El propio usuario puede; el resto necesita `users.update` y ver al usuario.
  - `FilePolicy` ampliada:
    - documento de usuario: para ver, `viewFiles`; para borrar, `update` del usuario;
    - avatar: para ver, uno mismo o quien puede ver al usuario; borrarlo por `/files` responde 403 (se borra desde `/me/avatar`).
  - Rutas `GET /users/{user}/files` (`can:viewFiles,user`) y `POST /users/{user}/files` (`can:update,user`).

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Files/UserFilesTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\File;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Files\FileStorage;
use App\Support\Permissions\BaseRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/**
 * Farmacia A: Titular, farmacéutico (users.view sin users.update) y técnico con un documento privado subido por el Titular.
 *
 * @return array{tenant: Tenant, owner: User, pharmacist: User, technician: User, document: File}
 */
function userFilesScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $technician = makeTenantUser($tenant, role: BaseRole::TECHNICIAN);
    $pharmacist->pharmacies()->attach($a->id);
    $technician->pharmacies()->attach($a->id);
    $document = inTenant($tenant, fn () => app(FileStorage::class)->store($technician, pdfUpload('Contrato técnico.pdf'), File::CATEGORY_DOCUMENT, $owner));

    return compact('tenant', 'owner', 'pharmacist', 'technician', 'document');
}

it('el titular sube y lista los documentos privados de un usuario', function () {
    $s = userFilesScenario();
    Sanctum::actingAs($s['owner']);

    $id = $this->post("/api/users/{$s['technician']->id}/files", ['file' => pdfUpload('Nómina.pdf')], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.original_name', 'Nómina.pdf')
        ->json('data.id');

    $this->getJson("/api/users/{$s['technician']->id}/files")->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $id);
    $path = inTenant($s['tenant'], fn () => File::query()->findOrFail($id)->path);
    expect($path)->toStartWith("tenants/{$s['tenant']->id}/users/{$s['technician']->id}/");
});

it('el propio usuario ve y descarga sus documentos, pero sin users.update no sube ni borra', function () {
    $s = userFilesScenario();
    Sanctum::actingAs($s['technician']);

    $this->getJson("/api/users/{$s['technician']->id}/files")->assertOk()->assertJsonCount(1, 'data');
    $this->getJson("/api/files/{$s['document']->id}/url")->assertOk();
    $this->post("/api/users/{$s['technician']->id}/files", ['file' => pdfUpload()], ['Accept' => 'application/json'])->assertForbidden();
    $this->deleteJson("/api/files/{$s['document']->id}")->assertForbidden();
});

it('ver a un compañero no basta: sus documentos privados exigen users.update', function () {
    $s = userFilesScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->getJson("/api/users/{$s['technician']->id}")->assertOk();
    $this->getJson("/api/users/{$s['technician']->id}/files")->assertForbidden();
    $this->getJson("/api/files/{$s['document']->id}/url")->assertForbidden();
});

it('los documentos de un usuario borrado ya no se sirven, aunque se conservan hasta la purga', function () {
    $s = userFilesScenario();
    Sanctum::actingAs($s['owner']);
    $this->deleteJson("/api/users/{$s['technician']->id}")->assertNoContent();

    $this->getJson("/api/files/{$s['document']->id}/url")->assertNotFound();
    Storage::disk('files')->assertExists($s['document']->path);
});

it('el avatar se descarga si se puede ver al usuario, pero no se borra desde /files', function () {
    $s = userFilesScenario();
    $avatar = inTenant($s['tenant'], fn () => app(FileStorage::class)->store($s['technician'], UploadedFile::fake()->image('yo.png'), File::CATEGORY_AVATAR, $s['technician']));
    Sanctum::actingAs($s['pharmacist']);

    $this->getJson("/api/files/{$avatar->id}/url")->assertOk();

    Sanctum::actingAs($s['owner']);
    $this->deleteJson("/api/files/{$avatar->id}")->assertForbidden();
    $this->getJson("/api/users/{$s['technician']->id}/files")->assertOk()->assertJsonCount(1, 'data');
});

it('aísla los documentos de usuario entre clientes', function () {
    $victim = userFilesScenario();
    $intruder = userFilesScenario();

    assertTenantIsolation($this, $intruder['owner'], $victim['document']->id, [
        'show' => '/api/files/{id}/url',
        'delete' => '/api/files/{id}',
    ]);
    $this->getJson("/api/users/{$victim['technician']->id}/files")->assertNotFound();
    $this->post("/api/users/{$victim['technician']->id}/files", ['file' => pdfUpload()], ['Accept' => 'application/json'])->assertNotFound();
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Files/UserFilesTest.php`
Resultado esperado: FAIL con 404 o 405 en `/api/users/{id}/files`, y 404 en la URL del documento de usuario porque `FilePolicy` todavía no conoce la ficha `User`.

- [ ] **Paso 3: Implementar**

En `api/app/Policies/UserPolicy.php`, añadir después de `delete()`:

```php
    /**
     * Documentos privados: el propio usuario los ve; el resto necesita users.update sobre él.
     */
    public function viewFiles(User $actor, User $target): Response
    {
        if ($actor->is($target)) {
            return Response::allow();
        }

        return $this->authorizeOn($actor, $target, 'users.update');
    }
```

`api/app/Policies/FilePolicy.php` (archivo completo):

```php
<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\File;
use App\Models\Pharmacy;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Un archivo se autoriza con la Policy de su ficha dueña. Si la ficha no existe o está borrada, 404.
 */
final class FilePolicy
{
    public function view(User $user, File $file): Response
    {
        $owner = $file->fileable;
        $gate = Gate::forUser($user);

        return match (true) {
            $owner instanceof Pharmacy => $gate->inspect('view', $owner),
            $owner instanceof User && $file->category === File::CATEGORY_AVATAR => $owner->is($user) ? Response::allow() : $gate->inspect('view', $owner),
            $owner instanceof User => $gate->inspect('viewFiles', $owner),
            default => Response::denyAsNotFound(),
        };
    }

    public function delete(User $user, File $file): Response
    {
        $owner = $file->fileable;
        $gate = Gate::forUser($user);

        return match (true) {
            $owner instanceof Pharmacy => $gate->inspect('update', $owner),
            // El avatar solo se cambia o se borra desde el perfil (/me/avatar).
            $owner instanceof User && $file->category === File::CATEGORY_AVATAR => Response::deny(),
            $owner instanceof User => $gate->inspect('update', $owner),
            default => Response::denyAsNotFound(),
        };
    }
}
```

`api/app/Http/Controllers/Files/UserFileController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Files;

use App\Http\Controllers\Controller;
use App\Http\Requests\Files\StoreFileRequest;
use App\Http\Resources\FileResource;
use App\Models\File;
use App\Models\User;
use App\Services\Files\FileStorage;
use Illuminate\Http\JsonResponse;

class UserFileController extends Controller
{
    public function index(User $user): JsonResponse
    {
        $files = $user->files()
            ->where('category', File::CATEGORY_DOCUMENT)
            ->with('uploader')
            ->latest()
            ->orderByDesc('id')
            ->get();

        return response()->json(['data' => FileResource::collection($files)->resolve()]);
    }

    public function store(StoreFileRequest $request, User $user, FileStorage $storage): JsonResponse
    {
        $uploader = $request->user();
        assert($uploader instanceof User);

        $file = $storage->store($user, $request->upload(), File::CATEGORY_DOCUMENT, $uploader);

        return (new FileResource($file->load('uploader')))->response()->setStatusCode(201);
    }
}
```

`api/routes/api.php`: añadir el import `use App\Http\Controllers\Files\UserFileController;` y, dentro del grupo de cliente, después de las rutas de usuarios:

```php
    Route::get('/users/{user}/files', [UserFileController::class, 'index'])->can('viewFiles', 'user');
    Route::post('/users/{user}/files', [UserFileController::class, 'store'])->can('update', 'user');
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Files tests/Feature/Security`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): documentos privados de usuario con autorización por la ficha dueña

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---
### Tarea 11: Roles (`/roles`) y catálogo de permisos (`/permissions`)

**Archivos:**
- Crear:
  - `api/app/Policies/RolePolicy.php`
  - `api/app/Services/Roles/RoleService.php`
  - `api/app/Http/Requests/Roles/SaveRoleRequest.php`
  - `api/app/Http/Resources/RoleResource.php`
  - `api/app/Http/Controllers/RoleController.php`, `api/app/Http/Controllers/PermissionController.php`
- Modificar: `api/app/Models/Role.php`, `api/app/Support/Permissions/PermissionCatalog.php`, `api/app/Support/Api/ErrorCode.php`, `api/routes/api.php`
- Test: `api/tests/Feature/Roles/RolesTest.php`

**Interfaces:**
- Consume:
  - `Role::scopeInCurrentTenant()` (tarea 8);
  - `PermissionCatalog::groups()`, `all()` y `GUARD`;
  - `TenantContext`;
  - `assertTenantIsolation()`.
- Produce:
  - `Role::resolveRouteBinding()`, que solo encuentra roles del cliente actual (los de otro cliente dan 404).
  - `PermissionCatalog::forApi(): list<array{module: string, label: string, permissions: list<array{name: string, label: string, restriction: bool}>}>`.
  - `RolePolicy`:
    - `viewAny`: `roles.manage`, `users.create` o `users.update`;
    - `view`, `create`, `update` y `delete`: `roles.manage`.
  - `RoleService`:
    - `create(string $name, list<string> $permissions): Role`;
    - `update(Role $role, string $name, list<string> $permissions): Role`;
    - `delete(Role $role): void`;
    - `static assertNotProtected(Role $role): void`.
  - `ErrorCode::RoleProtected` (`ROLE_PROTECTED`, 403). Mensaje: «El rol Titular está protegido: no se puede modificar ni eliminar.»
  - 409 `RESOURCE_IN_USE`: «No se puede eliminar un rol con usuarios asignados, aunque estén desactivados. Cámbiales el rol antes.»
  - JSON `Role` y `PermissionModule`, y las rutas: los del contrato.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Roles/RolesTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use App\Support\Permissions\PermissionCatalog;
use Laravel\Sanctum\Sanctum;

/**
 * Cliente con sus 4 roles base, un rol propio «Repartidor» (solo shipments.view), su Titular y un farmacéutico.
 *
 * @return array{tenant: Tenant, owner: User, pharmacist: User, custom: Role}
 */
function rolesScenario(): array
{
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $custom = inTenant($tenant, function () use ($tenant): Role {
        $role = Role::query()->create(['name' => 'Repartidor', 'guard_name' => 'web', 'team_id' => $tenant->id]);
        $role->syncPermissions(['shipments.view']);

        return $role;
    });

    return compact('tenant', 'owner', 'pharmacist', 'custom');
}

function baseRole(Tenant $tenant, string $name): Role
{
    return Role::query()->where('team_id', $tenant->id)->where('name', $name)->firstOrFail();
}

it('lista los roles con el Titular primero, sus usuarios y sus permisos', function () {
    $s = rolesScenario();
    Sanctum::actingAs($s['owner']);

    $response = $this->getJson('/api/roles')->assertOk()
        ->assertJsonCount(5, 'data')
        ->assertJsonPath('data.0.name', BaseRole::OWNER)
        ->assertJsonPath('data.0.protected', true)
        ->assertJsonPath('data.0.users_count', 1);

    expect($response->json('data.0.permissions'))->toHaveCount(count(app(PermissionCatalog::class)->all()))
        ->and(collect($response->json('data'))->firstWhere('name', 'Repartidor'))->toBe([
            'id' => $s['custom']->id,
            'name' => 'Repartidor',
            'protected' => false,
            'users_count' => 0,
            'permissions' => ['shipments.view'],
        ]);
});

it('con users.create o users.update se listan los roles sin la matriz de permisos', function () {
    $s = rolesScenario();
    Sanctum::actingAs(makeTenantUser($s['tenant'], ['users.create']));

    $first = $this->getJson('/api/roles')->assertOk()->json('data.0');

    expect($first)->toHaveKeys(['id', 'name', 'protected', 'users_count'])
        ->and($first)->not->toHaveKey('permissions');
    $this->getJson("/api/roles/{$s['custom']->id}")->assertForbidden();
});

it('sin roles.manage ni permisos de usuarios no se ven los roles ni el catálogo', function () {
    $s = rolesScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->getJson('/api/roles')->assertForbidden();
    $this->getJson('/api/permissions')->assertForbidden();
});

it('devuelve el catálogo de permisos agrupado por módulo y marca las restricciones', function () {
    $s = rolesScenario();
    Sanctum::actingAs($s['owner']);

    $modules = collect($this->getJson('/api/permissions')->assertOk()->json('data'));
    $centers = collect($modules->firstWhere('module', 'centers')['permissions']);

    expect($modules->first())->toMatchArray(['module' => 'pharmacies', 'label' => 'Farmacias'])
        ->and($centers->firstWhere('name', 'centers.view_assigned_only'))
        ->toBe(['name' => 'centers.view_assigned_only', 'label' => 'Solo centros asignados', 'restriction' => true])
        ->and($centers->firstWhere('name', 'centers.view')['restriction'])->toBeFalse();
});

it('crea un rol con permisos del catálogo', function () {
    $s = rolesScenario();
    Sanctum::actingAs($s['owner']);

    $id = $this->postJson('/api/roles', ['name' => ' Auxiliar ', 'permissions' => ['users.view', 'pharmacies.view']])->assertCreated()
        ->assertJsonPath('data.name', 'Auxiliar')
        ->assertJsonPath('data.protected', false)
        ->assertJsonPath('data.users_count', 0)
        ->assertJsonPath('data.permissions', ['pharmacies.view', 'users.view'])
        ->json('data.id');

    expect(Role::query()->findOrFail($id)->team_id)->toBe($s['tenant']->id);
});

it('valida el nombre (único en la cuenta y distinto de Titular) y que los permisos sean del catálogo', function () {
    $s = rolesScenario();
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/roles', ['name' => 'titular', 'permissions' => []])->assertStatus(422)
        ->assertJsonPath('errors.name.0', 'El nombre Titular está reservado.');
    $this->postJson('/api/roles', ['name' => BaseRole::DRIVER, 'permissions' => []])->assertStatus(422)
        ->assertJsonPath('errors.name.0', 'Ya existe un rol con ese nombre.');
    $this->postJson('/api/roles', ['name' => 'Volador', 'permissions' => ['pharmacies.fly']])->assertStatus(422)
        ->assertJsonValidationErrors('permissions.0');
});

it('el mismo nombre de rol puede existir en otra cuenta', function () {
    Sanctum::actingAs(rolesScenario()['owner']);
    $this->postJson('/api/roles', ['name' => 'Auxiliar', 'permissions' => []])->assertCreated();

    Sanctum::actingAs(rolesScenario()['owner']);
    $this->postJson('/api/roles', ['name' => 'Auxiliar', 'permissions' => []])->assertCreated();
});

it('los nuevos permisos de un rol llegan a sus usuarios en la siguiente petición', function () {
    $s = rolesScenario();
    $pharmacistRole = baseRole($s['tenant'], BaseRole::PHARMACIST);
    Sanctum::actingAs($s['owner']);

    $this->putJson("/api/roles/{$pharmacistRole->id}", ['name' => BaseRole::PHARMACIST, 'permissions' => ['pharmacies.view', 'pharmacies.update']])
        ->assertOk()
        ->assertJsonPath('data.permissions', ['pharmacies.update', 'pharmacies.view']);

    Sanctum::actingAs($s['pharmacist']);
    expect($this->getJson('/api/auth/me')->assertOk()->json('data.permissions'))->toBe(['pharmacies.update', 'pharmacies.view']);
});

it('el rol Titular no se puede editar ni borrar', function () {
    $s = rolesScenario();
    $ownerRole = baseRole($s['tenant'], BaseRole::OWNER);
    Sanctum::actingAs($s['owner']);

    $this->putJson("/api/roles/{$ownerRole->id}", ['name' => BaseRole::OWNER, 'permissions' => []])->assertForbidden()
        ->assertJsonPath('code', 'ROLE_PROTECTED')
        ->assertJsonPath('message', 'El rol Titular está protegido: no se puede modificar ni eliminar.');
    $this->deleteJson("/api/roles/{$ownerRole->id}")->assertForbidden()->assertJsonPath('code', 'ROLE_PROTECTED');

    expect($ownerRole->permissions()->count())->toBe(count(app(PermissionCatalog::class)->all()));
});

it('no se borra un rol con usuarios, aunque estén desactivados', function () {
    $s = rolesScenario();
    $inactive = makeTenantUser($s['tenant'], role: 'Repartidor', attributes: ['active' => false]);
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/roles/{$s['custom']->id}")->assertStatus(409)->assertJsonPath('code', 'RESOURCE_IN_USE');

    inTenant($s['tenant'], fn () => $inactive->syncRoles([]));
    $this->deleteJson("/api/roles/{$s['custom']->id}")->assertNoContent();
    expect(Role::query()->find($s['custom']->id))->toBeNull();
});

it('sin roles.manage no se crean, editan ni borran roles', function () {
    $s = rolesScenario();
    Sanctum::actingAs(makeTenantUser($s['tenant'], ['users.create', 'users.update']));

    $this->postJson('/api/roles', ['name' => 'X', 'permissions' => []])->assertForbidden();
    $this->putJson("/api/roles/{$s['custom']->id}", ['name' => 'X', 'permissions' => []])->assertForbidden();
    $this->deleteJson("/api/roles/{$s['custom']->id}")->assertForbidden();
});

it('aísla los roles entre clientes', function () {
    $victim = rolesScenario();
    $intruder = rolesScenario();
    inTenant($victim['tenant'], fn () => Role::query()->create(['name' => 'Solo de la víctima', 'guard_name' => 'web', 'team_id' => $victim['tenant']->id]));

    assertTenantIsolation($this, $intruder['owner'], $victim['custom']->id, [
        'list' => '/api/roles',
        'show' => '/api/roles/{id}',
        'update' => ['/api/roles/{id}', ['name' => 'Robado', 'permissions' => []]],
        'delete' => '/api/roles/{id}',
        'link' => [['POST', '/api/users', ['name' => 'X', 'email' => 'x@intruso.es', 'role' => 'Solo de la víctima', 'pharmacy_ids' => []], 'role']],
    ]);

    expect(Role::query()->findOrFail($victim['custom']->id)->name)->toBe('Repartidor');
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Roles/RolesTest.php`
Resultado esperado: FAIL con 404 en `/api/roles` y `/api/permissions` (no hay rutas).

- [ ] **Paso 3: Implementar**

`api/app/Models/Role.php`: añadir el import `use Illuminate\Database\Eloquent\Model;` y este método al final de la clase:

```php
    /**
     * El binding de rutas solo encuentra roles del cliente actual: los de otro cliente responden 404.
     *
     * @param  mixed  $value
     * @param  string|null  $field
     */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        return $this->newQuery()->inCurrentTenant()->where($field ?? $this->getRouteKeyName(), $value)->first();
    }
```

`api/app/Support/Permissions/PermissionCatalog.php`: añadir después de `all()`:

```php
    /**
     * Catálogo para la pantalla de roles. Los permisos `*_assigned_only` son restricciones («Solo asignados»).
     *
     * @return list<array{module: string, label: string, permissions: list<array{name: string, label: string, restriction: bool}>}>
     */
    public function forApi(): array
    {
        $modules = [];

        foreach ($this->groups() as $module => $group) {
            $permissions = [];

            foreach ($group['permissions'] as $name => $label) {
                $permissions[] = ['name' => $name, 'label' => $label, 'restriction' => str_ends_with($name, '_assigned_only')];
            }

            $modules[] = ['module' => $module, 'label' => $group['label'], 'permissions' => $permissions];
        }

        return $modules;
    }
```

`api/app/Support/Api/ErrorCode.php`: añadir después de `case UserExistsInactive = 'USER_EXISTS_INACTIVE';`:

```php
    case RoleProtected = 'ROLE_PROTECTED';
```

`api/app/Policies/RolePolicy.php`:

```php
<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Role;
use App\Models\User;

final class RolePolicy
{
    /**
     * El formulario de usuarios necesita la lista de roles: también se permite con users.create o users.update.
     */
    public function viewAny(User $user): bool
    {
        return $user->checkPermissionTo('roles.manage')
            || $user->checkPermissionTo('users.create')
            || $user->checkPermissionTo('users.update');
    }

    public function view(User $user, Role $role): bool
    {
        return $user->checkPermissionTo('roles.manage');
    }

    public function create(User $user): bool
    {
        return $user->checkPermissionTo('roles.manage');
    }

    public function update(User $user, Role $role): bool
    {
        return $user->checkPermissionTo('roles.manage');
    }

    public function delete(User $user, Role $role): bool
    {
        return $user->checkPermissionTo('roles.manage');
    }
}
```

`api/app/Services/Roles/RoleService.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Roles;

use App\Exceptions\ApiException;
use App\Models\Role;
use App\Support\Api\ErrorCode;
use App\Support\Permissions\PermissionCatalog;
use App\Support\Tenancy\TenantContext;
use Spatie\Permission\PermissionRegistrar;

final class RoleService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly PermissionRegistrar $registrar,
    ) {}

    /**
     * @param  list<string>  $permissions
     */
    public function create(string $name, array $permissions): Role
    {
        $role = Role::query()->create([
            'name' => $name,
            'guard_name' => PermissionCatalog::GUARD,
            'team_id' => $this->context->id(),
            'is_protected' => false,
            'is_base' => false,
        ]);
        $role->syncPermissions($permissions);
        $this->registrar->forgetCachedPermissions();

        return $role;
    }

    /**
     * Los usuarios del rol reciben los permisos nuevos en su siguiente petición o refresco de sesión.
     *
     * @param  list<string>  $permissions
     */
    public function update(Role $role, string $name, array $permissions): Role
    {
        self::assertNotProtected($role);

        $role->update(['name' => $name]);
        $role->syncPermissions($permissions);
        $this->registrar->forgetCachedPermissions();

        return $role;
    }

    public function delete(Role $role): void
    {
        self::assertNotProtected($role);

        // Los usuarios borrados ya no tienen rol; los desactivados sí cuentan.
        if ($role->users()->exists()) {
            throw new ApiException(
                ErrorCode::ResourceInUse,
                'No se puede eliminar un rol con usuarios asignados, aunque estén desactivados. Cámbiales el rol antes.',
                409,
            );
        }

        $role->delete();
        $this->registrar->forgetCachedPermissions();
    }

    public static function assertNotProtected(Role $role): void
    {
        if ($role->is_protected) {
            throw new ApiException(ErrorCode::RoleProtected, 'El rol Titular está protegido: no se puede modificar ni eliminar.', 403);
        }
    }
}
```

`api/app/Http/Requests/Roles/SaveRoleRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Roles;

use App\Models\Role;
use App\Services\Roles\RoleService;
use App\Support\Permissions\BaseRole;
use App\Support\Permissions\PermissionCatalog;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveRoleRequest extends FormRequest
{
    /**
     * La ruta autoriza con `can:`. Aquí solo se corta antes de validar si el rol es el Titular,
     * para responder ROLE_PROTECTED y no un error de validación del nombre reservado.
     */
    public function authorize(): bool
    {
        $role = $this->route('role');

        if ($role instanceof Role) {
            RoleService::assertNotProtected($role);
        }

        return true;
    }

    protected function prepareForValidation(): void
    {
        $name = $this->input('name');

        if (is_string($name)) {
            $this->merge(['name' => trim($name)]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $role = $this->route('role');

        return [
            'name' => [
                'required',
                'string',
                'max:100',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && mb_strtolower($value) === mb_strtolower(BaseRole::OWNER)) {
                        $fail('El nombre Titular está reservado.');
                    }
                },
                Rule::unique('roles', 'name')
                    ->where('team_id', app(TenantContext::class)->id())
                    ->where('guard_name', PermissionCatalog::GUARD)
                    ->ignore($role instanceof Role ? $role->id : null),
            ],
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string', 'distinct', Rule::in(app(PermissionCatalog::class)->all())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.unique' => 'Ya existe un rol con ese nombre.',
            'permissions.*.in' => 'El permiso :input no existe.',
        ];
    }

    /**
     * @return list<string>
     */
    public function permissionNames(): array
    {
        return array_values(array_map('strval', (array) $this->validated('permissions', [])));
    }
}
```

`api/app/Http/Resources/RoleResource.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Role
 */
class RoleResource extends JsonResource
{
    /**
     * Sin roles.manage (formulario de usuarios) no se incluye la matriz de permisos.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $withPermissions = $viewer instanceof User && $viewer->checkPermissionTo('roles.manage');

        return [
            'id' => $this->id,
            'name' => $this->name,
            'protected' => (bool) $this->is_protected,
            'users_count' => (int) ($this->users_count ?? $this->users()->count()),
            'permissions' => $this->when($withPermissions, fn (): array => $this->permissions->pluck('name')->sort()->values()->all()),
        ];
    }
}
```

`api/app/Http/Controllers/RoleController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Roles\SaveRoleRequest;
use App\Http\Resources\RoleResource;
use App\Models\Role;
use App\Services\Roles\RoleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class RoleController extends Controller
{
    public function __construct(private readonly RoleService $roles) {}

    public function index(): JsonResponse
    {
        $roles = Role::query()->inCurrentTenant()
            ->withCount('users')
            ->with('permissions')
            ->orderByDesc('is_protected')
            ->orderBy('name')
            ->get();

        return response()->json(['data' => RoleResource::collection($roles)->resolve()]);
    }

    public function store(SaveRoleRequest $request): JsonResponse
    {
        $role = $this->roles->create((string) $request->validated('name'), $request->permissionNames());

        return (new RoleResource($this->present($role)))->response()->setStatusCode(201);
    }

    public function show(Role $role): RoleResource
    {
        return new RoleResource($this->present($role));
    }

    public function update(SaveRoleRequest $request, Role $role): RoleResource
    {
        $role = $this->roles->update($role, (string) $request->validated('name'), $request->permissionNames());

        return new RoleResource($this->present($role));
    }

    public function destroy(Role $role): Response
    {
        $this->roles->delete($role);

        return response()->noContent();
    }

    private function present(Role $role): Role
    {
        return $role->loadCount('users')->load('permissions');
    }
}
```

`api/app/Http/Controllers/PermissionController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Permissions\PermissionCatalog;
use Illuminate\Http\JsonResponse;

class PermissionController extends Controller
{
    public function __invoke(PermissionCatalog $catalog): JsonResponse
    {
        return response()->json(['data' => $catalog->forApi()]);
    }
}
```

`api/routes/api.php`: añadir los imports `use App\Http\Controllers\PermissionController;`, `use App\Http\Controllers\RoleController;` y `use App\Models\Role;`, y dentro del grupo de cliente, después de las rutas de documentos de usuario:

```php
    Route::get('/roles', [RoleController::class, 'index'])->can('viewAny', Role::class);
    Route::post('/roles', [RoleController::class, 'store'])->can('create', Role::class);
    Route::get('/roles/{role}', [RoleController::class, 'show'])->can('view', 'role');
    Route::put('/roles/{role}', [RoleController::class, 'update'])->can('update', 'role');
    Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->can('delete', 'role');
    Route::get('/permissions', PermissionController::class)->can('roles.manage');
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Roles tests/Feature/Permissions tests/Feature/Security`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): gestión de roles con matriz de permisos y catálogo agrupado por módulo

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---
### Tarea 12: Perfil: datos y cambio de contraseña (`/me`)

**Archivos:**
- Crear:
  - `api/app/Http/Controllers/ProfileController.php`
  - `api/app/Http/Requests/Profile/UpdateProfileRequest.php`, `api/app/Http/Requests/Profile/UpdatePasswordRequest.php`
- Modificar: `api/app/Providers/AppServiceProvider.php`, `api/app/Http/Requests/Auth/ResetPasswordRequest.php`, `api/routes/api.php`, `api/tests/Feature/Security/RouteAuditTest.php`
- Test: `api/tests/Feature/Profile/ProfileTest.php`

**Interfaces:**
- Consume: `UserResource` (tarea 8) y `password_set_at` (tarea 7).
- Produce:
  - `Password::defaults()`: mínimo 8 caracteres, con letras y números. Lo usan `ResetPasswordRequest` y `UpdatePasswordRequest`.
  - `ProfileController`:
    - `show`, `update` y `updatePassword`;
    - métodos privados `resource(User $user): UserResource` y `actor(Request $request): User`, que reutiliza la tarea 13.
  - Rutas:
    - `GET /me` y `PUT /me`, que devuelven `{data: User}`;
    - `PUT /me/password`, que devuelve `{data: {message: 'Contraseña actualizada. Se han cerrado tus otras sesiones.'}}`, con `throttle:password`.

    Van en el grupo `tenant`, sin `can:` (están en `SELF_SCOPED_TENANT_ROUTES`). El super-administrador recibe 403.
  - Error de contraseña actual: `errors.current_password.0` = «La contraseña actual no es correcta.»

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Profile/ProfileTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

function profileUser(): User
{
    $tenant = makeTenant();
    $user = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Diego', 'email' => 'diego@farmacia.es']);
    $user->pharmacies()->attach(inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Centro']))->id);

    return $user;
}

it('devuelve el perfil del usuario con su rol y sus farmacias', function () {
    $user = profileUser();
    Sanctum::actingAs($user);

    $this->getJson('/api/me')->assertOk()
        ->assertJsonPath('data.id', $user->id)
        ->assertJsonPath('data.role', BaseRole::DRIVER)
        ->assertJsonPath('data.pharmacies.0.name', 'Farmacia Centro')
        ->assertJsonPath('data.has_password', true);
});

it('edita sus datos pero no su email, su estado, su rol ni sus farmacias', function () {
    $user = profileUser();
    Sanctum::actingAs($user);

    $this->putJson('/api/me', [
        'name' => 'Diego Andrés',
        'phone' => '611000111',
        'city' => 'Valencia',
        'email' => 'otro@farmacia.es',
        'active' => false,
        'role' => BaseRole::OWNER,
        'pharmacy_ids' => [],
    ])->assertOk()
        ->assertJsonPath('data.name', 'Diego Andrés')
        ->assertJsonPath('data.phone', '611000111')
        ->assertJsonPath('data.email', 'diego@farmacia.es')
        ->assertJsonPath('data.active', true)
        ->assertJsonPath('data.role', BaseRole::DRIVER)
        ->assertJsonPath('data.pharmacies.0.name', 'Farmacia Centro');

    $stored = $user->fresh();
    expect($stored->email)->toBe('diego@farmacia.es')->and($stored->active)->toBeTrue();
});

it('el nombre es obligatorio', function () {
    Sanctum::actingAs(profileUser());

    $this->putJson('/api/me', ['name' => ''])->assertStatus(422)->assertJsonValidationErrors('name');
});

it('cambiar la contraseña exige la actual y cierra las demás sesiones', function () {
    $user = profileUser();
    $current = $user->createToken('web');
    $user->createToken('movil');

    $this->withToken($current->plainTextToken)->putJson('/api/me/password', [
        'current_password' => 'password',
        'password' => 'NuevaClave123',
        'password_confirmation' => 'NuevaClave123',
    ])->assertOk()->assertJsonPath('data.message', 'Contraseña actualizada. Se han cerrado tus otras sesiones.');

    expect($user->tokens()->pluck('id')->all())->toBe([$current->accessToken->id])
        ->and(Hash::check('NuevaClave123', $user->fresh()->password))->toBeTrue();
});

it('rechaza una contraseña actual incorrecta o una nueva débil', function () {
    $user = profileUser();
    Sanctum::actingAs($user);

    $this->putJson('/api/me/password', ['current_password' => 'mala', 'password' => 'NuevaClave123', 'password_confirmation' => 'NuevaClave123'])
        ->assertStatus(422)
        ->assertJsonPath('errors.current_password.0', 'La contraseña actual no es correcta.');
    $this->putJson('/api/me/password', ['current_password' => 'password', 'password' => 'corta', 'password_confirmation' => 'corta'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('password');

    expect(Hash::check('password', $user->fresh()->password))->toBeTrue();
});

it('el super-administrador no tiene perfil en este hito', function () {
    Sanctum::actingAs(User::factory()->superadmin()->create());

    $this->getJson('/api/me')->assertForbidden();
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Profile/ProfileTest.php`
Resultado esperado: FAIL con 404 en `/api/me` y `/api/me/password`.

- [ ] **Paso 3: Implementar**

`api/app/Providers/AppServiceProvider.php`: añadir el import `use Illuminate\Validation\Rules\Password as PasswordRule;` y, al principio de `boot()`:

```php
        // Política única de contraseña: alta, recuperación y cambio desde el perfil.
        PasswordRule::defaults(fn () => PasswordRule::min(8)->letters()->numbers());
```

`api/app/Http/Requests/Auth/ResetPasswordRequest.php`: en `rules()`, sustituir la regla de `password` por:

```php
            'password' => ['required', 'confirmed', PasswordRule::defaults()],
```

`api/app/Http/Requests/Profile/UpdateProfileRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Profile;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Solo datos personales: email, estado, rol y farmacias no se cambian desde el perfil.
 */
class UpdateProfileRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'dni' => ['nullable', 'string', 'max:20'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'province' => ['nullable', 'string', 'max:100'],
            'zip_code' => ['nullable', 'string', 'max:10'],
        ];
    }
}
```

`api/app/Http/Requests/Profile/UpdatePasswordRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Profile;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password as PasswordRule;

class UpdatePasswordRequest extends FormRequest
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
            'current_password' => ['required', 'string', 'current_password:sanctum'],
            'password' => ['required', 'string', 'confirmed', PasswordRule::defaults()],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['current_password.current_password' => 'La contraseña actual no es correcta.'];
    }
}
```

`api/app/Http/Controllers/ProfileController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Profile\UpdatePasswordRequest;
use App\Http\Requests\Profile\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

class ProfileController extends Controller
{
    public function show(Request $request): UserResource
    {
        return $this->resource($this->actor($request));
    }

    public function update(UpdateProfileRequest $request): UserResource
    {
        $user = $this->actor($request);
        $user->fill($request->validated())->save();

        return $this->resource($user);
    }

    /**
     * Cambia la contraseña y revoca todos los tokens salvo el de la sesión actual.
     */
    public function updatePassword(UpdatePasswordRequest $request): JsonResponse
    {
        $user = $this->actor($request);
        $user->forceFill([
            'password' => Hash::make((string) $request->validated('password')),
            'password_set_at' => now(),
        ])->save();

        $others = $user->tokens();
        $current = $user->currentAccessToken();

        // @phpstan-ignore instanceof.alwaysTrue (Sanctum::actingAs usa un token simulado; solo un PersonalAccessToken tiene id)
        if ($current instanceof PersonalAccessToken) {
            $others->whereKeyNot($current->getKey());
        }

        $others->delete();

        return response()->json(['data' => ['message' => 'Contraseña actualizada. Se han cerrado tus otras sesiones.']]);
    }

    private function resource(User $user): UserResource
    {
        return new UserResource($user->load([
            'roles',
            'avatar',
            'pharmacies' => fn (BelongsToMany $q) => $q->orderBy('pharmacies.name'),
        ]));
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
```

`api/routes/api.php`: añadir el import `use App\Http\Controllers\ProfileController;` y, dentro del grupo de cliente, justo después de `Route::get('/account', AccountController::class);`:

```php
    Route::get('/me', [ProfileController::class, 'show']);
    Route::put('/me', [ProfileController::class, 'update']);
    Route::put('/me/password', [ProfileController::class, 'updatePassword'])->middleware('throttle:password');
```

`api/tests/Feature/Security/RouteAuditTest.php`: sustituir la constante por:

```php
const SELF_SCOPED_TENANT_ROUTES = ['api/account', 'api/me', 'api/me/password'];
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Profile tests/Feature/Auth tests/Feature/Security`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): perfil propio con edición de datos y cambio de contraseña que cierra las demás sesiones

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 13: Perfil: avatar (`/me/avatar`)

**Archivos:**
- Crear: `api/app/Http/Requests/Profile/AvatarRequest.php`
- Modificar: `api/app/Services/Files/FileStorage.php`, `api/app/Http/Controllers/ProfileController.php`, `api/routes/api.php`, `api/tests/Feature/Security/RouteAuditTest.php`
- Test: `api/tests/Feature/Profile/AvatarTest.php`

**Interfaces:**
- Consume: `FileStorage::store()` y `delete()` (tarea 3), `User::avatar()` (tarea 7) y `ProfileController::resource()`/`actor()` (tarea 12).
- Produce:
  - `FileStorage::replaceAvatar(User $user, UploadedFile $upload): File` (un único avatar; borra los anteriores, filas y ficheros) y `FileStorage::deleteAvatar(User $user): void`.
  - Rutas:
    - `POST /me/avatar` (multipart, campo `avatar`) devuelve 200 `{data: User}`, con `avatar_url` firmada;
    - `DELETE /me/avatar` devuelve 200 `{data: User}`, con `avatar_url: null`.
  - Errores 422:
    - `errors.avatar.0` = «El avatar debe ser una imagen JPG, PNG o WEBP.»;
    - `errors.avatar.0` = «La imagen no puede superar los 2 MB.»

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Profile/AvatarTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\File;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

function avatarUser(): User
{
    return makeTenantUser(makeTenant(), role: BaseRole::OWNER);
}

/**
 * @return list<File>
 */
function avatarsOf(User $user): array
{
    return inTenant($user->tenant, fn () => $user->files()->where('category', File::CATEGORY_AVATAR)->get()->all());
}

it('sube el avatar y lo devuelve como URL firmada', function () {
    $user = avatarUser();
    Sanctum::actingAs($user);

    $url = $this->post('/api/me/avatar', ['avatar' => UploadedFile::fake()->image('yo.png', 200, 200)], ['Accept' => 'application/json'])
        ->assertOk()
        ->json('data.avatar_url');

    $avatars = avatarsOf($user);
    expect($avatars)->toHaveCount(1)
        ->and($avatars[0]->path)->toStartWith("tenants/{$user->tenant_id}/users/{$user->id}/")
        ->and($url)->toContain($avatars[0]->path);
    Storage::disk('files')->assertExists($avatars[0]->path);
});

it('un avatar nuevo sustituye al anterior y borra su fichero', function () {
    $user = avatarUser();
    Sanctum::actingAs($user);
    $this->post('/api/me/avatar', ['avatar' => UploadedFile::fake()->image('uno.png')], ['Accept' => 'application/json'])->assertOk();
    $old = avatarsOf($user)[0];

    $this->post('/api/me/avatar', ['avatar' => UploadedFile::fake()->image('dos.jpg')], ['Accept' => 'application/json'])->assertOk();

    $avatars = avatarsOf($user);
    expect($avatars)->toHaveCount(1)->and($avatars[0]->id)->not->toBe($old->id);
    Storage::disk('files')->assertMissing($old->path);
});

it('solo acepta imágenes JPG, PNG o WEBP de hasta 2 MB', function () {
    Sanctum::actingAs(avatarUser());

    $this->post('/api/me/avatar', ['avatar' => pdfUpload()], ['Accept' => 'application/json'])->assertStatus(422)
        ->assertJsonPath('errors.avatar.0', 'El avatar debe ser una imagen JPG, PNG o WEBP.');
    $this->post('/api/me/avatar', ['avatar' => UploadedFile::fake()->image('enorme.png')->size(3000)], ['Accept' => 'application/json'])->assertStatus(422)
        ->assertJsonPath('errors.avatar.0', 'La imagen no puede superar los 2 MB.');
});

it('borra el avatar y su fichero', function () {
    $user = avatarUser();
    Sanctum::actingAs($user);
    $this->post('/api/me/avatar', ['avatar' => UploadedFile::fake()->image('yo.png')], ['Accept' => 'application/json'])->assertOk();
    $path = avatarsOf($user)[0]->path;

    $this->deleteJson('/api/me/avatar')->assertOk()->assertJsonPath('data.avatar_url', null);

    expect(avatarsOf($user))->toBe([]);
    Storage::disk('files')->assertMissing($path);
});

it('el avatar aparece en el listado de usuarios', function () {
    $user = avatarUser();
    Sanctum::actingAs($user);
    $this->post('/api/me/avatar', ['avatar' => UploadedFile::fake()->image('yo.png')], ['Accept' => 'application/json'])->assertOk();

    expect($this->getJson('/api/users')->assertOk()->json('data.0.avatar_url'))->not->toBeNull();
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Profile/AvatarTest.php`
Resultado esperado: FAIL con 404 o 405 en `/api/me/avatar`.

- [ ] **Paso 3: Implementar**

`api/app/Services/Files/FileStorage.php`: añadir después de `delete()`:

```php
    /**
     * Un único avatar por usuario: guarda el nuevo y después borra los anteriores (filas y ficheros).
     */
    public function replaceAvatar(User $user, UploadedFile $upload): File
    {
        $previous = $user->files()->where('category', File::CATEGORY_AVATAR)->get();
        $avatar = $this->store($user, $upload, File::CATEGORY_AVATAR, $user);

        foreach ($previous as $file) {
            $this->delete($file);
        }

        return $avatar;
    }

    public function deleteAvatar(User $user): void
    {
        foreach ($user->files()->where('category', File::CATEGORY_AVATAR)->get() as $file) {
            $this->delete($file);
        }
    }
```

`api/app/Http/Requests/Profile/AvatarRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Profile;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class AvatarRequest extends FormRequest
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
        /** @var list<string> $mimes */
        $mimes = config('gesfar.files.avatar_mimes');

        return [
            'avatar' => ['required', 'file', 'max:'.(int) config('gesfar.files.avatar_max_kb'), 'mimetypes:'.implode(',', $mimes)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'avatar.mimetypes' => 'El avatar debe ser una imagen JPG, PNG o WEBP.',
            'avatar.max' => 'La imagen no puede superar los 2 MB.',
        ];
    }

    public function upload(): UploadedFile
    {
        $file = $this->file('avatar');
        assert($file instanceof UploadedFile);

        return $file;
    }
}
```

`api/app/Http/Controllers/ProfileController.php`: añadir los imports `use App\Http\Requests\Profile\AvatarRequest;` y `use App\Services\Files\FileStorage;`, y estos métodos después de `updatePassword()`:

```php
    public function storeAvatar(AvatarRequest $request, FileStorage $storage): UserResource
    {
        $user = $this->actor($request);
        $storage->replaceAvatar($user, $request->upload());

        return $this->resource($user);
    }

    public function destroyAvatar(Request $request, FileStorage $storage): UserResource
    {
        $user = $this->actor($request);
        $storage->deleteAvatar($user);

        return $this->resource($user);
    }
```

`api/routes/api.php`: dentro del grupo de cliente, después de la ruta `/me/password`:

```php
    Route::post('/me/avatar', [ProfileController::class, 'storeAvatar']);
    Route::delete('/me/avatar', [ProfileController::class, 'destroyAvatar']);
```

`api/tests/Feature/Security/RouteAuditTest.php`: sustituir la constante por:

```php
const SELF_SCOPED_TENANT_ROUTES = ['api/account', 'api/me', 'api/me/password', 'api/me/avatar'];
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Profile tests/Feature/Security`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): avatar del perfil en la tabla de archivos con sustitución del anterior

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 14: Documentación (reglas en CLAUDE.md y limpieza de pendientes)

**Archivos:**
- Modificar: `CLAUDE.md`, `docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md`

**Interfaces:**
- Consume: las tareas 1 a 13.
- Produce: las reglas del hito 3 documentadas para los hitos siguientes.

- [ ] **Paso 1: CLAUDE.md**

En «Reglas de arquitectura (no negociables)», sustituir la línea de los helpers de prueba por:

```markdown
- Helpers de prueba (`tests/Pest.php`): `makeTenant()`, `makeTenantUser($tenant, $permissions, $role)`, `inTenant($tenant, fn)`, `uploadWithContent($nombre, $contenido)` y `pdfUpload()`. El aislamiento se prueba con `assertTenantIsolation($this, $intruso, $idVictima, [...])` (`tests/Support/TenantIsolation.php`). `TestCase` falsea el disco `files` en todas las pruebas.
```

Y añadir al final de esa sección:

```markdown
- **Autorización de rutas:** toda ruta del grupo `tenant` declara `->can(...)` (Policy del modelo o permiso) y `RouteAuditTest` lo exige. Solo se libran las que actúan sobre el propio usuario (`/account`, `/me*`), listadas en `SELF_SCOPED_TENANT_ROUTES`. Las Policies responden 404 (`Response::denyAsNotFound()`) si el recurso existe pero no es visible, y 403 si es visible pero falta el permiso.
- **Visibilidad:** `Pharmacy::visibleTo($user)` y `User::visibleTo($user)`. Con `pharmacies.access_all` se ve todo el cliente; sin él, las farmacias asignadas y los usuarios que comparten alguna. Los módulos que cuelgan de farmacias (centros, albaranes…) parten de estos scopes.
- Los FormRequest que reciben ids de cliente usan `new TenantExists(Modelo::class)`, nunca `exists:`. `User` y `Role` no llevan scope global: su route binding (`resolveRouteBinding`) y sus consultas filtran por cliente (`inCurrentTenant()`).
- Las operaciones que dependen de contadores (límites del plan, última farmacia, último Titular) van en `DB::transaction` con `TenantLock::acquire()`.
- **Usuarios:** las plazas del plan cuentan solo usuarios activos. Borrar es lógico: el email pasa a `deleted+{id}@gesfar.invalid`, se revocan tokens, rol y farmacias, y se borran sus enlaces de contraseña pendientes. `active` no está en `$fillable`.
- **Archivos:** tabla `files` (modelo `File`, polimórfico con el trait `HasFiles`) y servicio `FileStorage` sobre el disco privado `files` (`FILES_DISK=local|s3`). La descarga es siempre `GET /files/{id}/url` (URL firmada de 5 minutos) tras `FilePolicy`, que delega en la Policy de la ficha dueña. El tipo se valida por el contenido (`mimetypes:`), nunca por la extensión.
- Los jobs y notificaciones en cola de un cliente usan el middleware `App\Jobs\Middleware\SetTenantContext`.
- Un `DELETE` correcto responde 204 sin cuerpo.
```

- [ ] **Paso 2: Pendientes**

En `docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md`:

1. Sustituir la subsección `### API` de «## Hito 3 (farmacias, usuarios, roles y perfil; antes llamado hito 2)» por:

```markdown
### API
Resuelto en el plan 3A (`docs/superpowers/plans/2026-10-08-hito3a-farmacias-usuarios-api.md`):
- `TenantExists`;
- perfil sin `active`;
- reenvío de la invitación;
- `SetTenantContext`;
- `assertTenantIsolation`;
- auditoría de `can:` en `RouteAuditTest`.

El reset del team de Spatie en workers de larga vida pasa al hito 7.
```

2. En «## Hito 7 (despliegue; antes llamado hito 6)», al final de su `### API`, añadir:

```markdown
- Resetear el team de Spatie (`setPermissionsTeamId(null)`) al terminar cada petición si se usan workers de larga vida (Octane o FrankenPHP worker). Viene del hito 3.
- Archivos en S3 real (o MinIO): comprobar la URL firmada con `ResponseContentDisposition`, y que la versión de libmagic del servidor detecta DOCX, XLSX, ODT y ODS con su MIME propio (si no, salen como `application/zip` y se rechazan).
- Rellenar `FILES_DISK=s3` y las variables `AWS_*` en producción.
```

- [ ] **Paso 3: Comprobación final y commit**

```bash
cd api && composer test && composer lint && composer analyse
cd .. && git add CLAUDE.md docs/superpowers/backlog && git commit -m "docs: reglas de autorización, visibilidad, usuarios y archivos del hito 3

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

## Autorrevisión

**1. Cobertura de la especificación:**

| Requisito | Tarea |
|---|---|
| §3.1 Farmacias: rutas, búsqueda y orden, visibilidad (404), alta con límite y asignación de quien crea, `users_count`, borrado lógico con `LAST_PHARMACY` y sin `pharmacy_user` | 5 |
| §3.1 Documentos de la farmacia | 6 |
| §3.2 Usuarios: listado con búsqueda, filtros y orden, ficha, alta (email normalizado, 409/422, límite, reglas, invitación tras el commit) | 7, 8 |
| §3.2 Edición, último Titular con bloqueo, reactivar (límite y reenvío), desactivar (tokens; uno mismo da 422), borrar (anonimizar; uno mismo da 422), reenviar (422 si ya tiene contraseña; 3 por hora) | 9 |
| §3.2 Contador del plan solo de activos (también `PLAN_BELOW_USAGE`) | 7 |
| §3.3 Roles: rutas, `GET /permissions`, `viewAny` con permisos de usuarios sin matriz, Titular protegido, nombres únicos, catálogo, `RESOURCE_IN_USE`, caché de Spatie | 11 |
| §3.4 Archivos: tabla, disco, rutas de almacenamiento, validación por contenido, URL firmada, `FilePolicy`, eliminación de `avatar_path` | 3, 6, 10 |
| §3.4 Purga de archivos | 4 |
| §3.5 Perfil: `GET/PUT /me`, contraseña que revoca los demás tokens, super-administrador sin perfil | 12 |
| §3.5 Avatar | 13 |
| §3.6 `TenantExists`, `SetTenantContext`, `assertTenantIsolation` y `RouteAuditTest` | 1, 2 |
| §3.7 Códigos de error nuevos | 5 (`LAST_PHARMACY`), 8 (`USER_EXISTS_INACTIVE`), 11 (`ROLE_PROTECTED`) |
| §5 Pruebas de la API: aislamiento en farmacias, usuarios, roles y archivos; visibilidad; reglas; email; roles; archivos con `Storage::fake`; perfil; auditoría | 2, 5, 6, 8, 9, 10, 11, 12, 13 |
| §6 3A.7 Documentación | 14 |

**Decisiones donde la especificación no concreta:**
- **Purga de ficheros.** `FilesPurger` borra las filas dentro de la transacción. Los ficheros del disco los sigue borrando `TenantFilesPurger` después del commit, ahora sobre el disco `files`, para no perderlos si la purga se deshace.
- **Rol Titular.** «Solo lo asigna un Titular» se aplica también a quitarlo. `LAST_OWNER` sigue protegiendo frente a desactivar o borrar al último Titular, y frente a dos degradaciones simultáneas.
- **`has_password`.** Sale de una columna nueva, `password_set_at`.
- **Errores «uno mismo».** Desactivarse o borrarse a uno mismo responde 422 con el código `VALIDATION_FAILED`.
- **Reenviar la invitación.** Exige `users.update`. Un usuario desactivado también responde 422.
- **Listados sin paginar.** Los roles y los documentos se devuelven sin paginar.
- **Orden por defecto** de farmacias y usuarios: `-created_at`.
- **Farmacias de un usuario.** La ficha solo muestra las que ve quien consulta. Al editar, se conservan las que el editor no ve.
- **Avatar.**
  - lo ve quien puede ver al usuario;
  - solo se borra desde `/me/avatar`;
  - `POST` y `DELETE /me/avatar` devuelven `User` con 200.

**2. Marcadores pendientes:** no hay «TBD», «TODO» ni pasos sin código. Los pasos que modifican un archivo existente indican el punto exacto e incluyen el código completo que se añade o sustituye.

**3. Coherencia de tipos y nombres:**
- **Tarea 3:** `FileStorage::store(Pharmacy|User, UploadedFile, string, ?User)` y `temporaryUrl(File): array{url, expires_at}`. Se usan igual en las tareas 4, 6, 8, 10 y 13.
- **Tarea 5:** `TenantLock::acquire()`. Lo usan `PharmacyService` y `UserService`.
- **Tarea 5:** `hasAllPharmacies()`. La tarea 7 la conserva en el `User.php` completo.
- **Tarea 8:**
  - `UserService::EMAIL_TAKEN`, que la prueba de la tarea 9 usa como constante pública;
  - `assertEmailAvailable()`, `findRole()` y `saveOrRejectEmail()`, que la tarea 9 reutiliza con los mismos nombres;
  - `UserAssignmentRules::assertRole()` y `resolvePharmacies()`;
  - `UserController::resource(User, User)`.
- **Tarea 8:** `Role::scopeInCurrentTenant()`. La tarea 11 lo usa en el binding y en el listado.
- **Tarea 11:** `RoleService::assertNotProtected()` es estático porque lo llama `SaveRoleRequest::authorize()`.
- **Tareas 2, 12 y 13:** `SELF_SCOPED_TENANT_ROUTES` crece en las tareas 12 y 13 con las URI exactas de `/me`.
- **Helpers de prueba con nombres únicos:**
  - `isolationHelperScenario`, `storageScenario`, `pharmacyScenario` y `pharmacyPayload`;
  - `pharmacyFilesScenario`, `userModelScenario` y `sortedIds`;
  - `usersScenario` y `newUserPayload`;
  - `lifecycleScenario`, `editUserPayload`, `inviteTokenFor`, `pharmacyIdsOf` y `roleOf`;
  - `userFilesScenario`, `rolesScenario` y `baseRole`;
  - `profileUser`, `avatarUser` y `avatarsOf`.

  Ninguno choca con los existentes (`captureToken`, `fullTenant`, `tenantPayload`, `apiRoutes`…).

**4. Puntos de atención:** cada uno de los cinco tiene su prueba en la tarea indicada (9, 9, 3/6, 9 y 6/10). Otros casos con prueba propia:
- un filtro por una farmacia no visible no revela nada (tarea 8);
- otra cuenta no agota el cupo de reenvíos (tarea 9);
- el avatar anterior se borra del disco (tarea 13).
