# Hito 6A-1: Plan de implementación de las notificaciones en la API

> **Para agentes que ejecuten este plan:** usad obligatoriamente la sub-skill superpowers:subagent-driven-development (recomendada) o superpowers:executing-plans para ir tarea por tarea. Los pasos usan casillas (`- [ ]`) para el seguimiento.

**Objetivo (Goal):** que cada usuario de un cliente reciba en la campana de la web los avisos de albaranes y de facturación que le afectan y, para los que exigen actuar, también un email que puede desactivar por grupos (`shipments`, `billing`), con endpoints para listarlos, contarlos, marcarlos y borrarlos, limpieza diaria y purga.

**Arquitectura (Architecture):**
- Sistema de notificaciones de Laravel con el canal `database` (y `mail` donde toque). La tabla `notifications` lleva `tenant_id`; el modelo propio `App\Models\Notification` (extiende `DatabaseNotification`) usa `BelongsToTenant` y `User::notifications()` lo devuelve. Un canal propio, `TenantDatabaseChannel`, sustituye al `DatabaseChannel` de Laravel en el contenedor: en cada envío toma el cliente de `TenantContext`, rechaza un destinatario de otro cliente y guarda la fila con su `tenant_id`.
- Cada aviso es una clase en `app/Notifications` que implementa `ShouldQueue` + `ShouldBeEncrypted`, llama a `afterCommit()` y devuelve el middleware `SetTenantContext` (el canal necesita el cliente también en el worker). `toDatabase()` construye el `data` de §4.1 con `BellData::make()`. `NotificationPreferences::wantsMail()` es el único sitio que decide si sale el email.
- `ShipmentNotifier` es el único punto que decide los destinatarios de los avisos de albaranes (nunca el autor, ni inactivos, borrados o quien ya no ve el albarán) y envía dentro de la transacción del flujo (`ShipmentWorkflow`, `ShipmentService`, `ShipmentEvidence::logTemperature`): con `afterCommit`, si la transacción se deshace no sale nada. Los avisos de facturación extienden `BillingNotification` y siguen saliendo por `BillingNotifier::notifyOwners` (deduplicación de `tenant_notices`), que ahora les fija el cliente.
- Endpoints en el grupo `tenant.billing` (funcionan con la suscripción caducada), solo sobre los avisos del propio usuario (404 en otro caso). `gesfar:prune-notifications` diario y `NotificationsPurger` antes de `CoreTenantPurger`.

**Stack técnico (Tech Stack):** Laravel 12, PHP 8.4, Sanctum, Spatie Permission (teams), Pest, Pint, Larastan nivel 6, MariaDB (`gesfar_test` para las pruebas).

**Especificación (Spec):** `docs/superpowers/specs/2026-10-10-gesfar-hito6a-notificaciones-design.md` (§2, §3, §4 y la parte «API» de §6). Amplía `docs/superpowers/specs/2026-10-09-gesfar-hito5-albaranes-design.md` §3.5. El plan web 6A-2 consume las formas JSON de §4.1/§4.2 tal cual.

## Desviaciones del contrato

Ninguna en rutas, cuerpos ni formas JSON de §4.1/§4.2. Concreciones compatibles que la web no necesita tratar de forma especial:
- `POST /notifications/{id}/read` y `DELETE /notifications/{id}` con un `{id}` que no es un UUID responden 404 `NOT_FOUND` (la ruta lleva `whereUuid`), igual que un aviso ajeno.
- `PUT /me/notification-preferences`: `shipments` es obligatoria; `billing` es opcional para el Titular (si falta, se conserva lo guardado) y se ignora sin validar para quien no lo es. La respuesta es la misma que la de `GET`.
- En los avisos de facturación, `data.subject` vale `null` (no hay ficha a la que apuntar) y `data.url` es `/suscripcion`. `subject` no sale en `GET /notifications`.

## Global Constraints (restricciones globales)

- Todas las reglas de `CLAUDE.md` siguen vigentes; en particular:
  - `declare(strict_types=1)` en todo archivo PHP nuevo; código en inglés, textos al usuario en español;
  - `tenant_id` nunca en `$fillable`; nada de `insert()`/`upsert()` masivos en modelos de cliente (el canal guarda fila a fila con el modelo);
  - errores con `ApiException` o `ModelNotFoundException` (404 `NOT_FOUND`); respuestas `{data}`, listados `ApiResponse::paginated()` (`{data, meta}`), `DELETE` correcto → 204 sin cuerpo;
  - listados con `ListQuery` (`filter`, `perPage`), nunca castear `$request->string()` sobre parámetros de consulta;
  - jobs y notificaciones en cola de un cliente con el middleware `SetTenantContext`;
  - fuera del ciclo HTTP, `TenantContext::runAs`;
  - commits convencionales en español (`feat(api): …`, `test(api): …`, `docs: …`) con el trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Valores literales de la especificación:
  - `type` funcionales (`data.kind`): `shipment.assigned`, `shipment.departed`, `shipment.delivered`, `shipment.failed`, `shipment.returned`, `shipment.temperature_out_of_range`, `billing.trial_ending`, `billing.payment_failed`, `billing.account_blocked`;
  - email: `shipment.assigned`, `shipment.failed`, `shipment.returned`, `shipment.temperature_out_of_range` (grupo `shipments`) y los tres de facturación (grupo `billing`); `shipment.departed` y `shipment.delivered`, solo campana;
  - `data`: `{"kind", "title", "body", "url", "actor": {"id", "name"} | null, "subject": {"type": "shipment", "id"}}`; `url` siempre ruta interna de la web; textos en español generados al crear el aviso; sin datos de salud, contraseñas ni tokens;
  - `notifications.type` guarda la clase PHP; tabla con `id` uuid, `type`, `notifiable` morph, `data` JSON, `read_at`, timestamps y `tenant_id` (FK restrict); índices (`notifiable_type`, `notifiable_id`, `read_at`) y (`tenant_id`, `created_at`);
  - `users.notification_preferences`: JSON nullable `{"shipments": true, "billing": true}`; `null` = todo `true`;
  - endpoints: `GET /notifications?filter[unread]=true&page=`, `GET /notifications/unread-count` → `{data: {count}}`, `POST /notifications/{id}/read` (idempotente) → `{data: notificación}`, `POST /notifications/read-all` → `{data: {updated}}`, `DELETE /notifications/{id}` → 204, `GET|PUT /me/notification-preferences` → `{data: {shipments: bool, billing: bool | null}}`; cada elemento del listado `{id, kind, title, body, url, actor, read_at, created_at}`;
  - campana de un albarán: «ALB-2026-0007 · Residencia Los Olivos»; la de temperatura añade la nevera, la lectura y el rango;
  - retención: leídos de más de 90 días y todos los de más de 180; comando `gesfar:prune-notifications`, diario;
  - asunto del email de asignación «Nuevo albarán asignado: {code}» y botón «Ver albarán» a `{FRONT_URL}/albaranes/{id}` (hito 5, §3.5).
- **Sin permisos nuevos ni códigos de error nuevos.**
- **Ningún comando destructivo contra la base de desarrollo `gesfar`:** nada de `migrate:fresh`, `migrate:refresh`, `db:wipe` ni `migrate` sobre `gesfar`. Las migraciones se prueban solo a través de `RefreshDatabase` en `gesfar_test` (`composer test` / `./vendor/bin/pest`). Las comprobaciones finales son solo `composer test`, `composer lint`, `composer analyse` y `composer format`.
- `Notification::fake()` registra el envío **en el momento** (ignora `afterCommit`): las pruebas de «transacción deshecha» y de «fila con `tenant_id`» usan los canales reales (cola `sync`, `MAIL_MAILER=array`) y `recordSentNotifications()`. El gestor de transacciones de prueba de Laravel 12 (`Foundation\Testing\DatabaseTransactionsManager`) ejecuta los `afterCommit` al confirmar la transacción de la aplicación, no la envolvente de `RefreshDatabase`, y los descarta si esta se deshace.
- `App\Models\Notification` choca de nombre con la fachada `Illuminate\Support\Facades\Notification`: en pruebas se importa como `use App\Models\Notification as BellNotification;` y en código de aplicación la fachada como `NotificationFacade`.
- Pest no admite dos funciones globales ni dos clases con el mismo nombre: cada archivo de prueba nuevo usa helpers con nombres propios. Solo se comparten los de `tests/Pest.php` y `tests/Support/*`.
- Todos los comandos se ejecutan desde `api/` salvo que se indique otra cosa.

## Review Focus

1. **Un aviso que se ejecuta en un worker sin cliente en el contexto**, o tras otro cliente en el mismo proceso (los de facturación salen de webhooks y comandos, sin `SetTenantContext` hasta hoy; `ChannelManager` guarda el canal entre jobs y `TenantContext` es *scoped*): debe guardarse con el `tenant_id` de su cliente, nunca lanzar `MissingTenantContextException` ni heredar el cliente anterior. Lo prueban la tarea 1 («dos clientes seguidos en el mismo proceso») y la tarea 6 (recordatorios reales lanzados desde el comando, sin contexto).
2. **Identificadores y filtros malformados** en los endpoints: `/notifications/123/read`, `/notifications/no-es-un-uuid`, un UUID válido inexistente, `filter[unread]=false` o `filter[unread][]=true`: 404 `NOT_FOUND` o el listado completo, nunca un 500. Lo prueba la tarea 2.
3. **«Marcar todos» repetido y con avisos de otros**: `updated` cuenta solo los no leídos propios (la segunda llamada devuelve 0), no toca los de otro usuario ni de otro cliente, y un aviso ya leído conserva su `read_at` original (también al marcarlo uno a uno otra vez). Lo prueba la tarea 2.
4. **Albaranes con datos incompletos**: sin centro (`center_id` null) la campana lleva solo el código y el email no pinta «Centro:» vacío; sin creador (`created_by` null, albaranes anteriores) no se avisa a nadie y la acción no falla. Lo prueba la tarea 4.
5. **Lecturas con decimales y negativas, y varias neveras fuera de rango a la vez** (salida con ambiente 26 °C y cadena de frío −1,5 °C): un aviso por lectura, con coma decimal («−1,5 °C» se escribe `-1,5 °C`) y el rango de cada nevera. Lo prueba la tarea 5.

## Mapa de archivos

| Archivo | Responsabilidad | Tarea |
|---|---|---|
| `database/migrations/2026_10_10_000000_create_notifications_table.php` | Tabla `notifications` con `tenant_id` e índices | 1 |
| `database/migrations/2026_10_10_000100_add_notification_preferences_to_users_table.php` | `users.notification_preferences` | 1 |
| `app/Models/Notification.php`, `app/Models/User.php` | Modelo propio con `BelongsToTenant`; `User::notifications()` y cast de preferencias | 1 |
| `app/Notifications/Channels/TenantDatabaseChannel.php`, `app/Providers/AppServiceProvider.php` | Canal `database` con cliente | 1 |
| `app/Support/Notifications/BellData.php` | Forma de `data` (§4.1) y `actor` | 1 |
| `app/Support/Notifications/NotificationPreferences.php` | `wantsMail`, `forUser`, `update` | 1 |
| `tests/Pest.php` | `makeBellNotification()`, `recordSentNotifications()` | 1 |
| `app/Services/Notifications/NotificationInbox.php` | Consultas y acciones sobre los avisos de un usuario | 2 |
| `app/Http/Controllers/Notifications/{Notification,NotificationPreferences}Controller.php`, `app/Http/Requests/Notifications/UpdateNotificationPreferencesRequest.php`, `app/Http/Resources/NotificationResource.php`, `routes/api.php` | Endpoints de §4.2 | 2 |
| `tests/Feature/Security/RouteAuditTest.php`, `tests/Support/TenantIsolation.php` | Auditoría de rutas `tenant.billing`; ids UUID en el helper de aislamiento | 2 |
| `app/Notifications/Shipments/{ShipmentSnapshot,ShipmentNotification,ShipmentAssignedNotification}.php`, `app/Services/Shipments/ShipmentNotifier.php` | Base de los avisos de albaranes y asignación | 3 |
| `app/Services/Shipments/{ShipmentWorkflow,ShipmentService}.php` | Llamadas a `ShipmentNotifier` | 3, 4 |
| `app/Notifications/Shipments/Shipment{Departed,Delivered,Failed,Returned}Notification.php` | Avisos de cambio de estado | 4 |
| `app/Notifications/Shipments/ShipmentTemperatureNotification.php`, `app/Services/Shipments/ShipmentEvidence.php`, `app/Support/Shipments/TemperatureRanges.php` | Aviso de temperatura | 5 |
| `app/Notifications/Billing/*.php`, `app/Services/Billing/BillingNotifier.php` | Facturación a la campana y preferencia | 6 |
| `config/gesfar/notifications.php`, `app/Console/Commands/PruneNotifications.php`, `routes/console.php`, `app/Services/Purge/NotificationsPurger.php` | Limpieza y purga | 7 |
| `CLAUDE.md` | Reglas nuevas | 8 |

Se borran: `app/Services/Shipments/DriverNotifier.php` y `app/Notifications/Shipments/ShipmentAssignedMail.php` (tarea 3). Se renombra `tests/Feature/Shipments/ShipmentAssignedMailTest.php` → `ShipmentAssignedNotificationTest.php` (tarea 3).

## Decisiones donde la especificación no concreta

1. **`DriverNotifier` desaparece.** §4.3 hace de `ShipmentNotifier` el único punto que decide destinatarios; la asignación (publicar y reasignar un pendiente) llama a `ShipmentNotifier::notify(..., ShipmentNotifier::ASSIGNED, $actor)` desde los mismos sitios que hoy.
2. **«Nunca quien hizo la acción» vale también para `shipment.assigned`:** quien se asigna a sí mismo un albarán no recibe aviso. Es el único cambio de comportamiento respecto al §3.5 del hito 5; el resto (asunto, contenido, cuándo sale y cuándo no se reenvía) se mantiene.
3. **«Quien ya no ve el albarán»** = lo que exige `ShipmentPolicy::view`: permiso `shipments.view` **y** `Shipment::isVisibleTo`. Un creador cuyo rol pierde `shipments.view` no recibe avisos (la campana le llevaría a un 403).
4. **Retención por antigüedad del aviso (`created_at`)** en los dos plazos: se borran los leídos con `created_at` de hace más de 90 días y todos los de más de 180. Plazos en `config/gesfar/notifications.php`. Se programa a las 04:30 (Europe/Madrid), `withoutOverlapping()->onOneServer()`, como la purga.
5. **`PurgeWarningNotification` no está en el catálogo:** sigue siendo solo email, sin preferencia (aviso de borrado definitivo de datos). Pasa a extender `BillingNotification` solo para ir cifrado y con `SetTenantContext`, como los demás de facturación. `CenterInvitationCompletedMail`, `CenterInvitationMail`, `SetPasswordNotification`, `ResetPasswordNotification` y `DemoRequestReceived` no cambian (solo email, siempre).
6. **Los motivos de fallo y devolución no van ni en la campana ni en el email:** son texto libre y pueden contener datos de salud (§4.1). El aviso lleva código y centro.
7. **Texto de la campana sin centro** (`center_id` null): solo el código. El email omite la línea «Centro:».
8. **Desempate del orden del listado:** `created_at` descendente y, a igualdad, `id` descendente (orden estable entre páginas).
9. **`filter[unread]`** solo filtra con el valor exacto `true`; cualquier otro valor (o un array) devuelve todos.
10. **Rango del aviso de temperatura** calculado al despachar el aviso (en la transacción), no al ejecutar el job: si el rango cambia entre medias, el texto refleja el rango con el que se marcó la lectura como fuera de rango.
11. **`assertTenantIsolation` acepta ids `int|string`** (los avisos tienen UUID); la batería es la misma.
12. **Rutas `tenant.billing` en `RouteAuditTest`:** se añade la lista `SUBSCRIPTION_EXEMPT_ROUTES` (las de avisos) a la comprobación de grupo, y `lacksAuthorization()` pasa a auditar también las rutas `tenant.billing` (las de `/billing` ya llevan `can:billing.manage`); las de avisos van además en `SELF_SCOPED_TENANT_ROUTES`.

---

### Task 1: Tabla, modelo, canal con cliente y preferencias

**Files:**
- Create: `api/database/migrations/2026_10_10_000000_create_notifications_table.php`
- Create: `api/database/migrations/2026_10_10_000100_add_notification_preferences_to_users_table.php`
- Create: `api/app/Models/Notification.php`
- Create: `api/app/Notifications/Channels/TenantDatabaseChannel.php`
- Create: `api/app/Support/Notifications/BellData.php`
- Create: `api/app/Support/Notifications/NotificationPreferences.php`
- Modify: `api/app/Models/User.php` (docblock, `casts()`, nuevo `notifications()`)
- Modify: `api/app/Providers/AppServiceProvider.php` (`register()`)
- Modify: `api/tests/Pest.php` (dos helpers)
- Test: `api/tests/Feature/Notifications/NotificationModelTest.php`

**Interfaces:**
- Consumes: `App\Support\Tenancy\{BelongsToTenant, TenantContext, MissingTenantContextException}`, `User::isOwner()`.
- Produces:
  - `App\Models\Notification extends Illuminate\Notifications\DatabaseNotification` (props `string $id`, `int $tenant_id`, `string $type`, `array<string, mixed> $data`, `?Carbon $read_at`, `?Carbon $created_at`).
  - `User::notifications(): MorphMany<Notification, User>` (ordenado por `created_at` desc); `User::$notification_preferences: array<string, bool>|null`.
  - `App\Notifications\Channels\TenantDatabaseChannel::send(mixed $notifiable, Notification $notification): Model`; enlazado en el contenedor como `Illuminate\Notifications\Channels\DatabaseChannel`.
  - `App\Support\Notifications\BellData::make(string $kind, string $title, string $body, string $url, ?array $actor, ?array $subject): array` (lanza `InvalidArgumentException` si `url` no es ruta interna) y `BellData::actor(User $user): array{id: int, name: string}`.
  - `App\Support\Notifications\NotificationPreferences`: constantes `SHIPMENTS = 'shipments'`, `BILLING = 'billing'`, `GROUPS`; `wantsMail(User $user, string $group): bool`; `forUser(User $user): array{shipments: bool, billing: bool|null}`; `update(User $user, array{shipments?: bool, billing?: bool} $changes): void`.
  - Helpers de prueba: `makeBellNotification(User $user, string $title = 'Entrega fallida', ?CarbonInterface $createdAt = null, ?CarbonInterface $readAt = null): App\Models\Notification` y `recordSentNotifications(): ArrayObject` (cada elemento `['channel' => string, 'notification' => class-string, 'notifiable' => int|null]`).

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Notifications/NotificationModelTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Notification as BellNotification;
use App\Models\User;
use App\Notifications\Channels\TenantDatabaseChannel;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\SetPasswordNotification;
use App\Support\Notifications\BellData;
use App\Support\Notifications\NotificationPreferences;
use App\Support\Permissions\BaseRole;
use App\Support\Tenancy\MissingTenantContextException;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Aviso mínimo, solo campana y sin cola, para probar el canal. */
final class PlainBellNotice extends BaseNotification
{
    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return BellData::make('shipment.failed', 'Entrega fallida', 'ALB-2026-0001 · Residencia Los Olivos', '/albaranes/1', null, ['type' => 'shipment', 'id' => 1]);
    }
}

it('la tabla notifications lleva tenant_id con FK a tenants y los índices de la especificación', function () {
    expect(Schema::hasColumns('notifications', [
        'id', 'tenant_id', 'type', 'notifiable_type', 'notifiable_id', 'data', 'read_at', 'created_at', 'updated_at',
    ]))->toBeTrue();

    $indexes = collect(Schema::getIndexes('notifications'))->pluck('columns')->all();
    expect($indexes)->toContain(['notifiable_type', 'notifiable_id', 'read_at'])
        ->toContain(['tenant_id', 'created_at']);

    $foreign = collect(Schema::getForeignKeys('notifications'))->firstWhere('columns', ['tenant_id']);
    expect($foreign['foreign_table'] ?? null)->toBe('tenants')
        ->and(Schema::hasColumn('users', 'notification_preferences'))->toBeTrue();
});

it('el canal database de la aplicación es TenantDatabaseChannel', function () {
    expect(app(DatabaseChannel::class))->toBeInstanceOf(TenantDatabaseChannel::class);
});

it('guarda el aviso con el cliente del contexto y User::notifications() devuelve el modelo propio', function () {
    $tenant = makeTenant();
    $user = makeTenantUser($tenant, role: BaseRole::PHARMACIST);

    inTenant($tenant, fn () => $user->notify(new PlainBellNotice));

    $row = inTenant($tenant, fn () => $user->notifications()->sole());
    expect($row)->toBeInstanceOf(BellNotification::class)
        ->and($row->tenant_id)->toBe($tenant->id)
        ->and($row->type)->toBe(PlainBellNotice::class)
        ->and($row->read_at)->toBeNull()
        ->and($row->data)->toEqual([
            'kind' => 'shipment.failed',
            'title' => 'Entrega fallida',
            'body' => 'ALB-2026-0001 · Residencia Los Olivos',
            'url' => '/albaranes/1',
            'actor' => null,
            'subject' => ['type' => 'shipment', 'id' => 1],
        ]);
});

it('sin cliente en el contexto no guarda nada y el modelo es fail-closed', function () {
    $tenant = makeTenant();
    $user = makeTenantUser($tenant, role: BaseRole::PHARMACIST);

    expect(fn () => $user->notify(new PlainBellNotice))->toThrow(MissingTenantContextException::class)
        ->and(DB::table('notifications')->count())->toBe(0)
        ->and(fn () => BellNotification::query()->count())->toThrow(MissingTenantContextException::class);
});

it('rechaza un destinatario de otro cliente aunque haya contexto', function () {
    $tenant = makeTenant();
    $other = makeTenant();
    $user = makeTenantUser($tenant, role: BaseRole::PHARMACIST);

    expect(fn () => inTenant($other, fn () => $user->notify(new PlainBellNotice)))
        ->toThrow(LogicException::class, 'El aviso no corresponde al cliente del contexto.')
        ->and(DB::table('notifications')->count())->toBe(0);
});

it('dos clientes seguidos en el mismo proceso guardan cada uno su tenant_id', function () {
    $a = makeTenant();
    $b = makeTenant();
    $ana = makeTenantUser($a, role: BaseRole::PHARMACIST);
    $bruno = makeTenantUser($b, role: BaseRole::PHARMACIST);

    inTenant($a, fn () => $ana->notify(new PlainBellNotice));
    inTenant($b, fn () => $bruno->notify(new PlainBellNotice));

    expect((int) DB::table('notifications')->where('notifiable_id', $ana->id)->value('tenant_id'))->toBe($a->id)
        ->and((int) DB::table('notifications')->where('notifiable_id', $bruno->id)->value('tenant_id'))->toBe($b->id);
});

it('tenant_id no es asignable en bloque', function () {
    $notification = (new BellNotification)->fill(['tenant_id' => 99, 'type' => 'x']);

    expect($notification->isFillable('tenant_id'))->toBeFalse()
        ->and($notification->getAttribute('tenant_id'))->toBeNull()
        ->and($notification->type)->toBe('x');
});

it('BellData exige una ruta interna de la web', function (string $url) {
    expect(fn () => BellData::make('shipment.failed', 'T', 'B', $url, null, null))->toThrow(InvalidArgumentException::class);
})->with(['https://evil.example/x', '//evil.example', 'albaranes/1', '']);

it('BellData::actor lleva el id y el nombre completo', function () {
    $user = (new User)->forceFill(['id' => 3, 'name' => 'Ana', 'last_name' => 'Ruiz']);

    expect(BellData::actor($user))->toBe(['id' => 3, 'name' => 'Ana Ruiz']);
});

it('sin preferencias guardadas todos los emails están activados', function () {
    $user = new User;

    expect(NotificationPreferences::wantsMail($user, 'shipments'))->toBeTrue()
        ->and(NotificationPreferences::wantsMail($user, 'billing'))->toBeTrue();
});

it('un grupo desactivado no recibe email y un grupo desconocido es un error', function () {
    $user = (new User)->forceFill(['notification_preferences' => ['shipments' => false, 'billing' => true]]);

    expect(NotificationPreferences::wantsMail($user, 'shipments'))->toBeFalse()
        ->and(NotificationPreferences::wantsMail($user, 'billing'))->toBeTrue()
        ->and(fn () => NotificationPreferences::wantsMail($user, 'incidents'))->toThrow(InvalidArgumentException::class);
});

it('los emails de seguridad salen siempre, aunque el usuario lo haya desactivado todo', function () {
    $user = (new User)->forceFill(['notification_preferences' => ['shipments' => false, 'billing' => false]]);

    expect((new SetPasswordNotification('tok'))->via($user))->toBe(['mail'])
        ->and((new ResetPasswordNotification('tok'))->via($user))->toBe(['mail']);
});

it('forUser: billing es null para quien no es Titular', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);

    inTenant($tenant, function () use ($owner, $pharmacist): void {
        expect(NotificationPreferences::forUser($owner))->toBe(['shipments' => true, 'billing' => true])
            ->and(NotificationPreferences::forUser($pharmacist))->toBe(['shipments' => true, 'billing' => null]);
    });
});

it('update: el Titular cambia los dos grupos; quien no lo es no cambia billing y se conserva lo guardado', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $pharmacist->forceFill(['notification_preferences' => ['shipments' => true, 'billing' => false]])->save();

    inTenant($tenant, function () use ($owner, $pharmacist): void {
        NotificationPreferences::update($owner, ['shipments' => false, 'billing' => false]);
        NotificationPreferences::update($pharmacist, ['shipments' => false, 'billing' => true]);
    });

    expect($owner->fresh()?->notification_preferences)->toEqual(['shipments' => false, 'billing' => false])
        ->and($pharmacist->fresh()?->notification_preferences)->toEqual(['shipments' => false, 'billing' => false]);
});
```

- [ ] **Step 2: Ejecutar la prueba y comprobar que falla**

Run: `./vendor/bin/pest tests/Feature/Notifications/NotificationModelTest.php`
Expected: FAIL (la tabla `notifications` no existe; `App\Models\Notification`, `TenantDatabaseChannel`, `BellData` y `NotificationPreferences` no existen).

- [ ] **Step 3: Migraciones**

Crear `api/database/migrations/2026_10_10_000000_create_notifications_table.php`:

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Avisos de la campana (hito 6A, §4.1): la tabla estándar de Laravel con tenant_id. Los índices morph se declaran a mano
 * para que el de la campana incluya read_at (contador de no leídos).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('type');
            $table->string('notifiable_type');
            $table->unsignedBigInteger('notifiable_id');
            $table->json('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['notifiable_type', 'notifiable_id', 'read_at']);
            $table->index(['tenant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
```

Crear `api/database/migrations/2026_10_10_000100_add_notification_preferences_to_users_table.php`:

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Preferencias de email por grupos (hito 6A, §4.1). null = todo activado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('notification_preferences')->nullable()->after('password_set_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('notification_preferences');
        });
    }
};
```

- [ ] **Step 4: Modelo `Notification` y relación en `User`**

Crear `api/app/Models/Notification.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;

/**
 * Aviso de la campana (hito 6A, §4.1). `type` es la clase PHP del aviso; el tipo funcional va en `data.kind`.
 * Lo crea TenantDatabaseChannel; tenant_id nunca se asigna en bloque.
 *
 * @property string $id
 * @property int $tenant_id
 * @property string $type
 * @property string $notifiable_type
 * @property int $notifiable_id
 * @property array<string, mixed> $data
 * @property Carbon|null $read_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Notification extends DatabaseNotification
{
    use BelongsToTenant;

    /**
     * DatabaseNotification no protege nada ($guarded = []): se limita a lo que construye el canal.
     */
    protected $fillable = ['id', 'type', 'data', 'read_at'];
}
```

En `api/app/Models/User.php`:
- Añadir el import `use Illuminate\Database\Eloquent\Relations\MorphMany;` junto a los demás de `Relations`.
- Añadir al docblock de la clase la línea ` * @property array<string, bool>|null $notification_preferences` debajo de `@property Carbon|null $last_login_at`.
- Añadir en `casts()` la entrada `'notification_preferences' => 'array',` tras `'is_superadmin' => 'boolean',`.
- Añadir el método tras `avatar()`:

```php
    /**
     * Avisos de la campana con el modelo propio (BelongsToTenant). Sustituye al de HasDatabaseNotifications: lo usan
     * el canal database, unreadNotifications() y readNotifications().
     *
     * @return MorphMany<Notification, $this>
     */
    public function notifications(): MorphMany
    {
        return $this->morphMany(Notification::class, 'notifiable')->latest();
    }
```

- [ ] **Step 5: Canal, `BellData` y `NotificationPreferences`**

Crear `api/app/Notifications/Channels/TenantDatabaseChannel.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Channels;

use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Notification;
use LogicException;

/**
 * Canal database con cliente (hito 6A, §4.3): guarda el aviso con el tenant_id del contexto (fail-closed si no hay) y
 * rechaza un destinatario de otro cliente. Una fila por destinatario, nunca un insert masivo.
 */
final class TenantDatabaseChannel extends DatabaseChannel
{
    /**
     * @param  mixed  $notifiable
     */
    public function send($notifiable, Notification $notification): Model
    {
        // Se resuelve en cada envío: ChannelManager conserva el canal entre jobs y TenantContext es scoped.
        $tenantId = app(TenantContext::class)->id();

        if (! $notifiable instanceof User || $notifiable->tenant_id === null || (int) $notifiable->tenant_id !== $tenantId) {
            throw new LogicException('El aviso no corresponde al cliente del contexto.');
        }

        $model = $notifiable->notifications()->make($this->buildPayload($notifiable, $notification));
        $model->forceFill(['tenant_id' => $tenantId])->save();

        return $model;
    }
}
```

Crear `api/app/Support/Notifications/BellData.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Models\User;
use InvalidArgumentException;

/**
 * Forma única del `data` de un aviso (hito 6A, §4.1). Los textos se generan en español al crear el aviso y no llevan
 * datos de salud, contraseñas ni tokens.
 */
final class BellData
{
    /**
     * @param  array{id: int, name: string}|null  $actor
     * @param  array{type: string, id: int}|null  $subject
     * @return array{kind: string, title: string, body: string, url: string, actor: array{id: int, name: string}|null, subject: array{type: string, id: int}|null}
     */
    public static function make(string $kind, string $title, string $body, string $url, ?array $actor, ?array $subject): array
    {
        if (! str_starts_with($url, '/') || str_starts_with($url, '//')) {
            throw new InvalidArgumentException("La url de un aviso debe ser una ruta interna de la web: «{$url}».");
        }

        return [
            'kind' => $kind,
            'title' => $title,
            'body' => $body,
            'url' => $url,
            'actor' => $actor,
            'subject' => $subject,
        ];
    }

    /**
     * @return array{id: int, name: string}
     */
    public static function actor(User $user): array
    {
        return ['id' => $user->id, 'name' => trim($user->name.' '.$user->last_name)];
    }
}
```

Crear `api/app/Support/Notifications/NotificationPreferences.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Models\User;
use InvalidArgumentException;

/**
 * Preferencias de email por grupos (hito 6A, §2 y §4.1). Solo afectan al email: la campana recibe siempre. Es el único
 * sitio que decide si un aviso sale por email (lo usan los via()). Los emails de seguridad no pasan por aquí.
 */
final class NotificationPreferences
{
    public const SHIPMENTS = 'shipments';

    public const BILLING = 'billing';

    public const GROUPS = [self::SHIPMENTS, self::BILLING];

    public static function wantsMail(User $user, string $group): bool
    {
        if (! in_array($group, self::GROUPS, true)) {
            throw new InvalidArgumentException("Grupo de avisos desconocido: {$group}.");
        }

        // Por defecto, todo activado: solo un false explícito lo desactiva.
        return ($user->notification_preferences[$group] ?? true) !== false;
    }

    /**
     * Lo que devuelve GET /me/notification-preferences: billing no aplica (null) a quien no es Titular.
     *
     * @return array{shipments: bool, billing: bool|null}
     */
    public static function forUser(User $user): array
    {
        return [
            'shipments' => self::wantsMail($user, self::SHIPMENTS),
            'billing' => $user->isOwner() ? self::wantsMail($user, self::BILLING) : null,
        ];
    }

    /**
     * Guarda los dos grupos; billing solo lo cambia un Titular (a los demás se les conserva lo guardado).
     *
     * @param  array{shipments?: bool, billing?: bool}  $changes
     */
    public static function update(User $user, array $changes): void
    {
        $preferences = [
            self::SHIPMENTS => self::wantsMail($user, self::SHIPMENTS),
            self::BILLING => self::wantsMail($user, self::BILLING),
        ];

        if (array_key_exists(self::SHIPMENTS, $changes)) {
            $preferences[self::SHIPMENTS] = $changes[self::SHIPMENTS];
        }

        if (array_key_exists(self::BILLING, $changes) && $user->isOwner()) {
            $preferences[self::BILLING] = $changes[self::BILLING];
        }

        $user->forceFill(['notification_preferences' => $preferences])->save();
    }
}
```

En `api/app/Providers/AppServiceProvider.php`, añadir los imports `use App\Notifications\Channels\TenantDatabaseChannel;` y `use Illuminate\Notifications\Channels\DatabaseChannel;`, y en `register()`, tras `$this->app->bind(Geocoder::class, NominatimGeocoder::class);`:

```php
        // Canal database de los avisos (hito 6A): guarda tenant_id desde TenantContext. ChannelManager lo resuelve por esta clase.
        $this->app->bind(DatabaseChannel::class, TenantDatabaseChannel::class);
```

- [ ] **Step 6: Helpers de prueba compartidos**

En `api/tests/Pest.php`, añadir estos imports a los existentes:

```php
use App\Models\Notification as BellNotification;
use App\Support\Notifications\BellData;
use Carbon\CarbonInterface;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
```

y al final del archivo:

```php
/**
 * Aviso de campana ya guardado (como lo deja TenantDatabaseChannel) para probar endpoints, limpieza y purga.
 */
function makeBellNotification(User $user, string $title = 'Entrega fallida', ?CarbonInterface $createdAt = null, ?CarbonInterface $readAt = null): BellNotification
{
    $tenant = Tenant::query()->findOrFail($user->tenant_id);

    return inTenant($tenant, function () use ($user, $title, $createdAt, $readAt): BellNotification {
        $notification = $user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'Tests\\BellNotification',
            'data' => BellData::make('shipment.failed', $title, 'ALB-2026-0001 · Residencia Los Olivos', '/albaranes/1', ['id' => 7, 'name' => 'Ana Ruiz'], ['type' => 'shipment', 'id' => 1]),
            'read_at' => $readAt,
        ]);

        if ($createdAt !== null) {
            $notification->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->save();
        }

        return $notification;
    });
}

/**
 * Envíos reales (sin Notification::fake, que ignora afterCommit): cada NotificationSent con su canal, clase y destinatario.
 *
 * @return ArrayObject<int, array{channel: string, notification: string, notifiable: mixed}>
 */
function recordSentNotifications(): ArrayObject
{
    /** @var ArrayObject<int, array{channel: string, notification: string, notifiable: mixed}> $sent */
    $sent = new ArrayObject;

    Event::listen(NotificationSent::class, function (NotificationSent $event) use ($sent): void {
        $sent[] = ['channel' => $event->channel, 'notification' => $event->notification::class, 'notifiable' => $event->notifiable->id ?? null];
    });

    return $sent;
}
```

- [ ] **Step 7: Ejecutar la prueba y comprobar que pasa**

Run: `./vendor/bin/pest tests/Feature/Notifications/NotificationModelTest.php`
Expected: PASS (todas).

Run: `composer test`
Expected: PASS (nada existente usa aún el canal database).

- [ ] **Step 8: Commit**

```bash
git add database/migrations/2026_10_10_000000_create_notifications_table.php database/migrations/2026_10_10_000100_add_notification_preferences_to_users_table.php app/Models/Notification.php app/Models/User.php app/Notifications/Channels/TenantDatabaseChannel.php app/Support/Notifications/BellData.php app/Support/Notifications/NotificationPreferences.php app/Providers/AppServiceProvider.php tests/Pest.php tests/Feature/Notifications/NotificationModelTest.php
git commit -m "$(cat <<'EOF'
feat(api): tabla de avisos con cliente, canal database propio y preferencias de email

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Task 2: Endpoints de avisos y preferencias (grupo `tenant.billing`)

**Files:**
- Create: `api/app/Services/Notifications/NotificationInbox.php`
- Create: `api/app/Http/Resources/NotificationResource.php`
- Create: `api/app/Http/Controllers/Notifications/NotificationController.php`
- Create: `api/app/Http/Controllers/Notifications/NotificationPreferencesController.php`
- Create: `api/app/Http/Requests/Notifications/UpdateNotificationPreferencesRequest.php`
- Modify: `api/routes/api.php`
- Modify: `api/tests/Feature/Security/RouteAuditTest.php`
- Modify: `api/tests/Support/TenantIsolation.php`
- Test: `api/tests/Feature/Notifications/NotificationsApiTest.php`
- Test: `api/tests/Feature/Notifications/NotificationPreferencesApiTest.php`

**Interfaces:**
- Consumes: `App\Models\Notification`, `NotificationPreferences::{forUser, update}`, `makeBellNotification()` (tarea 1).
- Produces:
  - `App\Services\Notifications\NotificationInbox`: `forUser(User $user): Builder<Notification>`, `unreadCount(User $user): int`, `find(User $user, string $id): Notification` (404 vía `ModelNotFoundException`), `markAsRead(User $user, string $id): Notification`, `markAllAsRead(User $user): int`, `delete(User $user, string $id): void`.
  - `NotificationResource`: `{id, kind, title, body, url, actor, read_at, created_at}`.
  - Rutas: `GET api/notifications`, `GET api/notifications/unread-count`, `POST api/notifications/read-all`, `POST api/notifications/{notification}/read`, `DELETE api/notifications/{notification}`, `GET|PUT api/me/notification-preferences`.
  - `assertTenantIsolation(TestCase $test, User $intruder, int|string $victimId, array $routes)`.

- [ ] **Step 1: Escribir las pruebas que fallan**

Crear `api/tests/Feature/Notifications/NotificationsApiTest.php`:

```php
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
```

Crear `api/tests/Feature/Notifications/NotificationPreferencesApiTest.php`:

```php
<?php

declare(strict_types=1);

use App\Support\Permissions\BaseRole;
use Laravel\Sanctum\Sanctum;

it('GET devuelve todo activado por defecto y billing null para quien no es Titular', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);

    Sanctum::actingAs($owner);
    $this->getJson('/api/me/notification-preferences')->assertOk()->assertExactJson(['data' => ['shipments' => true, 'billing' => true]]);

    Sanctum::actingAs($pharmacist);
    $this->getJson('/api/me/notification-preferences')->assertOk()->assertExactJson(['data' => ['shipments' => true, 'billing' => null]]);
});

it('PUT de un Titular cambia los dos grupos y devuelve lo guardado', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    Sanctum::actingAs($owner);

    $this->putJson('/api/me/notification-preferences', ['shipments' => false, 'billing' => false])->assertOk()
        ->assertExactJson(['data' => ['shipments' => false, 'billing' => false]]);

    expect($owner->fresh()?->notification_preferences)->toEqual(['shipments' => false, 'billing' => false]);

    $this->putJson('/api/me/notification-preferences', ['shipments' => true])->assertOk()
        ->assertExactJson(['data' => ['shipments' => true, 'billing' => false]]);
});

it('PUT de quien no es Titular ignora billing, aunque no sea booleano, y conserva lo guardado', function () {
    $tenant = makeTenant();
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    Sanctum::actingAs($pharmacist);

    $this->putJson('/api/me/notification-preferences', ['shipments' => false, 'billing' => 'sí'])->assertOk()
        ->assertExactJson(['data' => ['shipments' => false, 'billing' => null]]);

    expect($pharmacist->fresh()?->notification_preferences)->toEqual(['shipments' => false, 'billing' => true]);
});

it('valida shipments obligatorio y booleano, y billing booleano para el Titular', function () {
    $tenant = makeTenant();
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::OWNER));

    $this->putJson('/api/me/notification-preferences', [])->assertStatus(422)->assertJsonValidationErrors('shipments');
    $this->putJson('/api/me/notification-preferences', ['shipments' => 'quizá'])->assertStatus(422)->assertJsonValidationErrors('shipments');
    $this->putJson('/api/me/notification-preferences', ['shipments' => true, 'billing' => null])->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonValidationErrors('billing');
});

it('cada usuario cambia solo sus preferencias', function () {
    $tenant = makeTenant();
    $ana = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $bruno = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    Sanctum::actingAs($ana);

    $this->putJson('/api/me/notification-preferences', ['shipments' => false])->assertOk();

    expect($bruno->fresh()?->notification_preferences)->toBeNull();
});
```

En `api/tests/Feature/Security/RouteAuditTest.php` añadir, debajo de `PUBLIC_API_ROUTES`:

```php
/**
 * Rutas de cliente que no exigen suscripción (grupo tenant.billing) además de /billing: los avisos (hito 6A, §4.2).
 */
const SUBSCRIPTION_EXEMPT_ROUTES = [
    'api/notifications',
    'api/notifications/unread-count',
    'api/notifications/read-all',
    'api/notifications/{notification}/read',
    'api/notifications/{notification}',
    'api/me/notification-preferences',
];
```

y al final del archivo:

```php
it('las rutas sin suscripción de la lista existen', function () {
    $uris = array_map(fn (RouteDefinition $r) => $r->uri(), apiRoutes());

    foreach (SUBSCRIPTION_EXEMPT_ROUTES as $uri) {
        expect(in_array($uri, $uris, true))->toBeTrue("No existe la ruta {$uri}");
    }
});

it('la auditoría detecta una ruta tenant.billing sin can:', function () {
    $bare = Route::middleware(['auth:sanctum', 'tenant.billing'])->get('api/__audit-test/billing-sin-policy', fn () => 'x');

    expect(lacksAuthorization($bare))->toBeTrue();
});
```

- [ ] **Step 2: Ejecutar las pruebas y comprobar que fallan**

Run: `./vendor/bin/pest tests/Feature/Notifications/NotificationsApiTest.php tests/Feature/Notifications/NotificationPreferencesApiTest.php tests/Feature/Security/RouteAuditTest.php`
Expected: FAIL (404 en `/api/notifications*`; las rutas de la lista no existen; `lacksAuthorization` no audita `tenant.billing`; `assertTenantIsolation` rechaza un id de texto por su tipo `int`).

- [ ] **Step 3: Servicio, recurso, FormRequest y controladores**

Crear `api/app/Services/Notifications/NotificationInbox.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Avisos de un usuario (hito 6A, §4.2). Cada usuario solo accede a los suyos: el de otro usuario o de otro cliente no
 * se encuentra (404). El scope de cliente de Notification se suma al filtro por destinatario.
 */
final class NotificationInbox
{
    /**
     * @return Builder<Notification>
     */
    public function forUser(User $user): Builder
    {
        return Notification::query()->whereMorphedTo('notifiable', $user);
    }

    public function unreadCount(User $user): int
    {
        return $this->forUser($user)->whereNull('read_at')->count();
    }

    public function find(User $user, string $id): Notification
    {
        return $this->forUser($user)->whereKey($id)->firstOrFail();
    }

    /**
     * Idempotente: un aviso ya leído conserva su read_at.
     */
    public function markAsRead(User $user, string $id): Notification
    {
        $notification = $this->find($user, $id);
        $notification->markAsRead();

        return $notification;
    }

    /**
     * Devuelve cuántos no leídos se han marcado (0 si no quedaba ninguno).
     */
    public function markAllAsRead(User $user): int
    {
        return $this->forUser($user)->whereNull('read_at')->update(['read_at' => now()]);
    }

    public function delete(User $user, string $id): void
    {
        $this->find($user, $id)->delete();
    }
}
```

Crear `api/app/Http/Resources/NotificationResource.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Notification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Elemento de GET /notifications (hito 6A, §4.2). `subject` se queda en la base de datos.
 *
 * @mixin Notification
 */
class NotificationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $data = $this->data;

        return [
            'id' => $this->id,
            'kind' => $data['kind'] ?? null,
            'title' => $data['title'] ?? '',
            'body' => $data['body'] ?? '',
            'url' => $data['url'] ?? null,
            'actor' => $data['actor'] ?? null,
            'read_at' => $this->read_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
```

Crear `api/app/Http/Requests/Notifications/UpdateNotificationPreferencesRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Notifications;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /me/notification-preferences (hito 6A, §4.2). Solo el Titular recibe avisos de facturación: a los demás se les
 * ignora `billing` sin validarlo.
 */
class UpdateNotificationPreferencesRequest extends FormRequest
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
            'shipments' => ['required', 'boolean'],
            'billing' => $this->actor()->isOwner() ? ['sometimes', 'boolean'] : ['exclude'],
        ];
    }

    /**
     * @return array{shipments: bool, billing?: bool}
     */
    public function changes(): array
    {
        $changes = ['shipments' => $this->boolean('shipments')];

        if (array_key_exists('billing', (array) $this->validated())) {
            $changes['billing'] = $this->boolean('billing');
        }

        return $changes;
    }

    private function actor(): User
    {
        $user = $this->user();
        assert($user instanceof User);

        return $user;
    }
}
```

Crear `api/app/Http/Controllers/Notifications/NotificationController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Resources\NotificationResource;
use App\Models\User;
use App\Services\Notifications\NotificationInbox;
use App\Support\Api\ApiResponse;
use App\Support\Api\ListQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Campana del usuario autenticado (hito 6A, §4.2). Sin Policy: todo se consulta sobre sus propios avisos.
 */
class NotificationController extends Controller
{
    public function __construct(private readonly NotificationInbox $inbox) {}

    public function index(Request $request): JsonResponse
    {
        $query = $this->inbox->forUser($this->actor($request))->orderByDesc('created_at')->orderByDesc('id');

        if (ListQuery::filter($request, 'unread') === 'true') {
            $query->whereNull('read_at');
        }

        return ApiResponse::paginated($query->paginate(ListQuery::perPage($request)), NotificationResource::class);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        return response()->json(['data' => ['count' => $this->inbox->unreadCount($this->actor($request))]]);
    }

    public function read(Request $request, string $notification): NotificationResource
    {
        return new NotificationResource($this->inbox->markAsRead($this->actor($request), $notification));
    }

    public function readAll(Request $request): JsonResponse
    {
        return response()->json(['data' => ['updated' => $this->inbox->markAllAsRead($this->actor($request))]]);
    }

    public function destroy(Request $request, string $notification): Response
    {
        $this->inbox->delete($this->actor($request), $notification);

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

Crear `api/app/Http/Controllers/Notifications/NotificationPreferencesController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Requests\Notifications\UpdateNotificationPreferencesRequest;
use App\Models\User;
use App\Support\Notifications\NotificationPreferences;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationPreferencesController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => NotificationPreferences::forUser($this->actor($request))]);
    }

    public function update(UpdateNotificationPreferencesRequest $request): JsonResponse
    {
        $user = $this->actor($request);
        NotificationPreferences::update($user, $request->changes());

        return response()->json(['data' => NotificationPreferences::forUser($user)]);
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
```

- [ ] **Step 4: Rutas**

En `api/routes/api.php`, añadir los imports `use App\Http\Controllers\Notifications\NotificationController;` y `use App\Http\Controllers\Notifications\NotificationPreferencesController;` (en orden alfabético) y, justo después del grupo `Route::middleware(['auth:sanctum', 'tenant.billing', 'can:billing.manage'])->prefix('billing')…`:

```php
// Avisos (hito 6A, §4.2): sin exigir suscripción, para que el Titular lea el de cuenta bloqueada. Cada usuario, solo los suyos.
Route::middleware(['auth:sanctum', 'tenant.billing'])->group(function (): void {
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll']);
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'read'])->whereUuid('notification');
    Route::delete('/notifications/{notification}', [NotificationController::class, 'destroy'])->whereUuid('notification');
    Route::get('/me/notification-preferences', [NotificationPreferencesController::class, 'show']);
    Route::put('/me/notification-preferences', [NotificationPreferencesController::class, 'update']);
});
```

- [ ] **Step 5: Auditoría de rutas y helper de aislamiento**

En `api/tests/Feature/Security/RouteAuditTest.php`:

1. En la prueba `las rutas de plataforma usan platform y el resto de rutas privadas usan tenant`, sustituir el `match` por:

```php
        $expected = match (true) {
            str_starts_with($uri, 'api/platform/') => 'platform',
            $uri === 'api/billing' || str_starts_with($uri, 'api/billing/') || in_array($uri, SUBSCRIPTION_EXEMPT_ROUTES, true) => 'tenant.billing',
            default => 'tenant',
        };
```

2. Sustituir `SELF_SCOPED_TENANT_ROUTES` por:

```php
const SELF_SCOPED_TENANT_ROUTES = [
    'api/account', 'api/me', 'api/me/password', 'api/me/avatar',
    // Avisos (hito 6A): cada usuario solo consulta y cambia los suyos.
    'api/notifications', 'api/notifications/unread-count', 'api/notifications/read-all',
    'api/notifications/{notification}/read', 'api/notifications/{notification}', 'api/me/notification-preferences',
];
```

3. En `lacksAuthorization()`, sustituir la primera comprobación por:

```php
    $isTenantRoute = in_array('tenant', $middleware, true) || in_array('tenant.billing', $middleware, true);

    if (! $isTenantRoute || in_array($route->uri(), SELF_SCOPED_TENANT_ROUTES, true)) {
        return false;
    }
```

En `api/tests/Support/TenantIsolation.php`, cambiar la firma a `function assertTenantIsolation(TestCase $test, User $intruder, int|string $victimId, array $routes): void` y añadir al docblock, tras la línea de `$routes`, ` * $victimId puede ser un UUID (avisos).`. El cuerpo ya convierte el id con `(string)` y compara con `in_array(..., true)`, así que no cambia.

- [ ] **Step 6: Ejecutar las pruebas y comprobar que pasan**

Run: `./vendor/bin/pest tests/Feature/Notifications tests/Feature/Security`
Expected: PASS.

- [ ] **Step 7: Commit**

```bash
git add app/Services/Notifications/NotificationInbox.php app/Http/Resources/NotificationResource.php app/Http/Requests/Notifications/UpdateNotificationPreferencesRequest.php app/Http/Controllers/Notifications routes/api.php tests/Feature/Security/RouteAuditTest.php tests/Support/TenantIsolation.php tests/Feature/Notifications/NotificationsApiTest.php tests/Feature/Notifications/NotificationPreferencesApiTest.php
git commit -m "$(cat <<'EOF'
feat(api): endpoints de la campana y de preferencias de avisos sin exigir suscripción

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Task 3: `ShipmentNotifier` y aviso de asignación (campana + email)

**Files:**
- Create: `api/app/Notifications/Shipments/ShipmentSnapshot.php`
- Create: `api/app/Notifications/Shipments/ShipmentNotification.php`
- Create: `api/app/Notifications/Shipments/ShipmentAssignedNotification.php`
- Create: `api/app/Services/Shipments/ShipmentNotifier.php`
- Delete: `api/app/Services/Shipments/DriverNotifier.php`
- Delete: `api/app/Notifications/Shipments/ShipmentAssignedMail.php`
- Modify: `api/app/Services/Shipments/ShipmentWorkflow.php` (constructor y `publish()`)
- Modify: `api/app/Services/Shipments/ShipmentService.php` (constructor y `update()`)
- Rename + rewrite: `api/tests/Feature/Shipments/ShipmentAssignedMailTest.php` → `api/tests/Feature/Shipments/ShipmentAssignedNotificationTest.php`
- Modify: `api/tests/Feature/Notifications/MarkdownInjectionTest.php`

**Interfaces:**
- Consumes: `BellData::{make, actor}`, `NotificationPreferences::{wantsMail, SHIPMENTS}` (tarea 1), `SetTenantContext`, `Shipment::isVisibleTo`.
- Produces:
  - `final readonly class ShipmentSnapshot(int $id, string $code, string $pharmacyName, string $centerName, ?Carbon $scheduledAt)`, `ShipmentSnapshot::of(Shipment $shipment): self`, `label(): string` («código · centro», o solo el código sin centro).
  - `abstract class ShipmentNotification extends Notification implements ShouldBeEncrypted, ShouldQueue`: `__construct(int $tenantId, ShipmentSnapshot $shipment, ?array $actor)`, `abstract kind(): string`, `abstract title(): string`, `abstract protected sendsMail(): bool`, `body(): string`, `via(object): list<string>`, `middleware(object, string): list<object>`, `path(): string`, `url(): string`, `toDatabase(object): array`, `protected mail(string $subject, list<string> $lines): MailMessage`, `protected centerLine(): list<string>`.
  - `ShipmentNotifier`: constantes `ASSIGNED`, `DEPARTED`, `DELIVERED`, `FAILED`, `RETURNED`, `TEMPERATURE_OUT_OF_RANGE` (valores de §3) y `KINDS`; `notify(Shipment $shipment, string $kind, User $actor, ?ShipmentTemperatureLog $reading = null): void`. En esta tarea `build()` solo conoce `ASSIGNED`; las tareas 4 y 5 añaden el resto.

- [ ] **Step 1: Reescribir la prueba de la asignación (falla)**

```bash
git mv tests/Feature/Shipments/ShipmentAssignedMailTest.php tests/Feature/Shipments/ShipmentAssignedNotificationTest.php
```

Sustituir el contenido de `api/tests/Feature/Shipments/ShipmentAssignedNotificationTest.php` por:

```php
<?php

declare(strict_types=1);

use App\Jobs\Middleware\SetTenantContext;
use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\Shipments\ShipmentAssignedNotification;
use App\Notifications\Shipments\ShipmentSnapshot;
use App\Services\Shipments\ShipmentNotifier;
use App\Support\Permissions\BaseRole;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * «Farmacia Norte» con el farmacéutico y dos conductores (Ana y Bruno) hacia «Residencia Los Olivos».
 *
 * @return array{tenant: Tenant, a: Pharmacy, pharmacist: User, driver: User, otherDriver: User, center: Center}
 */
function assignedMailScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['name' => 'Pilar', 'last_name' => 'Gómez']);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $otherDriver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Bruno', 'last_name' => 'Bajo']);
    foreach ([$pharmacist, $driver, $otherDriver] as $user) {
        $user->pharmacies()->attach($a->id);
    }
    $center = makeCenter($tenant, [$a], ['nombre_centro' => 'Residencia Los Olivos']);

    return compact('tenant', 'a', 'pharmacist', 'driver', 'otherDriver', 'center');
}

function assignedSnapshot(?Carbon $scheduledAt = null, string $pharmacy = 'Farmacia Norte', string $center = 'Residencia Los Olivos'): ShipmentSnapshot
{
    return new ShipmentSnapshot(12, 'ALB-2026-0007', $pharmacy, $center, $scheduledAt);
}

it('publicar con conductor le envía campana y email en cola, con el cliente en el contexto', function () {
    $s = assignedMailScenario();
    $draft = makeShipment($s['tenant'], $s['a'], $s['center'], ['code' => 'ALB-2026-0007', 'driver_id' => $s['driver']->id]);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/shipments/{$draft->id}/publish")->assertOk();

    Notification::assertSentTo($s['driver'], ShipmentAssignedNotification::class, function (ShipmentAssignedNotification $n, array $channels) use ($s, $draft): bool {
        $middleware = $n->middleware($s['driver'], 'database');

        return $channels === ['database', 'mail']
            && $n->shipment->id === $draft->id
            && $n->shipment->code === 'ALB-2026-0007'
            && $n->shipment->pharmacyName === 'Farmacia Norte'
            && $n->shipment->centerName === 'Residencia Los Olivos'
            && $middleware[0] instanceof SetTenantContext
            && $middleware[0]->tenantId === $s['tenant']->id;
    });
    Notification::assertSentTimes(ShipmentAssignedNotification::class, 1);
    Notification::assertNotSentTo($s['otherDriver'], ShipmentAssignedNotification::class);
});

it('la campana lleva el tipo, el código y el centro, la ruta interna y quién lo publicó', function () {
    $s = assignedMailScenario();
    $draft = makeShipment($s['tenant'], $s['a'], $s['center'], ['code' => 'ALB-2026-0007', 'driver_id' => $s['driver']->id]);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/shipments/{$draft->id}/publish")->assertOk();

    Notification::assertSentTo($s['driver'], ShipmentAssignedNotification::class, fn (ShipmentAssignedNotification $n) => $n->toDatabase($s['driver']) === [
        'kind' => 'shipment.assigned',
        'title' => 'Nuevo albarán asignado',
        'body' => 'ALB-2026-0007 · Residencia Los Olivos',
        'url' => "/albaranes/{$draft->id}",
        'actor' => ['id' => $s['pharmacist']->id, 'name' => 'Pilar Gómez'],
        'subject' => ['type' => 'shipment', 'id' => $draft->id],
    ]);
});

it('con «Albaranes» desactivado el conductor solo recibe la campana', function () {
    $s = assignedMailScenario();
    $s['driver']->forceFill(['notification_preferences' => ['shipments' => false, 'billing' => true]])->save();
    $draft = makeShipment($s['tenant'], $s['a'], $s['center'], ['driver_id' => $s['driver']->id]);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/shipments/{$draft->id}/publish")->assertOk();

    Notification::assertSentTo($s['driver'], ShipmentAssignedNotification::class, fn ($n, array $channels) => $channels === ['database']);
});

it('crear con publish: true envía un aviso; crear un borrador, ninguno', function () {
    $s = assignedMailScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson('/api/shipments', shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['driver']->id]))->assertCreated();
    Notification::assertNothingSent();

    $this->postJson('/api/shipments', shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['driver']->id, 'publish' => true]))->assertCreated();
    Notification::assertSentTimes(ShipmentAssignedNotification::class, 1);
});

it('editar un borrador con publish: true envía un aviso', function () {
    $s = assignedMailScenario();
    $draft = makeShipment($s['tenant'], $s['a'], $s['center'], ['driver_id' => $s['driver']->id]);
    Sanctum::actingAs($s['pharmacist']);

    $this->putJson("/api/shipments/{$draft->id}", shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['driver']->id, 'publish' => true]))->assertOk();

    Notification::assertSentTo($s['driver'], ShipmentAssignedNotification::class);
    Notification::assertSentTimes(ShipmentAssignedNotification::class, 1);
});

it('reasignar un pendiente avisa solo al nuevo conductor; guardarlo sin cambiar de conductor no reenvía nada', function () {
    $s = assignedMailScenario();
    $pending = makeShipment($s['tenant'], $s['a'], $s['center'], ['status' => Shipment::STATUS_PENDING, 'driver_id' => $s['driver']->id]);
    Sanctum::actingAs($s['pharmacist']);

    $this->putJson("/api/shipments/{$pending->id}", shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['driver']->id, 'notes' => 'Portón trasero']))->assertOk();
    Notification::assertNothingSent();

    $this->putJson("/api/shipments/{$pending->id}", shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['otherDriver']->id]))->assertOk();
    Notification::assertSentTo($s['otherDriver'], ShipmentAssignedNotification::class);
    Notification::assertNotSentTo($s['driver'], ShipmentAssignedNotification::class);
    Notification::assertSentTimes(ShipmentAssignedNotification::class, 1);
});

it('cambiar el conductor de un borrador no envía nada (el aviso llega al publicar)', function () {
    $s = assignedMailScenario();
    $draft = makeShipment($s['tenant'], $s['a'], $s['center'], ['driver_id' => $s['driver']->id]);
    Sanctum::actingAs($s['pharmacist']);

    $this->putJson("/api/shipments/{$draft->id}", shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['otherDriver']->id]))->assertOk();

    Notification::assertNothingSent();
});

it('ShipmentNotifier no avisa al conductor si es quien hace la acción, si está inactivo o borrado o si ya no ve el albarán', function (string $case) {
    $s = assignedMailScenario();
    $pending = makeShipment($s['tenant'], $s['a'], $s['center'], ['status' => Shipment::STATUS_PENDING, 'driver_id' => $s['driver']->id]);
    $actor = $case === 'autor' ? $s['driver'] : $s['pharmacist'];
    inTenant($s['tenant'], fn () => match ($case) {
        'autor' => null,
        'inactivo' => $s['driver']->forceFill(['active' => false])->save(),
        'borrado' => $s['driver']->delete(),
        'sin la farmacia' => $s['driver']->pharmacies()->detach(),
    });

    inTenant($s['tenant'], fn () => app(ShipmentNotifier::class)->notify($pending, ShipmentNotifier::ASSIGNED, $actor));

    Notification::assertNothingSent();
})->with(['autor', 'inactivo', 'borrado', 'sin la farmacia']);

it('un tipo de aviso desconocido es un error de programación', function () {
    $s = assignedMailScenario();
    $pending = makeShipment($s['tenant'], $s['a'], $s['center'], ['status' => Shipment::STATUS_PENDING, 'driver_id' => $s['driver']->id]);

    expect(fn () => inTenant($s['tenant'], fn () => app(ShipmentNotifier::class)->notify($pending, 'shipment.cancelled', $s['pharmacist'])))
        ->toThrow(InvalidArgumentException::class);
});

it('el email mantiene asunto, código, farmacia, centro, fecha en Madrid y el botón a la ficha', function () {
    $s = assignedMailScenario();
    $notification = new ShipmentAssignedNotification($s['tenant']->id, assignedSnapshot(Carbon::parse('2026-07-01 08:00:00', 'UTC')), null);
    $message = $notification->toMail($s['driver']);
    $html = (string) $message->render();

    expect($message->subject)->toBe('Nuevo albarán asignado: ALB-2026-0007')
        ->and($message->actionText)->toBe('Ver albarán')
        ->and($message->actionUrl)->toBe(config('gesfar.app.front_url').'/albaranes/12')
        ->and($html)->toContain('ALB-2026-0007')
        ->toContain('Farmacia Norte')
        ->toContain('Residencia Los Olivos')
        ->toContain('01/07/2026 10:00');

    $unscheduled = (string) (new ShipmentAssignedNotification($s['tenant']->id, assignedSnapshot(), null))->toMail($s['driver'])->render();
    expect($unscheduled)->toContain('Sin fecha programada');
});

it('va en cola, cifrado, después del commit y con SetTenantContext', function () {
    $notification = new ShipmentAssignedNotification(1, assignedSnapshot(), null);

    expect($notification)->toBeInstanceOf(ShouldQueue::class)
        ->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($notification->afterCommit)->toBeTrue()
        ->and($notification->via(new User))->toBe(['database', 'mail'])
        ->and($notification->middleware(new User, 'database')[0])->toBeInstanceOf(SetTenantContext::class);
});
```

En `api/tests/Feature/Notifications/MarkdownInjectionTest.php`, cambiar el import `use App\Notifications\Shipments\ShipmentAssignedMail;` por:

```php
use App\Notifications\Shipments\ShipmentAssignedNotification;
use App\Notifications\Shipments\ShipmentSnapshot;
```

y sustituir la prueba `no convierte en enlace el nombre de la farmacia ni del centro en el aviso al conductor` por:

```php
it('no convierte en enlace el nombre de la farmacia ni del centro en el aviso al conductor', function () {
    $notification = new ShipmentAssignedNotification(1, new ShipmentSnapshot(12, 'ALB-2026-0001', EVIL_LINK, EVIL_LINK, null), null);

    $html = renderedHtml($notification->toMail(new User(['name' => 'Ana'])));

    expect($html)->not->toContain('href="https://evil.example"')->and($html)->toContain('Verifica tu cuenta');
});
```

- [ ] **Step 2: Ejecutar las pruebas y comprobar que fallan**

Run: `./vendor/bin/pest tests/Feature/Shipments/ShipmentAssignedNotificationTest.php tests/Feature/Notifications/MarkdownInjectionTest.php`
Expected: FAIL («Class "App\Notifications\Shipments\ShipmentAssignedNotification" not found»).

- [ ] **Step 3: Instantánea, clase base y aviso de asignación**

Crear `api/app/Notifications/Shipments/ShipmentSnapshot.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Shipments;

use App\Models\Shipment;
use Illuminate\Support\Carbon;

/**
 * Datos ya resueltos de un albarán para sus avisos (no el modelo): el job se ejecuta después del commit y, si el
 * cliente se ha purgado, SetTenantContext lo descarta sin tocar la base de datos.
 */
final readonly class ShipmentSnapshot
{
    public function __construct(
        public int $id,
        public string $code,
        public string $pharmacyName,
        public string $centerName,
        public ?Carbon $scheduledAt,
    ) {}

    public static function of(Shipment $shipment): self
    {
        // Se recargan: la edición pudo cambiar la farmacia o el centro.
        $shipment->load(['pharmacy', 'center']);

        return new self(
            $shipment->id,
            $shipment->code,
            (string) $shipment->pharmacy?->name,
            (string) $shipment->center?->nombre_centro,
            $shipment->scheduled_at,
        );
    }

    /**
     * «ALB-2026-0007 · Residencia Los Olivos»; sin centro, solo el código.
     */
    public function label(): string
    {
        return $this->centerName === '' ? $this->code : "{$this->code} · {$this->centerName}";
    }
}
```

Crear `api/app/Notifications/Shipments/ShipmentNotification.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Shipments;

use App\Jobs\Middleware\SetTenantContext;
use App\Models\User;
use App\Support\Notifications\BellData;
use App\Support\Notifications\NotificationPreferences;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Base de los avisos de albaranes (hito 6A, §3 y §4.3): campana siempre y email (grupo «shipments») solo en los que lo
 * llevan. En cola, cifrados, después del commit y dentro del cliente. Los crea únicamente ShipmentNotifier.
 */
abstract class ShipmentNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /**
     * @param  array{id: int, name: string}|null  $actor
     */
    public function __construct(
        public readonly int $tenantId,
        public readonly ShipmentSnapshot $shipment,
        public readonly ?array $actor,
    ) {
        $this->afterCommit();
    }

    abstract public function kind(): string;

    abstract public function title(): string;

    /**
     * Si el aviso sale también por email (según la preferencia «shipments» de quien lo recibe).
     */
    abstract protected function sendsMail(): bool;

    public function body(): string
    {
        return $this->shipment->label();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        $mail = $this->sendsMail()
            && $notifiable instanceof User
            && NotificationPreferences::wantsMail($notifiable, NotificationPreferences::SHIPMENTS);

        return $mail ? ['database', 'mail'] : ['database'];
    }

    /**
     * @return list<object>
     */
    public function middleware(object $notifiable, string $channel): array
    {
        return [new SetTenantContext($this->tenantId)];
    }

    /**
     * Ruta interna de la web (campana).
     */
    public function path(): string
    {
        return '/albaranes/'.$this->shipment->id;
    }

    /**
     * URL completa (botón del email).
     */
    public function url(): string
    {
        return (string) config('gesfar.app.front_url').$this->path();
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return BellData::make($this->kind(), $this->title(), $this->body(), $this->path(), $this->actor, ['type' => 'shipment', 'id' => $this->shipment->id]);
    }

    /**
     * @param  list<string>  $lines
     */
    protected function mail(string $subject, array $lines): MailMessage
    {
        $message = (new MailMessage)->subject($subject)->greeting('Hola');

        foreach ($lines as $line) {
            $message->line($line);
        }

        return $message->action('Ver albarán', $this->url());
    }

    /**
     * @return list<string>
     */
    protected function centerLine(): array
    {
        return $this->shipment->centerName === '' ? [] : ["Centro: {$this->shipment->centerName}"];
    }
}
```

Crear `api/app/Notifications/Shipments/ShipmentAssignedNotification.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Shipments;

use App\Services\Shipments\ShipmentNotifier;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Aviso al conductor de un albarán publicado o reasignado (hito 5, §3.5; hito 6A, §3). Mantiene el asunto y el
 * contenido del antiguo ShipmentAssignedMail.
 */
final class ShipmentAssignedNotification extends ShipmentNotification
{
    public function kind(): string
    {
        return ShipmentNotifier::ASSIGNED;
    }

    public function title(): string
    {
        return 'Nuevo albarán asignado';
    }

    protected function sendsMail(): bool
    {
        return true;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $scheduled = $this->shipment->scheduledAt === null
            ? 'Sin fecha programada'
            : 'Fecha programada: '.$this->shipment->scheduledAt->copy()->timezone((string) config('gesfar.app.display_timezone'))->format('d/m/Y H:i');

        return $this->mail("Nuevo albarán asignado: {$this->shipment->code}", [
            "Se te ha asignado el albarán {$this->shipment->code}.",
            "Farmacia: {$this->shipment->pharmacyName}",
            "Centro: {$this->shipment->centerName}",
            $scheduled,
        ]);
    }
}
```

- [ ] **Step 4: `ShipmentNotifier` y puntos de llamada de la asignación**

Crear `api/app/Services/Shipments/ShipmentNotifier.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Shipments;

use App\Models\Shipment;
use App\Models\ShipmentTemperatureLog;
use App\Models\User;
use App\Notifications\Shipments\ShipmentAssignedNotification;
use App\Notifications\Shipments\ShipmentNotification;
use App\Notifications\Shipments\ShipmentSnapshot;
use App\Support\Notifications\BellData;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use InvalidArgumentException;

/**
 * Único punto que decide los destinatarios de los avisos de albaranes (hito 6A, §2 y §4.3): la asignación va al
 * conductor y el resto a quien creó el albarán; nunca a quien hizo la acción, a inactivos o borrados, ni a quien ya
 * no ve el albarán (shipments.view y Shipment::isVisibleTo, como ShipmentPolicy::view). Se llama dentro de la
 * transacción del flujo: los avisos van con afterCommit y no salen si se deshace.
 */
final class ShipmentNotifier
{
    public const ASSIGNED = 'shipment.assigned';

    public const DEPARTED = 'shipment.departed';

    public const DELIVERED = 'shipment.delivered';

    public const FAILED = 'shipment.failed';

    public const RETURNED = 'shipment.returned';

    public const TEMPERATURE_OUT_OF_RANGE = 'shipment.temperature_out_of_range';

    public const KINDS = [self::ASSIGNED, self::DEPARTED, self::DELIVERED, self::FAILED, self::RETURNED, self::TEMPERATURE_OUT_OF_RANGE];

    public function __construct(private readonly TenantContext $context) {}

    public function notify(Shipment $shipment, string $kind, User $actor, ?ShipmentTemperatureLog $reading = null): void
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException("Tipo de aviso de albarán desconocido: {$kind}.");
        }

        $recipient = $this->recipient($shipment, $kind === self::ASSIGNED ? $shipment->driver_id : $shipment->created_by, $actor);

        if ($recipient === null) {
            return;
        }

        NotificationFacade::send([$recipient], $this->build($shipment, $kind, $actor, $reading));
    }

    private function recipient(Shipment $shipment, ?int $userId, User $actor): ?User
    {
        if ($userId === null || $userId === $actor->id) {
            return null;
        }

        // Sin borrados (SoftDeletes) ni inactivos.
        $user = User::query()->inCurrentTenant()->where('active', true)->find($userId);

        if ($user === null || ! $user->checkPermissionTo('shipments.view') || ! $shipment->isVisibleTo($user)) {
            return null;
        }

        return $user;
    }

    private function build(Shipment $shipment, string $kind, User $actor, ?ShipmentTemperatureLog $reading): ShipmentNotification
    {
        $tenantId = $this->context->id();
        $snapshot = ShipmentSnapshot::of($shipment);
        $by = BellData::actor($actor);

        return match ($kind) {
            self::ASSIGNED => new ShipmentAssignedNotification($tenantId, $snapshot, $by),
            default => throw new InvalidArgumentException("Tipo de aviso de albarán sin clase: {$kind}."),
        };
    }
}
```

> El parámetro `$reading` aún no se usa (lo usa la tarea 5); si Larastan avisa de parámetro sin usar en `build()`, se mantiene: la tarea 5 lo consume. Larastan nivel 6 no comprueba parámetros sin usar.

En `api/app/Services/Shipments/ShipmentWorkflow.php`:
- Sustituir en el constructor `private readonly DriverNotifier $notifier,` por `private readonly ShipmentNotifier $notifier,` (mismo namespace, sin import).
- Sustituir el docblock de `publish()` por:

```php
    /**
     * Borrador → pendiente. Exige un conductor que pueda hacer el reparto (activo, con shipments.deliver y con la
     * farmacia) y le avisa (campana y email, en cola, después del commit). Bloquea antes el cliente: desactivar o borrar
     * al conductor (UserService) también lo bloquea.
     */
```

- Sustituir `$this->notifier->assigned($published);` por `$this->notifier->notify($published, ShipmentNotifier::ASSIGNED, $actor);`.

En `api/app/Services/Shipments/ShipmentService.php`:
- En el constructor, sustituir `private readonly DriverNotifier $notifier,` por `private readonly ShipmentNotifier $notifier,`.
- En `update()`, sustituir `$this->notifier->assigned($locked);` por `$this->notifier->notify($locked, ShipmentNotifier::ASSIGNED, $actor);`.

Borrar los archivos sustituidos:

```bash
git rm app/Services/Shipments/DriverNotifier.php app/Notifications/Shipments/ShipmentAssignedMail.php
```

Comprobar que no queda ninguna referencia:

Run: `grep -rn "DriverNotifier\|ShipmentAssignedMail" app tests routes`
Expected: sin resultados.

- [ ] **Step 5: Ejecutar las pruebas y comprobar que pasan**

Run: `./vendor/bin/pest tests/Feature/Shipments tests/Feature/Notifications`
Expected: PASS (incluidas las pruebas de albaranes existentes, que usan `Notification::fake()` o no tienen destinatarios).

- [ ] **Step 6: Commit**

```bash
git add app/Notifications/Shipments app/Services/Shipments/ShipmentNotifier.php app/Services/Shipments/ShipmentWorkflow.php app/Services/Shipments/ShipmentService.php tests/Feature/Shipments/ShipmentAssignedNotificationTest.php tests/Feature/Notifications/MarkdownInjectionTest.php
git commit -m "$(cat <<'EOF'
feat(api): ShipmentNotifier y aviso de asignación con campana y email

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Task 4: Avisos de salida, entrega, entrega fallida y devolución

**Files:**
- Create: `api/app/Notifications/Shipments/ShipmentDepartedNotification.php`
- Create: `api/app/Notifications/Shipments/ShipmentDeliveredNotification.php`
- Create: `api/app/Notifications/Shipments/ShipmentFailedNotification.php`
- Create: `api/app/Notifications/Shipments/ShipmentReturnedNotification.php`
- Modify: `api/app/Services/Shipments/ShipmentNotifier.php` (`build()`)
- Modify: `api/app/Services/Shipments/ShipmentWorkflow.php` (`depart`, `deliver`, `fail`, `markReturned`, `transition`)
- Modify: `api/tests/Feature/Notifications/MarkdownInjectionTest.php`
- Test: `api/tests/Feature/Notifications/ShipmentNoticesTest.php`

**Interfaces:**
- Consumes: `ShipmentNotification`, `ShipmentSnapshot`, `ShipmentNotifier::notify()` (tarea 3); `recordSentNotifications()` (tarea 1); `signatureDataUri()`, `makeShipment()`, `makeCenter()` (`tests/Pest.php`).
- Produces: `ShipmentDepartedNotification` y `ShipmentDeliveredNotification` (solo campana), `ShipmentFailedNotification` y `ShipmentReturnedNotification` (campana + email «shipments»); `ShipmentWorkflow::transition(..., ?callable $apply = null, ?string $notice = null)` llama a `ShipmentNotifier::notify($locked, $notice, $actor)` dentro de su transacción.

- [ ] **Step 1: Escribir las pruebas que fallan**

Crear `api/tests/Feature/Notifications/ShipmentNoticesTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\Shipments\ShipmentDeliveredNotification;
use App\Notifications\Shipments\ShipmentDepartedNotification;
use App\Notifications\Shipments\ShipmentFailedNotification;
use App\Notifications\Shipments\ShipmentNotification;
use App\Notifications\Shipments\ShipmentReturnedNotification;
use App\Services\Shipments\ShipmentWorkflow;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

/**
 * Pilar (farmacéutica) crea los albaranes de «Farmacia Norte» hacia «Residencia Los Olivos»; Ana es la conductora.
 *
 * @return array{tenant: Tenant, a: Pharmacy, pharmacist: User, driver: User, center: Center}
 */
function noticeScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['name' => 'Pilar', 'last_name' => 'Gómez']);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $pharmacist->pharmacies()->attach($a->id);
    $driver->pharmacies()->attach($a->id);
    $center = makeCenter($tenant, [$a], ['nombre_centro' => 'Residencia Los Olivos']);

    return compact('tenant', 'a', 'pharmacist', 'driver', 'center');
}

/**
 * Albarán ALB-2026-0007 creado por Pilar, con Ana de conductora y sin neveras.
 *
 * @param  array{tenant: Tenant, a: Pharmacy, pharmacist: User, driver: User, center: Center}  $s
 * @param  array<string, mixed>  $attributes
 */
function noticeShipment(array $s, string $status, array $attributes = []): Shipment
{
    return makeShipment($s['tenant'], $s['a'], $s['center'], [
        'code' => 'ALB-2026-0007',
        'status' => $status,
        'driver_id' => $s['driver']->id,
        'created_by' => $s['pharmacist']->id,
        'has_room_cooler' => false,
        'has_cold_chain_cooler' => false,
        'departed_at' => $status === Shipment::STATUS_IN_TRANSIT ? now()->subHour() : null,
        ...$attributes,
    ]);
}

/**
 * @return array<string, mixed>
 */
function noticeActionBody(string $action): array
{
    return match ($action) {
        'depart' => [],
        'deliver' => ['signer_name' => 'María López', 'signature' => signatureDataUri()],
        'fail' => ['reason' => 'Nadie en recepción'],
        'return' => ['reason' => 'Caja dañada'],
    };
}

dataset('avisos de estado', [
    'salida' => ['depart', Shipment::STATUS_PENDING, ShipmentDepartedNotification::class, 'shipment.departed', 'Albarán en ruta', ['database']],
    'entrega' => ['deliver', Shipment::STATUS_IN_TRANSIT, ShipmentDeliveredNotification::class, 'shipment.delivered', 'Albarán entregado', ['database']],
    'fallida' => ['fail', Shipment::STATUS_IN_TRANSIT, ShipmentFailedNotification::class, 'shipment.failed', 'Entrega fallida', ['database', 'mail']],
    'devolución' => ['return', Shipment::STATUS_IN_TRANSIT, ShipmentReturnedNotification::class, 'shipment.returned', 'Devolución registrada', ['database', 'mail']],
]);

it('cada cambio de estado avisa a quien creó el albarán, con su tipo, su texto y sus canales', function (string $action, string $from, string $class, string $kind, string $title, array $channels) {
    Notification::fake();
    $s = noticeScenario();
    $shipment = noticeShipment($s, $from);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/{$action}", noticeActionBody($action))->assertOk();

    Notification::assertSentTo($s['pharmacist'], $class, function (ShipmentNotification $n, array $sent) use ($s, $shipment, $kind, $title, $channels): bool {
        $data = $n->toDatabase($s['pharmacist']);

        return $sent === $channels
            && $data['kind'] === $kind
            && $data['title'] === $title
            && $data['body'] === 'ALB-2026-0007 · Residencia Los Olivos'
            && $data['url'] === "/albaranes/{$shipment->id}"
            && $data['actor'] === ['id' => $s['driver']->id, 'name' => 'Ana Ruiz'];
    });
    Notification::assertNotSentTo($s['driver'], $class);
    Notification::assertCount(1);
})->with('avisos de estado');

it('cancelar no avisa a nadie', function () {
    Notification::fake();
    $s = noticeScenario();
    $shipment = noticeShipment($s, Shipment::STATUS_PENDING);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/shipments/{$shipment->id}/cancel")->assertOk();

    Notification::assertNothingSent();
});

it('quien creó el albarán y registra la acción no se avisa a sí mismo', function () {
    Notification::fake();
    $s = noticeScenario();
    $shipment = noticeShipment($s, Shipment::STATUS_IN_TRANSIT);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/shipments/{$shipment->id}/fail", ['reason' => 'Nadie en recepción'])->assertOk();

    Notification::assertNothingSent();
});

it('no avisa a un creador inactivo, borrado o que ya no ve el albarán', function (string $case) {
    Notification::fake();
    $s = noticeScenario();
    $shipment = noticeShipment($s, Shipment::STATUS_IN_TRANSIT);
    inTenant($s['tenant'], fn () => match ($case) {
        'inactivo' => $s['pharmacist']->forceFill(['active' => false])->save(),
        'borrado' => $s['pharmacist']->delete(),
        'sin la farmacia' => $s['pharmacist']->pharmacies()->detach(),
        'sin shipments.view' => $s['pharmacist']->syncRoles([BaseRole::TECHNICIAN]),
    });
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/fail", ['reason' => 'Nadie en recepción'])->assertOk();

    Notification::assertNothingSent();
})->with(['inactivo', 'borrado', 'sin la farmacia', 'sin shipments.view']);

it('un albarán sin creador no avisa a nadie y la acción no falla', function () {
    Notification::fake();
    $s = noticeScenario();
    $shipment = noticeShipment($s, Shipment::STATUS_IN_TRANSIT, ['created_by' => null]);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/fail", ['reason' => 'Nadie en recepción'])->assertOk();

    Notification::assertNothingSent();
});

it('un albarán sin centro: la campana lleva solo el código y el email no pinta «Centro:»', function () {
    Notification::fake();
    $s = noticeScenario();
    $shipment = noticeShipment($s, Shipment::STATUS_IN_TRANSIT, ['center_id' => null]);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/fail", ['reason' => 'Nadie en recepción'])->assertOk();

    Notification::assertSentTo($s['pharmacist'], ShipmentFailedNotification::class, function (ShipmentFailedNotification $n) use ($s): bool {
        $html = (string) $n->toMail($s['pharmacist'])->render();

        return $n->toDatabase($s['pharmacist'])['body'] === 'ALB-2026-0007'
            && ! str_contains($html, 'Centro:');
    });
});

it('con «Albaranes» desactivado la entrega fallida solo va a la campana', function () {
    Notification::fake();
    $s = noticeScenario();
    $s['pharmacist']->forceFill(['notification_preferences' => ['shipments' => false, 'billing' => true]])->save();
    $shipment = noticeShipment($s, Shipment::STATUS_IN_TRANSIT);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/fail", ['reason' => 'Nadie en recepción'])->assertOk();

    Notification::assertSentTo($s['pharmacist'], ShipmentFailedNotification::class, fn ($n, array $channels) => $channels === ['database']);
});

it('la fallida deja en la campana del creador la fila con su cliente y el data de §4.1, sin el motivo, y le envía el email', function () {
    $s = noticeScenario();
    $shipment = noticeShipment($s, Shipment::STATUS_IN_TRANSIT);
    $sent = recordSentNotifications();
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/fail", ['reason' => 'Nadie en recepción'])->assertOk();

    $row = DB::table('notifications')->sole();
    expect((int) $row->tenant_id)->toBe($s['tenant']->id)
        ->and((int) $row->notifiable_id)->toBe($s['pharmacist']->id)
        ->and($row->type)->toBe(ShipmentFailedNotification::class)
        ->and($row->read_at)->toBeNull()
        ->and(json_decode((string) $row->data, true))->toEqual([
            'kind' => 'shipment.failed',
            'title' => 'Entrega fallida',
            'body' => 'ALB-2026-0007 · Residencia Los Olivos',
            'url' => "/albaranes/{$shipment->id}",
            'actor' => ['id' => $s['driver']->id, 'name' => 'Ana Ruiz'],
            'subject' => ['type' => 'shipment', 'id' => $shipment->id],
        ])
        ->and((string) $row->data)->not->toContain('Nadie en recepción')
        ->and($sent->getArrayCopy())->toEqual([
            ['channel' => 'database', 'notification' => ShipmentFailedNotification::class, 'notifiable' => $s['pharmacist']->id],
            ['channel' => 'mail', 'notification' => ShipmentFailedNotification::class, 'notifiable' => $s['pharmacist']->id],
        ]);
});

it('si la transacción se deshace no se crea ningún aviso ni sale ningún email', function () {
    $s = noticeScenario();
    $shipment = noticeShipment($s, Shipment::STATUS_IN_TRANSIT);
    $sent = recordSentNotifications();
    $workflow = app(ShipmentWorkflow::class);

    expect(fn () => inTenant($s['tenant'], fn () => DB::transaction(function () use ($workflow, $shipment, $s): void {
        $workflow->fail($shipment, $s['driver'], 'Nadie en recepción');

        throw new RuntimeException('Fallo posterior a la acción');
    })))->toThrow(RuntimeException::class, 'Fallo posterior a la acción');

    expect(DB::table('notifications')->count())->toBe(0)
        ->and($sent)->toHaveCount(0)
        ->and(inTenant($s['tenant'], fn () => $shipment->fresh()?->status))->toBe(Shipment::STATUS_IN_TRANSIT);

    // Control: la misma acción confirmada sí deja la campana y el email (el canal real funciona en esta prueba).
    inTenant($s['tenant'], fn () => $workflow->fail($shipment, $s['driver'], 'Nadie en recepción'));

    expect(DB::table('notifications')->where('notifiable_id', $s['pharmacist']->id)->count())->toBe(1)
        ->and(array_column($sent->getArrayCopy(), 'channel'))->toBe(['database', 'mail']);
});
```

En `api/tests/Feature/Notifications/MarkdownInjectionTest.php`, añadir los imports `use App\Notifications\Shipments\ShipmentFailedNotification;` y `use App\Notifications\Shipments\ShipmentReturnedNotification;` y la prueba:

```php
it('no convierte en enlace el nombre del centro en los avisos de entrega fallida y devolución', function () {
    $snapshot = new ShipmentSnapshot(12, 'ALB-2026-0001', 'Farmacia', EVIL_LINK, null);
    $user = new User(['name' => 'Ana']);

    foreach ([new ShipmentFailedNotification(1, $snapshot, null), new ShipmentReturnedNotification(1, $snapshot, null)] as $notification) {
        $html = renderedHtml($notification->toMail($user));

        expect($html)->not->toContain('href="https://evil.example"')->and($html)->toContain('Verifica tu cuenta');
    }
});
```

- [ ] **Step 2: Ejecutar las pruebas y comprobar que fallan**

Run: `./vendor/bin/pest tests/Feature/Notifications/ShipmentNoticesTest.php tests/Feature/Notifications/MarkdownInjectionTest.php`
Expected: FAIL (las clases `Shipment{Departed,Delivered,Failed,Returned}Notification` no existen).

- [ ] **Step 3: Clases de aviso**

Crear `api/app/Notifications/Shipments/ShipmentDepartedNotification.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Shipments;

use App\Services\Shipments\ShipmentNotifier;

/**
 * Salida registrada: a quien creó el albarán, solo campana (hito 6A, §3).
 */
final class ShipmentDepartedNotification extends ShipmentNotification
{
    public function kind(): string
    {
        return ShipmentNotifier::DEPARTED;
    }

    public function title(): string
    {
        return 'Albarán en ruta';
    }

    protected function sendsMail(): bool
    {
        return false;
    }
}
```

Crear `api/app/Notifications/Shipments/ShipmentDeliveredNotification.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Shipments;

use App\Services\Shipments\ShipmentNotifier;

/**
 * Entrega registrada: a quien creó el albarán, solo campana (hito 6A, §3).
 */
final class ShipmentDeliveredNotification extends ShipmentNotification
{
    public function kind(): string
    {
        return ShipmentNotifier::DELIVERED;
    }

    public function title(): string
    {
        return 'Albarán entregado';
    }

    protected function sendsMail(): bool
    {
        return false;
    }
}
```

Crear `api/app/Notifications/Shipments/ShipmentFailedNotification.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Shipments;

use App\Services\Shipments\ShipmentNotifier;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Entrega fallida: a quien creó el albarán, campana y email (hito 6A, §3). El motivo no viaja: es texto libre y puede
 * contener datos de salud.
 */
final class ShipmentFailedNotification extends ShipmentNotification
{
    public function kind(): string
    {
        return ShipmentNotifier::FAILED;
    }

    public function title(): string
    {
        return 'Entrega fallida';
    }

    protected function sendsMail(): bool
    {
        return true;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail("Entrega fallida: {$this->shipment->code}", [
            "No se ha podido entregar el albarán {$this->shipment->code}.",
            ...$this->centerLine(),
        ]);
    }
}
```

Crear `api/app/Notifications/Shipments/ShipmentReturnedNotification.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Shipments;

use App\Services\Shipments\ShipmentNotifier;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Devolución registrada: a quien creó el albarán, campana y email (hito 6A, §3). Sin el motivo.
 */
final class ShipmentReturnedNotification extends ShipmentNotification
{
    public function kind(): string
    {
        return ShipmentNotifier::RETURNED;
    }

    public function title(): string
    {
        return 'Devolución registrada';
    }

    protected function sendsMail(): bool
    {
        return true;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail("Devolución registrada: {$this->shipment->code}", [
            "Se ha registrado la devolución del albarán {$this->shipment->code}.",
            ...$this->centerLine(),
        ]);
    }
}
```

- [ ] **Step 4: `ShipmentNotifier::build()` y `ShipmentWorkflow`**

En `api/app/Services/Shipments/ShipmentNotifier.php`, añadir los imports:

```php
use App\Notifications\Shipments\ShipmentDeliveredNotification;
use App\Notifications\Shipments\ShipmentDepartedNotification;
use App\Notifications\Shipments\ShipmentFailedNotification;
use App\Notifications\Shipments\ShipmentReturnedNotification;
```

y sustituir el `match` de `build()` por:

```php
        return match ($kind) {
            self::ASSIGNED => new ShipmentAssignedNotification($tenantId, $snapshot, $by),
            self::DEPARTED => new ShipmentDepartedNotification($tenantId, $snapshot, $by),
            self::DELIVERED => new ShipmentDeliveredNotification($tenantId, $snapshot, $by),
            self::FAILED => new ShipmentFailedNotification($tenantId, $snapshot, $by),
            self::RETURNED => new ShipmentReturnedNotification($tenantId, $snapshot, $by),
            default => throw new InvalidArgumentException("Tipo de aviso de albarán sin clase: {$kind}."),
        };
```

En `api/app/Services/Shipments/ShipmentWorkflow.php`:

1. En `depart()`, cerrar la llamada a `transition` con el aviso:

```php
    public function depart(Shipment $shipment, User $actor, ?string $occurredAt, ?float $roomTemp, ?float $coldChainTemp): Shipment
    {
        return $this->transition($shipment, 'depart', $actor, null, function (Shipment $locked) use ($actor, $occurredAt, $roomTemp, $coldChainTemp): void {
            $at = OccurredAt::resolve($occurredAt, 'occurred_at');
            $this->evidence->logCoolerReadings($locked, $roomTemp, $coldChainTemp, $at, $actor);
            $locked->departed_at = $at;
        }, ShipmentNotifier::DEPARTED);
    }
```

2. En `deliver()`, cambiar el cierre de la llamada a `transition` de `});` a `}, ShipmentNotifier::DELIVERED);` (justo después de `$locked->forceFill(['arrived_at' => $at, 'completed_at' => $at]);`).

3. Sustituir `fail()`:

```php
    public function fail(Shipment $shipment, User $actor, string $reason): Shipment
    {
        return $this->transition($shipment, 'fail', $actor, $reason, null, ShipmentNotifier::FAILED);
    }
```

4. En `markReturned()`, cambiar el cierre de la llamada a `transition` de `});` a `}, ShipmentNotifier::RETURNED);`.

5. Sustituir `transition()` (docblock incluido):

```php
    /**
     * Esqueleto común: fila bloqueada → transición válida desde el estado ACTUAL (si no, 422 INVALID_TRANSITION) →
     * efectos de la acción → estado, autor y cierre → historial → aviso (hito 6A), todo en la misma transacción: el
     * aviso va con afterCommit y no sale si algo se deshace. Un estado final sin completed_at lo cierra ahora.
     *
     * @param  (callable(Shipment): void)|null  $apply
     * @param  string|null  $notice  uno de ShipmentNotifier::KINDS
     */
    private function transition(Shipment $shipment, string $action, User $actor, ?string $reason, ?callable $apply = null, ?string $notice = null): Shipment
    {
        return DB::transaction(function () use ($shipment, $action, $actor, $reason, $apply, $notice): Shipment {
            $locked = Shipment::query()->whereKey($shipment->id)->lockForUpdate()->firstOrFail();
            $from = $locked->status;
            $to = ShipmentStateMachine::target($action, $from);

            if ($apply !== null) {
                $apply($locked);
            }

            $locked->forceFill(['status' => $to, 'updated_by' => $actor->id]);

            if (ShipmentStateMachine::isFinal($to) && $locked->completed_at === null) {
                $locked->completed_at = now();
            }

            $locked->save();
            ShipmentStatusHistory::record($locked, $from, $to, $actor, $reason);

            if ($notice !== null) {
                $this->notifier->notify($locked, $notice, $actor);
            }

            return $locked;
        });
    }
```

- [ ] **Step 5: Ejecutar las pruebas y comprobar que pasan**

Run: `./vendor/bin/pest tests/Feature/Notifications tests/Feature/Shipments`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Notifications/Shipments app/Services/Shipments/ShipmentNotifier.php app/Services/Shipments/ShipmentWorkflow.php tests/Feature/Notifications/ShipmentNoticesTest.php tests/Feature/Notifications/MarkdownInjectionTest.php
git commit -m "$(cat <<'EOF'
feat(api): avisos de salida, entrega, entrega fallida y devolución a quien creó el albarán

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Task 5: Aviso de temperatura fuera de rango

**Files:**
- Create: `api/app/Notifications/Shipments/ShipmentTemperatureNotification.php`
- Modify: `api/app/Support/Shipments/TemperatureRanges.php` (nuevo `formatCelsius`)
- Modify: `api/app/Services/Shipments/ShipmentEvidence.php` (constructor y `logTemperature`)
- Modify: `api/app/Services/Shipments/ShipmentNotifier.php` (`build()` y `temperature()`)
- Modify: `api/tests/Feature/Notifications/MarkdownInjectionTest.php`
- Test: `api/tests/Feature/Notifications/TemperatureNoticesTest.php`

**Interfaces:**
- Consumes: `ShipmentNotification`, `ShipmentNotifier::notify(..., ?ShipmentTemperatureLog $reading)` (tarea 3); `TemperatureRanges::{LABELS, describe}`; `recordSentNotifications()`.
- Produces:
  - `TemperatureRanges::formatCelsius(float $celsius): string` («27,5 °C», «-1,5 °C», «26 °C»).
  - `ShipmentTemperatureNotification(int $tenantId, ShipmentSnapshot $shipment, ?array $actor, string $coolerLabel, string $reading, string $range)`; `body()` = «{código} · {centro} · {Nevera}: {lectura} (rango {rango})».
  - `ShipmentEvidence::__construct(FileStorage $files, ShipmentNotifier $notifier)`; `logTemperature()` avisa cuando `is_out_of_range`.

- [ ] **Step 1: Escribir las pruebas que fallan**

Crear `api/tests/Feature/Notifications/TemperatureNoticesTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\Shipments\ShipmentDepartedNotification;
use App\Notifications\Shipments\ShipmentTemperatureNotification;
use App\Services\Shipments\ShipmentNotifier;
use App\Support\Permissions\BaseRole;
use App\Support\Shipments\TemperatureRanges;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

/**
 * @return array{tenant: Tenant, a: Pharmacy, pharmacist: User, driver: User, center: Center}
 */
function temperatureScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $pharmacist->pharmacies()->attach($a->id);
    $driver->pharmacies()->attach($a->id);
    $center = makeCenter($tenant, [$a], ['nombre_centro' => 'Residencia Los Olivos']);

    return compact('tenant', 'a', 'pharmacist', 'driver', 'center');
}

/**
 * ALB-2026-0007 creado por la farmacéutica, con nevera de ambiente y conducido por Ana.
 *
 * @param  array{tenant: Tenant, a: Pharmacy, pharmacist: User, driver: User, center: Center}  $s
 * @param  array<string, mixed>  $attributes
 */
function temperatureShipment(array $s, string $status, array $attributes = []): Shipment
{
    return makeShipment($s['tenant'], $s['a'], $s['center'], [
        'code' => 'ALB-2026-0007',
        'status' => $status,
        'driver_id' => $s['driver']->id,
        'created_by' => $s['pharmacist']->id,
        'has_room_cooler' => true,
        'room_cooler_serial' => 'R-9',
        'has_cold_chain_cooler' => false,
        'departed_at' => $status === Shipment::STATUS_IN_TRANSIT ? now()->subHour() : null,
        ...$attributes,
    ]);
}

/**
 * @return list<string>
 */
function temperatureBodies(User $recipient): array
{
    return Notification::sent($recipient, ShipmentTemperatureNotification::class)
        ->map(fn (ShipmentTemperatureNotification $n): string => (string) $n->toDatabase($recipient)['body'])
        ->values()
        ->all();
}

it('formatCelsius usa coma decimal, admite negativos y quita ceros sobrantes', function (float $value, string $expected) {
    expect(TemperatureRanges::formatCelsius($value))->toBe($expected);
})->with([[27.5, '27,5 °C'], [-1.5, '-1,5 °C'], [26.0, '26 °C'], [8.25, '8,25 °C']]);

it('una salida con la lectura fuera de rango avisa de la temperatura y de la salida', function () {
    Notification::fake();
    $s = temperatureScenario();
    $shipment = temperatureShipment($s, Shipment::STATUS_PENDING);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/depart", ['room_temp' => 27.5])->assertOk();

    Notification::assertSentTo($s['pharmacist'], ShipmentTemperatureNotification::class, function (ShipmentTemperatureNotification $n, array $channels) use ($s, $shipment): bool {
        $data = $n->toDatabase($s['pharmacist']);

        return $channels === ['database', 'mail']
            && $data['kind'] === 'shipment.temperature_out_of_range'
            && $data['title'] === 'Temperatura fuera de rango'
            && $data['url'] === "/albaranes/{$shipment->id}";
    });
    expect(temperatureBodies($s['pharmacist']))->toBe(['ALB-2026-0007 · Residencia Los Olivos · Nevera de ambiente: 27,5 °C (rango 15–25 °C)']);
    Notification::assertSentTo($s['pharmacist'], ShipmentDepartedNotification::class);
});

it('una lectura en rango no avisa de temperatura', function () {
    Notification::fake();
    $s = temperatureScenario();
    $shipment = temperatureShipment($s, Shipment::STATUS_PENDING);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/depart", ['room_temp' => 20])->assertOk();

    Notification::assertNotSentTo($s['pharmacist'], ShipmentTemperatureNotification::class);
    Notification::assertSentTo($s['pharmacist'], ShipmentDepartedNotification::class);
});

it('dos neveras fuera de rango en la misma salida: un aviso por lectura, con coma decimal y negativos', function () {
    Notification::fake();
    $s = temperatureScenario();
    $shipment = temperatureShipment($s, Shipment::STATUS_PENDING, ['has_cold_chain_cooler' => true, 'cold_chain_cooler_serial' => 'F-1']);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/depart", ['room_temp' => 26, 'cold_chain_temp' => -1.5])->assertOk();

    expect(temperatureBodies($s['pharmacist']))->toBe([
        'ALB-2026-0007 · Residencia Los Olivos · Nevera de ambiente: 26 °C (rango 15–25 °C)',
        'ALB-2026-0007 · Residencia Los Olivos · Nevera de cadena de frío: -1,5 °C (rango 2–8 °C)',
    ]);
});

it('una lectura suelta fuera de rango avisa; una en rango, no', function () {
    Notification::fake();
    $s = temperatureScenario();
    $shipment = temperatureShipment($s, Shipment::STATUS_IN_TRANSIT);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/temperature-logs", ['cooler_type' => 'room', 'temp_celsius' => 27.5])->assertOk();
    $this->postJson("/api/shipments/{$shipment->id}/temperature-logs", ['cooler_type' => 'room', 'temp_celsius' => 18])->assertOk();

    Notification::assertSentToTimes($s['pharmacist'], ShipmentTemperatureNotification::class, 1);
});

it('con «Albaranes» desactivado el aviso de temperatura solo va a la campana', function () {
    Notification::fake();
    $s = temperatureScenario();
    $s['pharmacist']->forceFill(['notification_preferences' => ['shipments' => false, 'billing' => true]])->save();
    $shipment = temperatureShipment($s, Shipment::STATUS_IN_TRANSIT);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/temperature-logs", ['cooler_type' => 'room', 'temp_celsius' => 30])->assertOk();

    Notification::assertSentTo($s['pharmacist'], ShipmentTemperatureNotification::class, fn ($n, array $channels) => $channels === ['database']);
});

it('el aviso de temperatura necesita la lectura', function () {
    Notification::fake();
    $s = temperatureScenario();
    $shipment = temperatureShipment($s, Shipment::STATUS_IN_TRANSIT);

    expect(fn () => inTenant($s['tenant'], fn () => app(ShipmentNotifier::class)->notify($shipment, ShipmentNotifier::TEMPERATURE_OUT_OF_RANGE, $s['driver'])))
        ->toThrow(InvalidArgumentException::class);
});

it('una entrega que falla después de registrar una lectura fuera de rango no deja ningún aviso', function () {
    $s = temperatureScenario();
    $shipment = temperatureShipment($s, Shipment::STATUS_IN_TRANSIT);
    config(['gesfar.shipments.max_photos' => 0]);
    $sent = recordSentNotifications();
    Sanctum::actingAs($s['driver']);

    $this->post("/api/shipments/{$shipment->id}/deliver", [
        'signer_name' => 'María López',
        'signature' => signatureDataUri(),
        'room_temp' => '30',
        'photo' => UploadedFile::fake()->image('entrega.jpg', 50, 50),
    ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('photo');

    expect(DB::table('shipment_temperature_logs')->count())->toBe(0)
        ->and(DB::table('notifications')->count())->toBe(0)
        ->and($sent)->toHaveCount(0);
});
```

En `api/tests/Feature/Notifications/MarkdownInjectionTest.php`, añadir el import `use App\Notifications\Shipments\ShipmentTemperatureNotification;` y:

```php
it('no convierte en enlace el nombre del centro en el aviso de temperatura', function () {
    $notification = new ShipmentTemperatureNotification(1, new ShipmentSnapshot(12, 'ALB-2026-0001', 'Farmacia', EVIL_LINK, null), null, 'Nevera de ambiente', '27,5 °C', '15–25 °C');

    $html = renderedHtml($notification->toMail(new User(['name' => 'Ana'])));

    expect($html)->not->toContain('href="https://evil.example"')->and($html)->toContain('Verifica tu cuenta');
});
```

- [ ] **Step 2: Ejecutar las pruebas y comprobar que fallan**

Run: `./vendor/bin/pest tests/Feature/Notifications/TemperatureNoticesTest.php tests/Feature/Notifications/MarkdownInjectionTest.php`
Expected: FAIL (`TemperatureRanges::formatCelsius` y `ShipmentTemperatureNotification` no existen).

- [ ] **Step 3: Formato, clase de aviso y llamada desde `ShipmentEvidence`**

En `api/app/Support/Shipments/TemperatureRanges.php`, añadir antes de `private static function number`:

```php
    /**
     * «27,5 °C», «-1,5 °C», «26 °C»: lectura para los avisos, con el mismo formato que los rangos.
     */
    public static function formatCelsius(float $celsius): string
    {
        return self::number($celsius).' °C';
    }
```

Crear `api/app/Notifications/Shipments/ShipmentTemperatureNotification.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Shipments;

use App\Services\Shipments\ShipmentNotifier;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Lectura fuera de rango (salida, entrega o lectura suelta), un aviso por lectura (hito 6A, §3). La nevera, la lectura
 * y el rango llegan ya formateados desde ShipmentNotifier (rango vigente al marcar la lectura).
 */
final class ShipmentTemperatureNotification extends ShipmentNotification
{
    /**
     * @param  array{id: int, name: string}|null  $actor
     */
    public function __construct(
        int $tenantId,
        ShipmentSnapshot $shipment,
        ?array $actor,
        public readonly string $coolerLabel,
        public readonly string $reading,
        public readonly string $range,
    ) {
        parent::__construct($tenantId, $shipment, $actor);
    }

    public function kind(): string
    {
        return ShipmentNotifier::TEMPERATURE_OUT_OF_RANGE;
    }

    public function title(): string
    {
        return 'Temperatura fuera de rango';
    }

    public function body(): string
    {
        return $this->shipment->label()." · {$this->coolerLabel}: {$this->reading} (rango {$this->range})";
    }

    protected function sendsMail(): bool
    {
        return true;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail("Temperatura fuera de rango: {$this->shipment->code}", [
            "Se ha registrado una temperatura fuera de rango en el albarán {$this->shipment->code}.",
            ...$this->centerLine(),
            "{$this->coolerLabel}: {$this->reading} (rango {$this->range})",
        ]);
    }
}
```

En `api/app/Services/Shipments/ShipmentNotifier.php`, añadir los imports `use App\Notifications\Shipments\ShipmentTemperatureNotification;` y `use App\Support\Shipments\TemperatureRanges;`, añadir al `match` de `build()` la línea (antes de `default`):

```php
            self::TEMPERATURE_OUT_OF_RANGE => $this->temperature($tenantId, $snapshot, $by, $reading),
```

y el método privado:

```php
    /**
     * @param  array{id: int, name: string}  $by
     */
    private function temperature(int $tenantId, ShipmentSnapshot $snapshot, array $by, ?ShipmentTemperatureLog $reading): ShipmentTemperatureNotification
    {
        if ($reading === null) {
            throw new InvalidArgumentException('El aviso de temperatura necesita la lectura.');
        }

        return new ShipmentTemperatureNotification(
            $tenantId,
            $snapshot,
            $by,
            TemperatureRanges::LABELS[$reading->cooler_type],
            TemperatureRanges::formatCelsius((float) $reading->temp_celsius),
            TemperatureRanges::describe($reading->cooler_type),
        );
    }
```

En `api/app/Services/Shipments/ShipmentEvidence.php`:
- Sustituir el constructor por `public function __construct(private readonly FileStorage $files, private readonly ShipmentNotifier $notifier) {}` (mismo namespace, sin import).
- Sustituir `logTemperature()`:

```php
    /**
     * Una lectura manual. is_out_of_range se calcula aquí con el rango vigente y no cambia si luego cambia el rango.
     * Fuera de rango, avisa a quien creó el albarán (hito 6A): un aviso por lectura, dentro de la transacción de quien llama.
     */
    public function logTemperature(Shipment $shipment, string $cooler, float $celsius, CarbonInterface $at, User $actor, ?string $notes): ShipmentTemperatureLog
    {
        $log = $shipment->temperatureLogs()->create([
            'cooler_type' => $cooler,
            'temp_celsius' => $celsius,
            'recorded_at' => $at,
            'is_out_of_range' => TemperatureRanges::isOutOfRange($cooler, $celsius),
            'source' => ShipmentTemperatureLog::SOURCE_MANUAL,
            'recorded_by' => $actor->id,
            'notes' => $notes,
        ]);

        if ($log->is_out_of_range) {
            $this->notifier->notify($shipment, ShipmentNotifier::TEMPERATURE_OUT_OF_RANGE, $actor, $log);
        }

        return $log;
    }
```

- [ ] **Step 4: Ejecutar las pruebas y comprobar que pasan**

Run: `./vendor/bin/pest tests/Feature/Notifications tests/Feature/Shipments`
Expected: PASS (`ShipmentEvidenceTest` y `ShipmentDeliveryTest` siguen pasando: sus albaranes no tienen `created_by` o usan `Notification::fake()`).

- [ ] **Step 5: Commit**

```bash
git add app/Notifications/Shipments/ShipmentTemperatureNotification.php app/Support/Shipments/TemperatureRanges.php app/Services/Shipments/ShipmentEvidence.php app/Services/Shipments/ShipmentNotifier.php tests/Feature/Notifications/TemperatureNoticesTest.php tests/Feature/Notifications/MarkdownInjectionTest.php
git commit -m "$(cat <<'EOF'
feat(api): aviso por cada lectura de temperatura fuera de rango

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Task 6: Avisos de facturación en la campana y preferencia «Facturación»

**Files:**
- Create: `api/app/Notifications/Billing/BillingNotification.php`
- Modify: `api/app/Notifications/Billing/TrialEndingNotification.php`
- Modify: `api/app/Notifications/Billing/PaymentFailedNotification.php`
- Modify: `api/app/Notifications/Billing/AccountBlockedNotification.php`
- Modify: `api/app/Notifications/Billing/PurgeWarningNotification.php`
- Modify: `api/app/Services/Billing/BillingNotifier.php`
- Test: `api/tests/Feature/Notifications/BillingNoticesTest.php`

**Interfaces:**
- Consumes: `BellData::make`, `NotificationPreferences::{wantsMail, BILLING}` (tarea 1), `SetTenantContext`, `TenantOwners::of`, `recordSentNotifications()`.
- Produces:
  - `abstract class BillingNotification extends Notification implements ShouldBeEncrypted, ShouldQueue`: `public ?int $tenantId`, `forTenant(int $tenantId): static`, `middleware(object, string): list<object>` (lanza `LogicException` sin cliente), `protected bellAndMail(object $notifiable): list<string>`.
  - `BillingNotifier::notifyOwners(Tenant $tenant, string $type, string $reference, BillingNotification $notification): bool` (fija el cliente con `forTenant`).
  - `toDatabase()` en `TrialEndingNotification`, `PaymentFailedNotification`, `AccountBlockedNotification`; `PurgeWarningNotification` sigue con `['mail']`.

- [ ] **Step 1: Escribir las pruebas que fallan**

Crear `api/tests/Feature/Notifications/BillingNoticesTest.php`:

```php
<?php

declare(strict_types=1);

use App\Jobs\Middleware\SetTenantContext;
use App\Models\User;
use App\Notifications\Billing\AccountBlockedNotification;
use App\Notifications\Billing\BillingNotification;
use App\Notifications\Billing\PaymentFailedNotification;
use App\Notifications\Billing\PurgeWarningNotification;
use App\Notifications\Billing\TrialEndingNotification;
use App\Services\Billing\BillingNotifier;
use App\Support\Permissions\BaseRole;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

function billingNotice(string $kind): BillingNotification
{
    return match ($kind) {
        'billing.trial_ending' => new TrialEndingNotification(3, Carbon::parse('2026-10-13 18:00:00', 'UTC')),
        'billing.payment_failed' => new PaymentFailedNotification,
        'billing.account_blocked' => new AccountBlockedNotification(Carbon::parse('2026-11-09 03:00:00', 'UTC')),
    };
}

dataset('avisos de facturación con campana', [
    'prueba' => ['billing.trial_ending', 'Tu periodo de prueba termina pronto', 'Te quedan 3 días de prueba. Activa tu suscripción para seguir usando Gesfar.'],
    'pago fallido' => ['billing.payment_failed', 'No hemos podido cobrar tu suscripción', 'Revisa o actualiza tu método de pago para no perder el acceso.'],
    'bloqueo' => ['billing.account_blocked', 'Tu cuenta está bloqueada', 'Activa tu suscripción antes del 9 de noviembre de 2026 para conservar tus datos.'],
]);

it('la campana lleva el texto del aviso y lleva a /suscripcion', function (string $kind, string $title, string $body) {
    expect(billingNotice($kind)->toDatabase(new User))->toBe([
        'kind' => $kind,
        'title' => $title,
        'body' => $body,
        'url' => '/suscripcion',
        'actor' => null,
        'subject' => null,
    ]);
})->with('avisos de facturación con campana');

it('van a la campana y al email por defecto, y solo a la campana con «Facturación» desactivado', function (string $kind) {
    $off = (new User)->forceFill(['notification_preferences' => ['shipments' => true, 'billing' => false]]);

    expect(billingNotice($kind)->via(new User))->toBe(['database', 'mail'])
        ->and(billingNotice($kind)->via($off))->toBe(['database']);
})->with('avisos de facturación con campana');

it('el aviso de borrado próximo sigue siendo solo email y sale siempre', function () {
    $off = (new User)->forceFill(['notification_preferences' => ['shipments' => false, 'billing' => false]]);

    expect((new PurgeWarningNotification(7, now()->addDays(7)))->via($off))->toBe(['mail']);
});

it('van en cola, cifrados, después del commit y con el cliente que fija notifyOwners', function () {
    Notification::fake();
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);

    app(BillingNotifier::class)->notifyOwners($tenant, 'payment_failed', 'in_1', new PaymentFailedNotification);

    Notification::assertSentTo($owner, PaymentFailedNotification::class, function (PaymentFailedNotification $n) use ($owner, $tenant): bool {
        $middleware = $n->middleware($owner, 'database');

        return $n instanceof ShouldQueue
            && $n instanceof ShouldBeEncrypted
            && $n->afterCommit === true
            && $n->tenantId === $tenant->id
            && $middleware[0] instanceof SetTenantContext
            && $middleware[0]->tenantId === $tenant->id;
    });
});

it('un aviso de facturación sin cliente no se puede encolar', function () {
    expect(fn () => (new PaymentFailedNotification)->middleware(new User, 'database'))->toThrow(LogicException::class);
});

it('los recordatorios crean la campana de cada Titular una sola vez y con su cliente, lanzados sin contexto', function () {
    $this->travelTo(now()->setTime(9, 0));
    $tenant = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(3)->setTime(18, 0)]);
    $first = makeTenantUser($tenant, role: BaseRole::OWNER);
    $second = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $sent = recordSentNotifications();

    $this->artisan('gesfar:billing-reminders')->assertSuccessful();
    $this->artisan('gesfar:billing-reminders')->assertSuccessful();

    $rows = DB::table('notifications')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('tenant_id')->map(fn ($id) => (int) $id)->unique()->all())->toBe([$tenant->id])
        ->and($rows->pluck('notifiable_id')->map(fn ($id) => (int) $id)->sort()->values()->all())->toBe(collect([$first->id, $second->id])->sort()->values()->all())
        ->and($rows->pluck('type')->unique()->all())->toBe([TrialEndingNotification::class])
        ->and(collect($sent->getArrayCopy())->where('channel', 'mail')->count())->toBe(2)
        ->and(collect($sent->getArrayCopy())->where('notifiable', $pharmacist->id)->count())->toBe(0);
});

it('un Titular con «Facturación» desactivado recibe la campana del bloqueo pero no el email', function () {
    $tenant = makeTenant(['billing_status' => 'trialing', 'trial_ends_at' => now()->subMinute()]);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $owner->forceFill(['notification_preferences' => ['shipments' => true, 'billing' => false]])->save();
    $sent = recordSentNotifications();

    $this->artisan('gesfar:expire-trials')->assertSuccessful();

    expect(DB::table('notifications')->where('notifiable_id', $owner->id)->where('type', AccountBlockedNotification::class)->count())->toBe(1)
        ->and(array_column($sent->getArrayCopy(), 'channel'))->toBe(['database']);
});
```

- [ ] **Step 2: Ejecutar las pruebas y comprobar que fallan**

Run: `./vendor/bin/pest tests/Feature/Notifications/BillingNoticesTest.php`
Expected: FAIL (`BillingNotification` no existe; los avisos no tienen `toDatabase` ni campana).

- [ ] **Step 3: Clase base y avisos de facturación**

Crear `api/app/Notifications/Billing/BillingNotification.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Billing;

use App\Jobs\Middleware\SetTenantContext;
use App\Models\User;
use App\Support\Notifications\NotificationPreferences;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use LogicException;

/**
 * Base de los avisos a los Titulares (hito 2; hito 6A, §3). Salen siempre por BillingNotifier::notifyOwners, que
 * deduplica en tenant_notices y fija el cliente: el canal database lo necesita también en el worker (webhooks y
 * comandos no tienen cliente en el contexto).
 */
abstract class BillingNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public ?int $tenantId = null;

    public function forTenant(int $tenantId): static
    {
        $this->tenantId = $tenantId;

        return $this;
    }

    /**
     * @return list<object>
     */
    public function middleware(object $notifiable, string $channel): array
    {
        if ($this->tenantId === null) {
            throw new LogicException('Aviso de facturación sin cliente: envíalo con BillingNotifier::notifyOwners.');
        }

        return [new SetTenantContext($this->tenantId)];
    }

    /**
     * Campana siempre; email según la preferencia «billing» de quien lo recibe.
     *
     * @return list<string>
     */
    protected function bellAndMail(object $notifiable): array
    {
        $mail = ! $notifiable instanceof User || NotificationPreferences::wantsMail($notifiable, NotificationPreferences::BILLING);

        return $mail ? ['database', 'mail'] : ['database'];
    }
}
```

Sustituir `api/app/Notifications/Billing/TrialEndingNotification.php` por:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Billing;

use App\Support\Notifications\BellData;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;

class TrialEndingNotification extends BillingNotification
{
    public function __construct(public readonly int $daysLeft, public readonly Carbon $trialEndsAt)
    {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $this->bellAndMail($notifiable);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->daysLeft === 1 ? 'Te queda 1 día de prueba en Gesfar' : "Te quedan {$this->daysLeft} días de prueba en Gesfar")
            ->line('Activa tu suscripción para seguir usando Gesfar sin interrupciones.')
            ->action('Activar suscripción', config('gesfar.app.front_url').'/suscripcion');
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        $left = $this->daysLeft === 1 ? 'Te queda 1 día de prueba.' : "Te quedan {$this->daysLeft} días de prueba.";

        return BellData::make('billing.trial_ending', 'Tu periodo de prueba termina pronto', "{$left} Activa tu suscripción para seguir usando Gesfar.", '/suscripcion', null, null);
    }
}
```

Sustituir `api/app/Notifications/Billing/PaymentFailedNotification.php` por:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Billing;

use App\Support\Notifications\BellData;
use Illuminate\Notifications\Messages\MailMessage;

class PaymentFailedNotification extends BillingNotification
{
    public function __construct()
    {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $this->bellAndMail($notifiable);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('No hemos podido cobrar tu suscripción de Gesfar')
            ->line('Stripe reintentará el cobro en los próximos días. Revisa o actualiza tu método de pago para no perder el acceso.')
            ->action('Revisar método de pago', config('gesfar.app.front_url').'/suscripcion');
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return BellData::make('billing.payment_failed', 'No hemos podido cobrar tu suscripción', 'Revisa o actualiza tu método de pago para no perder el acceso.', '/suscripcion', null, null);
    }
}
```

Sustituir `api/app/Notifications/Billing/AccountBlockedNotification.php` por:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Billing;

use App\Support\Notifications\BellData;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;

class AccountBlockedNotification extends BillingNotification
{
    public function __construct(public readonly Carbon $purgeAt)
    {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $this->bellAndMail($notifiable);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Tu cuenta de Gesfar está bloqueada')
            ->line('La suscripción de tu farmacia no está activa y el acceso a Gesfar se ha bloqueado.')
            ->line('Si no la activas, todos los datos de tu cuenta se borrarán definitivamente el '.$this->purgeDate().'.')
            ->action('Activar suscripción', config('gesfar.app.front_url').'/suscripcion');
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return BellData::make('billing.account_blocked', 'Tu cuenta está bloqueada', 'Activa tu suscripción antes del '.$this->purgeDate().' para conservar tus datos.', '/suscripcion', null, null);
    }

    private function purgeDate(): string
    {
        return $this->purgeAt->locale('es')->isoFormat('D [de] MMMM [de] YYYY');
    }
}
```

Sustituir `api/app/Notifications/Billing/PurgeWarningNotification.php` por:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Billing;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;

/**
 * Aviso de borrado definitivo próximo. No está en el catálogo de la campana (hito 6A, §3): solo email y sin
 * preferencia, porque avisa de una pérdida de datos.
 */
class PurgeWarningNotification extends BillingNotification
{
    public function __construct(public readonly int $daysLeft, public readonly Carbon $purgeAt)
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
            ->subject("Los datos de tu cuenta de Gesfar se borrarán en {$this->daysLeft} días")
            ->line('Activa tu suscripción antes del '.$this->purgeAt->locale('es')->isoFormat('D [de] MMMM [de] YYYY').' para conservar tus datos. Después, el borrado es definitivo.')
            ->action('Activar suscripción', config('gesfar.app.front_url').'/suscripcion');
    }
}
```

- [ ] **Step 4: `BillingNotifier` fija el cliente**

Sustituir `api/app/Services/Billing/BillingNotifier.php` por:

```php
<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\Tenant;
use App\Notifications\Billing\BillingNotification;
use App\Support\Billing\TenantOwners;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Throwable;

final class BillingNotifier
{
    /**
     * Envía el aviso a los Titulares una sola vez por (cliente, tipo, referencia): la campana se suma a esta misma
     * deduplicación. Fija el cliente del aviso (SetTenantContext en el worker). Devuelve si se envió.
     */
    public function notifyOwners(Tenant $tenant, string $type, string $reference, BillingNotification $notification): bool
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

        try {
            NotificationFacade::send(TenantOwners::of($tenant), $notification->forTenant($tenant->id));
        } catch (Throwable $e) {
            DB::table('tenant_notices')->where(['tenant_id' => $tenant->id, 'type' => $type, 'reference' => $reference])->delete();

            throw $e;
        }

        return true;
    }
}
```

- [ ] **Step 5: Ejecutar las pruebas y comprobar que pasan**

Run: `./vendor/bin/pest tests/Feature/Notifications/BillingNoticesTest.php tests/Feature/Billing`
Expected: PASS (las pruebas de facturación existentes no cambian: `notifyOwners` sigue con la misma deduplicación y los mismos destinatarios).

- [ ] **Step 6: Commit**

```bash
git add app/Notifications/Billing app/Services/Billing/BillingNotifier.php tests/Feature/Notifications/BillingNoticesTest.php
git commit -m "$(cat <<'EOF'
feat(api): avisos de facturación en la campana con preferencia de email

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Task 7: Limpieza diaria y purga de avisos

**Files:**
- Create: `api/config/gesfar/notifications.php`
- Create: `api/app/Console/Commands/PruneNotifications.php`
- Create: `api/app/Services/Purge/NotificationsPurger.php`
- Modify: `api/routes/console.php`
- Modify: `api/app/Providers/AppServiceProvider.php` (tag `gesfar.purgers`)
- Modify: `api/tests/Feature/Billing/PurgeTenantsTest.php`
- Test: `api/tests/Feature/Notifications/PruneNotificationsTest.php`

**Interfaces:**
- Consumes: `App\Models\Notification`, `TenantContext::runAs`, `makeBellNotification()` (tarea 1), `App\Contracts\TenantDataPurger`.
- Produces: comando `gesfar:prune-notifications` (salida «N avisos borrados.»); `config('gesfar.notifications.prune_read_after_days')` = 90 y `config('gesfar.notifications.prune_all_after_days')` = 180; `NotificationsPurger::purge(Tenant $tenant): void`.

- [ ] **Step 1: Escribir las pruebas que fallan**

Crear `api/tests/Feature/Notifications/PruneNotificationsTest.php`:

```php
<?php

declare(strict_types=1);

use App\Support\Permissions\BaseRole;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

it('borra los leídos de más de 90 días y todos los de más de 180, en todos los clientes', function () {
    $this->travelTo(Carbon::parse('2026-10-10 10:00:00', 'UTC'));
    $a = makeTenant();
    $b = makeTenant();
    $ana = makeTenantUser($a, role: BaseRole::PHARMACIST);
    $bruno = makeTenantUser($b, role: BaseRole::PHARMACIST);
    makeBellNotification($ana, 'Leído hace 91 días', now()->subDays(91), now()->subDays(91));
    $readRecent = makeBellNotification($ana, 'Leído, de hace 89 días', now()->subDays(89), now()->subDay());
    $unread179 = makeBellNotification($ana, 'Sin leer, de hace 179 días', now()->subDays(179));
    makeBellNotification($ana, 'Sin leer, de hace 181 días', now()->subDays(181));
    makeBellNotification($bruno, 'Otro cliente, leído hace 100 días', now()->subDays(100), now()->subDays(95));
    $brunoRecent = makeBellNotification($bruno, 'Otro cliente, reciente');

    $this->artisan('gesfar:prune-notifications')
        ->expectsOutputToContain('3 avisos borrados.')
        ->assertSuccessful();

    expect(DB::table('notifications')->pluck('id')->sort()->values()->all())
        ->toBe(collect([$readRecent->id, $unread179->id, $brunoRecent->id])->sort()->values()->all());
});

it('los plazos salen de la configuración', function () {
    expect(config('gesfar.notifications.prune_read_after_days'))->toBe(90)
        ->and(config('gesfar.notifications.prune_all_after_days'))->toBe(180);
});

it('se programa a diario', function () {
    $this->artisan('schedule:list')
        ->expectsOutputToContain('gesfar:prune-notifications')
        ->assertSuccessful();
});
```

En `api/tests/Feature/Billing/PurgeTenantsTest.php`:
- En `fullTenant()`, justo antes de `return $tenant;`, añadir:

```php
    // Avisos (hito 6A): uno del Titular en la campana.
    makeBellNotification($owner);
```

- En la prueba `borra todos los datos del cliente vencido y deja intactos los demás`, añadir a la cadena de `$survivor` la línea `->and($survivor('notifications'))->toBe(1)` tras `->and($survivor('tenant_notices'))->toBe(1)`.

- [ ] **Step 2: Ejecutar las pruebas y comprobar que fallan**

Run: `./vendor/bin/pest tests/Feature/Notifications/PruneNotificationsTest.php tests/Feature/Billing/PurgeTenantsTest.php`
Expected: FAIL (el comando no existe; la purga choca con la FK restrict de `notifications.tenant_id` al borrar el cliente).

- [ ] **Step 3: Configuración, comando y programación**

Crear `api/config/gesfar/notifications.php`:

```php
<?php

declare(strict_types=1);

return [
    // Retención de los avisos de la campana (hito 6A, §2), por antigüedad del aviso (created_at).
    'prune_read_after_days' => 90,
    'prune_all_after_days' => 180,
];
```

Crear `api/app/Console/Commands/PruneNotifications.php`:

```php
<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Notification;
use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

class PruneNotifications extends Command
{
    protected $signature = 'gesfar:prune-notifications';

    protected $description = 'Borra los avisos leídos de más de 90 días y todos los de más de 180';

    public function handle(TenantContext $context): int
    {
        $readBefore = now()->subDays((int) config('gesfar.notifications.prune_read_after_days'));
        $allBefore = now()->subDays((int) config('gesfar.notifications.prune_all_after_days'));
        $deleted = 0;
        $failed = 0;

        Tenant::query()->eachById(function (Tenant $tenant) use ($context, $readBefore, $allBefore, &$deleted, &$failed): void {
            try {
                $deleted += $context->runAs($tenant, fn (): int => (int) Notification::query()
                    ->where(fn (Builder $query) => $query
                        ->where('created_at', '<', $allBefore)
                        ->orWhere(fn (Builder $read) => $read->whereNotNull('read_at')->where('created_at', '<', $readBefore)))
                    ->delete());
            } catch (Throwable $e) {
                report($e);
                $failed++;
                $this->error("Error al limpiar los avisos del cliente {$tenant->id}: {$e->getMessage()}");
            }
        });

        $this->info("{$deleted} avisos borrados.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
```

En `api/routes/console.php`, añadir al final:

```php
Schedule::command('gesfar:prune-notifications')->dailyAt('04:30')->timezone('Europe/Madrid')->withoutOverlapping()->onOneServer();
```

- [ ] **Step 4: Purgador**

Crear `api/app/Services/Purge/NotificationsPurger.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Purge;

use App\Contracts\TenantDataPurger;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Avisos de la campana del cliente (hito 6A, §4.4). Va antes de CoreTenantPurger: notifications.tenant_id es FK
 * restrict hacia tenants.
 */
final class NotificationsPurger implements TenantDataPurger
{
    public function purge(Tenant $tenant): void
    {
        DB::table('notifications')->where('tenant_id', $tenant->id)->delete();
    }
}
```

En `api/app/Providers/AppServiceProvider.php`, añadir el import `use App\Services\Purge\NotificationsPurger;` y sustituir la línea del tag por:

```php
        $this->app->tag([ShipmentsPurger::class, FilesPurger::class, CentersPurger::class, NotificationsPurger::class, CoreTenantPurger::class], 'gesfar.purgers');
```

- [ ] **Step 5: Ejecutar las pruebas y comprobar que pasan**

Run: `./vendor/bin/pest tests/Feature/Notifications/PruneNotificationsTest.php tests/Feature/Billing/PurgeTenantsTest.php`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add config/gesfar/notifications.php app/Console/Commands/PruneNotifications.php routes/console.php app/Services/Purge/NotificationsPurger.php app/Providers/AppServiceProvider.php tests/Feature/Notifications/PruneNotificationsTest.php tests/Feature/Billing/PurgeTenantsTest.php
git commit -m "$(cat <<'EOF'
feat(api): limpieza diaria de avisos y purga con el cliente

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Task 8: CLAUDE.md y comprobaciones finales

**Files:**
- Modify: `CLAUDE.md` (raíz del repositorio)

**Interfaces:**
- Consumes: todo lo anterior.
- Produces: reglas documentadas para 6B (incidencias enviará sus avisos con esta base).

- [ ] **Step 1: Actualizar `CLAUDE.md`**

En el bloque «Comandos (api/)», sustituir la línea de `schedule:work` por:

```bash
php artisan schedule:work              # ejecuta gesfar:expire-trials, gesfar:billing-reminders, gesfar:purge-tenants y gesfar:prune-notifications en local
```

En «Reglas de arquitectura (no negociables)», en la línea de helpers de prueba (`tests/Pest.php`), añadir tras `geocoder()` (el `FakeGeocoder`): `, makeBellNotification($usuario, $titulo, $creado, $leido)` (aviso de campana ya guardado) y `recordSentNotifications()` (envíos reales por canal, para pruebas sin `Notification::fake()`)`; y cambiar «`assertTenantIsolation($this, $intruso, $idVictima, [...])`» por «`assertTenantIsolation($this, $intruso, $idVictima, [...])` (id entero o UUID)».

Añadir al final de «Reglas de arquitectura (no negociables)»:

```markdown
- **Avisos (hito 6A):** tabla `notifications` con `tenant_id` (modelo `App\Models\Notification`, `BelongsToTenant`; `User::notifications()` lo devuelve) y canal `database` propio (`TenantDatabaseChannel`, enlazado en lugar de `DatabaseChannel`): toma el cliente de `TenantContext` en cada envío y rechaza destinatarios de otro cliente. Toda clase de aviso con campana implementa `ShouldQueue` y `ShouldBeEncrypted`, llama a `afterCommit()` y devuelve `SetTenantContext` en `middleware()` (sin él, el worker no tiene cliente); `toDatabase()` usa `BellData::make()` (`url` interna de la web, textos en español, sin datos de salud, contraseñas ni tokens; los motivos libres no viajan). El email de un aviso lo decide solo `NotificationPreferences::wantsMail($usuario, 'shipments'|'billing')` dentro de su `via()`; los emails de seguridad (contraseñas, invitaciones) no la consultan.
- Los avisos de albaranes solo salen por `ShipmentNotifier::notify($albaran, ShipmentNotifier::X, $autor, $lectura)`, dentro de la transacción del flujo: asignación al conductor, el resto a quien creó el albarán; nunca al autor, a inactivos o borrados, ni a quien no ve el albarán (`shipments.view` + `isVisibleTo`). Los de facturación extienden `BillingNotification` y salen por `BillingNotifier::notifyOwners` (deduplica y fija el cliente). 6B añade sus avisos con el mismo patrón y su grupo en `NotificationPreferences::GROUPS`.
- `Notification::fake()` ignora `afterCommit`: las pruebas de «transacción deshecha» y de filas con `tenant_id` usan los canales reales (cola `sync`) con `recordSentNotifications()`.
- Endpoints de avisos (`api/notifications*`, `api/me/notification-preferences`) en el grupo `tenant.billing`, solo sobre los avisos propios (404 si no): están en `SUBSCRIPTION_EXEMPT_ROUTES` y `SELF_SCOPED_TENANT_ROUTES` de `RouteAuditTest`, que también audita `can:` en las rutas `tenant.billing`. `gesfar:prune-notifications` se programa a diario (plazos en `config/gesfar/notifications.php`) y `NotificationsPurger` va antes de `CoreTenantPurger`.
```

- [ ] **Step 2: Formato**

Run: `composer format`
Expected: Pint corrige el estilo de los archivos nuevos o modificados (si cambia algo, revisar el diff).

- [ ] **Step 3: Lint**

Run: `composer lint`
Expected: PASS sin archivos pendientes.

- [ ] **Step 4: Análisis estático**

Run: `composer analyse`
Expected: `[OK] No errors`. Si Larastan señala la sobrescritura de `User::notifications()` respecto al genérico de `HasDatabaseNotifications` (`MorphMany<DatabaseNotification>` frente a `MorphMany<Notification>`), corregirlo en el docblock de `User::notifications()` con `@return MorphMany<Notification, $this>` (ya está) y, si persiste, añadir encima del método `/** @phpstan-ignore method.childReturnType */` con el identificador exacto que muestre Larastan; no se añaden entradas a `phpstan.neon`.

- [ ] **Step 5: Suite completa**

Run: `composer test`
Expected: PASS (toda la suite, contra `gesfar_test`). No ejecutar `migrate`, `migrate:fresh`, `migrate:refresh` ni `db:wipe` contra `gesfar`.

- [ ] **Step 6: Commit**

```bash
git add ../CLAUDE.md
git commit -m "$(cat <<'EOF'
docs: reglas de avisos del hito 6A en CLAUDE.md

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

Si `composer format` cambió archivos de tareas anteriores, añadirlos en un commit previo `style(api): formato de Pint` con el mismo trailer.

---

## Cobertura de §6 (API)

| Línea de §6 «API» | Prueba |
|---|---|
| Aislamiento: no ve, marca ni borra avisos de otro usuario ni de otro cliente (404) | Tarea 2: «no deja ver, marcar ni borrar avisos de otro usuario…», «aísla los avisos entre clientes» |
| Cada aviso llega a sus destinatarios y no al autor, inactivos, borrados ni a quien no ve el albarán | Tarea 3 (asignación: HTTP y dataset de exclusiones), tarea 4 (dataset de estados y de exclusiones, autor, sin creador), tarea 5 (temperatura), tarea 6 (facturación solo a Titulares) |
| Preferencias: grupo desactivado → solo campana; emails de seguridad siempre | Tarea 1 («los emails de seguridad salen siempre»), tareas 3, 4, 5 («con «Albaranes» desactivado…»), tarea 6 («solo a la campana con «Facturación» desactivado», borrado próximo siempre) |
| Si la transacción se deshace, no se crea ningún aviso | Tarea 4 (transacción envolvente que lanza, canales reales + control) y tarea 5 (entrega que falla tras la lectura, por HTTP) |
| Temperatura: uno por lectura fuera de rango, ninguno en rango | Tarea 5 |
| Facturación: la campana se suma a la deduplicación | Tarea 6 («los recordatorios crean la campana… una sola vez») |
| Contador, marcar uno, marcar todos y borrar | Tarea 2 |
| Funcionan con la suscripción caducada | Tarea 2 |
| Limpieza (90 y 180 días), purga y auditoría de rutas | Tarea 7 (limpieza, programación, `PurgeTenantsTest`), tarea 2 (`RouteAuditTest`) |

## Autorrevisión

1. **Cobertura de la especificación:** §2 (aislamiento, destinatarios, envío en cola con `afterCommit` y `SetTenantContext`, preferencias, retención) → tareas 1, 3–7. §3 (catálogo y textos) → tareas 3–6. §4.1 (migración, `data`, `type`, preferencias, `wantsMail`) → tarea 1. §4.2 (endpoints, `tenant.billing`, 404, `SELF_SCOPED_TENANT_ROUTES`) → tarea 2. §4.3 (`ShipmentNotifier`, puntos de llamada, clases en cola cifradas, `TenantDatabaseChannel`) → tareas 1, 3, 4, 5. §4.4 (comando y purgador) → tarea 7. §6 API → tabla anterior. §7: ninguna tarea toca `gesfar`. Sin huecos.
2. **Marcadores:** ningún «TBD», «TODO» ni «similar a la tarea N»; todo paso de código lleva el código. La única instrucción condicional (Larastan en la tarea 8) indica el cambio exacto.
3. **Coherencia de tipos y nombres:** `ShipmentNotifier::{ASSIGNED, DEPARTED, DELIVERED, FAILED, RETURNED, TEMPERATURE_OUT_OF_RANGE, KINDS}` y `notify(Shipment, string, User, ?ShipmentTemperatureLog)` iguales en las tareas 3, 4 y 5; `ShipmentNotification::__construct(int, ShipmentSnapshot, ?array)` y `ShipmentTemperatureNotification` con los tres campos de texto; `ShipmentSnapshot(int $id, string $code, string $pharmacyName, string $centerName, ?Carbon $scheduledAt)` igual en código y pruebas; `BillingNotification::forTenant()` y `notifyOwners(..., BillingNotification)`; `makeBellNotification(User, string, ?CarbonInterface, ?CarbonInterface)` y `recordSentNotifications()` con las mismas firmas en todas las pruebas; `NotificationInbox` solo lo usa `NotificationController`.
4. **Review Focus:** las cinco líneas tienen prueba en su tarea (1 y 6; 2; 2; 4; 5).
