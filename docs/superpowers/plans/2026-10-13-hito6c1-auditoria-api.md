# Hito 6C-1: Plan de implementación de la auditoría en la API

> **Para agentes que ejecuten este plan:** usad obligatoriamente la sub-skill superpowers:subagent-driven-development (recomendada) o superpowers:executing-plans para ir tarea por tarea. Los pasos usan casillas (`- [ ]`) para el seguimiento.

**Objetivo (Goal):** que cada cliente guarde un registro inmutable de quién creó, cambió o borró qué y cuándo (farmacias, usuarios, roles, centros, albaranes, incidencias) y de quién entró o intentó entrar, sin datos sensibles, y que quien tenga `audit.view` lo consulte con filtros; con limpieza a los 2 años y purga con el cliente.

**Arquitectura (Architecture):**
- Tabla `audit_logs` con `tenant_id` (modelo `AuditLog`, `BelongsToTenant`, inmutable por instancia). Registro explícito con `App\Services\Audit\Audit::record()` llamado desde cada servicio, **dentro de la transacción de la acción**; el tipo de ficha es el prefijo del evento (`shipment.delivered` → `shipment`) y el nombre del autor y de la ficha se copian en el momento.
- `App\Support\Audit\AuditDiff` construye los cambios: `{campo: {old, new}}` para la lista blanca, `{campo: {redacted: true}}` para los sensibles y `{campo: {added, removed}}` para listas de nombres. Cada servicio declara `AUDITED_FIELDS` y `REDACTED_FIELDS`; las etiquetas de eventos y campos viven en `config/gesfar/audit.php`. Los valores se guardan ya legibles (nombres y etiquetas, no ids ni *slugs*).
- Consulta `GET /audit-logs` y `GET /audit-logs/actors` (grupo `tenant`, `can:audit.view`); `gesfar:prune-audit` diario (730 días) y `AuditPurger` en `gesfar.purgers`.

**Stack técnico (Tech Stack):** Laravel 12, PHP 8.4, Sanctum, Spatie Permission (teams), Pest, Pint, Larastan nivel 6, MariaDB (`gesfar_test` para las pruebas). Sin dependencias nuevas.

**Especificación (Spec):** `docs/superpowers/specs/2026-10-13-gesfar-hito6c-panel-auditoria-design.md` (§2, §3 completo, la parte «API, auditoría» de §6 y «6C-1» de §7). Para los campos sensibles de centros, `docs/superpowers/specs/2026-10-09-gesfar-hito4-centros-campos.md` y `App\Support\Centers\CenterFields`. Es el primero de tres planes (6C-1 auditoría API, 6C-2 panel API, 6C-3 web) que van en la rama `feature/hito6c-panel-auditoria`; 6C-3 consume tal cual el «Contrato para la web» de este plan.

## Desviaciones del contrato

Ninguna en rutas, permisos, tabla ni catálogo de eventos. Concreciones que la web debe conocer (están en «Contrato para la web»):
- **`actor` es siempre un objeto `{id: int|null, name: string}`** (la especificación dice `{id, name} | null`): sin usuario, `id` es `null` y `name` es «Invitación pública» (alta de centro por invitación) o «Desconocido» (login fallido). Así la web pinta siempre el nombre guardado.
- **Eventos `auth.*`:** `subject.type = "auth"`, `subject.id` = id del usuario y `subject.label` = su nombre. No tienen página propia (la web no enlaza).
- **422 de `filter[subject_type]`:** la clave del error es `filter.subject_type` («El tipo de ficha no es válido.»). Un `filter[subject_type]` que no es texto (p. ej. un array) se ignora, como el resto de filtros.
- **`Audit::record` lleva un sexto parámetro opcional `?string $actorName`** (registro sin autor con ese nombre, sin mirar la sesión) y hay un ayudante `Audit::recordForUserTenant()` para las rutas sin cliente en el contexto (login y restablecer contraseña).
- **`center.force_deleted` tiene etiqueta pero ningún servicio lo emite:** hoy no existe el borrado definitivo de centros (no hay ruta). Queda en el catálogo para cuando exista.

## Global Constraints (restricciones globales)

- Todas las reglas de `CLAUDE.md` siguen vigentes; en particular:
  - `declare(strict_types=1)` en todo archivo PHP nuevo; código en inglés, textos al usuario en español;
  - `tenant_id` nunca en `$fillable` (lo rellena `BelongsToTenant`); nada de `insert()`/`upsert()` masivos en modelos de cliente: `Audit::record` usa siempre `AuditLog::query()->create()`;
  - respuestas `{data}`, listados `ApiResponse::paginated()` (`{data, meta}`); errores con `ApiException` o `ValidationException`;
  - listados con `ListQuery` (`stringParam`, `filter`, `like`, `perPage`), nunca castear `$request->string()` sobre parámetros de consulta; filtros comprobados con `!== null`;
  - toda ruta nueva del grupo `tenant` con `->can(...)`; `RouteAuditTest` debe seguir en verde;
  - fuera del ciclo HTTP se usa `TenantContext::runAs($tenant, fn () => ...)`;
  - cada módulo con datos de cliente registra su purgador en el tag `gesfar.purgers` ANTES de `CoreTenantPurger` y pasa `PurgeTenantsTest`;
  - commits convencionales en español (`feat(api): …`, `test(api): …`, `docs: …`) con el trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Valores literales de la especificación:
  - columnas: `actor_name` string, `event` string(64), `subject_type` string(32), `subject_id` unsignedBigInteger nullable, `subject_label` string, `changes` JSON nullable, `ip` string(45) nullable, `created_at` sin `updated_at`; FK `tenant_id` restrict y `actor_id` `nullOnDelete`;
  - índices (`tenant_id`, `created_at`), (`tenant_id`, `subject_type`, `subject_id`), (`tenant_id`, `actor_id`, `created_at`);
  - tipos de ficha: `pharmacy`, `user`, `role`, `center`, `shipment`, `incident`, `auth`;
  - autor sin usuario: «Invitación pública»; login fallido: «Desconocido»;
  - formato de `changes`: `{"campo": {"old": x, "new": y}}`, `{"campo": {"redacted": true}}`, `{"campo": {"added": [...], "removed": [...]}}` (con nombres);
  - retención `retention_days = 730` en `config/gesfar/audit.php`, limpieza diaria `gesfar:prune-audit`;
  - **nunca** aparecen, ni como cambiados: contraseñas, tokens, firmas, contenido de archivos; comentarios, adjuntos, fotos, firmas y lecturas de temperatura no se auditan.
- **Sin permisos nuevos** (`audit.view` ya está en `config/gesfar/permissions.php` y solo lo tiene el Titular) **y sin dependencias nuevas** (ni composer ni pnpm). En particular, **no** `spatie/laravel-activitylog`.
- **Ningún comando destructivo contra la base de desarrollo `gesfar`:** prohibidos siempre `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `db:wipe` y `DROP`. **Ninguna tarea ejecuta `php artisan migrate`**: la migración nueva solo crea la tabla `audit_logs` y se prueba únicamente a través de `RefreshDatabase` en `gesfar_test` (`composer test` / `./vendor/bin/pest`). Las comprobaciones finales son solo `composer test`, `composer lint`, `composer analyse` y `composer format`.
- Pest no admite dos funciones globales con el mismo nombre: los helpers de cada archivo de prueba llevan nombres propios con el prefijo `audit`. Solo se comparten los de `tests/Pest.php` y `tests/Support/*`.
- Todos los comandos se ejecutan desde `api/` salvo que se indique otra cosa.

## Review Focus

1. **Una acción que falla después de registrar no deja rastro**: crear un albarán con `publish: true` y sin conductor responde 422 y no deja ni `shipment.created` ni nada en `audit_logs` (el registro va dentro de la transacción). Lo prueba la tarea 6 (y la 2 con una transacción deshecha a mano).
2. **Guardar sin cambios y fugas de datos sensibles**: reenviar el mismo cuerpo (farmacia, usuario, paso de centro, albarán, incidencia) no crea un segundo registro; cambiar el IBAN, un email, el teléfono, el director de un centro, las notas de un albarán o la descripción de una incidencia deja `{redacted: true}` y el JSON guardado no contiene el valor nuevo ni el viejo. Lo prueban las tareas 3, 4, 5, 6 y 7.
3. **Logins con emails dudosos**: email en mayúsculas con espacios (se registra en su cliente), email inexistente, Super-administrador con contraseña mala y usuario borrado no registran nada; un usuario desactivado o de un cliente suspendido con la contraseña correcta registra `auth.login_failed` y la respuesta (403 y su código) no cambia; el 401 sigue siendo exactamente `{"message": "Email o contraseña incorrectos.", "code": "INVALID_CREDENTIALS"}`. Lo prueba la tarea 8.
4. **Parámetros de consulta malformados**: `filter[actor_id]=abc`, `filter[subject_id]=7` sin `filter[subject_type]`, `filter[from]=2026-13-45`, `filter[to]=ayer`, `filter[subject_type][]=user`, `search[]=x`, `search=%` y `sort=actor_name` se ignoran o se escapan (listado completo, orden por fecha), nunca un 500; solo `filter[subject_type]=planeta` responde 422. Lo prueba la tarea 9.
5. **Bordes del día en `display_timezone`**: un registro de las 22:30 UTC del 12 de octubre (00:30 del 13 en Madrid) entra con `filter[from]=2026-10-13` y no con `filter[to]=2026-10-12`. Lo prueba la tarea 9.

## Mapa de archivos

| Archivo | Responsabilidad | Tarea |
|---|---|---|
| `database/migrations/2026_10_13_000000_create_audit_logs_table.php` | Tabla `audit_logs` | 1 |
| `app/Models/AuditLog.php` | Modelo inmutable con `BelongsToTenant`, tipos de ficha y etiqueta de evento | 1 |
| `config/gesfar/audit.php` | Retención, tipos de ficha, etiquetas de eventos y de campos | 1 |
| `tests/Pest.php` | Helpers `makeAuditLog()` y `auditEntries()` | 1 |
| `app/Services/Audit/Audit.php` | `record()`, `recordForUserTenant()`, `labelOf()`, `personName()` | 2 |
| `app/Support/Audit/AuditDiff.php` | `between()`, `lists()`, `normalize()` | 2 |
| `app/Services/Pharmacies/PharmacyService.php` | Eventos `pharmacy.*` y listas de campos | 3 |
| `app/Services/Roles/RoleService.php`, `app/Support/Permissions/PermissionCatalog.php` | Eventos `role.*`; etiquetas de permisos | 3 |
| `app/Services/Users/UserService.php`, `app/Http/Controllers/ProfileController.php` (perfil) | Eventos `user.*` (salvo contraseña) | 4 |
| `app/Services/Centers/CenterService.php`, `app/Services/Centers/TechnicianAssignments.php` | Eventos `center.*` (también la invitación pública) | 5 |
| `app/Services/Shipments/ShipmentService.php`, `app/Services/Shipments/ShipmentWorkflow.php` | Eventos `shipment.*` | 6 |
| `app/Services/Incidents/IncidentService.php`, `app/Services/Incidents/IncidentWorkflow.php` | Eventos `incident.*` | 7 |
| `app/Http/Controllers/Auth/AuthController.php`, `app/Http/Controllers/Auth/PasswordController.php`, `app/Http/Controllers/ProfileController.php` (contraseña) | `auth.login`, `auth.login_failed`, `user.password_changed` | 8 |
| `app/Http/Controllers/AuditLogController.php`, `app/Http/Resources/AuditLogResource.php`, `routes/api.php` | Consulta | 9 |
| `app/Console/Commands/PruneAuditLogs.php`, `routes/console.php`, `app/Services/Purge/AuditPurger.php`, `app/Providers/AppServiceProvider.php` | Limpieza y purga | 10 |
| `CLAUDE.md` | Reglas nuevas del módulo | 11 |

Pruebas nuevas en `tests/Feature/Audit/` (`AuditLogModelTest`, `AuditRecordTest`, `PharmacyRoleAuditTest`, `UserAuditTest`, `CenterAuditTest`, `ShipmentAuditTest`, `IncidentAuditTest`, `AccessAuditTest`, `AuditLogApiTest`, `PruneAuditLogsTest`) y cambios en `tests/Feature/Billing/PurgeTenantsTest.php`.

## Decisiones donde la especificación no concreta

1. **Tipo de ficha = prefijo del evento.** `Audit::record` lanza `LogicException` si el evento no tiene etiqueta en `config/gesfar/audit.php` (`events`) o si su prefijo no es un tipo de ficha: así «todo evento registrado tiene etiqueta» se cumple por construcción y una prueba fija el catálogo completo.
2. **Valores legibles.** Los servicios pasan a `AuditDiff` valores ya presentables: nombres en lugar de ids (farmacia, centro y conductor del albarán), etiquetas en lugar de *slugs* (estado del albarán y de la incidencia, opciones de centros con `CenterOptions::label`, tipo de albarán) y fechas en ISO 8601 UTC (`incident_date`, `YYYY-MM-DD`). Booleanos, números y textos van tal cual; objetos y listas (horario, camas por planta) como arrays.
3. **Altas, borrados, papelera y restauración sin `changes`** (`null`). Las transiciones de albaranes e incidencias llevan `status` con las etiquetas en español («Pendiente» → «En ruta»); resolver una incidencia añade `resolution_notes: {redacted: true}`.
4. **`center.updated` lleva el paso** como primera entrada: `"step": {"old": null, "new": "4. Recursos Humanos y Equipo Interdisciplinar"}` (`CenterReport::STEP_TITLES`). Cambiar el estado en el paso 1 registra `center.status_changed` (`status`) y, si cambió algo más del paso, además `center.updated` sin `status`. Las farmacias del paso 6 van en `center.updated` como lista (`pharmacies`). La ubicación en el mapa (`PUT /centers/{id}/location`) no se audita (no está en el catálogo).
5. **Campos sensibles (siempre `redacted`):**
   - farmacias: `iban` y todos los teléfonos y emails: `phone`, `owner_phone`, `owner_email`, `order_manager_phone`, `order_manager_email`, `order_manager_2_phone`, `order_manager_2_email`, `robot_manager_phone`, `robot_manager_email`, `robot_manager_2_phone`, `robot_manager_2_email`;
   - usuarios: `email`, `phone` y, además (documento de identidad y domicilio, protocolo de datos de `CLAUDE.md` global), `dni` y `address`;
   - centros (datos de contacto y notas, según `CenterFields` y el anexo): `director`, `supervisor` (objetos `{nombre, telefono, email}`), las filas de profesionales `medicos`, `enfermeros`, `fisioterapeutas`, `terapeutas`, `trabajadores_sociales`, `dietistas`, `otros` (`{nombre, telefono, email}`), `nombre_responsable_pedidos`, y las áreas de texto libre `otros_profesionales_descripcion`, `otros_miembros`, `descripcion_almacenamiento`, `distribucion_descripcion`;
   - albaranes: `notes` (texto libre) e `items` (las líneas: «Líneas: cambiado»);
   - incidencias: `description` y `resolution_notes`.
6. **Usuarios:** `user.updated` (perfil), `user.role_changed` (`role: {old, new}` con nombres de rol), `user.pharmacies_changed` (`pharmacies`) y `user.centers_changed` (`centers`, solo si la petición trae `center_ids`), en ese orden y cada uno solo si cambió. La edición del propio perfil (`PUT /me`) también registra `user.updated` con uno mismo como autor. Alta y borrado sin cambios. `user.activated`/`user.deactivated` solo si el estado cambia de verdad.
7. **Contraseñas:** `user.password_changed` sin `changes` al cambiarla en el perfil (autor: uno mismo), al restablecerla y al crearla desde la invitación (`type: set`), con el propio usuario como autor y ficha.
8. **Roles:** `role.updated` solo con `name`; `role.permissions_changed` con las **etiquetas** de los permisos (`PermissionCatalog::labels()`): «Ver usuarios», no `users.view`.
9. **Técnicos de un centro:** `center.technicians_changed` se registra desde `PUT /centers/{id}/technicians`; cambiar los centros desde la ficha del usuario registra `user.centers_changed` (no duplica en el centro).
10. **Albaranes:** el cambio de conductor (en borrador o pendiente) es `shipment.driver_changed` (`driver: {old, new}` con nombres o `null`) y no entra en `shipment.updated`. Crear con `publish: true` registra `shipment.created` y `shipment.published`; editar y publicar, `shipment.updated` (si cambió algo), `shipment.driver_changed` (si cambió) y `shipment.published`.
11. **Logins:** `auth.login` con el usuario como autor. `auth.login_failed` sin autor («Desconocido»), solo si el email es de un usuario no borrado con cliente: contraseña incorrecta, cuenta desactivada o cliente no activo. Se registra justo antes de lanzar la excepción, con `TenantContext::runAs` sobre el cliente del usuario.
12. **Transacciones nuevas:** `PharmacyService::update`, las tres operaciones de `RoleService`, `ProfileController::update`/`updatePassword` y el restablecimiento de contraseña pasan a ir dentro de `DB::transaction` para que el registro y el cambio se confirmen juntos.
13. **IP:** `request()->ip()` (en las pruebas, `127.0.0.1`). `subject_label` se corta a 250 caracteres.
14. **Consulta:** orden fijo `created_at` desc y desempate `id` desc (cualquier `sort` se ignora). `filter[actor_id]` y `filter[subject_id]` solo si son enteros (`ctype_digit`); `filter[subject_id]` solo con `filter[subject_type]`; `from`/`to` solo si son fechas `YYYY-MM-DD` válidas (inclusivas, en `display_timezone`). `GET /audit-logs/actors` devuelve `{data: [{id, name, deleted}]}` sin paginar, ordenado por nombre y apellidos.
15. **`AuditPurger`** va justo antes de `CoreTenantPurger` (después de `NotificationsPurger`): `audit_logs.actor_id` apunta a `users`. La purga borra con consultas y no registra nada.
16. **Limpieza:** `gesfar:prune-audit` a las 04:45 (Europe/Madrid), `withoutOverlapping()->onOneServer()`, borra con `created_at` estrictamente anterior a `now() - 730 días`.

## Contrato para la web (6C-3)

`GET /audit-logs` → `{data: Registro[], meta: {current_page, per_page, total, last_page}}`. Fechas en ISO 8601 UTC.

```json
{
  "id": 41,
  "event": "user.updated",
  "event_label": "Usuario editado",
  "actor": { "id": 3, "name": "Olga Pérez" },
  "subject": { "type": "user", "id": 9, "label": "Ana Ruiz" },
  "changes": [
    { "field": "name", "label": "Nombre", "old": "Ana", "new": "Ana María" },
    { "field": "phone", "label": "Teléfono", "redacted": true }
  ],
  "ip": "83.45.10.2",
  "created_at": "2026-10-13T09:15:00+00:00"
}
```

- `changes` es siempre una lista (vacía si no hay cambios). Cada elemento es uno de: `{field, label, old, new}` (valores ya legibles: texto, número, booleano, `null`, lista u objeto), `{field, label, redacted: true}` («cambiado» sin valor) o `{field, label, added: string[], removed: string[]}` (listas de nombres: `pharmacies`, `centers`, `technicians`, `permissions`).
- Ejemplos: `shipment.departed` → `[{field: "status", label: "Estado", old: "Pendiente", new: "En ruta"}]`; `role.permissions_changed` → `[{field: "permissions", label: "Permisos", added: ["Ver usuarios"], removed: []}]`; `center.updated` → primera entrada `{field: "step", label: "Paso", old: null, new: "4. Recursos Humanos y Equipo Interdisciplinar"}`.
- `actor` es siempre un objeto; `actor.id` es `null` en «Invitación pública» y «Desconocido».
- `subject.type` ∈ `pharmacy`, `user`, `role`, `center`, `shipment`, `incident`, `auth`; con `auth`, `subject.id` es el usuario y no hay página que enlazar.
- Filtros: `filter[actor_id]`, `filter[subject_type]` (otro valor → 422 con `errors["filter.subject_type"]`), `filter[subject_id]` (solo junto a `subject_type`), `filter[event]`, `filter[from]`, `filter[to]` (`YYYY-MM-DD`), `search` (sobre `subject.label` y `actor.name`), `page`, `per_page` (1–100). Sin ordenación configurable.
- `GET /audit-logs/actors` → `{data: [{id: 3, name: "Olga Pérez", deleted: false}, …]}`.
- Ambas responden 403 sin `audit.view`.
- Etiquetas de tipos de ficha (para el filtro; la API no las sirve): Farmacia, Usuario, Rol, Centro, Albarán, Incidencia, Acceso.

---

### Task 1: Tabla `audit_logs`, modelo `AuditLog` y configuración

**Files:**
- Create: `api/database/migrations/2026_10_13_000000_create_audit_logs_table.php`
- Create: `api/app/Models/AuditLog.php`
- Create: `api/config/gesfar/audit.php`
- Modify: `api/tests/Pest.php` (helpers `makeAuditLog()` y `auditEntries()`)
- Test: `api/tests/Feature/Audit/AuditLogModelTest.php`

**Interfaces:**
- Consumes: `BelongsToTenant`, `TenantContext`, `CenterReport::LABELS`, `makeTenant()`, `inTenant()`.
- Produces:
  - `App\Models\AuditLog` (`UPDATED_AT = null`; `SUBJECT_TYPES`: `list<string>`; `public static function eventLabel(string $event): string`; `$fillable` = `actor_id, actor_name, event, subject_type, subject_id, subject_label, changes, ip`; cast `changes` → array);
  - `config('gesfar.audit.retention_days')` (730), `config('gesfar.audit.subject_types')`, `config('gesfar.audit.events')`, `config('gesfar.audit.fields.{tipo}')`;
  - helpers `makeAuditLog(Tenant $tenant, array $attributes = [], ?CarbonInterface $createdAt = null): AuditLog` y `auditEntries(Tenant $tenant, ?string $event = null): list<AuditLog>`.

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Audit/AuditLogModelTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Support\Tenancy\MissingTenantContextException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

it('guarda el registro en el cliente del contexto con created_at y sin updated_at', function () {
    $this->travelTo(Carbon::parse('2026-10-13 09:00:00', 'UTC'));
    $tenant = makeTenant();

    $log = makeAuditLog($tenant, ['changes' => ['city' => ['old' => 'Valencia', 'new' => 'Alicante']]]);

    expect($log->tenant_id)->toBe($tenant->id)
        ->and($log->created_at?->toIso8601String())->toBe('2026-10-13T09:00:00+00:00')
        ->and($log->changes)->toBe(['city' => ['old' => 'Valencia', 'new' => 'Alicante']])
        ->and(DB::getSchemaBuilder()->hasColumn('audit_logs', 'updated_at'))->toBeFalse();
});

it('sin cliente en el contexto no se puede consultar ni crear', function () {
    expect(fn () => AuditLog::query()->count())->toThrow(MissingTenantContextException::class)
        ->and(fn () => AuditLog::query()->create(['actor_name' => 'X', 'event' => 'auth.login', 'subject_type' => 'auth', 'subject_label' => 'X']))
        ->toThrow(MissingTenantContextException::class);
});

it('no se puede modificar ni borrar un registro por instancia; las consultas sí borran', function () {
    $tenant = makeTenant();
    $log = makeAuditLog($tenant);

    inTenant($tenant, function () use ($log): void {
        expect(fn () => $log->forceFill(['actor_name' => 'Otro'])->save())->toThrow(LogicException::class, 'no se pueden modificar')
            ->and(fn () => $log->delete())->toThrow(LogicException::class, 'no se pueden borrar');
    });

    expect(DB::table('audit_logs')->where('id', $log->id)->value('actor_name'))->toBe('Olga Pérez');

    inTenant($tenant, fn () => AuditLog::query()->whereKey($log->id)->delete());

    expect(DB::table('audit_logs')->count())->toBe(0);
});

it('el catálogo de eventos de la especificación tiene una etiqueta para cada evento', function () {
    $catalog = [
        'pharmacy.created', 'pharmacy.updated', 'pharmacy.deleted',
        'user.created', 'user.updated', 'user.role_changed', 'user.pharmacies_changed', 'user.centers_changed',
        'user.activated', 'user.deactivated', 'user.deleted', 'user.invitation_resent', 'user.password_changed',
        'role.created', 'role.updated', 'role.permissions_changed', 'role.deleted',
        'center.created', 'center.updated', 'center.status_changed', 'center.technicians_changed', 'center.trashed',
        'center.restored', 'center.force_deleted',
        'shipment.created', 'shipment.updated', 'shipment.published', 'shipment.departed', 'shipment.delivered',
        'shipment.failed', 'shipment.returned', 'shipment.cancelled', 'shipment.driver_changed', 'shipment.trashed',
        'shipment.restored', 'shipment.force_deleted',
        'incident.created', 'incident.updated', 'incident.started', 'incident.resolved', 'incident.reopened', 'incident.deleted',
        'auth.login', 'auth.login_failed',
    ];
    $events = (array) config('gesfar.audit.events');

    expect(array_keys($events))->toBe($catalog)
        ->and(AuditLog::eventLabel('shipment.delivered'))->toBe('Albarán entregado')
        ->and(AuditLog::eventLabel('desconocido.evento'))->toBe('desconocido.evento');

    foreach ($events as $event => $label) {
        expect($label)->toBeString()->not->toBe('')
            ->and(in_array(explode('.', (string) $event)[0], AuditLog::SUBJECT_TYPES, true))->toBeTrue("{$event} no tiene un tipo de ficha válido");
    }
});

it('los tipos de ficha y la retención salen de la configuración', function () {
    expect(array_keys((array) config('gesfar.audit.subject_types')))->toBe(AuditLog::SUBJECT_TYPES)
        ->and(AuditLog::SUBJECT_TYPES)->toBe(['pharmacy', 'user', 'role', 'center', 'shipment', 'incident', 'auth'])
        ->and(config('gesfar.audit.retention_days'))->toBe(730);
});
```

- [ ] **Step 2: Ejecutar la prueba y comprobar que falla**

Run: `./vendor/bin/pest tests/Feature/Audit/AuditLogModelTest.php`
Expected: FAIL (`Call to undefined function makeAuditLog()` / clase `App\Models\AuditLog` no encontrada).

- [ ] **Step 3: Migración**

Crear `api/database/migrations/2026_10_13_000000_create_audit_logs_table.php`:

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro de auditoría (hito 6C, §3.1). Solo añade la tabla.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            // null = sin usuario (invitación pública, login fallido).
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name');
            $table->string('event', 64);
            $table->string('subject_type', 32);
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('subject_label');
            $table->json('changes')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'created_at']);
            $table->index(['tenant_id', 'subject_type', 'subject_id']);
            $table->index(['tenant_id', 'actor_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
```

- [ ] **Step 4: Modelo**

Crear `api/app/Models/AuditLog.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Registro de auditoría (hito 6C, §3.1). Inmutable: nadie lo edita ni lo borra desde la aplicación. La limpieza por
 * antigüedad y la purga del cliente borran con consultas (AuditLog::query()->...->delete()), que no pasan por aquí.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int|null $actor_id
 * @property string $actor_name
 * @property string $event
 * @property string $subject_type
 * @property int|null $subject_id
 * @property string $subject_label
 * @property array<string, array<string, mixed>>|null $changes
 * @property string|null $ip
 * @property Carbon|null $created_at
 */
class AuditLog extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    /** Tipos de ficha: el prefijo de cada evento (pharmacy.updated → pharmacy). */
    public const SUBJECT_TYPES = ['pharmacy', 'user', 'role', 'center', 'shipment', 'incident', 'auth'];

    protected $fillable = ['actor_id', 'actor_name', 'event', 'subject_type', 'subject_id', 'subject_label', 'changes', 'ip'];

    protected function casts(): array
    {
        return [
            'actor_id' => 'integer',
            'subject_id' => 'integer',
            'changes' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('Los registros de auditoría no se pueden modificar.'));
        static::deleting(fn (): never => throw new LogicException('Los registros de auditoría no se pueden borrar uno a uno.'));
    }

    /**
     * Etiqueta en español del evento (config/gesfar/audit.php); si falta, el propio evento.
     */
    public static function eventLabel(string $event): string
    {
        $events = (array) config('gesfar.audit.events');
        $label = $events[$event] ?? null;

        return is_string($label) ? $label : $event;
    }
}
```

- [ ] **Step 5: Configuración**

Crear `api/config/gesfar/audit.php`:

```php
<?php

declare(strict_types=1);

use App\Services\Centers\CenterReport;

return [
    // Retención del registro (hito 6C, §2): gesfar:prune-audit borra a diario lo anterior.
    'retention_days' => 730,

    'subject_types' => [
        'pharmacy' => 'Farmacia',
        'user' => 'Usuario',
        'role' => 'Rol',
        'center' => 'Centro',
        'shipment' => 'Albarán',
        'incident' => 'Incidencia',
        'auth' => 'Acceso',
    ],

    // Catálogo de eventos (§3.3). Audit::record rechaza un evento que no esté aquí.
    'events' => [
        'pharmacy.created' => 'Farmacia creada',
        'pharmacy.updated' => 'Farmacia editada',
        'pharmacy.deleted' => 'Farmacia eliminada',
        'user.created' => 'Usuario creado',
        'user.updated' => 'Usuario editado',
        'user.role_changed' => 'Rol del usuario cambiado',
        'user.pharmacies_changed' => 'Farmacias del usuario cambiadas',
        'user.centers_changed' => 'Centros del usuario cambiados',
        'user.activated' => 'Usuario activado',
        'user.deactivated' => 'Usuario desactivado',
        'user.deleted' => 'Usuario eliminado',
        'user.invitation_resent' => 'Invitación reenviada',
        'user.password_changed' => 'Contraseña cambiada',
        'role.created' => 'Rol creado',
        'role.updated' => 'Rol renombrado',
        'role.permissions_changed' => 'Permisos del rol cambiados',
        'role.deleted' => 'Rol eliminado',
        'center.created' => 'Centro creado',
        'center.updated' => 'Centro editado',
        'center.status_changed' => 'Estado del centro cambiado',
        'center.technicians_changed' => 'Técnicos del centro cambiados',
        'center.trashed' => 'Centro enviado a la papelera',
        'center.restored' => 'Centro restaurado',
        'center.force_deleted' => 'Centro eliminado definitivamente',
        'shipment.created' => 'Albarán creado',
        'shipment.updated' => 'Albarán editado',
        'shipment.published' => 'Albarán publicado',
        'shipment.departed' => 'Albarán en ruta',
        'shipment.delivered' => 'Albarán entregado',
        'shipment.failed' => 'Entrega fallida',
        'shipment.returned' => 'Albarán devuelto',
        'shipment.cancelled' => 'Albarán cancelado',
        'shipment.driver_changed' => 'Conductor cambiado',
        'shipment.trashed' => 'Albarán enviado a la papelera',
        'shipment.restored' => 'Albarán restaurado',
        'shipment.force_deleted' => 'Albarán eliminado definitivamente',
        'incident.created' => 'Incidencia creada',
        'incident.updated' => 'Incidencia editada',
        'incident.started' => 'Incidencia en curso',
        'incident.resolved' => 'Incidencia resuelta',
        'incident.reopened' => 'Incidencia reabierta',
        'incident.deleted' => 'Incidencia eliminada',
        'auth.login' => 'Inicio de sesión',
        'auth.login_failed' => 'Inicio de sesión fallido',
    ],

    // Etiquetas de los campos de `changes` por tipo de ficha (las listas de cada servicio deben tener la suya).
    'fields' => [
        'pharmacy' => [
            'name' => 'Nombre',
            'nif' => 'NIF',
            'pharmacy_number' => 'Nº de farmacia',
            'address' => 'Dirección',
            'city' => 'Ciudad',
            'province' => 'Provincia',
            'zip_code' => 'Código postal',
            'country' => 'País',
            'phone' => 'Teléfono',
            'website' => 'Web',
            'iban' => 'IBAN',
            'owner_name' => 'Nombre del titular',
            'owner_last_name' => 'Apellidos del titular',
            'professional_college' => 'Colegio profesional',
            'collegiate_number' => 'Nº de colegiado',
            'owner_phone' => 'Teléfono del titular',
            'owner_email' => 'Email del titular',
            'order_manager' => 'Responsable de pedidos',
            'order_manager_phone' => 'Teléfono del responsable de pedidos',
            'order_manager_email' => 'Email del responsable de pedidos',
            'order_manager_2' => 'Segundo responsable de pedidos',
            'order_manager_2_phone' => 'Teléfono del segundo responsable de pedidos',
            'order_manager_2_email' => 'Email del segundo responsable de pedidos',
            'robot_manager' => 'Responsable del robot',
            'robot_manager_phone' => 'Teléfono del responsable del robot',
            'robot_manager_email' => 'Email del responsable del robot',
            'robot_manager_2' => 'Segundo responsable del robot',
            'robot_manager_2_phone' => 'Teléfono del segundo responsable del robot',
            'robot_manager_2_email' => 'Email del segundo responsable del robot',
            'current_system' => 'Sistema actual',
            'has_robot' => 'Tiene robot',
            'has_robot_space' => 'Tiene espacio para robot',
            'robot_space_area' => 'Superficie para el robot (m²)',
            'num_technicians' => 'Nº de técnicos',
            'num_pharmacists' => 'Nº de farmacéuticos',
            'has_spd_experience' => 'Experiencia en SPD',
            'num_spd_patients' => 'Nº de pacientes de SPD',
            'pharmacy_systems' => 'Sistemas de la farmacia',
            'has_center_management_experience' => 'Experiencia en gestión de centros',
        ],
        'user' => [
            'name' => 'Nombre',
            'last_name' => 'Apellidos',
            'email' => 'Email',
            'dni' => 'DNI',
            'phone' => 'Teléfono',
            'address' => 'Dirección',
            'city' => 'Ciudad',
            'province' => 'Provincia',
            'zip_code' => 'Código postal',
            'role' => 'Rol',
            'pharmacies' => 'Farmacias',
            'centers' => 'Centros',
        ],
        'role' => [
            'name' => 'Nombre',
            'permissions' => 'Permisos',
        ],
        // Las columnas de la ficha, con las etiquetas del informe (una sola lista, CenterReport::LABELS).
        'center' => [
            'step' => 'Paso',
            ...CenterReport::LABELS,
            'pharmacies' => 'Farmacias',
            'technicians' => 'Técnicos',
        ],
        'shipment' => [
            'type' => 'Tipo',
            'pharmacy' => 'Farmacia',
            'center' => 'Centro',
            'driver' => 'Conductor',
            'status' => 'Estado',
            'scheduled_at' => 'Fecha prevista',
            'num_packages' => 'Nº de bultos',
            'num_containers' => 'Nº de contenedores',
            'container_serials' => 'Nº de serie de los contenedores',
            'has_food_box' => 'Caja de alimentación',
            'has_diapers' => 'Pañales',
            'other_products' => 'Otros productos',
            'documentation_included' => 'Documentación incluida',
            'has_room_cooler' => 'Nevera de ambiente',
            'room_cooler_serial' => 'Nº de serie de la nevera de ambiente',
            'has_cold_chain_cooler' => 'Nevera de cadena de frío',
            'cold_chain_cooler_serial' => 'Nº de serie de la nevera de cadena de frío',
            'notes' => 'Observaciones',
            'items' => 'Líneas',
        ],
        'incident' => [
            'title' => 'Título',
            'incident_date' => 'Fecha',
            'description' => 'Descripción',
            'status' => 'Estado',
            'resolution_notes' => 'Notas de resolución',
        ],
        'auth' => [],
    ],
];
```

- [ ] **Step 6: Helpers de prueba**

En `api/tests/Pest.php`, añadir a los `use` `use App\Models\AuditLog;` y, al final del archivo:

```php
/**
 * Registro de auditoría ya guardado (sin pasar por Audit::record) para probar la consulta, la limpieza y la purga.
 * Por defecto: «Olga Pérez» editó «Farmacia Norte».
 *
 * @param  array<string, mixed>  $attributes
 */
function makeAuditLog(Tenant $tenant, array $attributes = [], ?CarbonInterface $createdAt = null): AuditLog
{
    return inTenant($tenant, function () use ($attributes, $createdAt): AuditLog {
        $log = new AuditLog([
            'actor_id' => null,
            'actor_name' => 'Olga Pérez',
            'event' => 'pharmacy.updated',
            'subject_type' => 'pharmacy',
            'subject_id' => 1,
            'subject_label' => 'Farmacia Norte',
            'changes' => null,
            'ip' => '127.0.0.1',
            ...$attributes,
        ]);

        // Al insertar, Eloquent respeta un created_at ya puesto (no hay updated_at).
        if ($createdAt !== null) {
            $log->setAttribute('created_at', $createdAt);
        }

        $log->save();

        return $log;
    });
}

/**
 * Registros de auditoría del cliente (solo de un evento si se indica), por orden de creación.
 *
 * @return list<AuditLog>
 */
function auditEntries(Tenant $tenant, ?string $event = null): array
{
    return inTenant($tenant, fn (): array => array_values(AuditLog::query()
        ->when($event !== null, fn ($query) => $query->where('event', $event))
        ->orderBy('id')
        ->get()
        ->all()));
}
```

- [ ] **Step 7: Ejecutar la prueba y comprobar que pasa**

Run: `./vendor/bin/pest tests/Feature/Audit/AuditLogModelTest.php`
Expected: PASS (5 pruebas).

- [ ] **Step 8: Commit**

```bash
git add database/migrations/2026_10_13_000000_create_audit_logs_table.php app/Models/AuditLog.php config/gesfar/audit.php tests/Pest.php tests/Feature/Audit/AuditLogModelTest.php
git commit -m "$(cat <<'MSG'
feat(api): tabla audit_logs, modelo inmutable y catálogo de eventos

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 2: `Audit::record` y `AuditDiff`

**Files:**
- Create: `api/app/Services/Audit/Audit.php`
- Create: `api/app/Support/Audit/AuditDiff.php`
- Test: `api/tests/Feature/Audit/AuditRecordTest.php`

**Interfaces:**
- Consumes: `AuditLog`, `TenantContext::runAs()`, `incidentScenario()`, `makeShipment()`, `makeIncident()`.
- Produces:
  - `App\Services\Audit\Audit::record(string $event, ?Model $subject, array $changes = [], ?User $actor = null, ?string $subjectLabel = null, ?string $actorName = null): AuditLog`;
  - `Audit::recordForUserTenant(string $event, User $user, ?User $actor = null, ?string $actorName = null): void`;
  - `Audit::labelOf(Model $subject): string`, `Audit::personName(User $user): string`;
  - constantes `Audit::PUBLIC_ACTOR = 'Invitación pública'`, `Audit::UNKNOWN_ACTOR = 'Desconocido'`;
  - `App\Support\Audit\AuditDiff::between(array $before, array $after, array $fields, array $redacted = []): array<string, array<string, mixed>>`;
  - `AuditDiff::lists(array $before, array $after): ?array{added: list<string>, removed: list<string>}` (entradas `id|clave => nombre`);
  - `AuditDiff::normalize(mixed $value): mixed`.

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Audit/AuditRecordTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\Pharmacy;
use App\Models\Role;
use App\Models\User;
use App\Services\Audit\Audit;
use App\Support\Audit\AuditDiff;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

it('toma el autor de la sesión, copia los nombres, deduce el tipo del evento y guarda la IP', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Pérez']);
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    Sanctum::actingAs($owner);

    $log = inTenant($tenant, fn () => Audit::record('pharmacy.updated', $pharmacy, ['city' => ['old' => 'Valencia', 'new' => 'Alicante']]));

    expect($log->tenant_id)->toBe($tenant->id)
        ->and($log->actor_id)->toBe($owner->id)
        ->and($log->actor_name)->toBe('Olga Pérez')
        ->and($log->event)->toBe('pharmacy.updated')
        ->and($log->subject_type)->toBe('pharmacy')
        ->and($log->subject_id)->toBe($pharmacy->id)
        ->and($log->subject_label)->toBe('Farmacia Norte')
        ->and($log->changes)->toBe(['city' => ['old' => 'Valencia', 'new' => 'Alicante']])
        ->and($log->ip)->toBe('127.0.0.1');
});

it('el autor explícito manda sobre la sesión y sin cambios guarda changes null', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $other = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['name' => 'Luis', 'last_name' => 'Gil']);
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());
    Sanctum::actingAs($owner);

    $log = inTenant($tenant, fn () => Audit::record('pharmacy.created', $pharmacy, [], $other));

    expect($log->actor_id)->toBe($other->id)
        ->and($log->actor_name)->toBe('Luis Gil')
        ->and($log->changes)->toBeNull();
});

it('sin autor queda «Invitación pública»; con actorName, ese nombre y nunca el de la sesión', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());

    $public = inTenant($tenant, fn () => Audit::record('pharmacy.created', $pharmacy));
    Sanctum::actingAs($owner);
    $unknown = inTenant($tenant, fn () => Audit::record('auth.login_failed', $owner, actorName: Audit::UNKNOWN_ACTOR));

    expect([$public->actor_id, $public->actor_name])->toBe([null, 'Invitación pública'])
        ->and([$unknown->actor_id, $unknown->actor_name])->toBe([null, 'Desconocido'])
        ->and($unknown->subject_type)->toBe('auth')
        ->and($unknown->subject_id)->toBe($owner->id);
});

it('la etiqueta de cada tipo de ficha es su nombre o su código, y se puede forzar', function () {
    $s = incidentScenario();
    $shipment = makeShipment($s['tenant'], $s['pharmacy'], $s['center'], ['code' => 'ALB-2026-0007']);
    $incident = makeIncident($s['tenant'], $s['center'], $s['owner'], ['code' => 'INC-2026-0003']);

    $labels = inTenant($s['tenant'], function () use ($s, $shipment, $incident): array {
        $role = Role::query()->inCurrentTenant()->where('name', BaseRole::TECHNICIAN)->firstOrFail();

        return [
            Audit::record('user.updated', $s['technician'], [], $s['owner'])->subject_label,
            Audit::record('role.updated', $role, [], $s['owner'])->subject_label,
            Audit::record('center.updated', $s['center'], [], $s['owner'])->subject_label,
            Audit::record('shipment.updated', $shipment, [], $s['owner'])->subject_label,
            Audit::record('incident.updated', $incident, [], $s['owner'])->subject_label,
            Audit::record('pharmacy.deleted', $s['pharmacy'], [], $s['owner'], 'Farmacia antigua')->subject_label,
        ];
    });

    expect($labels)->toBe(['Ana Ruiz', 'Técnico', 'Residencia Los Olivos', 'ALB-2026-0007', 'INC-2026-0003', 'Farmacia antigua']);
});

it('un evento sin etiqueta o una ficha no prevista es un error de programación', function () {
    $tenant = makeTenant();
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());

    inTenant($tenant, function () use ($pharmacy): void {
        expect(fn () => Audit::record('pharmacy.renamed', $pharmacy))->toThrow(LogicException::class, 'no tiene etiqueta')
            ->and(fn () => Audit::record('pharmacy.updated', new AuditLog))->toThrow(LogicException::class, 'no prevista');
    });

    expect(DB::table('audit_logs')->count())->toBe(0);
});

it('dentro de una transacción deshecha no queda registro', function () {
    $tenant = makeTenant();
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());

    try {
        inTenant($tenant, fn () => DB::transaction(function () use ($pharmacy): void {
            Audit::record('pharmacy.deleted', $pharmacy);

            throw new RuntimeException('falla después de registrar');
        }));
    } catch (RuntimeException) {
    }

    expect(DB::table('audit_logs')->count())->toBe(0);
});

it('recordForUserTenant registra en el cliente del usuario e ignora a los usuarios sin cliente', function () {
    $tenant = makeTenant();
    $ana = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $admin = User::factory()->superadmin()->create();

    Audit::recordForUserTenant('auth.login', $ana, $ana);
    Audit::recordForUserTenant('auth.login', $admin, $admin);

    expect(DB::table('audit_logs')->count())->toBe(1)
        ->and(DB::table('audit_logs')->value('tenant_id'))->toBe($tenant->id)
        ->and(DB::table('audit_logs')->value('actor_name'))->toBe('Ana Ruiz');
});

it('AuditDiff solo incluye lo que cambia, sin valor para lo sensible y con fechas comparables', function () {
    $before = [
        'name' => 'Farmacia Norte', 'city' => 'Valencia', 'iban' => 'ES11', 'phone' => '600',
        'scheduled_at' => Carbon::parse('2026-10-20 10:00', 'Europe/Madrid'), 'systems' => ['A'], 'flag' => false,
    ];
    $after = [
        'name' => 'Farmacia Norte', 'city' => 'Alicante', 'iban' => 'ES22', 'phone' => '600',
        'scheduled_at' => Carbon::parse('2026-10-20 08:00', 'UTC'), 'systems' => ['A', 'B'], 'flag' => true,
    ];

    expect(AuditDiff::between($before, $after, ['name', 'city', 'scheduled_at', 'systems', 'flag', 'missing'], ['iban', 'phone']))->toBe([
        'city' => ['old' => 'Valencia', 'new' => 'Alicante'],
        'systems' => ['old' => ['A'], 'new' => ['A', 'B']],
        'flag' => ['old' => false, 'new' => true],
        'iban' => ['redacted' => true],
    ])
        ->and(AuditDiff::between($before, $before, ['name', 'city'], ['iban']))->toBe([])
        ->and(AuditDiff::normalize(Carbon::parse('2026-10-20 10:00', 'Europe/Madrid')))->toBe('2026-10-20T08:00:00+00:00');
});

it('AuditDiff::lists devuelve nombres añadidos y quitados ordenados, o null si no cambia nada', function () {
    expect(AuditDiff::lists([1 => 'Farmacia A', 2 => 'Farmacia B'], [2 => 'Farmacia B', 4 => 'Farmacia D', 3 => 'Farmacia C']))
        ->toBe(['added' => ['Farmacia C', 'Farmacia D'], 'removed' => ['Farmacia A']])
        ->and(AuditDiff::lists([1 => 'A'], [1 => 'A']))->toBeNull()
        ->and(AuditDiff::lists(['users.view' => 'Ver usuarios'], []))->toBe(['added' => [], 'removed' => ['Ver usuarios']]);
});
```

- [ ] **Step 2: Ejecutar la prueba y comprobar que falla**

Run: `./vendor/bin/pest tests/Feature/Audit/AuditRecordTest.php`
Expected: FAIL (`Class "App\Services\Audit\Audit" not found`).

- [ ] **Step 3: `AuditDiff`**

Crear `api/app/Support/Audit/AuditDiff.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Audit;

use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Cambios que se guardan en audit_logs.changes (hito 6C, §3.2):
 * - {"campo": {"old": x, "new": y}} para los campos de la lista blanca;
 * - {"campo": {"redacted": true}} para los sensibles que cambian (nunca su valor);
 * - {"campo": {"added": [...], "removed": [...]}} para listas de nombres (farmacias, centros, técnicos, permisos).
 * Solo entra lo que cambia.
 */
final class AuditDiff
{
    /**
     * Recorre $fields y después $redacted; un campo sensible nunca guarda valor. Un campo que no está en ninguno de los
     * dos arrays se salta (p. ej. los sensibles de otro paso de un centro).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  list<string>  $fields
     * @param  list<string>  $redacted
     * @return array<string, array<string, mixed>>
     */
    public static function between(array $before, array $after, array $fields, array $redacted = []): array
    {
        $changes = [];

        foreach (array_values(array_unique([...$fields, ...$redacted])) as $field) {
            if (! array_key_exists($field, $before) && ! array_key_exists($field, $after)) {
                continue;
            }

            $old = self::normalize($before[$field] ?? null);
            $new = self::normalize($after[$field] ?? null);

            if ($old === $new) {
                continue;
            }

            $changes[$field] = in_array($field, $redacted, true) ? ['redacted' => true] : ['old' => $old, 'new' => $new];
        }

        return $changes;
    }

    /**
     * Compara dos listas por su clave (id o nombre de permiso) y devuelve los NOMBRES añadidos y quitados, ordenados.
     *
     * @param  array<array-key, string>  $before
     * @param  array<array-key, string>  $after
     * @return array{added: list<string>, removed: list<string>}|null
     */
    public static function lists(array $before, array $after): ?array
    {
        $added = array_values(array_diff_key($after, $before));
        $removed = array_values(array_diff_key($before, $after));

        if ($added === [] && $removed === []) {
            return null;
        }

        sort($added);
        sort($removed);

        return ['added' => $added, 'removed' => $removed];
    }

    /**
     * Fechas en ISO 8601 UTC (la misma hora en otra zona no es un cambio), enums por su valor y arrays en profundidad.
     */
    public static function normalize(mixed $value): mixed
    {
        return match (true) {
            $value instanceof DateTimeInterface => CarbonImmutable::instance($value)->utc()->toIso8601String(),
            $value instanceof BackedEnum => $value->value,
            is_array($value) => array_map(self::normalize(...), $value),
            default => $value,
        };
    }
}
```

- [ ] **Step 4: `Audit`**

Crear `api/app/Services/Audit/Audit.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Models\AuditLog;
use App\Models\Center;
use App\Models\Incident;
use App\Models\Pharmacy;
use App\Models\Role;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;

/**
 * Registro de auditoría (hito 6C, §3.2). Se llama DENTRO de la transacción de cada acción: si se deshace, no queda
 * registro. El tipo de ficha es el prefijo del evento (pharmacy.updated → pharmacy) y el nombre del autor y de la ficha
 * se copian en el momento (los usuarios se borran de forma lógica y las fichas pueden desaparecer).
 */
final class Audit
{
    public const PUBLIC_ACTOR = 'Invitación pública';

    public const UNKNOWN_ACTOR = 'Desconocido';

    /**
     * @param  array<string, mixed>  $changes  formato de AuditDiff; [] = sin cambios (null en la tabla)
     * @param  User|null  $actor  null: el usuario de la petición; si no hay, «Invitación pública»
     * @param  string|null  $subjectLabel  null: el nombre o código de $subject (labelOf)
     * @param  string|null  $actorName  registro sin autor con este nombre (login fallido): no se mira la sesión
     */
    public static function record(
        string $event,
        ?Model $subject,
        array $changes = [],
        ?User $actor = null,
        ?string $subjectLabel = null,
        ?string $actorName = null,
    ): AuditLog {
        $type = self::subjectType($event);

        if ($actorName === null) {
            $actor ??= self::currentUser();
        }

        $subjectId = $subject?->getKey();
        $label = $subjectLabel ?? ($subject !== null ? self::labelOf($subject) : '');

        return AuditLog::query()->create([
            'actor_id' => $actor?->id,
            'actor_name' => $actor !== null ? self::personName($actor) : ($actorName ?? self::PUBLIC_ACTOR),
            'event' => $event,
            'subject_type' => $type,
            'subject_id' => is_int($subjectId) ? $subjectId : null,
            'subject_label' => Str::limit($label, 250, '…'),
            'changes' => $changes === [] ? null : $changes,
            'ip' => request()->ip(),
        ]);
    }

    /**
     * Para rutas sin cliente en el contexto (login, restablecer la contraseña): registra en el cliente del usuario,
     * con el usuario como ficha. Los usuarios sin cliente (Super-administrador) no se auditan (§1).
     */
    public static function recordForUserTenant(string $event, User $user, ?User $actor = null, ?string $actorName = null): void
    {
        if ($user->tenant_id === null) {
            return;
        }

        $tenant = Tenant::query()->find($user->tenant_id);

        if (! $tenant instanceof Tenant) {
            return;
        }

        app(TenantContext::class)->runAs($tenant, fn (): AuditLog => self::record($event, $user, [], $actor, null, $actorName));
    }

    public static function labelOf(Model $subject): string
    {
        return match (true) {
            $subject instanceof Pharmacy => $subject->name,
            $subject instanceof User => self::personName($subject),
            $subject instanceof Role => (string) $subject->name,
            $subject instanceof Center => $subject->nombre_centro,
            $subject instanceof Shipment => $subject->code,
            $subject instanceof Incident => $subject->code,
            default => throw new LogicException('Ficha de auditoría no prevista: '.$subject::class),
        };
    }

    public static function personName(User $user): string
    {
        return trim($user->name.' '.$user->last_name);
    }

    private static function subjectType(string $event): string
    {
        if (! array_key_exists($event, (array) config('gesfar.audit.events'))) {
            throw new LogicException("El evento de auditoría «{$event}» no tiene etiqueta en config/gesfar/audit.php.");
        }

        $type = Str::before($event, '.');

        if (! in_array($type, AuditLog::SUBJECT_TYPES, true)) {
            throw new LogicException("El evento de auditoría «{$event}» no empieza por un tipo de ficha.");
        }

        return $type;
    }

    private static function currentUser(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }
}
```

- [ ] **Step 5: Ejecutar la prueba y comprobar que pasa**

Run: `./vendor/bin/pest tests/Feature/Audit`
Expected: PASS (14 pruebas).

- [ ] **Step 6: Commit**

```bash
git add app/Services/Audit/Audit.php app/Support/Audit/AuditDiff.php tests/Feature/Audit/AuditRecordTest.php
git commit -m "$(cat <<'MSG'
feat(api): Audit::record y AuditDiff para el registro de auditoría

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 3: Auditoría de farmacias y roles

**Files:**
- Modify: `api/app/Services/Pharmacies/PharmacyService.php` (constantes y registros; `update` en transacción)
- Modify: `api/app/Services/Roles/RoleService.php` (registros; las tres operaciones en transacción)
- Modify: `api/app/Support/Permissions/PermissionCatalog.php` (`labels()`)
- Test: `api/tests/Feature/Audit/PharmacyRoleAuditTest.php`

**Interfaces:**
- Consumes: `Audit::record()`, `AuditDiff::between()`, `AuditDiff::lists()`, `auditEntries()`.
- Produces:
  - `PharmacyService::AUDITED_FIELDS` y `PharmacyService::REDACTED_FIELDS` (`list<string>`; juntas son `Pharmacy::$fillable`);
  - `PermissionCatalog::labels(): array<string, string>` (nombre del permiso → etiqueta);
  - eventos `pharmacy.created|updated|deleted`, `role.created|updated|permissions_changed|deleted`.

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Audit/PharmacyRoleAuditTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\Pharmacy;
use App\Services\Pharmacies\PharmacyService;
use App\Support\Permissions\BaseRole;
use Laravel\Sanctum\Sanctum;

/**
 * @param  list<AuditLog>  $logs
 * @return list<string>
 */
function auditEvents(array $logs): array
{
    return array_map(fn (AuditLog $log): string => $log->event, $logs);
}

it('registra el alta, la edición y el borrado de una farmacia con su autor', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Pérez']);
    // Una segunda farmacia: la única de la cuenta no se puede borrar.
    inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Sur']));
    Sanctum::actingAs($owner);

    $id = $this->postJson('/api/pharmacies', ['name' => 'Farmacia Norte', 'city' => 'Valencia'])->assertCreated()->json('data.id');
    $this->putJson("/api/pharmacies/{$id}", ['name' => 'Farmacia Norte', 'city' => 'Alicante'])->assertOk();
    $this->deleteJson("/api/pharmacies/{$id}")->assertNoContent();

    $logs = auditEntries($tenant);

    expect(auditEvents($logs))->toBe(['pharmacy.created', 'pharmacy.updated', 'pharmacy.deleted']);

    foreach ($logs as $log) {
        expect([$log->actor_id, $log->actor_name, $log->subject_type, $log->subject_id, $log->subject_label])
            ->toBe([$owner->id, 'Olga Pérez', 'pharmacy', $id, 'Farmacia Norte']);
    }

    expect($logs[0]->changes)->toBeNull()
        ->and($logs[1]->changes)->toBe(['city' => ['old' => 'Valencia', 'new' => 'Alicante']])
        ->and($logs[2]->changes)->toBeNull();
});

it('el IBAN, los teléfonos y los emails de una farmacia se marcan cambiados sin valor', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte', 'iban' => 'ES7620770024003102575766', 'owner_email' => 'viejo@norte.es']));
    Sanctum::actingAs($owner);

    $this->putJson("/api/pharmacies/{$pharmacy->id}", [
        'name' => 'Farmacia Norte',
        'iban' => 'ES9121000418450200051332',
        'owner_email' => 'olga@norte.es',
        'order_manager_phone' => '611222333',
    ])->assertOk();

    $log = auditEntries($tenant, 'pharmacy.updated')[0];
    $stored = (string) json_encode($log->changes);

    expect($log->changes)->toBe([
        'iban' => ['redacted' => true],
        'owner_email' => ['redacted' => true],
        'order_manager_phone' => ['redacted' => true],
    ])
        ->and($stored)->not->toContain('ES91')->not->toContain('ES76')->not->toContain('olga@')->not->toContain('viejo@')->not->toContain('611222333');
});

it('guardar una farmacia sin cambios no registra nada', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    Sanctum::actingAs($owner);
    $body = ['name' => 'Farmacia Norte', 'city' => 'Xàtiva', 'robot_space_area' => 12.5, 'pharmacy_systems' => ['Nixfarma']];

    $this->putJson("/api/pharmacies/{$pharmacy->id}", $body)->assertOk();
    $this->putJson("/api/pharmacies/{$pharmacy->id}", $body)->assertOk();

    expect(auditEntries($tenant, 'pharmacy.updated'))->toHaveCount(1);
});

it('las listas de campos de farmacias cubren todas las columnas editables y tienen etiqueta', function () {
    $columns = [...PharmacyService::AUDITED_FIELDS, ...PharmacyService::REDACTED_FIELDS];
    $fillable = (new Pharmacy)->getFillable();
    sort($columns);
    sort($fillable);

    expect($columns)->toBe($fillable)
        ->and(array_intersect(PharmacyService::AUDITED_FIELDS, PharmacyService::REDACTED_FIELDS))->toBe([]);

    foreach ($columns as $column) {
        expect(config('gesfar.audit.fields.pharmacy.'.$column))->toBeString("Falta la etiqueta de {$column}");
    }
});

it('registra el alta de un rol, su nombre, sus permisos con etiqueta y su borrado', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    Sanctum::actingAs($owner);

    $id = $this->postJson('/api/roles', ['name' => 'Mozo', 'permissions' => ['pharmacies.view']])->assertCreated()->json('data.id');
    $this->putJson("/api/roles/{$id}", ['name' => 'Mozo de almacén', 'permissions' => ['pharmacies.view', 'users.view']])->assertOk();
    $this->putJson("/api/roles/{$id}", ['name' => 'Mozo de almacén', 'permissions' => ['users.view']])->assertOk();
    $this->putJson("/api/roles/{$id}", ['name' => 'Mozo de almacén', 'permissions' => ['users.view']])->assertOk();
    $this->deleteJson("/api/roles/{$id}")->assertNoContent();

    $logs = auditEntries($tenant);

    expect(auditEvents($logs))->toBe(['role.created', 'role.updated', 'role.permissions_changed', 'role.permissions_changed', 'role.deleted'])
        ->and($logs[0]->subject_label)->toBe('Mozo')
        ->and($logs[1]->changes)->toBe(['name' => ['old' => 'Mozo', 'new' => 'Mozo de almacén']])
        ->and($logs[2]->changes)->toBe(['permissions' => ['added' => ['Ver usuarios'], 'removed' => []]])
        ->and($logs[3]->changes)->toBe(['permissions' => ['added' => [], 'removed' => ['Ver farmacias']]])
        ->and($logs[4]->subject_label)->toBe('Mozo de almacén')
        ->and($logs[4]->subject_id)->toBe($id);
});
```

- [ ] **Step 2: Ejecutar la prueba y comprobar que falla**

Run: `./vendor/bin/pest tests/Feature/Audit/PharmacyRoleAuditTest.php`
Expected: FAIL (no hay registros: `auditEvents(...)` devuelve `[]`; `PharmacyService::AUDITED_FIELDS` no existe).

- [ ] **Step 3: `PharmacyService`**

En `api/app/Services/Pharmacies/PharmacyService.php`, añadir a los `use`:

```php
use App\Services\Audit\Audit;
use App\Support\Audit\AuditDiff;
```

Añadir al principio de la clase:

```php
    /** Campos de la farmacia que se auditan con su valor (hito 6C, §3.2). */
    public const AUDITED_FIELDS = [
        'name', 'nif', 'pharmacy_number', 'address', 'city', 'province', 'zip_code', 'country', 'website',
        'owner_name', 'owner_last_name', 'professional_college', 'collegiate_number',
        'order_manager', 'order_manager_2', 'robot_manager', 'robot_manager_2', 'current_system',
        'has_robot', 'has_robot_space', 'robot_space_area', 'num_technicians', 'num_pharmacists',
        'has_spd_experience', 'num_spd_patients', 'pharmacy_systems', 'has_center_management_experience',
    ];

    /** Sensibles: el IBAN y todos los teléfonos y emails; se marcan cambiados sin valor. */
    public const REDACTED_FIELDS = [
        'iban', 'phone', 'owner_phone', 'owner_email',
        'order_manager_phone', 'order_manager_email', 'order_manager_2_phone', 'order_manager_2_email',
        'robot_manager_phone', 'robot_manager_email', 'robot_manager_2_phone', 'robot_manager_2_email',
    ];
```

En `create()`, sustituir

```php
            if (! $actor->hasAllPharmacies()) {
                $pharmacy->users()->attach($actor->id);
            }

            return $pharmacy->refresh();
```

por

```php
            if (! $actor->hasAllPharmacies()) {
                $pharmacy->users()->attach($actor->id);
            }

            Audit::record('pharmacy.created', $pharmacy, [], $actor);

            return $pharmacy->refresh();
```

Sustituir el método `update()` entero por:

```php
    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Pharmacy $pharmacy, array $data): Pharmacy
    {
        return DB::transaction(function () use ($pharmacy, $data): Pharmacy {
            $columns = [...self::AUDITED_FIELDS, ...self::REDACTED_FIELDS];
            $before = $pharmacy->only($columns);
            $pharmacy->update($data);
            $changes = AuditDiff::between($before, $pharmacy->only($columns), self::AUDITED_FIELDS, self::REDACTED_FIELDS);

            if ($changes !== []) {
                Audit::record('pharmacy.updated', $pharmacy, $changes);
            }

            return $pharmacy->refresh();
        });
    }
```

En `delete()`, sustituir

```php
            $pharmacy->centers()->detach();
            $pharmacy->delete();
```

por

```php
            $pharmacy->centers()->detach();
            $pharmacy->delete();
            Audit::record('pharmacy.deleted', $pharmacy);
```

- [ ] **Step 4: Etiquetas de permisos**

En `api/app/Support/Permissions/PermissionCatalog.php`, añadir después de `all()`:

```php
    /**
     * Etiqueta de cada permiso (nombre => «Ver usuarios»), para la auditoría de roles.
     *
     * @return array<string, string>
     */
    public function labels(): array
    {
        /** @var array<string, string> $labels */
        $labels = collect($this->groups())->flatMap(fn (array $group): array => $group['permissions'])->all();

        return $labels;
    }
```

- [ ] **Step 5: `RoleService`**

Sustituir el contenido de `api/app/Services/Roles/RoleService.php` por:

```php
<?php

declare(strict_types=1);

namespace App\Services\Roles;

use App\Exceptions\ApiException;
use App\Models\Role;
use App\Services\Audit\Audit;
use App\Support\Api\ErrorCode;
use App\Support\Audit\AuditDiff;
use App\Support\Permissions\PermissionCatalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

final class RoleService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly PermissionRegistrar $registrar,
        private readonly PermissionCatalog $catalog,
    ) {}

    /**
     * @param  list<string>  $permissions
     */
    public function create(string $name, array $permissions): Role
    {
        return DB::transaction(function () use ($name, $permissions): Role {
            $role = Role::query()->create([
                'name' => $name,
                'guard_name' => PermissionCatalog::GUARD,
                'team_id' => $this->context->id(),
                'is_protected' => false,
                'is_base' => false,
            ]);
            $role->syncPermissions($permissions);
            $this->registrar->forgetCachedPermissions();
            Audit::record('role.created', $role);

            return $role;
        });
    }

    /**
     * Los usuarios del rol reciben los permisos nuevos en su siguiente petición o refresco de sesión. Registra el cambio
     * de nombre (role.updated) y el de permisos (role.permissions_changed, con etiquetas), cada uno solo si lo hay.
     *
     * @param  list<string>  $permissions
     */
    public function update(Role $role, string $name, array $permissions): Role
    {
        self::assertNotProtected($role);

        return DB::transaction(function () use ($role, $name, $permissions): Role {
            $before = ['name' => $role->name];
            $beforePermissions = $this->permissionLabels($role);

            $role->update(['name' => $name]);
            $role->syncPermissions($permissions);
            $this->registrar->forgetCachedPermissions();

            $renamed = AuditDiff::between($before, ['name' => $role->name], ['name']);

            if ($renamed !== []) {
                Audit::record('role.updated', $role, $renamed);
            }

            $permissionChanges = AuditDiff::lists($beforePermissions, $this->permissionLabels($role));

            if ($permissionChanges !== null) {
                Audit::record('role.permissions_changed', $role, ['permissions' => $permissionChanges]);
            }

            return $role;
        });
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

        DB::transaction(function () use ($role): void {
            $role->delete();
            $this->registrar->forgetCachedPermissions();
            Audit::record('role.deleted', $role);
        });
    }

    public static function assertNotProtected(Role $role): void
    {
        if ($role->is_protected) {
            throw new ApiException(ErrorCode::RoleProtected, 'El rol Titular está protegido: no se puede modificar ni eliminar.', 403);
        }
    }

    /**
     * Permisos actuales del rol (consulta nueva, no la relación cargada) con su etiqueta.
     *
     * @return array<string, string>
     */
    private function permissionLabels(Role $role): array
    {
        $labels = $this->catalog->labels();

        return $role->permissions()->pluck('name')
            ->mapWithKeys(fn ($name): array => [(string) $name => $labels[(string) $name] ?? (string) $name])
            ->all();
    }
}
```

- [ ] **Step 6: Ejecutar las pruebas y comprobar que pasan**

Run: `./vendor/bin/pest tests/Feature/Audit tests/Feature/Pharmacies tests/Feature/Roles tests/Feature/Permissions`
Expected: PASS (las pruebas existentes de farmacias y roles siguen en verde).

- [ ] **Step 7: Commit**

```bash
git add app/Services/Pharmacies/PharmacyService.php app/Services/Roles/RoleService.php app/Support/Permissions/PermissionCatalog.php tests/Feature/Audit/PharmacyRoleAuditTest.php
git commit -m "$(cat <<'MSG'
feat(api): auditoría de farmacias y roles

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 4: Auditoría de usuarios

**Files:**
- Modify: `api/app/Services/Users/UserService.php`
- Modify: `api/app/Http/Controllers/ProfileController.php` (`update`)
- Test: `api/tests/Feature/Audit/UserAuditTest.php`

**Interfaces:**
- Consumes: `Audit::record()`, `Audit::personName()`, `AuditDiff::between()`, `AuditDiff::lists()`, `auditEntries()`, `makeCenter()`.
- Produces:
  - `UserService::AUDITED_FIELDS = ['name', 'last_name', 'city', 'province', 'zip_code']`, `UserService::REDACTED_FIELDS = ['email', 'phone', 'dni', 'address']`;
  - `UserService::recordProfileChanges(User $target, array $before, User $actor): void` (la usa `ProfileController::update`);
  - eventos `user.created|updated|role_changed|pharmacies_changed|centers_changed|activated|deactivated|deleted|invitation_resent` (`user.password_changed` llega en la tarea 8).

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Audit/UserAuditTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Users\UserService;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * Farmacia Norte (A) y Farmacia Sur (B); «Residencia Los Olivos» la atiende B. Olga Pérez es Titular.
 *
 * @return array{tenant: Tenant, owner: User, a: Pharmacy, b: Pharmacy, center: Center}
 */
function auditUserScenario(): array
{
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Pérez']);
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Sur']));
    $center = makeCenter($tenant, [$b], ['nombre_centro' => 'Residencia Los Olivos']);

    return compact('tenant', 'owner', 'a', 'b', 'center');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function auditUserBody(int $pharmacyId, array $overrides = []): array
{
    return array_replace([
        'name' => 'Ana',
        'last_name' => 'Ruiz',
        'email' => 'ana@norte.es',
        'phone' => '600000001',
        'role' => BaseRole::TECHNICIAN,
        'pharmacy_ids' => [$pharmacyId],
    ], $overrides);
}

/**
 * @param  list<AuditLog>  $logs
 * @return list<string>
 */
function auditUserEvents(array $logs): array
{
    return array_map(fn (AuditLog $log): string => $log->event, $logs);
}

it('registra el alta de un usuario sin cambios y con su nombre como ficha', function () {
    $s = auditUserScenario();
    Sanctum::actingAs($s['owner']);

    $id = $this->postJson('/api/users', auditUserBody($s['a']->id))->assertCreated()->json('data.id');

    $logs = auditEntries($s['tenant']);

    expect(auditUserEvents($logs))->toBe(['user.created'])
        ->and([$logs[0]->actor_id, $logs[0]->subject_id, $logs[0]->subject_label, $logs[0]->changes])
        ->toBe([$s['owner']->id, $id, 'Ana Ruiz', null]);
});

it('una edición registra por separado el perfil, el rol, las farmacias y los centros, sin el teléfono', function () {
    $s = auditUserScenario();
    Sanctum::actingAs($s['owner']);
    $id = $this->postJson('/api/users', auditUserBody($s['a']->id))->assertCreated()->json('data.id');

    $this->putJson("/api/users/{$id}", auditUserBody($s['b']->id, [
        'name' => 'Ana María',
        'phone' => '699999999',
        'role' => BaseRole::PHARMACIST,
        'center_ids' => [$s['center']->id],
    ]))->assertOk();

    $logs = auditEntries($s['tenant']);

    expect(auditUserEvents($logs))->toBe(['user.created', 'user.updated', 'user.role_changed', 'user.pharmacies_changed', 'user.centers_changed'])
        ->and($logs[1]->changes)->toBe(['name' => ['old' => 'Ana', 'new' => 'Ana María'], 'phone' => ['redacted' => true]])
        ->and($logs[2]->changes)->toBe(['role' => ['old' => 'Técnico', 'new' => 'Farmacéutico']])
        ->and($logs[3]->changes)->toBe(['pharmacies' => ['added' => ['Farmacia Sur'], 'removed' => ['Farmacia Norte']]])
        ->and($logs[4]->changes)->toBe(['centers' => ['added' => ['Residencia Los Olivos'], 'removed' => []]])
        ->and((string) json_encode($logs[1]->changes))->not->toContain('699999999')->not->toContain('600000001');
});

it('guardar un usuario sin cambios no registra nada y sin center_ids no mira los centros', function () {
    $s = auditUserScenario();
    Sanctum::actingAs($s['owner']);
    $id = $this->postJson('/api/users', auditUserBody($s['a']->id))->assertCreated()->json('data.id');

    $this->putJson("/api/users/{$id}", auditUserBody($s['a']->id))->assertOk();

    expect(auditUserEvents(auditEntries($s['tenant'])))->toBe(['user.created']);
});

it('registra desactivar, activar, reenviar la invitación y borrar, solo cuando cambia algo', function () {
    $s = auditUserScenario();
    $ana = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $invited = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['name' => 'Eva', 'last_name' => 'Sanz', 'password_set_at' => null]);
    Sanctum::actingAs($s['owner']);

    $this->postJson("/api/users/{$ana->id}/activate")->assertOk();
    $this->postJson("/api/users/{$ana->id}/deactivate")->assertOk();
    $this->postJson("/api/users/{$ana->id}/deactivate")->assertOk();
    $this->postJson("/api/users/{$ana->id}/activate")->assertOk();
    $this->postJson("/api/users/{$invited->id}/resend-invite")->assertOk();
    $this->deleteJson("/api/users/{$ana->id}")->assertNoContent();

    $logs = auditEntries($s['tenant']);

    expect(auditUserEvents($logs))->toBe(['user.deactivated', 'user.activated', 'user.invitation_resent', 'user.deleted'])
        ->and(array_map(fn (AuditLog $log): ?int => $log->actor_id, $logs))->toBe(array_fill(0, 4, $s['owner']->id))
        ->and($logs[2]->subject_label)->toBe('Eva Sanz')
        ->and($logs[3]->subject_label)->toBe('Ana Ruiz');
});

it('editar el propio perfil registra user.updated con uno mismo como autor', function () {
    $s = auditUserScenario();
    Sanctum::actingAs($s['owner']);

    $this->putJson('/api/me', ['name' => 'Olga María', 'last_name' => 'Pérez', 'dni' => '12345678Z'])->assertOk();

    $log = auditEntries($s['tenant'], 'user.updated')[0];

    expect([$log->actor_id, $log->subject_id])->toBe([$s['owner']->id, $s['owner']->id])
        ->and($log->changes)->toBe(['name' => ['old' => 'Olga', 'new' => 'Olga María'], 'dni' => ['redacted' => true]]);
});

it('las listas de campos de usuarios cubren el perfil y tienen etiqueta', function () {
    $columns = [...UserService::AUDITED_FIELDS, ...UserService::REDACTED_FIELDS];
    $fillable = (new User)->getFillable();
    sort($columns);
    sort($fillable);

    expect($columns)->toBe($fillable);

    foreach ([...$columns, 'role', 'pharmacies', 'centers'] as $field) {
        expect(config('gesfar.audit.fields.user.'.$field))->toBeString("Falta la etiqueta de {$field}");
    }
});
```

- [ ] **Step 2: Ejecutar la prueba y comprobar que falla**

Run: `./vendor/bin/pest tests/Feature/Audit/UserAuditTest.php`
Expected: FAIL (no hay registros de usuarios; `UserService::AUDITED_FIELDS` no existe).

- [ ] **Step 3: `UserService`**

En `api/app/Services/Users/UserService.php`, añadir a los `use`:

```php
use App\Services\Audit\Audit;
use App\Support\Audit\AuditDiff;
```

Añadir después de `private const PROFILE_FIELDS = [...]`:

```php
    /** Campos del perfil que se auditan con su valor (hito 6C, §3.2). */
    public const AUDITED_FIELDS = ['name', 'last_name', 'city', 'province', 'zip_code'];

    /** Sensibles: email, teléfono, documento de identidad y domicilio; se marcan cambiados sin valor. */
    public const REDACTED_FIELDS = ['email', 'phone', 'dni', 'address'];
```

En `create()`, sustituir

```php
            if ($centerIds !== null) {
                $this->technicians->syncForUser($user, $centerIds, $actor);
            }

            return $user;
        });

        $this->passwordLinks->sendSetPasswordLink($user);
```

por

```php
            if ($centerIds !== null) {
                $this->technicians->syncForUser($user, $centerIds, $actor);
            }

            Audit::record('user.created', $user, [], $actor);

            return $user;
        });

        $this->passwordLinks->sendSetPasswordLink($user);
```

Sustituir el método `update()` entero por:

```php
    /**
     * @param  array<string, mixed>  $data  datos validados por SaveUserRequest
     * @param  list<int>  $pharmacyIds
     * @param  list<int>|null  $centerIds  null: los centros asignados no cambian
     */
    public function update(User $target, array $data, array $pharmacyIds, User $actor, ?array $centerIds = null): User
    {
        return DB::transaction(function () use ($target, $data, $pharmacyIds, $actor, $centerIds): User {
            $this->lock->acquire();
            // Con el cliente bloqueado se decide sobre el estado actual, no sobre el cargado antes.
            $target->refresh();
            $this->assertEmailAvailable((string) $data['email'], $target, $actor);
            $role = $this->findRole((string) $data['role']);
            $this->rules->assertRole($actor, $role, $target);

            if ($role->name !== BaseRole::OWNER) {
                $this->assertNotLastOwner($target);
            }

            $pharmacies = $this->rules->resolvePharmacies($actor, $pharmacyIds, $target);

            $before = $target->only(self::PROFILE_FIELDS);
            $beforeRole = $this->roleName($target);
            $beforePharmacies = $this->pharmacyNames($target);
            $beforeCenters = $centerIds !== null ? $this->centerNames($target) : null;

            $target->fill(Arr::only($data, self::PROFILE_FIELDS));
            $this->saveOrRejectEmail($target);
            $target->syncRoles([$role]);
            $target->pharmacies()->sync($pharmacies);

            if ($centerIds !== null) {
                $this->technicians->syncForUser($target, $centerIds, $actor);
            }

            self::recordProfileChanges($target, $before, $actor);

            if ($beforeRole !== $role->name) {
                Audit::record('user.role_changed', $target, ['role' => ['old' => $beforeRole, 'new' => $role->name]], $actor);
            }

            $pharmacyChanges = AuditDiff::lists($beforePharmacies, $this->pharmacyNames($target));

            if ($pharmacyChanges !== null) {
                Audit::record('user.pharmacies_changed', $target, ['pharmacies' => $pharmacyChanges], $actor);
            }

            $centerChanges = $beforeCenters !== null ? AuditDiff::lists($beforeCenters, $this->centerNames($target)) : null;

            if ($centerChanges !== null) {
                Audit::record('user.centers_changed', $target, ['centers' => $centerChanges], $actor);
            }

            return $target;
        });
    }

    /**
     * user.updated con los campos del perfil que cambiaron (también desde PUT /me). Se llama dentro de la transacción,
     * después de guardar; $before son los PROFILE_FIELDS anteriores.
     *
     * @param  array<string, mixed>  $before
     */
    public static function recordProfileChanges(User $target, array $before, User $actor): void
    {
        $changes = AuditDiff::between($before, $target->only([...self::AUDITED_FIELDS, ...self::REDACTED_FIELDS]), self::AUDITED_FIELDS, self::REDACTED_FIELDS);

        if ($changes !== []) {
            Audit::record('user.updated', $target, $changes, $actor);
        }
    }
```

En `deactivate()`, sustituir

```php
        return DB::transaction(function () use ($target): User {
            $this->lock->acquire();

            if (! $target->refresh()->active) {
                return $target;
            }

            $this->assertNotLastOwner($target);
            $this->assertNotDriving($target);
            $target->forceFill(['active' => false])->save();
            $target->tokens()->delete();

            return $target;
        });
```

por

```php
        return DB::transaction(function () use ($target, $actor): User {
            $this->lock->acquire();

            if (! $target->refresh()->active) {
                return $target;
            }

            $this->assertNotLastOwner($target);
            $this->assertNotDriving($target);
            $target->forceFill(['active' => false])->save();
            $target->tokens()->delete();
            Audit::record('user.deactivated', $target, [], $actor);

            return $target;
        });
```

En `activate()`, sustituir

```php
            $this->limits->assertCanAdd($tenant, 'users');
            $target->forceFill(['active' => true])->save();

            return true;
```

por

```php
            $this->limits->assertCanAdd($tenant, 'users');
            $target->forceFill(['active' => true])->save();
            Audit::record('user.activated', $target);

            return true;
```

En `delete()`, sustituir `DB::transaction(function () use ($target): void {` por `DB::transaction(function () use ($target, $actor): void {` y

```php
            $target->forceFill(['email' => "deleted+{$target->id}@gesfar.invalid", 'active' => false])->save();
            $target->delete();
        });
```

por

```php
            $target->forceFill(['email' => "deleted+{$target->id}@gesfar.invalid", 'active' => false])->save();
            $target->delete();
            Audit::record('user.deleted', $target, [], $actor);
        });
```

En `resendInvite()`, sustituir

```php
        RateLimiter::hit($key, 3600);
        $this->passwordLinks->sendSetPasswordLink($target);
```

por

```php
        RateLimiter::hit($key, 3600);
        $this->passwordLinks->sendSetPasswordLink($target);
        Audit::record('user.invitation_resent', $target);
```

Añadir al final de la clase (antes de la llave de cierre):

```php
    private function roleName(User $user): ?string
    {
        $name = $user->roles()->value('name');

        return is_string($name) ? $name : null;
    }

    /**
     * @return array<int, string>
     */
    private function pharmacyNames(User $user): array
    {
        return $user->pharmacies()->pluck('pharmacies.name', 'pharmacies.id')->map(fn ($name): string => (string) $name)->all();
    }

    /**
     * También los centros en la papelera: su asignación se conserva (TechnicianAssignments::syncForUser).
     *
     * @return array<int, string>
     */
    private function centerNames(User $user): array
    {
        return $user->centers()->withTrashed()->pluck('centers.nombre_centro', 'centers.id')->map(fn ($name): string => (string) $name)->all();
    }
```

- [ ] **Step 4: `ProfileController::update`**

En `api/app/Http/Controllers/ProfileController.php`, añadir a los `use`:

```php
use App\Services\Users\UserService;
use Illuminate\Support\Facades\DB;
```

Sustituir el método `update()` por:

```php
    public function update(UpdateProfileRequest $request): UserResource
    {
        $user = $this->actor($request);

        DB::transaction(function () use ($user, $request): void {
            $before = $user->only([...UserService::AUDITED_FIELDS, ...UserService::REDACTED_FIELDS]);
            $user->fill($request->validated())->save();
            UserService::recordProfileChanges($user, $before, $user);
        });

        return $this->resource($user);
    }
```

- [ ] **Step 5: Ejecutar las pruebas y comprobar que pasan**

Run: `./vendor/bin/pest tests/Feature/Audit tests/Feature/Users tests/Feature/Profile tests/Feature/Centers/CenterTechniciansTest.php`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Services/Users/UserService.php app/Http/Controllers/ProfileController.php tests/Feature/Audit/UserAuditTest.php
git commit -m "$(cat <<'MSG'
feat(api): auditoría de usuarios y del propio perfil

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 5: Auditoría de centros (también la invitación pública)

**Files:**
- Modify: `api/app/Services/Centers/CenterService.php`
- Modify: `api/app/Services/Centers/TechnicianAssignments.php` (`syncForCenter`)
- Test: `api/tests/Feature/Audit/CenterAuditTest.php`

**Interfaces:**
- Consumes: `Audit::record()`, `Audit::personName()`, `AuditDiff`, `CenterFields::STEPS`, `CenterFields::OPTION_LISTS`, `CenterOptions::label()`, `CenterReport::STEP_TITLES`, `centerPayload()`, `makeCenter()`, `CenterInvitation::factory()->withToken()`.
- Produces:
  - `CenterService::REDACTED_FIELDS` (`list<string>`, subconjunto de `CenterFields::COLUMNS`);
  - `CenterService::auditValues(Center $center, list<string> $fields): array<string, mixed>` (opciones con su etiqueta);
  - eventos `center.created` (con autor o «Invitación pública»), `center.updated` (con `step`), `center.status_changed`, `center.technicians_changed`, `center.trashed`, `center.restored`.

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Audit/CenterAuditTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\CenterInvitation;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Centers\CenterService;
use App\Support\Centers\CenterFields;
use App\Support\Permissions\BaseRole;
use Database\Factories\CenterFactory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * Farmacia A y Farmacia B; Olga Pérez es Titular y Ana Ruiz, técnica de la farmacia A.
 *
 * @return array{tenant: Tenant, owner: User, technician: User, a: Pharmacy, b: Pharmacy}
 */
function auditCenterScenario(): array
{
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Pérez']);
    $technician = makeTenantUser($tenant, role: BaseRole::TECHNICIAN, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $technician->pharmacies()->attach($a->id);

    return compact('tenant', 'owner', 'technician', 'a', 'b');
}

/**
 * Cuerpo de PUT /centers/{id}/steps/{step} con los datos de ejemplo (y pharmacy_ids en el paso 6).
 *
 * @param  array<string, mixed>  $overrides
 * @param  list<int>  $pharmacyIds
 * @return array<string, mixed>
 */
function auditCenterStep(int $step, array $overrides = [], array $pharmacyIds = []): array
{
    $fields = [...CenterFields::STEPS[$step], ...($step === 6 ? ['pharmacy_ids'] : [])];

    return Arr::only(centerPayload($pharmacyIds, $overrides), $fields);
}

/**
 * @param  list<AuditLog>  $logs
 * @return list<string>
 */
function auditCenterEvents(array $logs): array
{
    return array_map(fn (AuditLog $log): string => $log->event, $logs);
}

it('registra el ciclo de vida de un centro con sus pasos, estado, técnicos y farmacias', function () {
    $s = auditCenterScenario();
    Sanctum::actingAs($s['owner']);

    $id = $this->postJson('/api/centers', centerPayload([$s['a']->id], ['nombre_centro' => 'Residencia Los Olivos']))
        ->assertCreated()->json('data.id');
    $this->putJson("/api/centers/{$id}/technicians", ['user_ids' => [$s['technician']->id]])->assertOk();
    $this->putJson("/api/centers/{$id}/steps/1", auditCenterStep(1, ['nombre_centro' => 'Residencia Olivos', 'status' => 'inactive']))->assertOk();
    $this->putJson("/api/centers/{$id}/steps/6", auditCenterStep(6, [], [$s['b']->id, $s['a']->id]))->assertOk();
    $this->deleteJson("/api/centers/{$id}")->assertNoContent();
    $this->postJson("/api/centers/{$id}/restore")->assertOk();

    $logs = auditEntries($s['tenant']);

    expect(auditCenterEvents($logs))->toBe([
        'center.created', 'center.technicians_changed', 'center.status_changed', 'center.updated', 'center.updated',
        'center.trashed', 'center.restored',
    ])
        ->and([$logs[0]->actor_id, $logs[0]->subject_id, $logs[0]->subject_label, $logs[0]->changes])
        ->toBe([$s['owner']->id, $id, 'Residencia Los Olivos', null])
        ->and($logs[1]->changes)->toBe(['technicians' => ['added' => ['Ana Ruiz'], 'removed' => []]])
        ->and($logs[2]->changes)->toBe(['status' => ['old' => 'Activo', 'new' => 'Inactivo']])
        ->and($logs[3]->changes)->toBe([
            'step' => ['old' => null, 'new' => '1. Datos del Centro'],
            'nombre_centro' => ['old' => 'Residencia Los Olivos', 'new' => 'Residencia Olivos'],
        ])
        ->and($logs[3]->subject_label)->toBe('Residencia Olivos')
        ->and($logs[4]->changes)->toBe([
            'step' => ['old' => null, 'new' => '6. Recursos disponibles para el servicio de atención farmacéutica'],
            'pharmacies' => ['added' => ['Farmacia B'], 'removed' => []],
        ])
        ->and($logs[5]->changes)->toBeNull()
        ->and($logs[6]->changes)->toBeNull();
});

it('los datos de contacto y las notas de un centro se marcan cambiados sin valor', function () {
    $s = auditCenterScenario();
    Sanctum::actingAs($s['owner']);
    $id = $this->postJson('/api/centers', centerPayload([$s['a']->id]))->assertCreated()->json('data.id');

    $this->putJson("/api/centers/{$id}/steps/4", auditCenterStep(4, [
        'director' => ['nombre' => 'Marta Gil', 'telefono' => '699111222', 'email' => 'marta@olivos.es'],
    ]))->assertOk();
    $this->putJson("/api/centers/{$id}/steps/7", auditCenterStep(7, [
        'distribucion_descripcion' => 'Carros por planta, revisión semanal',
        'nombre_responsable_pedidos' => 'Pedro Sanz',
    ]))->assertOk();

    $logs = auditEntries($s['tenant'], 'center.updated');
    $stored = (string) json_encode([$logs[0]->changes, $logs[1]->changes]);

    expect($logs[0]->changes)->toBe([
        'step' => ['old' => null, 'new' => '4. Recursos Humanos y Equipo Interdisciplinar'],
        'director' => ['redacted' => true],
    ])
        ->and($logs[1]->changes)->toMatchArray([
            'nombre_responsable_pedidos' => ['redacted' => true],
            'distribucion_descripcion' => ['redacted' => true],
        ])
        ->and($stored)->not->toContain('Marta')->not->toContain('699111222')->not->toContain('Pedro')->not->toContain('Carros');
});

it('guardar un paso sin cambios no registra nada', function () {
    $s = auditCenterScenario();
    Sanctum::actingAs($s['owner']);
    $id = $this->postJson('/api/centers', centerPayload([$s['a']->id]))->assertCreated()->json('data.id');
    $body = auditCenterStep(3, ['numero_comedores' => 3]);

    $this->putJson("/api/centers/{$id}/steps/3", $body)->assertOk();
    $this->putJson("/api/centers/{$id}/steps/3", $body)->assertOk();
    $this->putJson("/api/centers/{$id}/technicians", ['user_ids' => []])->assertOk();

    expect(auditCenterEvents(auditEntries($s['tenant'])))->toBe(['center.created', 'center.updated']);
});

it('el centro creado por invitación pública queda sin autor', function () {
    $s = auditCenterScenario();
    $token = Str::random(64);
    inTenant($s['tenant'], fn () => CenterInvitation::factory()->withToken($token)->create([
        'pharmacy_ids' => [$s['a']->id], 'created_by' => $s['owner']->id,
    ]));
    $body = array_replace(Arr::except(CenterFactory::payload(), ['status']), ['nombre_centro' => 'Residencia Invitada', 'consentimiento' => true]);

    $this->postJson("/api/public/center-invitations/{$token}", $body)->assertCreated();

    $logs = auditEntries($s['tenant']);

    expect(auditCenterEvents($logs))->toBe(['center.created'])
        ->and([$logs[0]->actor_id, $logs[0]->actor_name, $logs[0]->subject_label])->toBe([null, 'Invitación pública', 'Residencia Invitada']);
});

it('los campos sensibles de centros son columnas de la ficha y todas las columnas tienen etiqueta', function () {
    expect(array_diff(CenterService::REDACTED_FIELDS, CenterFields::COLUMNS))->toBe([]);

    foreach ([...CenterFields::COLUMNS, 'step', 'pharmacies', 'technicians'] as $field) {
        expect(config('gesfar.audit.fields.center.'.$field))->toBeString("Falta la etiqueta de {$field}");
    }
});
```

- [ ] **Step 2: Ejecutar la prueba y comprobar que falla**

Run: `./vendor/bin/pest tests/Feature/Audit/CenterAuditTest.php`
Expected: FAIL (no hay registros de centros; `CenterService::REDACTED_FIELDS` no existe).

- [ ] **Step 3: `CenterService`**

En `api/app/Services/Centers/CenterService.php`, añadir a los `use`:

```php
use App\Services\Audit\Audit;
use App\Support\Audit\AuditDiff;
use App\Support\Centers\CenterFields;
use App\Support\Centers\CenterOptions;
```

Añadir al principio de la clase:

```php
    /**
     * Datos de contacto y notas de la ficha (anexo del hito 4): director, supervisor y filas de profesionales
     * ({nombre, telefono, email}), responsable de pedidos y áreas de texto libre. Se auditan sin valor (hito 6C, §3.2);
     * el resto de columnas de CenterFields se audita con su valor.
     */
    public const REDACTED_FIELDS = [
        'director', 'supervisor',
        'medicos', 'enfermeros', 'fisioterapeutas', 'terapeutas', 'trabajadores_sociales', 'dietistas', 'otros',
        'nombre_responsable_pedidos',
        'otros_profesionales_descripcion', 'otros_miembros', 'descripcion_almacenamiento', 'distribucion_descripcion',
    ];
```

En `create()`, sustituir

```php
            $center = new Center($attributes);
            $center->forceFill(['created_by' => $actor?->id])->save();
            $center->pharmacies()->sync($pharmacyIds);

            return $center->refresh();
```

por

```php
            $center = new Center($attributes);
            $center->forceFill(['created_by' => $actor?->id])->save();
            $center->pharmacies()->sync($pharmacyIds);
            // Sin $actor ni sesión (invitación pública), el registro queda como «Invitación pública».
            Audit::record('center.created', $center, [], $actor);

            return $center->refresh();
```

Sustituir el método `updateStep()` entero por:

```php
    /**
     * Guarda los campos de un paso. Paso 1: pasar a activo desde otro estado exige plaza. Paso 6: sustituye las farmacias.
     * Auditoría: el cambio de estado va en center.status_changed y el resto del paso (con las farmacias) en center.updated.
     *
     * @param  array<string, mixed>  $attributes  columnas normalizadas del paso
     * @param  list<int>|null  $pharmacyIds
     */
    public function updateStep(Center $center, int $step, array $attributes, ?array $pharmacyIds, User $actor): Center
    {
        return DB::transaction(function () use ($center, $step, $attributes, $pharmacyIds, $actor): Center {
            $tenant = $this->lock->acquire();
            // Con el cliente bloqueado se decide sobre el estado actual, no sobre el cargado antes.
            $center->refresh();

            if ($step === 1 && $attributes['status'] === Center::STATUS_ACTIVE && $center->status !== Center::STATUS_ACTIVE) {
                $this->limits->assertCanAdd($tenant, 'centers');
            }

            $fields = CenterFields::STEPS[$step];
            $before = self::auditValues($center, $fields);
            $beforePharmacies = $pharmacyIds !== null ? $this->pharmacyNames($center) : null;

            $center->fill($attributes)->save();

            if ($pharmacyIds !== null) {
                $center->pharmacies()->sync($this->withHiddenPharmacies($center, $pharmacyIds, $actor));
            }

            $changes = AuditDiff::between($before, self::auditValues($center, $fields), $fields, self::REDACTED_FIELDS);
            $status = $changes['status'] ?? null;
            unset($changes['status']);

            if ($beforePharmacies !== null) {
                $pharmacyChanges = AuditDiff::lists($beforePharmacies, $this->pharmacyNames($center));

                if ($pharmacyChanges !== null) {
                    $changes['pharmacies'] = $pharmacyChanges;
                }
            }

            if ($status !== null) {
                Audit::record('center.status_changed', $center, ['status' => $status], $actor);
            }

            if ($changes !== []) {
                Audit::record('center.updated', $center, ['step' => ['old' => null, 'new' => CenterReport::STEP_TITLES[$step]], ...$changes], $actor);
            }

            return $center;
        });
    }
```

En `delete()`, sustituir `            $center->delete();` (dentro de la transacción) por:

```php
            $center->delete();
            Audit::record('center.trashed', $center);
```

En `restore()`, sustituir

```php
            $center->restore();

            return $center;
```

por

```php
            $center->restore();
            Audit::record('center.restored', $center);

            return $center;
```

Añadir antes de `updateLocation()`:

```php
    /**
     * Valores de la ficha tal como se auditan: las opciones con su etiqueta (center_options.php), el resto tal cual.
     *
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    public static function auditValues(Center $center, array $fields): array
    {
        $values = [];

        foreach ($fields as $field) {
            $value = $center->getAttribute($field);
            $list = CenterFields::OPTION_LISTS[$field] ?? null;

            if ($list !== null && is_string($value)) {
                $value = CenterOptions::label($list, $value);
            } elseif ($list !== null && is_array($value)) {
                $value = array_map(fn ($item) => is_string($item) ? CenterOptions::label($list, $item) : $item, $value);
            }

            $values[$field] = $value;
        }

        return $values;
    }

    /**
     * @return array<int, string>
     */
    private function pharmacyNames(Center $center): array
    {
        return $center->pharmacies()->pluck('pharmacies.name', 'pharmacies.id')->map(fn ($name): string => (string) $name)->all();
    }
```

(`CenterReport` está en el mismo espacio de nombres `App\Services\Centers`: no necesita `use`.)

- [ ] **Step 4: `TechnicianAssignments::syncForCenter`**

En `api/app/Services/Centers/TechnicianAssignments.php`, añadir a los `use`:

```php
use App\Services\Audit\Audit;
use App\Support\Audit\AuditDiff;
```

Dentro de `syncForCenter()`, sustituir

```php
            $center->technicians()->sync(array_values(array_unique([...$userIds, ...$kept])));
        });
```

por

```php
            $center->technicians()->sync(array_values(array_unique([...$userIds, ...$kept])));

            $changes = AuditDiff::lists(
                $current->map(fn (User $user): string => Audit::personName($user))->all(),
                $center->technicians()->get()->mapWithKeys(fn (User $user): array => [$user->id => Audit::personName($user)])->all(),
            );

            if ($changes !== null) {
                Audit::record('center.technicians_changed', $center, ['technicians' => $changes], $actor);
            }
        });
```

- [ ] **Step 5: Ejecutar las pruebas y comprobar que pasan**

Run: `./vendor/bin/pest tests/Feature/Audit tests/Feature/Centers`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Services/Centers/CenterService.php app/Services/Centers/TechnicianAssignments.php tests/Feature/Audit/CenterAuditTest.php
git commit -m "$(cat <<'MSG'
feat(api): auditoría de centros, también los de invitación pública

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 6: Auditoría de albaranes

**Files:**
- Modify: `api/app/Services/Shipments/ShipmentService.php`
- Modify: `api/app/Services/Shipments/ShipmentWorkflow.php` (`transition`)
- Test: `api/tests/Feature/Audit/ShipmentAuditTest.php`

**Interfaces:**
- Consumes: `Audit::record()`, `Audit::personName()`, `AuditDiff::between()`, `Shipment::TYPE_LABELS`, `Shipment::STATUS_LABELS`, `shipmentPayload()`, `makeShipment()`, `signatureDataUri()`, `SIGNATURE_PNG_BASE64`, `Delivery`.
- Produces:
  - `ShipmentService::AUDITED_FIELDS` y `ShipmentService::REDACTED_FIELDS = ['notes', 'items']`;
  - `ShipmentWorkflow::EVENTS` (acción → evento);
  - eventos `shipment.created|updated|driver_changed|published|departed|delivered|failed|returned|cancelled|trashed|restored|force_deleted`.

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Audit/ShipmentAuditTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Shipments\Delivery;
use App\Services\Shipments\ShipmentService;
use App\Services\Shipments\ShipmentWorkflow;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * Farmacia Norte atiende «Residencia Los Olivos»; Olga Pérez es Titular; Dani Ruta y Eva Sanz, conductores de la farmacia.
 *
 * @return array{tenant: Tenant, a: Pharmacy, center: Center, owner: User, driver: User, driver2: User}
 */
function auditShipmentScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    $center = makeCenter($tenant, [$a], ['nombre_centro' => 'Residencia Los Olivos']);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Pérez']);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Dani', 'last_name' => 'Ruta']);
    $driver2 = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Eva', 'last_name' => 'Sanz']);
    $driver->pharmacies()->attach($a->id);
    $driver2->pharmacies()->attach($a->id);

    return compact('tenant', 'a', 'center', 'owner', 'driver', 'driver2');
}

/**
 * @param  list<AuditLog>  $logs
 * @return list<string>
 */
function auditShipmentEvents(array $logs): array
{
    return array_map(fn (AuditLog $log): string => $log->event, $logs);
}

it('registra el alta publicada, la edición sin las notas ni las líneas y el cambio de conductor', function () {
    $s = auditShipmentScenario();
    Sanctum::actingAs($s['owner']);
    $created = $this->postJson('/api/shipments', shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['driver']->id, 'publish' => true]))
        ->assertCreated();
    $id = $created->json('data.id');
    $edit = shipmentPayload($s['a']->id, $s['center']->id, [
        'driver_id' => $s['driver2']->id,
        'num_packages' => 3,
        'notes' => 'Llamar antes de llegar',
        'items' => [[
            'name' => 'Omeprazol 20mg', 'national_code' => '123456', 'quantity' => 5, 'batch' => 'L1',
            'expiry_date' => '2027-01-31', 'requires_cold_chain' => false, 'notes' => null,
        ]],
    ]);

    $this->putJson("/api/shipments/{$id}", $edit)->assertOk();
    $this->putJson("/api/shipments/{$id}", $edit)->assertOk();

    $logs = auditEntries($s['tenant']);

    expect(auditShipmentEvents($logs))->toBe(['shipment.created', 'shipment.published', 'shipment.updated', 'shipment.driver_changed'])
        ->and($logs[0]->subject_label)->toBe($created->json('data.code'))
        ->and($logs[0]->changes)->toBeNull()
        ->and($logs[1]->changes)->toBe(['status' => ['old' => 'Borrador', 'new' => 'Pendiente']])
        ->and($logs[2]->changes)->toBe([
            'num_packages' => ['old' => 2, 'new' => 3],
            'notes' => ['redacted' => true],
            'items' => ['redacted' => true],
        ])
        ->and($logs[3]->changes)->toBe(['driver' => ['old' => 'Dani Ruta', 'new' => 'Eva Sanz']])
        ->and((string) json_encode($logs[2]->changes))->not->toContain('Llamar')->not->toContain('Omeprazol');

    foreach ($logs as $log) {
        expect($log->actor_id)->toBe($s['owner']->id);
    }
});

it('cada transición registra su evento con el estado en español y sin el motivo', function () {
    $s = auditShipmentScenario();
    $noCoolers = ['driver_id' => $s['driver']->id, 'has_room_cooler' => false, 'has_cold_chain_cooler' => false];
    $pending = makeShipment($s['tenant'], $s['a'], $s['center'], ['status' => Shipment::STATUS_PENDING, ...$noCoolers]);
    $failing = makeShipment($s['tenant'], $s['a'], $s['center'], ['status' => Shipment::STATUS_IN_TRANSIT, ...$noCoolers]);
    $returning = makeShipment($s['tenant'], $s['a'], $s['center'], ['status' => Shipment::STATUS_IN_TRANSIT, ...$noCoolers]);
    $draft = makeShipment($s['tenant'], $s['a'], $s['center'], ['status' => Shipment::STATUS_DRAFT, ...$noCoolers]);

    inTenant($s['tenant'], function () use ($s, $pending, $failing, $returning, $draft): void {
        $workflow = app(ShipmentWorkflow::class);
        $workflow->depart($pending, $s['driver'], null, null, null);
        $workflow->deliver($pending, $s['driver'], new Delivery(null, 'María López', null, (string) base64_decode(SIGNATURE_PNG_BASE64), null, null, null));
        $workflow->fail($failing, $s['driver'], 'Nadie en recepción');
        $workflow->markReturned($returning, $s['driver'], 'Caja dañada', []);
        $workflow->cancel($draft, $s['owner'], 'El centro ha cerrado');
    });

    $logs = auditEntries($s['tenant']);
    $rows = array_map(fn (AuditLog $log): array => [$log->event, $log->subject_id, $log->actor_id, $log->changes], $logs);
    $status = fn (string $old, string $new): array => ['status' => ['old' => $old, 'new' => $new]];

    expect($rows)->toBe([
        ['shipment.departed', $pending->id, $s['driver']->id, $status('Pendiente', 'En ruta')],
        ['shipment.delivered', $pending->id, $s['driver']->id, $status('En ruta', 'Entregado')],
        ['shipment.failed', $failing->id, $s['driver']->id, $status('En ruta', 'Fallido')],
        ['shipment.returned', $returning->id, $s['driver']->id, $status('En ruta', 'Devuelto')],
        ['shipment.cancelled', $draft->id, $s['owner']->id, $status('Borrador', 'Cancelado')],
    ])
        ->and((string) json_encode(array_map(fn (AuditLog $log): mixed => $log->changes, $logs)))
        ->not->toContain('recepción')->not->toContain('dañada')->not->toContain('María');
});

it('registra papelera, restauración y borrado definitivo', function () {
    $s = auditShipmentScenario();
    $shipment = makeShipment($s['tenant'], $s['a'], $s['center'], ['status' => Shipment::STATUS_DELIVERED, 'code' => 'ALB-2026-0007']);
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/shipments/{$shipment->id}")->assertNoContent();
    $this->postJson("/api/shipments/{$shipment->id}/restore")->assertOk();
    $this->deleteJson("/api/shipments/{$shipment->id}")->assertNoContent();
    $this->deleteJson("/api/shipments/{$shipment->id}/force")->assertNoContent();

    $logs = auditEntries($s['tenant']);

    expect(auditShipmentEvents($logs))->toBe(['shipment.trashed', 'shipment.restored', 'shipment.trashed', 'shipment.force_deleted'])
        ->and([$logs[3]->subject_id, $logs[3]->subject_label, $logs[3]->changes])->toBe([$shipment->id, 'ALB-2026-0007', null]);
});

it('si la publicación del alta falla, no queda ni el albarán ni ningún registro', function () {
    $s = auditShipmentScenario();
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/shipments', shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => null, 'publish' => true]))
        ->assertStatus(422)->assertJsonValidationErrors('driver_id');

    expect(DB::table('shipments')->count())->toBe(0)
        ->and(DB::table('audit_logs')->count())->toBe(0);
});

it('los campos auditados de albaranes tienen etiqueta', function () {
    foreach ([...ShipmentService::AUDITED_FIELDS, ...ShipmentService::REDACTED_FIELDS, 'driver', 'status'] as $field) {
        expect(config('gesfar.audit.fields.shipment.'.$field))->toBeString("Falta la etiqueta de {$field}");
    }
});
```

- [ ] **Step 2: Ejecutar la prueba y comprobar que falla**

Run: `./vendor/bin/pest tests/Feature/Audit/ShipmentAuditTest.php`
Expected: FAIL (no hay registros de albaranes; `ShipmentService::AUDITED_FIELDS` no existe). La prueba de la publicación fallida ya pasa (no hay registros todavía); seguirá pasando después porque el registro va dentro de la transacción.

- [ ] **Step 3: `ShipmentService`**

En `api/app/Services/Shipments/ShipmentService.php`, añadir a los `use`:

```php
use App\Models\ShipmentItem;
use App\Services\Audit\Audit;
use App\Support\Audit\AuditDiff;
```

Añadir después de `public const CENTER_GONE = ...;`:

```php
    /** Campos del albarán que se auditan con su valor (hito 6C, §3.2); farmacia y centro, por su nombre. */
    public const AUDITED_FIELDS = [
        'type', 'pharmacy', 'center', 'scheduled_at', 'num_packages', 'num_containers', 'container_serials',
        'has_food_box', 'has_diapers', 'other_products', 'documentation_included',
        'has_room_cooler', 'room_cooler_serial', 'has_cold_chain_cooler', 'cold_chain_cooler_serial',
    ];

    /** Texto libre y líneas: se marcan cambiados sin valor. El conductor va en shipment.driver_changed. */
    public const REDACTED_FIELDS = ['notes', 'items'];
```

En `create()`, sustituir

```php
            $this->syncItems($shipment, $items);
            ShipmentStatusHistory::record($shipment, null, Shipment::STATUS_DRAFT, $actor, null);
```

por

```php
            $this->syncItems($shipment, $items);
            ShipmentStatusHistory::record($shipment, null, Shipment::STATUS_DRAFT, $actor, null);
            Audit::record('shipment.created', $shipment, [], $actor);
```

En `update()`, sustituir

```php
            $reassigned = $locked->status === Shipment::STATUS_PENDING && $locked->driver_id !== $attributes['driver_id'];
            $locked->fill($attributes)->forceFill(['updated_by' => $actor->id])->save();
            $this->syncItems($locked, $items);
```

por

```php
            $reassigned = $locked->status === Shipment::STATUS_PENDING && $locked->driver_id !== $attributes['driver_id'];
            $before = $this->auditValues($locked);
            $beforeDriver = $locked->driver_id;
            $locked->fill($attributes)->forceFill(['updated_by' => $actor->id])->save();
            $this->syncItems($locked, $items);
            $this->recordUpdate($locked, $before, $beforeDriver, $actor);
```

En `delete()`, sustituir `            $locked->delete();` por:

```php
            $locked->delete();
            Audit::record('shipment.trashed', $locked);
```

En `restore()`, sustituir

```php
            $locked->restore();

            return $locked;
```

por

```php
            $locked->restore();
            Audit::record('shipment.restored', $locked);

            return $locked;
```

En `forceDelete()`, sustituir

```php
            $locked->forceDelete();
            File::query()->whereKey($files->modelKeys())->delete();
```

por

```php
            $locked->forceDelete();
            File::query()->whereKey($files->modelKeys())->delete();
            Audit::record('shipment.force_deleted', $locked);
```

Añadir antes de `destinationAlive()`:

```php
    /**
     * shipment.updated con lo que cambió y shipment.driver_changed si cambió el conductor; nada si no cambió nada.
     *
     * @param  array<string, mixed>  $before  auditValues() antes de guardar
     */
    private function recordUpdate(Shipment $shipment, array $before, ?int $beforeDriver, User $actor): void
    {
        $changes = AuditDiff::between($before, $this->auditValues($shipment), self::AUDITED_FIELDS, self::REDACTED_FIELDS);

        if ($changes !== []) {
            Audit::record('shipment.updated', $shipment, $changes, $actor);
        }

        if ($beforeDriver !== $shipment->driver_id) {
            Audit::record('shipment.driver_changed', $shipment, [
                'driver' => ['old' => $this->driverName($beforeDriver), 'new' => $this->driverName($shipment->driver_id)],
            ], $actor);
        }
    }

    /**
     * Valores auditables: tipo con su etiqueta, farmacia y centro por su nombre y las líneas (solo para saber si cambian;
     * se guardan sin valor). Las líneas se comparan sin id: syncItems crea filas nuevas para las que llegan sin id.
     *
     * @return array<string, mixed>
     */
    private function auditValues(Shipment $shipment): array
    {
        return [
            'type' => Shipment::TYPE_LABELS[$shipment->type] ?? $shipment->type,
            'pharmacy' => Pharmacy::withTrashed()->whereKey($shipment->pharmacy_id)->value('name'),
            'center' => $shipment->center_id === null ? null : Center::withTrashed()->whereKey($shipment->center_id)->value('nombre_centro'),
            ...$shipment->only([
                'scheduled_at', 'num_packages', 'num_containers', 'container_serials', 'has_food_box', 'has_diapers',
                'other_products', 'documentation_included', 'has_room_cooler', 'room_cooler_serial',
                'has_cold_chain_cooler', 'cold_chain_cooler_serial', 'notes',
            ]),
            'items' => $shipment->items()->orderBy('position')->get()
                ->map(fn (ShipmentItem $item): array => $item->only(['name', 'national_code', 'quantity', 'batch', 'expiry_date', 'requires_cold_chain', 'notes']))
                ->all(),
        ];
    }

    private function driverName(?int $driverId): ?string
    {
        if ($driverId === null) {
            return null;
        }

        $driver = User::withTrashed()->inCurrentTenant()->whereKey($driverId)->first();

        return $driver instanceof User ? Audit::personName($driver) : null;
    }
```

- [ ] **Step 4: `ShipmentWorkflow`**

En `api/app/Services/Shipments/ShipmentWorkflow.php`, añadir `use App\Services\Audit\Audit;` y, al principio de la clase:

```php
    /** Evento de auditoría de cada acción (hito 6C, §3.3). */
    public const EVENTS = [
        'publish' => 'shipment.published',
        'depart' => 'shipment.departed',
        'deliver' => 'shipment.delivered',
        'fail' => 'shipment.failed',
        'return' => 'shipment.returned',
        'cancel' => 'shipment.cancelled',
    ];
```

En `transition()`, sustituir

```php
            $locked->save();
            ShipmentStatusHistory::record($locked, $from, $to, $actor, $reason);
```

por

```php
            $locked->save();
            ShipmentStatusHistory::record($locked, $from, $to, $actor, $reason);
            // El motivo no se audita (queda en el historial del albarán).
            Audit::record(self::EVENTS[$action], $locked, [
                'status' => ['old' => Shipment::STATUS_LABELS[$from], 'new' => Shipment::STATUS_LABELS[$to]],
            ], $actor);
```

- [ ] **Step 5: Ejecutar las pruebas y comprobar que pasan**

Run: `./vendor/bin/pest tests/Feature/Audit tests/Feature/Shipments tests/Feature/Notifications`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Services/Shipments/ShipmentService.php app/Services/Shipments/ShipmentWorkflow.php tests/Feature/Audit/ShipmentAuditTest.php
git commit -m "$(cat <<'MSG'
feat(api): auditoría de albaranes y de sus transiciones

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 7: Auditoría de incidencias

**Files:**
- Modify: `api/app/Services/Incidents/IncidentService.php`
- Modify: `api/app/Services/Incidents/IncidentWorkflow.php` (`transition`)
- Test: `api/tests/Feature/Audit/IncidentAuditTest.php`

**Interfaces:**
- Consumes: `Audit::record()`, `AuditDiff::between()`, `Incident::STATUS_LABELS`, `incidentScenario()`.
- Produces:
  - `IncidentService::AUDITED_FIELDS = ['title', 'incident_date']`, `IncidentService::REDACTED_FIELDS = ['description']`;
  - `IncidentWorkflow::EVENTS` (acción → evento);
  - eventos `incident.created|updated|started|resolved|reopened|deleted`.

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Audit/IncidentAuditTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Services\Incidents\IncidentService;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

it('registra el ciclo de vida de una incidencia sin la descripción ni las notas, y no los comentarios', function () {
    $s = incidentScenario();
    Sanctum::actingAs($s['owner']);
    $today = now('Europe/Madrid')->toDateString();

    $created = $this->postJson('/api/incidents', [
        'center_id' => $s['center']->id,
        'incident_date' => $today,
        'title' => 'Nevera sin frío',
        'description' => '<p>La nevera no enfría.</p>',
    ])->assertCreated();
    $id = $created->json('data.id');
    $edit = ['incident_date' => $today, 'title' => 'Nevera de la planta 2 sin frío', 'description' => '<p>Sigue sin enfriar desde ayer.</p>'];

    $this->putJson("/api/incidents/{$id}", $edit)->assertOk();
    $this->putJson("/api/incidents/{$id}", $edit)->assertOk();
    $this->postJson("/api/incidents/{$id}/comments", ['body' => '<p>Avisado el técnico</p>'])->assertSuccessful();
    $this->postJson("/api/incidents/{$id}/start")->assertOk();
    $this->postJson("/api/incidents/{$id}/resolve", ['resolution_notes' => '<p>Cambiado el termostato</p>'])->assertOk();
    $this->postJson("/api/incidents/{$id}/reopen")->assertOk();
    $this->deleteJson("/api/incidents/{$id}")->assertNoContent();

    $logs = auditEntries($s['tenant']);
    $rows = array_map(fn (AuditLog $log): array => [$log->event, $log->changes], $logs);

    expect($rows)->toBe([
        ['incident.created', null],
        ['incident.updated', [
            'title' => ['old' => 'Nevera sin frío', 'new' => 'Nevera de la planta 2 sin frío'],
            'description' => ['redacted' => true],
        ]],
        ['incident.started', ['status' => ['old' => 'Abierta', 'new' => 'En curso']]],
        ['incident.resolved', ['status' => ['old' => 'En curso', 'new' => 'Resuelta'], 'resolution_notes' => ['redacted' => true]]],
        ['incident.reopened', ['status' => ['old' => 'Resuelta', 'new' => 'Abierta']]],
        ['incident.deleted', null],
    ]);

    foreach ($logs as $log) {
        expect([$log->actor_id, $log->subject_id, $log->subject_label])->toBe([$s['owner']->id, $id, $created->json('data.code')]);
    }

    expect((string) json_encode(array_map(fn (AuditLog $log): mixed => $log->changes, $logs)))
        ->not->toContain('enfría')->not->toContain('enfriar')->not->toContain('termostato')->not->toContain('técnico');
});

it('los campos auditados de incidencias tienen etiqueta', function () {
    foreach ([...IncidentService::AUDITED_FIELDS, ...IncidentService::REDACTED_FIELDS, 'status', 'resolution_notes'] as $field) {
        expect(config('gesfar.audit.fields.incident.'.$field))->toBeString("Falta la etiqueta de {$field}");
    }
});
```

- [ ] **Step 2: Ejecutar la prueba y comprobar que falla**

Run: `./vendor/bin/pest tests/Feature/Audit/IncidentAuditTest.php`
Expected: FAIL (no hay registros de incidencias; `IncidentService::AUDITED_FIELDS` no existe).

- [ ] **Step 3: `IncidentService`**

En `api/app/Services/Incidents/IncidentService.php`, añadir a los `use`:

```php
use App\Services\Audit\Audit;
use App\Support\Audit\AuditDiff;
```

Añadir después de `public const CENTER_GONE = ...;`:

```php
    /** Campos de la incidencia que se auditan con su valor (hito 6C, §3.2). */
    public const AUDITED_FIELDS = ['title', 'incident_date'];

    /** La descripción (cifrada) se marca cambiada sin valor. */
    public const REDACTED_FIELDS = ['description'];
```

En `create()`, sustituir

```php
                $mentioned = $this->mentions->sync($incident, null, $attributes['description'], 'description');
                $this->notifier->notify($incident, IncidentNotifier::CREATED, $actor, $mentioned);
```

por

```php
                $mentioned = $this->mentions->sync($incident, null, $attributes['description'], 'description');
                Audit::record('incident.created', $incident, [], $actor);
                $this->notifier->notify($incident, IncidentNotifier::CREATED, $actor, $mentioned);
```

En `update()`, sustituir

```php
            $locked->fill($attributes)->forceFill(['updated_by' => $actor->id])->save();
            $mentioned = $this->mentions->sync($locked, null, $attributes['description'], 'description');
```

por

```php
            $before = self::auditValues($locked);
            $locked->fill($attributes)->forceFill(['updated_by' => $actor->id])->save();
            $changes = AuditDiff::between($before, self::auditValues($locked), self::AUDITED_FIELDS, self::REDACTED_FIELDS);

            if ($changes !== []) {
                Audit::record('incident.updated', $locked, $changes, $actor);
            }

            $mentioned = $this->mentions->sync($locked, null, $attributes['description'], 'description');
```

En `delete()`, sustituir

```php
            $locked->delete();
            File::query()->whereKey($files->modelKeys())->delete();
```

por

```php
            $locked->delete();
            File::query()->whereKey($files->modelKeys())->delete();
            Audit::record('incident.deleted', $locked);
```

Añadir antes de `assertCenter()`:

```php
    /**
     * @return array{title: string, incident_date: string, description: string}
     */
    private static function auditValues(Incident $incident): array
    {
        return [
            'title' => $incident->title,
            'incident_date' => $incident->incident_date->toDateString(),
            'description' => $incident->description,
        ];
    }
```

- [ ] **Step 4: `IncidentWorkflow`**

En `api/app/Services/Incidents/IncidentWorkflow.php`, añadir `use App\Services\Audit\Audit;` y, junto a `NOTICES`:

```php
    /** Evento de auditoría de cada transición (hito 6C, §3.3). */
    public const EVENTS = [
        'start' => 'incident.started',
        'resolve' => 'incident.resolved',
        'reopen' => 'incident.reopened',
    ];
```

En `transition()`, sustituir

```php
            $this->notifier->notify($locked, self::NOTICES[$action], $actor);
```

por

```php
            $changes = ['status' => ['old' => Incident::STATUS_LABELS[$from], 'new' => Incident::STATUS_LABELS[$to]]];

            if ($action === 'resolve') {
                $changes['resolution_notes'] = ['redacted' => true];
            }

            Audit::record(self::EVENTS[$action], $locked, $changes, $actor);
            $this->notifier->notify($locked, self::NOTICES[$action], $actor);
```

- [ ] **Step 5: Ejecutar las pruebas y comprobar que pasan**

Run: `./vendor/bin/pest tests/Feature/Audit tests/Feature/Incidents`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Services/Incidents/IncidentService.php app/Services/Incidents/IncidentWorkflow.php tests/Feature/Audit/IncidentAuditTest.php
git commit -m "$(cat <<'MSG'
feat(api): auditoría de incidencias

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 8: Logins y contraseñas

**Files:**
- Modify: `api/app/Http/Controllers/Auth/AuthController.php` (`login`)
- Modify: `api/app/Http/Controllers/Auth/PasswordController.php` (`reset`)
- Modify: `api/app/Http/Controllers/ProfileController.php` (`updatePassword`)
- Test: `api/tests/Feature/Audit/AccessAuditTest.php`

**Interfaces:**
- Consumes: `Audit::recordForUserTenant()`, `Audit::record()`, `Audit::UNKNOWN_ACTOR`, `AccountAccess::assertCanAccess()`.
- Produces: eventos `auth.login`, `auth.login_failed` y `user.password_changed`.

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Audit/AccessAuditTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Laravel\Sanctum\Sanctum;

/**
 * @return array{0: Tenant, 1: User}
 */
function auditLoginOwner(): array
{
    $tenant = makeTenant(['name' => 'Farmacia Centro']);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: [
        'name' => 'Olga', 'last_name' => 'Pérez', 'email' => 'owner@farmacia.com', 'password' => 'secreto123',
    ]);

    return [$tenant, $owner];
}

it('un login correcto registra auth.login con el usuario como autor y ficha', function () {
    [$tenant, $owner] = auditLoginOwner();

    $this->postJson('/api/auth/login', ['email' => '  OWNER@Farmacia.com ', 'password' => 'secreto123'])->assertOk();

    $logs = auditEntries($tenant);

    expect($logs)->toHaveCount(1)
        ->and([$logs[0]->event, $logs[0]->actor_id, $logs[0]->actor_name, $logs[0]->subject_type, $logs[0]->subject_id, $logs[0]->subject_label, $logs[0]->ip])
        ->toBe(['auth.login', $owner->id, 'Olga Pérez', 'auth', $owner->id, 'Olga Pérez', '127.0.0.1']);
});

it('una contraseña incorrecta registra auth.login_failed sin autor y la respuesta no cambia', function () {
    [$tenant, $owner] = auditLoginOwner();

    $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'mala'])
        ->assertStatus(401)->assertExactJson(['message' => 'Email o contraseña incorrectos.', 'code' => 'INVALID_CREDENTIALS']);

    $logs = auditEntries($tenant);

    expect($logs)->toHaveCount(1)
        ->and([$logs[0]->event, $logs[0]->actor_id, $logs[0]->actor_name, $logs[0]->subject_id, $logs[0]->changes])
        ->toBe(['auth.login_failed', null, 'Desconocido', $owner->id, null])
        ->and((string) json_encode($logs[0]->toArray()))->not->toContain('mala');
});

it('una cuenta desactivada o un cliente suspendido registran el fallo y conservan su 403', function () {
    [$tenant, $owner] = auditLoginOwner();
    $owner->forceFill(['active' => false])->save();

    $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'secreto123'])
        ->assertStatus(403)->assertJsonPath('code', 'USER_DISABLED');

    $owner->forceFill(['active' => true])->save();
    $tenant->forceFill(['status' => 'suspended'])->save();

    $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'secreto123'])
        ->assertStatus(403)->assertJsonPath('code', 'TENANT_SUSPENDED');

    expect(array_map(fn ($log): string => $log->event, auditEntries($tenant)))->toBe(['auth.login_failed', 'auth.login_failed']);
});

it('un email inexistente, un Super-administrador o un usuario borrado no registran nada', function () {
    [$tenant] = auditLoginOwner();
    User::factory()->superadmin()->create(['email' => 'admin@gesfar.es', 'password' => 'secreto123']);
    $gone = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['email' => 'gone@farmacia.com', 'password' => 'secreto123']);
    inTenant($tenant, fn () => $gone->delete());

    $this->postJson('/api/auth/login', ['email' => 'nadie@farmacia.com', 'password' => 'mala'])->assertStatus(401);
    $this->postJson('/api/auth/login', ['email' => 'admin@gesfar.es', 'password' => 'mala'])->assertStatus(401);
    $this->postJson('/api/auth/login', ['email' => 'admin@gesfar.es', 'password' => 'secreto123'])->assertOk();
    $this->postJson('/api/auth/login', ['email' => 'gone@farmacia.com', 'password' => 'secreto123'])->assertStatus(401);

    expect(DB::table('audit_logs')->count())->toBe(0);
});

it('restablecer o crear la contraseña desde un enlace registra user.password_changed', function () {
    [$tenant, $owner] = auditLoginOwner();
    $reset = Password::broker('users')->createToken($owner);

    $this->postJson('/api/auth/reset-password', [
        'token' => $reset, 'email' => 'owner@farmacia.com', 'password' => 'NuevaClave123', 'password_confirmation' => 'NuevaClave123', 'type' => 'reset',
    ])->assertOk();

    $invited = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['name' => 'Luis', 'last_name' => 'Gil', 'email' => 'luis@farmacia.com', 'password_set_at' => null]);
    $set = Password::broker('new_users')->createToken($invited);

    $this->postJson('/api/auth/reset-password', [
        'token' => $set, 'email' => 'luis@farmacia.com', 'password' => 'Clave12345', 'password_confirmation' => 'Clave12345', 'type' => 'set',
    ])->assertOk();

    $logs = auditEntries($tenant, 'user.password_changed');

    expect(array_map(fn ($log): array => [$log->actor_id, $log->subject_id, $log->subject_label, $log->changes], $logs))->toBe([
        [$owner->id, $owner->id, 'Olga Pérez', null],
        [$invited->id, $invited->id, 'Luis Gil', null],
    ]);
});

it('cambiar la contraseña en el perfil registra user.password_changed', function () {
    [$tenant, $owner] = auditLoginOwner();
    Sanctum::actingAs($owner);

    $this->putJson('/api/me/password', ['current_password' => 'secreto123', 'password' => 'NuevaClave123', 'password_confirmation' => 'NuevaClave123'])
        ->assertOk();

    $logs = auditEntries($tenant);

    expect(array_map(fn ($log): array => [$log->event, $log->actor_id, $log->subject_id, $log->changes], $logs))
        ->toBe([['user.password_changed', $owner->id, $owner->id, null]]);
});
```

- [ ] **Step 2: Ejecutar la prueba y comprobar que falla**

Run: `./vendor/bin/pest tests/Feature/Audit/AccessAuditTest.php`
Expected: FAIL (no hay registros de acceso ni de contraseñas; «un email inexistente…» ya pasa y debe seguir pasando).

- [ ] **Step 3: `AuthController::login`**

En `api/app/Http/Controllers/Auth/AuthController.php`, añadir `use App\Services\Audit\Audit;` y sustituir el método `login()` por:

```php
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

        $token = $user->createToken($this->deviceName($request))->plainTextToken;
        $user->forceFill(['last_login_at' => now()])->save();
        Audit::recordForUserTenant('auth.login', $user, $user);

        return response()->json(['data' => ['token' => $token] + $this->payload->for($user)]);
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
```

- [ ] **Step 4: `PasswordController::reset`**

En `api/app/Http/Controllers/Auth/PasswordController.php`, añadir a los `use`:

```php
use App\Services\Audit\Audit;
use Illuminate\Support\Facades\DB;
```

Sustituir el *callback* de `reset()`:

```php
            function (User $user, string $password): void {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'password_set_at' => now(),
                    'remember_token' => Str::random(60),
                ])->save();
                $user->tokens()->delete();
            },
```

por

```php
            function (User $user, string $password): void {
                DB::transaction(function () use ($user, $password): void {
                    $user->forceFill([
                        'password' => Hash::make($password),
                        'password_set_at' => now(),
                        'remember_token' => Str::random(60),
                    ])->save();
                    $user->tokens()->delete();
                    // Restablecer o crear la contraseña desde el enlace: sin valores, el propio usuario como autor.
                    Audit::recordForUserTenant('user.password_changed', $user, $user);
                });
            },
```

- [ ] **Step 5: `ProfileController::updatePassword`**

En `api/app/Http/Controllers/ProfileController.php` (ya importa `DB` desde la tarea 4), añadir `use App\Services\Audit\Audit;` y sustituir el método `updatePassword()` por:

```php
    public function updatePassword(UpdatePasswordRequest $request): JsonResponse
    {
        $user = $this->actor($request);

        DB::transaction(function () use ($user, $request): void {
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
            Audit::record('user.password_changed', $user, [], $user);
        });

        return response()->json(['data' => ['message' => 'Contraseña actualizada. Se han cerrado tus otras sesiones.']]);
    }
```

- [ ] **Step 6: Ejecutar las pruebas y comprobar que pasan**

Run: `./vendor/bin/pest tests/Feature/Audit tests/Feature/Auth tests/Feature/Profile`
Expected: PASS (las pruebas de login y contraseñas existentes siguen en verde).

- [ ] **Step 7: Commit**

```bash
git add app/Http/Controllers/Auth/AuthController.php app/Http/Controllers/Auth/PasswordController.php app/Http/Controllers/ProfileController.php tests/Feature/Audit/AccessAuditTest.php
git commit -m "$(cat <<'MSG'
feat(api): auditoría de logins y cambios de contraseña

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 9: Consulta (`GET /audit-logs` y `GET /audit-logs/actors`)

**Files:**
- Create: `api/app/Http/Controllers/AuditLogController.php`
- Create: `api/app/Http/Resources/AuditLogResource.php`
- Modify: `api/routes/api.php`
- Test: `api/tests/Feature/Audit/AuditLogApiTest.php` (y `tests/Feature/Security/RouteAuditTest.php` sin cambios, que debe seguir en verde)

**Interfaces:**
- Consumes: `AuditLog`, `AuditLog::eventLabel()`, `AuditLog::SUBJECT_TYPES`, `ListQuery`, `ApiResponse::paginated()`, `makeAuditLog()`, `assertTenantIsolation()`.
- Produces:
  - `GET /api/audit-logs` → `{data: Registro[], meta}` (forma en «Contrato para la web»);
  - `GET /api/audit-logs/actors` → `{data: [{id, name, deleted}]}`;
  - `App\Http\Resources\AuditLogResource::presentChanges(string $subjectType, array $changes): list<array<string, mixed>>`.

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Audit/AuditLogApiTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\Audit;
use App\Support\Permissions\BaseRole;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/**
 * @return array{tenant: Tenant, owner: User, pharmacist: User}
 */
function auditApiScenario(): array
{
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Pérez']);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['name' => 'Luis', 'last_name' => 'Gil']);

    return compact('tenant', 'owner', 'pharmacist');
}

/**
 * @return list<int>
 */
function auditApiIds(TestResponse $response): array
{
    return array_map('intval', (array) $response->assertOk()->json('data.*.id'));
}

/**
 * Tres registros: L1 del Titular a las 00:30 del 13 en Madrid, L2 del farmacéutico a las 23:30 del 12 en Madrid y L3 de
 * la invitación pública del día 10.
 *
 * @param  array{tenant: Tenant, owner: User, pharmacist: User}  $s
 * @return array{0: int, 1: int, 2: int}
 */
function auditApiLogs(array $s): array
{
    $l3 = makeAuditLog($s['tenant'], [
        'actor_name' => 'Invitación pública', 'event' => 'center.created', 'subject_type' => 'center', 'subject_id' => 9,
        'subject_label' => 'Residencia 100% Olivos',
    ], Carbon::parse('2026-10-10 10:00:00', 'UTC'));
    $l2 = makeAuditLog($s['tenant'], [
        'actor_id' => $s['pharmacist']->id, 'actor_name' => 'Luis Gil', 'event' => 'user.updated', 'subject_type' => 'user',
        'subject_id' => 5, 'subject_label' => 'Ana Ruiz',
    ], Carbon::parse('2026-10-12 21:30:00', 'UTC'));
    $l1 = makeAuditLog($s['tenant'], [
        'actor_id' => $s['owner']->id, 'actor_name' => 'Olga Pérez',
    ], Carbon::parse('2026-10-12 22:30:00', 'UTC'));

    return [$l1->id, $l2->id, $l3->id];
}

it('solo quien tiene audit.view consulta el registro y sus autores', function () {
    $s = auditApiScenario();

    Sanctum::actingAs($s['pharmacist']);
    $this->getJson('/api/audit-logs')->assertForbidden();
    $this->getJson('/api/audit-logs/actors')->assertForbidden();

    Sanctum::actingAs($s['owner']);
    $this->getJson('/api/audit-logs')->assertOk();
    $this->getJson('/api/audit-logs/actors')->assertOk();
});

it('las dos rutas están en el grupo tenant y declaran can:audit.view', function () {
    foreach (['api/audit-logs', 'api/audit-logs/actors'] as $uri) {
        $route = collect(Route::getRoutes()->getRoutes())->first(fn (RouteDefinition $r): bool => $r->uri() === $uri && in_array('GET', $r->methods(), true));

        expect($route)->toBeInstanceOf(RouteDefinition::class)
            ->and($route->gatherMiddleware())->toContain('tenant', 'can:audit.view');
    }
});

it('presenta cada registro con su etiqueta, autor, ficha y cambios, del más nuevo al más antiguo', function () {
    $this->travelTo(Carbon::parse('2026-10-13 09:00:00', 'UTC'));
    $s = auditApiScenario();
    $pharmacy = inTenant($s['tenant'], fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    inTenant($s['tenant'], function () use ($s, $pharmacy): void {
        Audit::record('pharmacy.updated', $pharmacy, ['city' => ['old' => 'Valencia', 'new' => 'Alicante'], 'iban' => ['redacted' => true]], $s['owner']);
        Audit::record('user.pharmacies_changed', $s['pharmacist'], ['pharmacies' => ['added' => ['Farmacia Norte'], 'removed' => []]], $s['owner']);
    });
    $public = makeAuditLog($s['tenant'], ['actor_name' => 'Invitación pública', 'event' => 'center.created', 'subject_type' => 'center', 'subject_id' => 4, 'subject_label' => 'Residencia Los Olivos']);
    Sanctum::actingAs($s['owner']);

    $response = $this->getJson('/api/audit-logs')->assertOk()
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('data.0.id', $public->id)
        ->assertJsonPath('data.0.actor', ['id' => null, 'name' => 'Invitación pública'])
        ->assertJsonPath('data.0.changes', []);

    expect($response->json('data.1'))->toMatchArray([
        'event' => 'user.pharmacies_changed',
        'event_label' => 'Farmacias del usuario cambiadas',
        'subject' => ['type' => 'user', 'id' => $s['pharmacist']->id, 'label' => 'Luis Gil'],
        'changes' => [['field' => 'pharmacies', 'label' => 'Farmacias', 'added' => ['Farmacia Norte'], 'removed' => []]],
    ])
        ->and($response->json('data.2'))->toBe([
            'id' => $response->json('data.2.id'),
            'event' => 'pharmacy.updated',
            'event_label' => 'Farmacia editada',
            'actor' => ['id' => $s['owner']->id, 'name' => 'Olga Pérez'],
            'subject' => ['type' => 'pharmacy', 'id' => $pharmacy->id, 'label' => 'Farmacia Norte'],
            'changes' => [
                ['field' => 'city', 'label' => 'Ciudad', 'old' => 'Valencia', 'new' => 'Alicante'],
                ['field' => 'iban', 'label' => 'IBAN', 'redacted' => true],
            ],
            'ip' => '127.0.0.1',
            'created_at' => '2026-10-13T09:00:00+00:00',
        ]);
});

it('filtra por autor, tipo y ficha, evento, fechas en display_timezone y búsqueda', function () {
    $s = auditApiScenario();
    [$l1, $l2, $l3] = auditApiLogs($s);
    Sanctum::actingAs($s['owner']);
    $ids = fn (string $query): array => auditApiIds($this->getJson('/api/audit-logs?'.$query));

    expect($ids(''))->toBe([$l1, $l2, $l3])
        ->and($ids('filter[actor_id]='.$s['owner']->id))->toBe([$l1])
        ->and($ids('filter[subject_type]=user'))->toBe([$l2])
        ->and($ids('filter[subject_type]=user&filter[subject_id]=5'))->toBe([$l2])
        ->and($ids('filter[subject_type]=user&filter[subject_id]=6'))->toBe([])
        ->and($ids('filter[event]=center.created'))->toBe([$l3])
        ->and($ids('filter[from]=2026-10-13'))->toBe([$l1])
        ->and($ids('filter[to]=2026-10-12'))->toBe([$l2, $l3])
        ->and($ids('filter[from]=2026-10-11&filter[to]=2026-10-12'))->toBe([$l2])
        ->and($ids('search=olivos'))->toBe([$l3])
        ->and($ids('search=Luis'))->toBe([$l2])
        ->and($ids('search=_'))->toBe([])
        ->and($ids('per_page=1'))->toBe([$l1]);
});

it('ignora los parámetros malformados y solo un tipo de ficha desconocido responde 422', function () {
    $s = auditApiScenario();
    [$l1, $l2, $l3] = auditApiLogs($s);
    Sanctum::actingAs($s['owner']);
    $all = [$l1, $l2, $l3];

    foreach ([
        'filter[actor_id]=abc', 'filter[subject_id]=5', 'filter[from]=2026-13-45', 'filter[to]=ayer',
        'filter[subject_type][]=user', 'search[]=x', 'sort=actor_name', 'filter=texto',
    ] as $query) {
        expect(auditApiIds($this->getJson('/api/audit-logs?'.$query)))->toBe($all, "Con {$query}");
    }

    $this->getJson('/api/audit-logs?filter[subject_type]=planeta')->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonPath('errors', ['filter.subject_type' => ['El tipo de ficha no es válido.']]);
});

it('los autores son los usuarios del cliente que aparecen en el registro, también los borrados, por nombre', function () {
    $s = auditApiScenario();
    $ana = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['name' => 'Bea', 'last_name' => 'Mora']);
    foreach ([$s['owner'], $s['pharmacist'], $ana, $s['owner']] as $actor) {
        makeAuditLog($s['tenant'], ['actor_id' => $actor->id, 'actor_name' => Audit::personName($actor)]);
    }
    makeAuditLog($s['tenant'], ['actor_name' => 'Invitación pública']);
    inTenant($s['tenant'], fn () => $ana->delete());
    $other = makeTenant();
    $outsider = makeTenantUser($other, role: BaseRole::OWNER, attributes: ['name' => 'Aitor', 'last_name' => 'Ajeno']);
    makeAuditLog($other, ['actor_id' => $outsider->id, 'actor_name' => 'Aitor Ajeno']);
    Sanctum::actingAs($s['owner']);

    $this->getJson('/api/audit-logs/actors')->assertOk()->assertExactJson(['data' => [
        ['id' => $ana->id, 'name' => 'Ana Ruiz', 'deleted' => true],
        ['id' => $s['pharmacist']->id, 'name' => 'Luis Gil', 'deleted' => false],
        ['id' => $s['owner']->id, 'name' => 'Olga Pérez', 'deleted' => false],
    ]]);
});

it('un cliente no ve los registros ni los autores de otro', function () {
    $victim = auditApiScenario();
    $log = makeAuditLog($victim['tenant'], ['actor_id' => $victim['owner']->id]);
    $intruderTenant = makeTenant();
    $intruder = makeTenantUser($intruderTenant, role: BaseRole::OWNER);
    makeAuditLog($intruderTenant);

    assertTenantIsolation($this, $intruder, $log->id, ['list' => '/api/audit-logs']);

    expect(auditApiIds($this->getJson('/api/audit-logs?filter[actor_id]='.$victim['owner']->id)))->toBe([])
        ->and(auditApiIds($this->getJson('/api/audit-logs?filter[subject_type]=pharmacy&filter[subject_id]=1')))->not->toContain($log->id);
    $this->getJson('/api/audit-logs/actors')->assertOk()->assertExactJson(['data' => []]);
});
```

- [ ] **Step 2: Ejecutar la prueba y comprobar que falla**

Run: `./vendor/bin/pest tests/Feature/Audit/AuditLogApiTest.php`
Expected: FAIL (404 en `/api/audit-logs`: la ruta no existe).

- [ ] **Step 3: Resource**

Crear `api/app/Http/Resources/AuditLogResource.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Registro de auditoría (hito 6C, §3.4). `actor` es siempre un objeto: sin usuario, id null y el nombre guardado
 * («Invitación pública», «Desconocido»).
 *
 * @mixin AuditLog
 */
class AuditLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event' => $this->event,
            'event_label' => AuditLog::eventLabel($this->event),
            'actor' => ['id' => $this->actor_id, 'name' => $this->actor_name],
            'subject' => ['type' => $this->subject_type, 'id' => $this->subject_id, 'label' => $this->subject_label],
            'changes' => self::presentChanges($this->subject_type, $this->changes ?? []),
            'ip' => $this->ip,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * De {campo: {...}} a una lista con la etiqueta del campo (config/gesfar/audit.php, fields): {field, label, old, new},
     * {field, label, redacted: true} o {field, label, added, removed}.
     *
     * @param  array<array-key, mixed>  $changes
     * @return list<array<string, mixed>>
     */
    public static function presentChanges(string $subjectType, array $changes): array
    {
        $labels = (array) config('gesfar.audit.fields.'.$subjectType, []);
        $rows = [];

        foreach ($changes as $field => $change) {
            $field = (string) $field;
            $change = is_array($change) ? $change : [];
            $label = $labels[$field] ?? null;
            $row = ['field' => $field, 'label' => is_string($label) ? $label : $field];

            $rows[] = match (true) {
                ($change['redacted'] ?? false) === true => [...$row, 'redacted' => true],
                array_key_exists('added', $change) => [...$row, 'added' => $change['added'], 'removed' => $change['removed'] ?? []],
                default => [...$row, 'old' => $change['old'] ?? null, 'new' => $change['new'] ?? null],
            };
        }

        return $rows;
    }
}
```

- [ ] **Step 4: Controlador**

Crear `api/app/Http/Controllers/AuditLogController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Resources\AuditLogResource;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Audit\Audit;
use App\Support\Api\ApiResponse;
use App\Support\Api\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Consulta del registro de auditoría (hito 6C, §3.4). Con audit.view se ve todo el cliente, sin filtro de visibilidad.
 * Sin endpoints de escritura.
 */
class AuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $type = ListQuery::filter($request, 'subject_type');

        if ($type !== null && ! in_array($type, AuditLog::SUBJECT_TYPES, true)) {
            throw ValidationException::withMessages(['filter.subject_type' => ['El tipo de ficha no es válido.']]);
        }

        $actorId = self::integer(ListQuery::filter($request, 'actor_id'));
        $subjectId = self::integer(ListQuery::filter($request, 'subject_id'));
        $event = ListQuery::filter($request, 'event');
        $from = self::day(ListQuery::filter($request, 'from'));
        $to = self::day(ListQuery::filter($request, 'to'));
        $search = ListQuery::stringParam($request, 'search');

        $query = AuditLog::query()
            ->when($actorId !== null, fn (Builder $q) => $q->where('actor_id', $actorId))
            ->when($type !== null, fn (Builder $q) => $q->where('subject_type', $type))
            // El id de ficha solo tiene sentido con su tipo.
            ->when($type !== null && $subjectId !== null, fn (Builder $q) => $q->where('subject_id', $subjectId))
            ->when($event !== null, fn (Builder $q) => $q->where('event', $event))
            ->when($from !== null, fn (Builder $q) => $q->where('created_at', '>=', $from?->copy()->utc()))
            ->when($to !== null, fn (Builder $q) => $q->where('created_at', '<', $to?->copy()->addDay()->utc()))
            ->when($search !== null, function (Builder $q) use ($search): void {
                $term = ListQuery::like((string) $search);
                $q->where(fn (Builder $w) => $w->where('subject_label', 'like', $term)->orWhere('actor_name', 'like', $term));
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        return ApiResponse::paginated($query->paginate(ListQuery::perPage($request)), AuditLogResource::class);
    }

    /**
     * Usuarios del cliente que aparecen como autor (también los borrados), para el filtro de la web.
     */
    public function actors(): JsonResponse
    {
        $ids = AuditLog::query()->whereNotNull('actor_id')->distinct()->pluck('actor_id');

        $users = User::withTrashed()->inCurrentTenant()->whereKey($ids)
            ->orderBy('name')->orderBy('last_name')->orderBy('id')
            ->get();

        return response()->json(['data' => $users->map(fn (User $user): array => [
            'id' => $user->id,
            'name' => Audit::personName($user),
            'deleted' => $user->trashed(),
        ])->values()->all()]);
    }

    private static function integer(?string $value): ?int
    {
        return $value !== null && ctype_digit($value) ? (int) $value : null;
    }

    /**
     * Medianoche del día YYYY-MM-DD en display_timezone, o null si no es una fecha válida (el filtro se ignora).
     */
    private static function day(?string $value): ?Carbon
    {
        if ($value === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return Carbon::parse($value, (string) config('gesfar.app.display_timezone'))->startOfDay();
    }
}
```

- [ ] **Step 5: Rutas**

En `api/routes/api.php`, añadir `use App\Http\Controllers\AuditLogController;` y, dentro del grupo `Route::middleware(['auth:sanctum', 'tenant'])`, después de la ruta `/incidents/{incident}/attachments`:

```php
    Route::get('/audit-logs', [AuditLogController::class, 'index'])->can('audit.view');
    Route::get('/audit-logs/actors', [AuditLogController::class, 'actors'])->can('audit.view');
```

- [ ] **Step 6: Ejecutar las pruebas y comprobar que pasan**

Run: `./vendor/bin/pest tests/Feature/Audit tests/Feature/Security`
Expected: PASS (`RouteAuditTest` incluido: las rutas nuevas exigen autenticación, van en `tenant` y declaran `can:`).

- [ ] **Step 7: Commit**

```bash
git add app/Http/Controllers/AuditLogController.php app/Http/Resources/AuditLogResource.php routes/api.php tests/Feature/Audit/AuditLogApiTest.php
git commit -m "$(cat <<'MSG'
feat(api): consulta del registro de auditoría y de sus autores

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 10: Limpieza a los 730 días y purga con el cliente

**Files:**
- Create: `api/app/Console/Commands/PruneAuditLogs.php`
- Modify: `api/routes/console.php`
- Create: `api/app/Services/Purge/AuditPurger.php`
- Modify: `api/app/Providers/AppServiceProvider.php` (tag `gesfar.purgers`)
- Modify: `api/tests/Feature/Billing/PurgeTenantsTest.php`
- Test: `api/tests/Feature/Audit/PruneAuditLogsTest.php`

**Interfaces:**
- Consumes: `AuditLog`, `TenantContext::runAs()`, `TenantDataPurger`, `makeAuditLog()`, `Audit::record()`.
- Produces: comando `gesfar:prune-audit` (programado a diario) y `App\Services\Purge\AuditPurger::purge(Tenant $tenant): void`, registrado justo antes de `CoreTenantPurger`.

- [ ] **Step 1: Escribir las pruebas que fallan**

Crear `api/tests/Feature/Audit/PruneAuditLogsTest.php`:

```php
<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

it('borra los registros de más de 730 días en todos los clientes y conserva el límite exacto', function () {
    $this->travelTo(Carbon::parse('2026-10-13 10:00:00', 'UTC'));
    $a = makeTenant();
    $b = makeTenant();
    makeAuditLog($a, [], now()->subDays(731));
    $limit = makeAuditLog($a, [], now()->subDays(730));
    $recent = makeAuditLog($a, [], now()->subDay());
    makeAuditLog($b, [], now()->subDays(800));
    $other = makeAuditLog($b);

    $this->artisan('gesfar:prune-audit')
        ->expectsOutputToContain('2 registros de auditoría borrados.')
        ->assertSuccessful();

    expect(DB::table('audit_logs')->orderBy('id')->pluck('id')->all())->toBe([$limit->id, $recent->id, $other->id]);
});

it('se programa a diario', function () {
    $this->artisan('schedule:list')
        ->expectsOutputToContain('gesfar:prune-audit')
        ->assertSuccessful();
});
```

En `api/tests/Feature/Billing/PurgeTenantsTest.php`, añadir a los `use`:

```php
use App\Services\Audit\Audit;
use App\Services\Purge\AuditPurger;
```

En `fullTenant()`, justo antes de `return $tenant;`, añadir:

```php
    // Auditoría (hito 6C): un registro del Titular.
    inTenant($tenant, fn () => Audit::record('pharmacy.created', $pharmacy, [], $owner));
```

En «borra todos los datos del cliente vencido y deja intactos los demás», añadir tras `->and($survivor('incident_mentions'))->toBe(1)`:

```php
        ->and($survivor('audit_logs'))->toBe(1)
```

Añadir al final del archivo:

```php
it('AuditPurger va justo antes de CoreTenantPurger', function () {
    $order = array_map(fn (object $purger): string => $purger::class, iterator_to_array(app()->tagged('gesfar.purgers'), false));
    $position = fn (string $class): int|false => array_search($class, $order, true);

    expect($position(AuditPurger::class))->toBeInt()
        ->and($position(AuditPurger::class))->toBe($position(CoreTenantPurger::class) - 1);
});
```

- [ ] **Step 2: Ejecutar las pruebas y comprobar que fallan**

Run: `./vendor/bin/pest tests/Feature/Audit/PruneAuditLogsTest.php tests/Feature/Billing/PurgeTenantsTest.php`
Expected: FAIL (el comando `gesfar:prune-audit` no existe; la purga choca con la FK restrict de `audit_logs.tenant_id` y `AuditPurger` no existe).

- [ ] **Step 3: Comando de limpieza y programación**

Crear `api/app/Console/Commands/PruneAuditLogs.php`:

```php
<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Throwable;

class PruneAuditLogs extends Command
{
    protected $signature = 'gesfar:prune-audit';

    protected $description = 'Borra los registros de auditoría más antiguos que el plazo de config/gesfar/audit.php';

    public function handle(TenantContext $context): int
    {
        $before = now()->subDays((int) config('gesfar.audit.retention_days'));
        $deleted = 0;
        $failed = 0;

        Tenant::query()->eachById(function (Tenant $tenant) use ($context, $before, &$deleted, &$failed): void {
            try {
                // Borrado con consulta: el modelo impide borrar registros uno a uno.
                $deleted += $context->runAs($tenant, fn (): int => (int) AuditLog::query()->where('created_at', '<', $before)->delete());
            } catch (Throwable $e) {
                report($e);
                $failed++;
                $this->error("Error al limpiar la auditoría del cliente {$tenant->id}: {$e->getMessage()}");
            }
        });

        $this->info("{$deleted} registros de auditoría borrados.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
```

En `api/routes/console.php`, añadir al final:

```php
Schedule::command('gesfar:prune-audit')->dailyAt('04:45')->timezone('Europe/Madrid')->withoutOverlapping()->onOneServer();
```

- [ ] **Step 4: Purgador y registro**

Crear `api/app/Services/Purge/AuditPurger.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Purge;

use App\Contracts\TenantDataPurger;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Registro de auditoría del cliente (hito 6C, §3.5). Va justo antes de CoreTenantPurger: audit_logs.tenant_id es FK
 * restrict hacia tenants y actor_id apunta a users. Borra con una consulta y no registra nada.
 */
final class AuditPurger implements TenantDataPurger
{
    public function purge(Tenant $tenant): void
    {
        DB::table('audit_logs')->where('tenant_id', $tenant->id)->delete();
    }
}
```

En `api/app/Providers/AppServiceProvider.php`, añadir `use App\Services\Purge\AuditPurger;` y sustituir la línea del tag por:

```php
        // AuditPurger, justo antes de CoreTenantPurger: audit_logs apunta a tenants y a users.
        $this->app->tag([ShipmentsPurger::class, IncidentsPurger::class, FilesPurger::class, CentersPurger::class, NotificationsPurger::class, AuditPurger::class, CoreTenantPurger::class], 'gesfar.purgers');
```

- [ ] **Step 5: Ejecutar las pruebas y comprobar que pasan**

Run: `./vendor/bin/pest tests/Feature/Audit tests/Feature/Billing/PurgeTenantsTest.php tests/Feature/Notifications/PruneNotificationsTest.php`
Expected: PASS (no queda ninguna fila con el `tenant_id` del cliente purgado, tampoco en `audit_logs`, y el otro cliente conserva la suya).

- [ ] **Step 6: Commit**

```bash
git add app/Console/Commands/PruneAuditLogs.php routes/console.php app/Services/Purge/AuditPurger.php app/Providers/AppServiceProvider.php tests/Feature/Audit/PruneAuditLogsTest.php tests/Feature/Billing/PurgeTenantsTest.php
git commit -m "$(cat <<'MSG'
feat(api): limpieza de la auditoría a los 730 días y purga con el cliente

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 11: CLAUDE.md y comprobaciones finales

**Files:**
- Modify: `CLAUDE.md` (raíz del repositorio)

**Interfaces:**
- Consumes: todo lo anterior.
- Produces: reglas del módulo para los planes 6C-2 y 6C-3 y para el resto del proyecto.

- [ ] **Step 1: Comando programado**

En `CLAUDE.md`, sustituir

```
php artisan schedule:work              # ejecuta gesfar:expire-trials, gesfar:billing-reminders, gesfar:purge-tenants y gesfar:prune-notifications en local
```

por

```
php artisan schedule:work              # ejecuta gesfar:expire-trials, gesfar:billing-reminders, gesfar:purge-tenants, gesfar:prune-notifications y gesfar:prune-audit en local
```

- [ ] **Step 2: Helpers de prueba**

En `CLAUDE.md`, sustituir

```
`makeIncidentComment($incidencia, $autor, $html, $atributos)` (entrada de la línea de tiempo sin menciones ni avisos). El aislamiento
```

por

```
`makeIncidentComment($incidencia, $autor, $html, $atributos)` (entrada de la línea de tiempo sin menciones ni avisos), `makeAuditLog($tenant, $atributos, $creado)` (registro de auditoría ya guardado) y `auditEntries($tenant, $evento)` (registros del cliente por orden de creación). El aislamiento
```

- [ ] **Step 3: Reglas del módulo**

En `CLAUDE.md`, justo después de la línea que empieza por `- Adjuntos de incidencias:` (la última de «Reglas de arquitectura»), añadir:

```markdown
- **Auditoría (hito 6C-1):** especificación `docs/superpowers/specs/2026-10-13-gesfar-hito6c-panel-auditoria-design.md` (§3). Tabla `audit_logs` (modelo `AuditLog`, `BelongsToTenant`, inmutable: guardar o borrar una instancia lanza `LogicException`; la limpieza y la purga borran con consultas). Se registra solo con `App\Services\Audit\Audit::record($evento, $ficha, $cambios, $autor)` **dentro de la transacción** de la acción (si se deshace, no queda registro) y siempre con `AuditLog::create`. El tipo de ficha es el prefijo del evento y todo evento necesita su etiqueta en `config/gesfar/audit.php` (`events`; si no, `LogicException`). Sin autor ni sesión queda «Invitación pública»; el login fallido pasa `actorName: Audit::UNKNOWN_ACTOR`; las rutas sin cliente en el contexto (login, restablecer contraseña) usan `Audit::recordForUserTenant()` y no auditan al Super-administrador.
- Cambios auditados: `App\Support\Audit\AuditDiff::between($antes, $después, AUDITED_FIELDS, REDACTED_FIELDS)` (`{old, new}` o `{redacted: true}`, solo lo que cambia; sin cambios auditables no se registra) y `AuditDiff::lists()` para listas de nombres (`{added, removed}`). Los valores se pasan ya legibles (nombres en vez de ids, etiquetas en vez de *slugs*, fechas ISO UTC). Cada servicio declara sus constantes (`PharmacyService`, `UserService`, `CenterService::REDACTED_FIELDS` sobre `CenterFields`, `ShipmentService`, `IncidentService`) y sus etiquetas van en `config/gesfar/audit.php` (`fields`); las pruebas de `tests/Feature/Audit` exigen que cubran las columnas editables y que tengan etiqueta. Columna nueva en un módulo auditado: decidir si va con valor o sin él. Nunca se auditan contraseñas, tokens, firmas, contenido de archivos, comentarios, adjuntos, fotos, temperaturas ni motivos libres.
- Consulta: `GET /audit-logs` y `GET /audit-logs/actors` con `can:audit.view` (todo el cliente, sin filtro de visibilidad; orden fijo `-created_at`; `filter[subject_type]` desconocido → 422 en `filter.subject_type`). `gesfar:prune-audit` diario (`retention_days` 730) y `AuditPurger` justo antes de `CoreTenantPurger` en `gesfar.purgers`.
```

- [ ] **Step 4: Formato, estilo, análisis y pruebas completas**

Run: `composer format`
Expected: Pint termina sin errores (puede reformatear archivos de este hito).

Run: `composer lint`
Expected: PASS (sin infracciones).

Run: `composer analyse`
Expected: `[OK] No errors` (Larastan nivel 6).

Run: `composer test`
Expected: PASS (toda la batería, incluidas `tests/Feature/Audit/*`, `RouteAuditTest` y `PurgeTenantsTest`; ninguna prueba toca la base `gesfar`).

- [ ] **Step 5: Commit**

```bash
git add ../CLAUDE.md app config database routes tests
git commit -m "$(cat <<'MSG'
docs: reglas de la auditoría en CLAUDE.md

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

## Cobertura de la especificación (§3 y «API, auditoría» de §6)

| Requisito | Tarea |
|---|---|
| §3.1 tabla, índices, FK, `AuditLog` con `BelongsToTenant`, inmutable por instancia | 1 |
| §3.2 `Audit::record` (autor, «Invitación pública», IP, dentro de la transacción, `create`) | 2 |
| §3.2 `AuditDiff::between` (lista blanca, `redacted`, solo cambios) y listas `{added, removed}` con nombres | 2 (y 3–7) |
| §3.2 constantes por módulo y etiquetas en `config/gesfar/audit.php` (`fields`) | 1, 3–7 |
| §3.2 sensibles: incidencias, farmacias, usuarios, centros (contacto y notas) | 3, 4, 5, 7 |
| §3.3 farmacias / usuarios / roles | 3, 4 |
| §3.3 centros (también por invitación pública, sin autor) | 5 |
| §3.3 albaranes | 6 |
| §3.3 incidencias | 7 |
| §3.3 acceso (`auth.login`, `auth.login_failed`) y `user.password_changed` (también al restablecerla) | 8 |
| §3.3 todo evento con etiqueta (prueba) | 1, 2 |
| §3.4 `GET /audit-logs` (filtros, 422, búsqueda, forma) y `GET /audit-logs/actors` | 9 |
| §3.4 `RouteAuditTest` y aislamiento entre clientes | 9 |
| §3.5 `gesfar:prune-audit` diario a los 730 días | 10 |
| §3.5 `AuditPurger` antes de `CoreTenantPurger`, `PurgeTenantsTest` | 10 |
| §6 transacción deshecha → sin registro | 2, 6 |
| §6 login correcto y fallido (y que el 401 no cambia) | 8 |

## Autorrevisión

- **Cobertura:** cada fila de §3 tiene tarea; `center.force_deleted` solo tiene etiqueta porque no existe la acción (desviación anotada). El panel (§4) y la web (§5) quedan para 6C-2 y 6C-3.
- **Marcadores:** ningún «TBD», «TODO» ni paso sin código; los comandos llevan la salida esperada.
- **Consistencia de nombres:** `Audit::record` (6 parámetros), `Audit::recordForUserTenant`, `Audit::personName`, `Audit::UNKNOWN_ACTOR`, `AuditDiff::between|lists|normalize`, `AuditLog::SUBJECT_TYPES|eventLabel`, `makeAuditLog`, `auditEntries`, `UserService::recordProfileChanges`, `CenterService::auditValues`, `ShipmentWorkflow::EVENTS`, `IncidentWorkflow::EVENTS` y `AuditLogResource::presentChanges` se usan con la misma firma en todas las tareas.
- **Review Focus:** las cinco líneas tienen su prueba en la tarea que posee el código (6 y 2; 3–7; 8; 9; 9).
