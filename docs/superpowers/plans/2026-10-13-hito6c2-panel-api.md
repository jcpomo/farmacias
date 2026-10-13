# Hito 6C-2: Plan de implementación del panel de inicio en la API

> **Para agentes que ejecuten este plan:** usad obligatoriamente la sub-skill superpowers:subagent-driven-development (recomendada) o superpowers:executing-plans para ir tarea por tarea. Los pasos usan casillas (`- [ ]`) para el seguimiento.

**Objetivo (Goal):** que `GET /dashboard` devuelva a cada usuario, según sus permisos y lo que ve, los albaranes de hoy y de la semana, los que están en ruta, las incidencias pendientes y el tamaño de su cliente, con un filtro opcional por farmacia.

**Arquitectura (Architecture):**
- Un único servicio, `App\Services\Dashboard\DashboardSummary`, calcula los tres bloques (`shipments`, `incidents`, `counts`) siempre sobre los scopes de visibilidad existentes (`Shipment::visibleTo`, `Incident::visibleTo`, `Center::visibleTo`, `Pharmacy::visibleTo`, `User::visibleTo`), con consultas agregadas `GROUP BY status` y sin caché.
- «Hoy» y «esta semana» (lunes a domingo) los da `App\Support\Dashboard\DashboardPeriod` como intervalos semiabiertos `[inicio, fin)` en UTC calculados en `display_timezone`, igual que los filtros de fecha del listado de albaranes (`scheduled_at`).
- Controller fino (`DashboardController`, invocable) → FormRequest (`DashboardRequest`: `filter[pharmacy_id]` validado como `pharmacy_id` con `TenantExists` + `VisibleTo`) → servicio. Ruta en el grupo `tenant` con `->can('dashboard.view')`.

**Stack técnico (Tech Stack):** Laravel 12, PHP 8.4, Sanctum, Spatie Permission (teams), Carbon 3, Pest, Pint, Larastan nivel 6, MariaDB (`gesfar_test` para las pruebas).

**Especificación (Spec):** `docs/superpowers/specs/2026-10-13-gesfar-hito6c-panel-auditoria-design.md` (§2 «Panel» y «Fechas del panel», §4 completo, la parte «API, panel» de §6 y «6C-2» de §7). El plan web 6C-3 consume tal cual la forma JSON de la sección «Contrato para la web».

**Orden de ejecución:** este plan se ejecuta DESPUÉS del 6C-1 (API de auditoría) en la rama `feature/hito6c-panel-auditoria`, pero no consume nada de él: no llama a `Audit::record()` (el panel es de solo lectura) ni depende de sus tablas. Si 6C-1 ya tocó `routes/api.php` o `CLAUDE.md`, las ediciones de este plan se hacen sobre lo que haya (los anclajes elegidos son líneas que 6C-1 no cambia).

## Desviaciones del contrato

Ninguna en la ruta, el permiso, el parámetro ni los nombres de campos de §4. Concreciones que la web debe conocer (están en «Contrato para la web»):
- **El error 422 del filtro va en `pharmacy_id`** (no en `filter.pharmacy_id`), como dice §4: `{message, code: "VALIDATION_FAILED", errors: {pharmacy_id: [...]}}`.
- **`counts` nunca es `null`:** siempre es un objeto `{centers, pharmacies, users}` y lo que puede ser `null` es cada recuento (no hay un permiso propio del bloque).
- **`upcoming[].center` puede ser `null`** (un albarán sin centro: la columna admite `null`, reservada para el tipo domicilio). La web debe tolerarlo.
- **Un `filter[pharmacy_id]` vacío o que no es texto** (`filter[pharmacy_id][]=1`) se ignora, como en los listados (`ListQuery::filter`): el panel responde como sin filtro. Cualquier otro valor que no sea una farmacia visible y viva (`abc`, `0`, `-1`, un id de otro cliente, una farmacia en la papelera) → 422.
- **Desempates:** `upcoming` por `scheduled_at` y después `id` ascendentes; `pending` por `created_at` y después `id` ascendentes.

## Global Constraints (restricciones globales)

- Todas las reglas de `CLAUDE.md` siguen vigentes; en particular:
  - `declare(strict_types=1)` en todo archivo PHP nuevo; código en inglés, textos al usuario en español;
  - el cliente actual sale solo de la sesión (grupo `tenant`); nunca de la URL ni del cuerpo;
  - los FormRequest con ids de cliente usan `new TenantExists(Modelo::class)` (y `VisibleTo` para exigir que se vea), nunca `exists:`;
  - parámetros de consulta leídos con `ListQuery::filter()` / `ListQuery::stringParam()`, nunca castear `$request->string()`; filtros comprobados con `!== null`;
  - toda ruta nueva del grupo `tenant` declara `->can(...)` y queda cubierta por `tests/Feature/Security/RouteAuditTest.php`;
  - respuestas correctas `{data}`; errores con `{message, code, errors?}` (el renderer ya lo hace con `ValidationException`);
  - Controller fino → FormRequest → Service; sin repositorios;
  - commits convencionales en español (`feat(api): …`, `test(api): …`, `docs: …`) con el trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Valores literales de la especificación:
  - ruta `GET /dashboard`, `->can('dashboard.view')`, grupo `tenant`;
  - parámetro `filter[pharmacy_id]`: solo farmacias visibles y vivas (`Pharmacy::visibleTo`); otra → 422 en `pharmacy_id`;
  - respuesta `{data: {shipments, incidents, counts}}`; `shipments` `null` sin `shipments.view`, `incidents` `null` sin `incidents.view`; en `counts`, `centers` `null` sin `centers.view`, `pharmacies` `null` sin `pharmacies.view`, `users` `null` sin `users.view`;
  - estados de albarán en este orden: `draft`, `pending`, `in_transit`, `delivered`, `failed`, `returned`, `cancelled`;
  - «hoy» y «esta semana» (lunes a domingo) en `display_timezone` (`config('gesfar.app.display_timezone')`, `Europe/Madrid`) sobre `scheduled_at`;
  - listas de hasta 5 (`upcoming`: pendientes o en ruta de hoy, por hora ascendente; `pending`: incidencias sin resolver, de la más antigua a la más nueva);
  - sin papelera en albaranes; centros y usuarios: solo activos; farmacias: no cambian con el filtro;
  - consultas agregadas con `GROUP BY status`; sin caché; lógica en `App\Services\Dashboard\DashboardSummary`.
- **Sin dependencias nuevas** (ni composer ni pnpm), **sin permisos nuevos** (`dashboard.view` ya está en `config/gesfar/permissions.php` y en los cuatro roles base), **sin códigos de error nuevos** y **sin migraciones**.
- **Ningún comando destructivo contra la base de desarrollo `gesfar`:** prohibidos siempre `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `db:wipe`, `DROP` y los seeders que vacían tablas. Ninguna tarea de este plan ejecuta `php artisan migrate`. Las pruebas van contra `gesfar_test` con `composer test` / `./vendor/bin/pest` (RefreshDatabase). Las comprobaciones finales son solo `composer format`, `composer lint`, `composer analyse`, `composer test` y `composer audit`.
- Las pruebas de fechas fijan el reloj con `$this->travelTo(Carbon::parse('…', 'UTC'))` (Laravel restaura el reloj al acabar cada prueba).
- Pest no admite dos funciones globales con el mismo nombre: los helpers de cada archivo de prueba llevan nombres propios con el prefijo `panel`/`dashboard` (`panelShipmentScenario`, `panelStatusCounts`, `panelIncidentScenario`, `panelCountsScenario`, `dashboardApiScenario`, `dashboardFor`). Solo se comparten los de `tests/Pest.php` y `tests/Support/*`.
- Todos los comandos se ejecutan desde `api/` salvo que se indique otra cosa.

## Review Focus

1. **`filter[pharmacy_id]` malformado:** `abc`, `0`, `-1` y `99999999999999999999` → 422 en `pharmacy_id`, nunca un 500; `filter[pharmacy_id][]=1` y `filter[pharmacy_id]=` se ignoran (200, lo mismo que sin filtro). Lo prueba la tarea 5.
2. **Farmacia en la papelera:** filtrar por ella es 422 también para el Titular (no está «viva»), y no cuenta en `counts.pharmacies`. Lo prueban las tareas 4 y 5.
3. **Cambio de hora (domingo 25/10/2026, día de 25 horas en Madrid):** «hoy» va de 24/10 22:00 a 25/10 23:00 UTC y la semana termina el 25/10 a las 23:00 UTC; un albarán a las 22:30 UTC cuenta hoy y uno a las 23:00 UTC ya no. Lo prueban las tareas 1 y 2.
4. **Lo que no ocupa sitio no cuenta:** usuarios inactivos, borrados (también un borrado que sigue `active`) y Super-administradores; centros pendientes, inactivos y en la papelera; farmacias en la papelera; incidencias de un centro borrado; albaranes en la papelera. Lo prueban las tareas 2, 3 y 4.
5. **Farmacéutico sin farmacias asignadas:** el panel responde 200 con todo a cero y listas vacías (`counts.users` = 1, él mismo), y cualquier `filter[pharmacy_id]` → 422. Lo prueba la tarea 5.

## Mapa de archivos

| Archivo | Responsabilidad | Tarea |
|---|---|---|
| `app/Support/Dashboard/DashboardPeriod.php` | «Hoy» y «esta semana» en `display_timezone` como `[inicio, fin)` en UTC | 1 |
| `app/Services/Dashboard/DashboardSummary.php` | Bloque `shipments` (constantes `LIST_LIMIT`, `SHIPMENT_STATUSES`) | 2 |
| `app/Services/Dashboard/DashboardSummary.php` | Bloque `incidents` | 3 |
| `app/Services/Dashboard/DashboardSummary.php` | Bloque `counts` | 4 |
| `app/Services/Dashboard/DashboardSummary.php` (`for`), `app/Http/Requests/DashboardRequest.php`, `app/Http/Controllers/DashboardController.php`, `routes/api.php` | Permisos por bloque, filtro con 422, endpoint | 5 |
| `CLAUDE.md` | Reglas del panel | 6 |

Pruebas nuevas en `tests/Feature/Dashboard/`: `DashboardPeriodTest.php` (1), `DashboardShipmentsTest.php` (2), `DashboardIncidentsTest.php` (3), `DashboardCountsTest.php` (4) y `DashboardApiTest.php` (5). `RouteAuditTest` no cambia: la ruta nueva entra en sus comprobaciones generales (autenticación, grupo `tenant`, orden de middleware y `can:`).

## Decisiones donde la especificación no concreta

1. **Intervalos semiabiertos en UTC:** «hoy» = `[00:00 de hoy, 00:00 de mañana)` y «semana» = `[lunes 00:00, lunes siguiente 00:00)` en `display_timezone`, pasados a UTC. Se suma un día / una semana en la zona local (no 24 h / 168 h), así que el día del cambio de hora dura 25 o 23 horas. Es el mismo criterio que `ShipmentController::day()` (`date_from` / `date_to` + 1 día), de modo que el enlace «Hoy» de la web con `date_from = date_to = hoy` devuelve exactamente lo que cuenta el panel. La semana se fija con `startOfWeek(CarbonInterface::MONDAY)` explícito (Carbon 3 puede tomar el primer día de la semana del *locale*).
2. **`week` incluye hoy** (es la semana actual completa, de lunes a domingo, también los días ya pasados y los que faltan).
3. **`in_transit_now`** no mira fechas, pero sí la visibilidad y el filtro de farmacia (§4: «Con el filtro, solo los de esa farmacia» se aplica a todo el bloque).
4. **El filtro de farmacia se valida aunque no se tenga `pharmacies.view`:** basta con que la farmacia sea visible (`Pharmacy::visibleTo`), como pide §4. Una técnica con la farmacia asignada puede filtrar por ella.
5. **Con el filtro**, `incidents` y `counts.centers` usan los centros que atiende esa farmacia (`center_pharmacy`), y `counts.users`, los usuarios asignados a ella (`pharmacy_user`): el Titular, que ve todo sin estar asignado, no cuenta en `users` con el filtro.
6. **Albaranes de una farmacia en la papelera** con `pharmacies.access_all`: siguen la regla de `Shipment::visibleTo` (el panel no añade condiciones de visibilidad propias), igual que el listado.
7. **`counts.users`** usa `User::visibleTo` (ya filtra por cliente, así que nunca cuenta Super-administradores) más `active = true`; `SoftDeletes` excluye a los borrados.
8. **Fechas en ISO 8601 UTC** (`toIso8601String()`), como el resto de la API (`2026-10-13T09:00:00+00:00`).
9. **Persona** = `{id, name}` con `name` = nombre y apellidos (`ShipmentResource::person`).

## Contrato para la web (6C-3)

`GET /api/dashboard` (opcional `?filter[pharmacy_id]=3`) → 200:

```json
{
  "data": {
    "shipments": {
      "today": { "draft": 1, "pending": 2, "in_transit": 0, "delivered": 0, "failed": 0, "returned": 0, "cancelled": 0 },
      "week": { "draft": 1, "pending": 2, "in_transit": 0, "delivered": 0, "failed": 0, "returned": 0, "cancelled": 0 },
      "in_transit_now": 0,
      "upcoming": [
        {
          "id": 41,
          "code": "ALB-2026-0001",
          "status": "pending",
          "center": { "id": 4, "name": "Residencia Los Olivos" },
          "scheduled_at": "2026-10-13T09:00:00+00:00",
          "driver": { "id": 12, "name": "Rubén Mora" }
        },
        {
          "id": 43,
          "code": "ALB-2026-0003",
          "status": "pending",
          "center": { "id": 6, "name": "Residencia Mar Azul" },
          "scheduled_at": "2026-10-13T11:00:00+00:00",
          "driver": null
        }
      ]
    },
    "incidents": {
      "open": 1,
      "in_progress": 1,
      "pending": [
        {
          "id": 7,
          "code": "INC-2026-0001",
          "title": "Nevera de la planta 2 sin frío",
          "status": "open",
          "center": { "id": 4, "name": "Residencia Los Olivos" },
          "created_at": "2026-10-10T09:00:00+00:00"
        }
      ]
    },
    "counts": { "centers": 2, "pharmacies": 2, "users": 4 }
  }
}
```

- `shipments` es `null` sin `shipments.view`; `incidents`, `null` sin `incidents.view`; `counts` siempre es un objeto, y cada recuento es `null` sin `centers.view` / `pharmacies.view` / `users.view`.
- `upcoming` (hasta 5): pendientes o en ruta con `scheduled_at` hoy, por hora ascendente. `center` y `driver` pueden ser `null`.
- `pending` (hasta 5): incidencias `open` o `in_progress`, de la más antigua a la más nueva (`created_at`).
- Sin `dashboard.view` → 403 `FORBIDDEN`. Farmacia no válida → 422 `VALIDATION_FAILED` con `errors.pharmacy_id`.

---

### Task 1: «Hoy» y «esta semana» en `display_timezone`

**Files:**
- Create: `api/app/Support/Dashboard/DashboardPeriod.php`
- Test: `api/tests/Feature/Dashboard/DashboardPeriodTest.php`

**Interfaces:**
- Consumes: `config('gesfar.app.display_timezone')`.
- Produces: `App\Support\Dashboard\DashboardPeriod::today(): array{0: CarbonImmutable, 1: CarbonImmutable}` y `DashboardPeriod::week(): array{0: CarbonImmutable, 1: CarbonImmutable}`; inicio incluido y fin excluido, ambos en UTC.

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Dashboard/DashboardPeriodTest.php`:

```php
<?php

declare(strict_types=1);

use App\Support\Dashboard\DashboardPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $range
 * @return array{0: string, 1: string}
 */
function panelRange(array $range): array
{
    expect($range[0]->getTimezone()->getName())->toBe('UTC')
        ->and($range[1]->getTimezone()->getName())->toBe('UTC');

    return [$range[0]->toDateTimeString(), $range[1]->toDateTimeString()];
}

it('hoy y la semana (lunes a domingo) son los de Madrid, pasados a UTC', function () {
    // Martes 13/10/2026 a las 23:30 en Madrid (UTC+2).
    $this->travelTo(Carbon::parse('2026-10-13 21:30:00', 'UTC'));

    expect(panelRange(DashboardPeriod::today()))->toBe(['2026-10-12 22:00:00', '2026-10-13 22:00:00'])
        ->and(panelRange(DashboardPeriod::week()))->toBe(['2026-10-11 22:00:00', '2026-10-18 22:00:00']);
});

it('a las 00:30 en Madrid ya es el día siguiente aunque en UTC siga siendo el anterior', function () {
    $this->travelTo(Carbon::parse('2026-10-13 22:30:00', 'UTC'));

    expect(panelRange(DashboardPeriod::today()))->toBe(['2026-10-13 22:00:00', '2026-10-14 22:00:00'])
        ->and(panelRange(DashboardPeriod::week()))->toBe(['2026-10-11 22:00:00', '2026-10-18 22:00:00']);
});

it('el domingo a las 23:59:59 sigue en la semana; el lunes a las 00:00 empieza la siguiente', function () {
    $this->travelTo(Carbon::parse('2026-10-18 21:59:59', 'UTC'));
    expect(panelRange(DashboardPeriod::week()))->toBe(['2026-10-11 22:00:00', '2026-10-18 22:00:00']);

    // La semana del 19/10 termina tras el cambio de hora del 25/10: el lunes 26 a las 00:00 (UTC+1) son las 23:00 UTC.
    $this->travelTo(Carbon::parse('2026-10-18 22:00:00', 'UTC'));
    expect(panelRange(DashboardPeriod::week()))->toBe(['2026-10-18 22:00:00', '2026-10-25 23:00:00']);
});

it('el día del cambio de hora dura 25 horas', function () {
    $this->travelTo(Carbon::parse('2026-10-25 12:00:00', 'UTC'));

    expect(panelRange(DashboardPeriod::today()))->toBe(['2026-10-24 22:00:00', '2026-10-25 23:00:00'])
        ->and(panelRange(DashboardPeriod::week()))->toBe(['2026-10-18 22:00:00', '2026-10-25 23:00:00']);
});

it('usa la zona horaria configurada en display_timezone', function () {
    config(['gesfar.app.display_timezone' => 'America/New_York']);
    // Lunes 12/10/2026 a las 23:00 en Nueva York (UTC-4), martes 13 en UTC.
    $this->travelTo(Carbon::parse('2026-10-13 03:00:00', 'UTC'));

    expect(panelRange(DashboardPeriod::today()))->toBe(['2026-10-12 04:00:00', '2026-10-13 04:00:00'])
        ->and(panelRange(DashboardPeriod::week()))->toBe(['2026-10-12 04:00:00', '2026-10-19 04:00:00']);
});
```

- [ ] **Step 2: Ejecutar la prueba y ver que falla**

Run: `./vendor/bin/pest tests/Feature/Dashboard/DashboardPeriodTest.php`
Expected: FAIL con `Class "App\Support\Dashboard\DashboardPeriod" not found`.

- [ ] **Step 3: Implementar `DashboardPeriod`**

Crear `api/app/Support/Dashboard/DashboardPeriod.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Dashboard;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * «Hoy» y «esta semana» (lunes a domingo) del panel (hito 6C, §2 y §4) en display_timezone, como intervalos [inicio,
 * fin) en UTC para comparar con scheduled_at. El fin se calcula sumando un día o una semana en la zona local: el día del
 * cambio de hora dura 23 o 25 horas, igual que los filtros date_from/date_to del listado de albaranes.
 */
final class DashboardPeriod
{
    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function today(): array
    {
        $start = self::localNow()->startOfDay();

        return [$start->utc(), $start->addDay()->utc()];
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function week(): array
    {
        // Lunes explícito: Carbon 3 puede tomar el primer día de la semana del locale.
        $start = self::localNow()->startOfWeek(CarbonInterface::MONDAY);

        return [$start->utc(), $start->addWeek()->utc()];
    }

    private static function localNow(): CarbonImmutable
    {
        return now()->toImmutable()->setTimezone((string) config('gesfar.app.display_timezone'));
    }
}
```

- [ ] **Step 4: Ejecutar la prueba y ver que pasa**

Run: `./vendor/bin/pest tests/Feature/Dashboard/DashboardPeriodTest.php`
Expected: PASS (5 pruebas).

- [ ] **Step 5: Commit**

```bash
git add app/Support/Dashboard/DashboardPeriod.php tests/Feature/Dashboard/DashboardPeriodTest.php
git commit -m "$(cat <<'MSG'
feat(api): periodos de hoy y semana del panel en display_timezone

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 2: Bloque de albaranes del panel

**Files:**
- Create: `api/app/Services/Dashboard/DashboardSummary.php`
- Test: `api/tests/Feature/Dashboard/DashboardShipmentsTest.php`

**Interfaces:**
- Consumes: `DashboardPeriod::today()`, `DashboardPeriod::week()` (tarea 1); `Shipment::scopeVisibleTo(Builder, User)`, constantes `Shipment::STATUS_*`; `ShipmentResource::person(?User): ?array`; helpers `makeTenant()`, `makeTenantUser()`, `makeCenter()`, `makeShipment()`, `inTenant()`.
- Produces:
  - `App\Services\Dashboard\DashboardSummary` (clase `final`, sin dependencias en el constructor; se resuelve con `app(DashboardSummary::class)`).
  - `DashboardSummary::LIST_LIMIT = 5`.
  - `DashboardSummary::SHIPMENT_STATUSES = ['draft', 'pending', 'in_transit', 'delivered', 'failed', 'returned', 'cancelled']` (con las constantes de `Shipment`).
  - `DashboardSummary::shipments(User $user, ?Pharmacy $pharmacy = null): array{today: array<string, int>, week: array<string, int>, in_transit_now: int, upcoming: array<int, array<string, mixed>>}`. No comprueba `shipments.view` (lo hace `for()` en la tarea 5).

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Dashboard/DashboardShipmentsTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Dashboard\DashboardSummary;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Carbon;

/**
 * Albaranes del panel con el reloj en el martes 13/10/2026 a las 08:00 UTC (10:00 en Madrid): hoy es [12/10 22:00,
 * 13/10 22:00) UTC y la semana, [11/10 22:00, 18/10 22:00) UTC. Norte atiende Los Olivos y El Pinar; Sur, Mar Azul.
 * Rubén Mora es conductor de Norte. El 0009 está en la papelera.
 *
 * @return array{tenant: Tenant, north: Pharmacy, south: Pharmacy, olivos: Center, pinar: Center, mar: Center, owner: User, driver: User}
 */
function panelShipmentScenario(): array
{
    $tenant = makeTenant();
    $north = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    $south = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Sur']));
    $olivos = makeCenter($tenant, [$north], ['nombre_centro' => 'Residencia Los Olivos']);
    $pinar = makeCenter($tenant, [$north], ['nombre_centro' => 'Residencia El Pinar']);
    $mar = makeCenter($tenant, [$south], ['nombre_centro' => 'Residencia Mar Azul']);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Rubén', 'last_name' => 'Mora']);
    $driver->pharmacies()->attach($north->id);

    $rows = [
        // número, farmacia, centro, estado, conductor, scheduled_at (UTC)
        ['0001', $north, $olivos, Shipment::STATUS_PENDING, $driver, '2026-10-13 09:00:00'],
        ['0002', $north, $pinar, Shipment::STATUS_IN_TRANSIT, $driver, '2026-10-13 07:00:00'],
        ['0003', $north, $olivos, Shipment::STATUS_DRAFT, $driver, '2026-10-13 10:00:00'],
        ['0004', $north, $olivos, Shipment::STATUS_DELIVERED, $driver, '2026-10-13 06:00:00'],
        ['0005', $south, $mar, Shipment::STATUS_PENDING, null, '2026-10-13 11:00:00'],
        ['0006', $north, $olivos, Shipment::STATUS_PENDING, null, '2026-10-13 12:00:00'],
        ['0007', $north, $olivos, Shipment::STATUS_PENDING, $driver, '2026-10-15 09:00:00'],
        ['0008', $north, $olivos, Shipment::STATUS_IN_TRANSIT, $driver, '2026-10-12 15:00:00'],
        ['0009', $north, $olivos, Shipment::STATUS_CANCELLED, $driver, '2026-10-13 09:30:00'],
        ['0010', $south, $mar, Shipment::STATUS_FAILED, null, '2026-10-20 09:00:00'],
        // Domingo 11/10 a las 23:59:59 en Madrid: semana anterior.
        ['0011', $north, $olivos, Shipment::STATUS_RETURNED, null, '2026-10-11 21:59:59'],
        // Martes 13/10 a las 00:00 en Madrid: primer instante de hoy.
        ['0012', $north, $pinar, Shipment::STATUS_FAILED, null, '2026-10-12 22:00:00'],
        // Miércoles 14/10 a las 00:00 en Madrid: ya no es hoy, sí esta semana.
        ['0013', $north, $pinar, Shipment::STATUS_CANCELLED, null, '2026-10-13 22:00:00'],
        // Domingo 18/10 a las 23:59:59 en Madrid: último instante de la semana.
        ['0014', $north, $olivos, Shipment::STATUS_DELIVERED, $driver, '2026-10-18 21:59:59'],
    ];

    foreach ($rows as [$number, $pharmacy, $center, $status, $assignee, $at]) {
        makeShipment($tenant, $pharmacy, $center, [
            'code' => "ALB-2026-{$number}", 'status' => $status, 'driver_id' => $assignee?->id, 'scheduled_at' => $at,
        ]);
    }

    inTenant($tenant, fn () => Shipment::query()->where('code', 'ALB-2026-0009')->firstOrFail()->delete());

    return compact('tenant', 'north', 'south', 'olivos', 'pinar', 'mar', 'owner', 'driver');
}

/**
 * Recuentos por estado con todas las claves, en el orden del contrato, y los no indicados a cero.
 *
 * @param  array<string, int>  $nonZero
 * @return array<string, int>
 */
function panelStatusCounts(array $nonZero = []): array
{
    return array_merge(array_fill_keys(DashboardSummary::SHIPMENT_STATUSES, 0), $nonZero);
}

/**
 * @return array{today: array<string, int>, week: array<string, int>, in_transit_now: int, upcoming: array<int, array<string, mixed>>}
 */
function panelShipments(Tenant $tenant, User $user, ?Pharmacy $pharmacy = null): array
{
    return inTenant($tenant, fn () => app(DashboardSummary::class)->shipments($user, $pharmacy));
}

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-13 08:00:00', 'UTC'));
});

it('el Titular ve los recuentos de hoy y de la semana por estado, sin la papelera', function () {
    $s = panelShipmentScenario();
    $result = panelShipments($s['tenant'], $s['owner']);

    expect($result['today'])->toBe(panelStatusCounts(['draft' => 1, 'pending' => 3, 'in_transit' => 1, 'delivered' => 1, 'failed' => 1]))
        ->and($result['week'])->toBe(panelStatusCounts(['draft' => 1, 'pending' => 4, 'in_transit' => 2, 'delivered' => 2, 'failed' => 1, 'cancelled' => 1]))
        ->and($result['in_transit_now'])->toBe(2);
});

it('los próximos de hoy son los pendientes o en ruta, por hora, con la forma del contrato', function () {
    $s = panelShipmentScenario();
    $result = panelShipments($s['tenant'], $s['owner']);

    expect(array_column($result['upcoming'], 'code'))->toBe(['ALB-2026-0002', 'ALB-2026-0001', 'ALB-2026-0005', 'ALB-2026-0006']);

    $first = inTenant($s['tenant'], fn () => Shipment::query()->where('code', 'ALB-2026-0002')->firstOrFail());

    expect($result['upcoming'][0])->toBe([
        'id' => $first->id,
        'code' => 'ALB-2026-0002',
        'status' => 'in_transit',
        'center' => ['id' => $s['pinar']->id, 'name' => 'Residencia El Pinar'],
        'scheduled_at' => '2026-10-13T07:00:00+00:00',
        'driver' => ['id' => $s['driver']->id, 'name' => 'Rubén Mora'],
    ])->and($result['upcoming'][2]['driver'])->toBeNull();
});

it('con una farmacia, solo cuentan sus albaranes', function () {
    $s = panelShipmentScenario();
    $north = panelShipments($s['tenant'], $s['owner'], $s['north']);
    $south = panelShipments($s['tenant'], $s['owner'], $s['south']);

    expect($north['today'])->toBe(panelStatusCounts(['draft' => 1, 'pending' => 2, 'in_transit' => 1, 'delivered' => 1, 'failed' => 1]))
        ->and($north['week'])->toBe(panelStatusCounts(['draft' => 1, 'pending' => 3, 'in_transit' => 2, 'delivered' => 2, 'failed' => 1, 'cancelled' => 1]))
        ->and($north['in_transit_now'])->toBe(2)
        ->and(array_column($north['upcoming'], 'code'))->toBe(['ALB-2026-0002', 'ALB-2026-0001', 'ALB-2026-0006'])
        ->and($south['today'])->toBe(panelStatusCounts(['pending' => 1]))
        ->and($south['week'])->toBe(panelStatusCounts(['pending' => 1]))
        ->and($south['in_transit_now'])->toBe(0)
        ->and(array_column($south['upcoming'], 'code'))->toBe(['ALB-2026-0005']);
});

it('el conductor solo cuenta los suyos y nunca los borradores', function () {
    $s = panelShipmentScenario();
    $result = panelShipments($s['tenant'], $s['driver']);

    expect($result['today'])->toBe(panelStatusCounts(['pending' => 1, 'in_transit' => 1, 'delivered' => 1]))
        ->and($result['week'])->toBe(panelStatusCounts(['pending' => 2, 'in_transit' => 2, 'delivered' => 2]))
        ->and($result['in_transit_now'])->toBe(2)
        ->and(array_column($result['upcoming'], 'code'))->toBe(['ALB-2026-0002', 'ALB-2026-0001']);
});

it('muestra como mucho 5 próximos, por hora y, a igual hora, por id', function () {
    $s = panelShipmentScenario();
    $tenant = makeTenant();
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $center = makeCenter($tenant, [$pharmacy]);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);

    foreach (['L1' => '12:00', 'L2' => '08:00', 'L3' => '15:00', 'L4' => '09:00', 'L5' => '08:00', 'L6' => '20:00', 'L7' => '10:00'] as $code => $time) {
        makeShipment($tenant, $pharmacy, $center, ['code' => $code, 'status' => Shipment::STATUS_PENDING, 'scheduled_at' => "2026-10-13 {$time}:00"]);
    }

    expect(array_column(panelShipments($tenant, $owner)['upcoming'], 'code'))->toBe(['L2', 'L5', 'L4', 'L7', 'L1'])
        ->and(panelShipments($tenant, $owner)['today'])->toBe(panelStatusCounts(['pending' => 7]))
        // El otro cliente no se mezcla.
        ->and(panelShipments($s['tenant'], $s['owner'])['today']['pending'])->toBe(3);
});

it('un albarán sin centro sale con center null', function () {
    $s = panelShipmentScenario();
    makeShipment($s['tenant'], $s['north'], $s['olivos'], [
        'code' => 'ALB-2026-0099', 'status' => Shipment::STATUS_PENDING, 'center_id' => null, 'scheduled_at' => '2026-10-13 21:00:00',
    ]);

    $upcoming = panelShipments($s['tenant'], $s['owner'])['upcoming'];

    expect(end($upcoming))->toMatchArray(['code' => 'ALB-2026-0099', 'center' => null]);
});

it('el día del cambio de hora cuenta 25 horas y la semana acaba el lunes a las 00:00 de Madrid', function () {
    $this->travelTo(Carbon::parse('2026-10-25 12:00:00', 'UTC'));
    $tenant = makeTenant();
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $center = makeCenter($tenant, [$pharmacy]);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);

    $rows = [
        'D1' => '2026-10-25 22:30:00', // domingo 23:30 (UTC+1): hoy y semana
        'D2' => '2026-10-25 23:00:00', // lunes 26 a las 00:00: ni hoy ni semana
        'D3' => '2026-10-24 21:59:00', // sábado 23:59 (UTC+2): semana, no hoy
        'D4' => '2026-10-18 22:00:00', // lunes 19 a las 00:00: primer instante de la semana
        'D5' => '2026-10-18 21:59:59', // domingo 18 a las 23:59:59: semana anterior
    ];

    foreach ($rows as $code => $at) {
        makeShipment($tenant, $pharmacy, $center, ['code' => $code, 'status' => Shipment::STATUS_PENDING, 'scheduled_at' => $at]);
    }

    $result = panelShipments($tenant, $owner);

    expect($result['today'])->toBe(panelStatusCounts(['pending' => 1]))
        ->and($result['week'])->toBe(panelStatusCounts(['pending' => 3]))
        ->and(array_column($result['upcoming'], 'code'))->toBe(['D1']);
});
```

- [ ] **Step 2: Ejecutar la prueba y ver que falla**

Run: `./vendor/bin/pest tests/Feature/Dashboard/DashboardShipmentsTest.php`
Expected: FAIL con `Class "App\Services\Dashboard\DashboardSummary" not found`.

- [ ] **Step 3: Implementar `DashboardSummary` con el bloque de albaranes**

Crear `api/app/Services/Dashboard/DashboardSummary.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Http\Resources\ShipmentResource;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\User;
use App\Support\Dashboard\DashboardPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Panel de inicio (hito 6C, §4). Todo sale de los scopes de visibilidad de cada módulo (nunca de condiciones propias),
 * con recuentos GROUP BY status y sin caché. $pharmacy llega ya validada como visible y viva (DashboardRequest).
 */
final class DashboardSummary
{
    /** Tamaño de las listas cortas (upcoming y pending). */
    public const LIST_LIMIT = 5;

    /** Claves de los recuentos de albaranes, en el orden del contrato con la web. */
    public const SHIPMENT_STATUSES = [
        Shipment::STATUS_DRAFT,
        Shipment::STATUS_PENDING,
        Shipment::STATUS_IN_TRANSIT,
        Shipment::STATUS_DELIVERED,
        Shipment::STATUS_FAILED,
        Shipment::STATUS_RETURNED,
        Shipment::STATUS_CANCELLED,
    ];

    /**
     * Albaranes visibles (sin papelera): recuentos por estado de hoy y de la semana (scheduled_at en display_timezone),
     * los que están en ruta (sin fecha) y hasta 5 pendientes o en ruta de hoy por hora. Los borradores solo cuentan si
     * la visibilidad los incluye (el conductor nunca los ve).
     *
     * @return array{today: array<string, int>, week: array<string, int>, in_transit_now: int, upcoming: array<int, array<string, mixed>>}
     */
    public function shipments(User $user, ?Pharmacy $pharmacy = null): array
    {
        $pharmacyId = $pharmacy?->id;
        [$todayFrom, $todayTo] = DashboardPeriod::today();
        [$weekFrom, $weekTo] = DashboardPeriod::week();

        $upcoming = $this->shipmentQuery($user, $pharmacyId)
            ->whereIn('shipments.status', [Shipment::STATUS_PENDING, Shipment::STATUS_IN_TRANSIT])
            ->where('shipments.scheduled_at', '>=', $todayFrom)
            ->where('shipments.scheduled_at', '<', $todayTo)
            ->with(['center', 'driver'])
            ->orderBy('shipments.scheduled_at')
            ->orderBy('shipments.id')
            ->limit(self::LIST_LIMIT)
            ->get();

        return [
            'today' => $this->shipmentCounts($this->shipmentQuery($user, $pharmacyId), $todayFrom, $todayTo),
            'week' => $this->shipmentCounts($this->shipmentQuery($user, $pharmacyId), $weekFrom, $weekTo),
            'in_transit_now' => $this->shipmentQuery($user, $pharmacyId)
                ->where('shipments.status', Shipment::STATUS_IN_TRANSIT)
                ->count(),
            'upcoming' => $upcoming->map(function (Shipment $shipment): array {
                $center = $shipment->center;

                return [
                    'id' => $shipment->id,
                    'code' => $shipment->code,
                    'status' => $shipment->status,
                    'center' => $center === null ? null : ['id' => $center->id, 'name' => $center->nombre_centro],
                    'scheduled_at' => $shipment->scheduled_at?->toIso8601String(),
                    'driver' => ShipmentResource::person($shipment->driver),
                ];
            })->values()->all(),
        ];
    }

    /**
     * @return Builder<Shipment>
     */
    private function shipmentQuery(User $user, ?int $pharmacyId): Builder
    {
        $query = Shipment::query()->visibleTo($user);

        if ($pharmacyId !== null) {
            $query->where('shipments.pharmacy_id', $pharmacyId);
        }

        return $query;
    }

    /**
     * Recuento por estado de los albaranes con scheduled_at en [$from, $to), con todas las claves (las que faltan, 0).
     *
     * @param  Builder<Shipment>  $query
     * @return array<string, int>
     */
    private function shipmentCounts(Builder $query, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $totals = $query
            ->where('shipments.scheduled_at', '>=', $from)
            ->where('shipments.scheduled_at', '<', $to)
            ->select('shipments.status')
            ->selectRaw('count(*) as total')
            ->groupBy('shipments.status')
            ->toBase()
            ->pluck('total', 'status');

        $counts = [];

        foreach (self::SHIPMENT_STATUSES as $status) {
            $counts[$status] = (int) $totals->get($status, 0);
        }

        return $counts;
    }
}
```

- [ ] **Step 4: Ejecutar la prueba y ver que pasa**

Run: `./vendor/bin/pest tests/Feature/Dashboard/DashboardShipmentsTest.php`
Expected: PASS (7 pruebas).

- [ ] **Step 5: Análisis estático del archivo nuevo**

Run: `composer analyse`
Expected: `[OK] No errors`. Si Larastan marca `$center->nombre_centro` o `$shipment->driver` (propiedades de relación), dejar el `assert($center instanceof Center)` dentro de la rama no nula; no se añaden entradas a `phpstan.neon`.

- [ ] **Step 6: Commit**

```bash
git add app/Services/Dashboard/DashboardSummary.php tests/Feature/Dashboard/DashboardShipmentsTest.php
git commit -m "$(cat <<'MSG'
feat(api): bloque de albaranes del panel de inicio

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 3: Bloque de incidencias del panel

**Files:**
- Modify: `api/app/Services/Dashboard/DashboardSummary.php`
- Test: `api/tests/Feature/Dashboard/DashboardIncidentsTest.php`

**Interfaces:**
- Consumes: `DashboardSummary::LIST_LIMIT` (tarea 2); `Incident::scopeVisibleTo(Builder, User)` (centros de `Center::visibleTo` con `incidents.view`; un centro borrado oculta sus incidencias), constantes `Incident::STATUS_*`; helpers `incidentScenario()`, `makeIncident()`, `makeCenter()`.
- Produces: `DashboardSummary::incidents(User $user, ?Pharmacy $pharmacy = null): array{open: int, in_progress: int, pending: array<int, array<string, mixed>>}`. No comprueba `incidents.view` (lo hace `for()` en la tarea 5).

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Dashboard/DashboardIncidentsTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Incident;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Dashboard\DashboardSummary;

/**
 * incidentScenario() (Norte atiende Los Olivos y El Pinar; Ana Ruiz, técnica de Los Olivos; Eva Sanz, de El Pinar) más
 * «Farmacia Sur» con «Residencia Mar Azul» y «Residencia Cerrada» (Norte), borrada después de abrir su incidencia.
 *
 * @return array{tenant: Tenant, pharmacy: Pharmacy, south: Pharmacy, center: Center, otherCenter: Center, mar: Center, owner: User, pharmacist: User, technician: User, outsider: User, first: Incident}
 */
function panelIncidentScenario(): array
{
    $s = incidentScenario();
    $south = inTenant($s['tenant'], fn () => Pharmacy::factory()->create(['name' => 'Farmacia Sur']));
    $mar = makeCenter($s['tenant'], [$south], ['nombre_centro' => 'Residencia Mar Azul']);
    $closed = makeCenter($s['tenant'], [$s['pharmacy']], ['nombre_centro' => 'Residencia Cerrada']);

    $first = makeIncident($s['tenant'], $s['center'], $s['technician'], ['code' => 'INC-2026-0001', 'created_at' => '2026-10-10 09:00:00']);
    makeIncident($s['tenant'], $s['otherCenter'], $s['pharmacist'], ['code' => 'INC-2026-0002', 'status' => Incident::STATUS_IN_PROGRESS, 'created_at' => '2026-10-11 09:00:00']);
    makeIncident($s['tenant'], $mar, $s['owner'], ['code' => 'INC-2026-0003', 'created_at' => '2026-10-12 09:00:00']);
    makeIncident($s['tenant'], $s['center'], $s['technician'], ['code' => 'INC-2026-0004', 'status' => Incident::STATUS_RESOLVED, 'created_at' => '2026-10-09 09:00:00']);
    makeIncident($s['tenant'], $closed, $s['owner'], ['code' => 'INC-2026-0005', 'created_at' => '2026-10-08 09:00:00']);

    inTenant($s['tenant'], fn () => $closed->delete());

    return [...$s, 'south' => $south, 'mar' => $mar, 'first' => $first];
}

/**
 * @return array{open: int, in_progress: int, pending: array<int, array<string, mixed>>}
 */
function panelIncidents(Tenant $tenant, User $user, ?Pharmacy $pharmacy = null): array
{
    return inTenant($tenant, fn () => app(DashboardSummary::class)->incidents($user, $pharmacy));
}

it('el Titular ve los recuentos y las pendientes de la más antigua a la más nueva, sin resueltas ni centros borrados', function () {
    $s = panelIncidentScenario();
    $result = panelIncidents($s['tenant'], $s['owner']);

    expect($result['open'])->toBe(2)
        ->and($result['in_progress'])->toBe(1)
        ->and(array_column($result['pending'], 'code'))->toBe(['INC-2026-0001', 'INC-2026-0002', 'INC-2026-0003'])
        ->and($result['pending'][0])->toBe([
            'id' => $s['first']->id,
            'code' => 'INC-2026-0001',
            'title' => 'Nevera de la planta 2 sin frío',
            'status' => 'open',
            'center' => ['id' => $s['center']->id, 'name' => 'Residencia Los Olivos'],
            'created_at' => '2026-10-10T09:00:00+00:00',
        ]);
});

it('con una farmacia, solo las de los centros que atiende', function () {
    $s = panelIncidentScenario();
    $north = panelIncidents($s['tenant'], $s['owner'], $s['pharmacy']);
    $south = panelIncidents($s['tenant'], $s['owner'], $s['south']);

    expect([$north['open'], $north['in_progress']])->toBe([1, 1])
        ->and(array_column($north['pending'], 'code'))->toBe(['INC-2026-0001', 'INC-2026-0002'])
        ->and([$south['open'], $south['in_progress']])->toBe([1, 0])
        ->and(array_column($south['pending'], 'code'))->toBe(['INC-2026-0003']);
});

it('cada persona ve las de sus centros', function () {
    $s = panelIncidentScenario();
    $pharmacist = panelIncidents($s['tenant'], $s['pharmacist']);
    $technician = panelIncidents($s['tenant'], $s['technician']);
    $outsider = panelIncidents($s['tenant'], $s['outsider']);

    expect([$pharmacist['open'], $pharmacist['in_progress']])->toBe([1, 1])
        ->and(array_column($pharmacist['pending'], 'code'))->toBe(['INC-2026-0001', 'INC-2026-0002'])
        ->and([$technician['open'], $technician['in_progress']])->toBe([1, 0])
        ->and(array_column($technician['pending'], 'code'))->toBe(['INC-2026-0001'])
        ->and([$outsider['open'], $outsider['in_progress']])->toBe([0, 1])
        ->and(array_column($outsider['pending'], 'code'))->toBe(['INC-2026-0002']);
});

it('muestra como mucho 5 pendientes, de la más antigua a la más nueva y, a igual fecha, por id', function () {
    $s = incidentScenario();
    $days = ['L1' => '05', 'L2' => '01', 'L3' => '07', 'L4' => '03', 'L5' => '01', 'L6' => '06', 'L7' => '02'];

    foreach ($days as $code => $day) {
        makeIncident($s['tenant'], $s['center'], $s['owner'], ['code' => $code, 'created_at' => "2026-10-{$day} 09:00:00"]);
    }

    makeIncident($s['tenant'], $s['center'], $s['owner'], ['code' => 'R1', 'status' => Incident::STATUS_RESOLVED, 'created_at' => '2026-09-30 09:00:00']);

    $result = panelIncidents($s['tenant'], $s['owner']);

    expect(array_column($result['pending'], 'code'))->toBe(['L2', 'L5', 'L7', 'L4', 'L1'])
        ->and($result['open'])->toBe(7);
});
```

- [ ] **Step 2: Ejecutar la prueba y ver que falla**

Run: `./vendor/bin/pest tests/Feature/Dashboard/DashboardIncidentsTest.php`
Expected: FAIL con `Call to undefined method App\Services\Dashboard\DashboardSummary::incidents()`.

- [ ] **Step 3: Añadir el bloque de incidencias**

En `api/app/Services/Dashboard/DashboardSummary.php`, añadir los imports (en orden alfabético con los existentes):

```php
use App\Models\Center;
use App\Models\Incident;
use Illuminate\Support\Facades\DB;
```

Y, justo después del método `shipments()`, añadir:

```php
    /**
     * Incidencias visibles: recuentos de abiertas y en curso y hasta 5 sin resolver, de la más antigua a la más nueva.
     * Con $pharmacy, las de los centros que atiende esa farmacia.
     *
     * @return array{open: int, in_progress: int, pending: array<int, array<string, mixed>>}
     */
    public function incidents(User $user, ?Pharmacy $pharmacy = null): array
    {
        $pharmacyId = $pharmacy?->id;

        $totals = $this->incidentQuery($user, $pharmacyId)
            ->whereIn('incidents.status', [Incident::STATUS_OPEN, Incident::STATUS_IN_PROGRESS])
            ->select('incidents.status')
            ->selectRaw('count(*) as total')
            ->groupBy('incidents.status')
            ->toBase()
            ->pluck('total', 'status');

        $pending = $this->incidentQuery($user, $pharmacyId)
            ->where('incidents.status', '!=', Incident::STATUS_RESOLVED)
            ->with('center')
            ->orderBy('incidents.created_at')
            ->orderBy('incidents.id')
            ->limit(self::LIST_LIMIT)
            ->get();

        return [
            'open' => (int) $totals->get(Incident::STATUS_OPEN, 0),
            'in_progress' => (int) $totals->get(Incident::STATUS_IN_PROGRESS, 0),
            'pending' => $pending->map(function (Incident $incident): array {
                $center = $incident->center;
                assert($center instanceof Center);

                return [
                    'id' => $incident->id,
                    'code' => $incident->code,
                    'title' => $incident->title,
                    'status' => $incident->status,
                    'center' => ['id' => $center->id, 'name' => $center->nombre_centro],
                    'created_at' => $incident->created_at?->toIso8601String(),
                ];
            })->values()->all(),
        ];
    }
```

Y, junto a los demás métodos privados (después de `shipmentCounts()`), añadir:

```php
    /**
     * @return Builder<Incident>
     */
    private function incidentQuery(User $user, ?int $pharmacyId): Builder
    {
        $query = Incident::query()->visibleTo($user);

        if ($pharmacyId !== null) {
            $query->whereIn('incidents.center_id', DB::table('center_pharmacy')->where('pharmacy_id', $pharmacyId)->select('center_id'));
        }

        return $query;
    }
```

- [ ] **Step 4: Ejecutar las pruebas y ver que pasan**

Run: `./vendor/bin/pest tests/Feature/Dashboard`
Expected: PASS (las de las tareas 1 a 3).

- [ ] **Step 5: Commit**

```bash
git add app/Services/Dashboard/DashboardSummary.php tests/Feature/Dashboard/DashboardIncidentsTest.php
git commit -m "$(cat <<'MSG'
feat(api): bloque de incidencias del panel de inicio

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 4: Recuentos de centros, farmacias y usuarios

**Files:**
- Modify: `api/app/Services/Dashboard/DashboardSummary.php`
- Test: `api/tests/Feature/Dashboard/DashboardCountsTest.php`

**Interfaces:**
- Consumes: `Center::scopeVisibleTo(Builder, User, bool = false)`, `Center::STATUS_ACTIVE`; `Pharmacy::scopeVisibleTo(Builder, User)`; `User::scopeVisibleTo(Builder, User)` (incluye `inCurrentTenant()`); `incidentScenario()`, `makeCenter()`, `makeTenantUser()`.
- Produces: `DashboardSummary::counts(User $user, ?Pharmacy $pharmacy = null): array{centers: int|null, pharmacies: int|null, users: int|null}`. Cada recuento es `null` sin `centers.view`, `pharmacies.view` o `users.view`.

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Dashboard/DashboardCountsTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Dashboard\DashboardSummary;
use App\Support\Permissions\BaseRole;

/**
 * incidentScenario() más: «Farmacia Sur» con «Residencia Mar Azul» y Pedro Sur (farmacéutico de Sur); centros de Norte
 * que no cuentan (inactivo, pendiente y en la papelera); una farmacia en la papelera; un farmacéutico inactivo, una
 * técnica borrada (sigue active) y un Super-administrador.
 *
 * @return array{tenant: Tenant, pharmacy: Pharmacy, south: Pharmacy, owner: User, pharmacist: User, technician: User, outsider: User}
 */
function panelCountsScenario(): array
{
    $s = incidentScenario();
    $tenant = $s['tenant'];
    $south = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Sur']));
    makeCenter($tenant, [$south], ['nombre_centro' => 'Residencia Mar Azul']);
    makeCenter($tenant, [$s['pharmacy']], ['nombre_centro' => 'Residencia Cerrada', 'status' => Center::STATUS_INACTIVE]);
    makeCenter($tenant, [$s['pharmacy']], ['nombre_centro' => 'Residencia Nueva', 'status' => Center::STATUS_PENDING]);
    $old = makeCenter($tenant, [$s['pharmacy']], ['nombre_centro' => 'Residencia Vieja']);
    $closedPharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Antigua']));

    inTenant($tenant, function () use ($old, $closedPharmacy): void {
        $old->delete();
        $closedPharmacy->delete();
    });

    $southPharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['name' => 'Pedro', 'last_name' => 'Sur']);
    $southPharmacist->pharmacies()->attach($south->id);
    $inactive = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['active' => false]);
    $inactive->pharmacies()->attach($s['pharmacy']->id);
    $deleted = makeTenantUser($tenant, role: BaseRole::TECHNICIAN);
    $deleted->pharmacies()->attach($s['pharmacy']->id);
    $deleted->delete();
    User::factory()->superadmin()->create();

    return [...$s, 'south' => $south];
}

/**
 * @return array{centers: int|null, pharmacies: int|null, users: int|null}
 */
function panelCounts(Tenant $tenant, User $user, ?Pharmacy $pharmacy = null): array
{
    return inTenant($tenant, fn () => app(DashboardSummary::class)->counts($user, $pharmacy));
}

it('el Titular cuenta los centros activos, las farmacias vivas y los usuarios activos del cliente', function () {
    $s = panelCountsScenario();

    expect(panelCounts($s['tenant'], $s['owner']))->toBe(['centers' => 3, 'pharmacies' => 2, 'users' => 5]);
});

it('con una farmacia, los centros que atiende y los usuarios asignados; las farmacias no cambian', function () {
    $s = panelCountsScenario();

    expect(panelCounts($s['tenant'], $s['owner'], $s['pharmacy']))->toBe(['centers' => 2, 'pharmacies' => 2, 'users' => 3])
        ->and(panelCounts($s['tenant'], $s['owner'], $s['south']))->toBe(['centers' => 1, 'pharmacies' => 2, 'users' => 1]);
});

it('el farmacéutico cuenta lo de su farmacia', function () {
    $s = panelCountsScenario();

    expect(panelCounts($s['tenant'], $s['pharmacist']))->toBe(['centers' => 2, 'pharmacies' => 1, 'users' => 3]);
});

it('cada recuento es null sin su permiso de ver; la técnica solo cuenta sus centros asignados', function () {
    $s = panelCountsScenario();
    $nothing = makeTenantUser($s['tenant'], ['dashboard.view']);

    expect(panelCounts($s['tenant'], $s['technician']))->toBe(['centers' => 1, 'pharmacies' => null, 'users' => null])
        ->and(panelCounts($s['tenant'], $nothing))->toBe(['centers' => null, 'pharmacies' => null, 'users' => null]);
});
```

- [ ] **Step 2: Ejecutar la prueba y ver que falla**

Run: `./vendor/bin/pest tests/Feature/Dashboard/DashboardCountsTest.php`
Expected: FAIL con `Call to undefined method App\Services\Dashboard\DashboardSummary::counts()`.

- [ ] **Step 3: Añadir los recuentos**

En `api/app/Services/Dashboard/DashboardSummary.php`, justo después del método `incidents()`, añadir:

```php
    /**
     * Tamaño del cliente según lo que ve quien pide: centros activos, farmacias vivas y usuarios activos. Cada recuento
     * es null sin su permiso de ver. Con $pharmacy, los centros que atiende y los usuarios asignados a ella; las
     * farmacias no cambian.
     *
     * @return array{centers: int|null, pharmacies: int|null, users: int|null}
     */
    public function counts(User $user, ?Pharmacy $pharmacy = null): array
    {
        $pharmacyId = $pharmacy?->id;

        return [
            'centers' => $user->checkPermissionTo('centers.view') ? $this->activeCenters($user, $pharmacyId) : null,
            'pharmacies' => $user->checkPermissionTo('pharmacies.view') ? Pharmacy::query()->visibleTo($user)->count() : null,
            'users' => $user->checkPermissionTo('users.view') ? $this->activeUsers($user, $pharmacyId) : null,
        ];
    }
```

Y, después de `incidentQuery()`, añadir:

```php
    private function activeCenters(User $user, ?int $pharmacyId): int
    {
        $query = Center::query()->visibleTo($user)->where('centers.status', Center::STATUS_ACTIVE);

        if ($pharmacyId !== null) {
            $query->whereIn('centers.id', DB::table('center_pharmacy')->where('pharmacy_id', $pharmacyId)->select('center_id'));
        }

        return $query->count();
    }

    /**
     * User::visibleTo ya filtra por el cliente actual (sin Super-administradores); SoftDeletes quita a los borrados.
     */
    private function activeUsers(User $user, ?int $pharmacyId): int
    {
        $query = User::query()->visibleTo($user)->where('users.active', true);

        if ($pharmacyId !== null) {
            $query->whereIn('users.id', DB::table('pharmacy_user')->where('pharmacy_id', $pharmacyId)->select('user_id'));
        }

        return $query->count();
    }
```

- [ ] **Step 4: Ejecutar las pruebas y ver que pasan**

Run: `./vendor/bin/pest tests/Feature/Dashboard`
Expected: PASS (las de las tareas 1 a 4).

- [ ] **Step 5: Commit**

```bash
git add app/Services/Dashboard/DashboardSummary.php tests/Feature/Dashboard/DashboardCountsTest.php
git commit -m "$(cat <<'MSG'
feat(api): recuentos de centros, farmacias y usuarios del panel

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 5: `GET /dashboard`: permisos, filtro de farmacia y aislamiento

**Files:**
- Modify: `api/app/Services/Dashboard/DashboardSummary.php` (método `for()`)
- Create: `api/app/Http/Requests/DashboardRequest.php`
- Create: `api/app/Http/Controllers/DashboardController.php`
- Modify: `api/routes/api.php`
- Test: `api/tests/Feature/Dashboard/DashboardApiTest.php`

**Interfaces:**
- Consumes: `DashboardSummary::{shipments, incidents, counts, SHIPMENT_STATUSES}` (tareas 2 a 4); `App\Rules\TenantExists`, `App\Rules\VisibleTo` (admite `Pharmacy::class`; `Pharmacy::query()` excluye la papelera); `ListQuery::filter(Request, string): ?string`; `assertTenantIsolation($test, $intruso, $id, ['link' => [[método, url, cuerpo, campo]]])`; `makeShipment()`, `makeIncident()`, `makeCenter()`.
- Produces:
  - `DashboardSummary::for(User $user, ?Pharmacy $pharmacy = null): array{shipments: array<string, mixed>|null, incidents: array<string, mixed>|null, counts: array{centers: int|null, pharmacies: int|null, users: int|null}}`.
  - `App\Http\Requests\DashboardRequest`: `actor(): User`, `pharmacy(): ?Pharmacy`; valida `filter[pharmacy_id]` como `pharmacy_id`.
  - `App\Http\Controllers\DashboardController` (invocable).
  - Ruta `GET /api/dashboard` → `{data: …}` (forma de «Contrato para la web»).

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Dashboard/DashboardApiTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Incident;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Dashboard\DashboardSummary;
use App\Support\Permissions\BaseRole;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/**
 * Martes 13/10/2026 a las 08:00 UTC. Norte atiende Los Olivos; Sur, Mar Azul. Luis Gil (farmacéutico), Ana Ruiz
 * (técnica de Los Olivos) y Rubén Mora (conductor) son de Norte. Albaranes de hoy: 0001 pendiente de Rubén en Los
 * Olivos a las 09:00, 0002 borrador de Rubén en Los Olivos a las 10:00 y 0003 pendiente sin conductor en Mar Azul a las
 * 11:00. Incidencias: 0001 abierta en Los Olivos (10/10) y 0002 en curso en Mar Azul (11/10).
 *
 * @return array{tenant: Tenant, north: Pharmacy, south: Pharmacy, olivos: Center, mar: Center, owner: User, pharmacist: User, technician: User, driver: User, first: Shipment, third: Shipment, i1: Incident, i2: Incident}
 */
function dashboardApiScenario(): array
{
    $tenant = makeTenant();
    $north = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    $south = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Sur']));
    $olivos = makeCenter($tenant, [$north], ['nombre_centro' => 'Residencia Los Olivos']);
    $mar = makeCenter($tenant, [$south], ['nombre_centro' => 'Residencia Mar Azul']);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['name' => 'Luis', 'last_name' => 'Gil']);
    $technician = makeTenantUser($tenant, role: BaseRole::TECHNICIAN, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Rubén', 'last_name' => 'Mora']);

    foreach ([$pharmacist, $technician, $driver] as $user) {
        $user->pharmacies()->attach($north->id);
    }

    $technician->centers()->attach($olivos->id);

    $first = makeShipment($tenant, $north, $olivos, ['code' => 'ALB-2026-0001', 'status' => Shipment::STATUS_PENDING, 'driver_id' => $driver->id, 'scheduled_at' => '2026-10-13 09:00:00']);
    makeShipment($tenant, $north, $olivos, ['code' => 'ALB-2026-0002', 'status' => Shipment::STATUS_DRAFT, 'driver_id' => $driver->id, 'scheduled_at' => '2026-10-13 10:00:00']);
    $third = makeShipment($tenant, $south, $mar, ['code' => 'ALB-2026-0003', 'status' => Shipment::STATUS_PENDING, 'scheduled_at' => '2026-10-13 11:00:00']);

    $i1 = makeIncident($tenant, $olivos, $technician, ['code' => 'INC-2026-0001', 'created_at' => '2026-10-10 09:00:00']);
    $i2 = makeIncident($tenant, $mar, $owner, ['code' => 'INC-2026-0002', 'status' => Incident::STATUS_IN_PROGRESS, 'created_at' => '2026-10-11 09:00:00']);

    return compact('tenant', 'north', 'south', 'olivos', 'mar', 'owner', 'pharmacist', 'technician', 'driver', 'first', 'third', 'i1', 'i2');
}

/**
 * @return TestResponse<\Illuminate\Http\JsonResponse>
 */
function dashboardFor(User $user, string $query = ''): TestResponse
{
    Sanctum::actingAs($user);

    return test()->getJson('/api/dashboard'.($query === '' ? '' : '?'.$query));
}

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-13 08:00:00', 'UTC'));
});

it('el Titular recibe los tres bloques con la forma del contrato', function () {
    $s = dashboardApiScenario();
    $counts = array_merge(array_fill_keys(DashboardSummary::SHIPMENT_STATUSES, 0), ['draft' => 1, 'pending' => 2]);

    dashboardFor($s['owner'])->assertOk()->assertExactJson(['data' => [
        'shipments' => [
            'today' => $counts,
            'week' => $counts,
            'in_transit_now' => 0,
            'upcoming' => [
                [
                    'id' => $s['first']->id, 'code' => 'ALB-2026-0001', 'status' => 'pending',
                    'center' => ['id' => $s['olivos']->id, 'name' => 'Residencia Los Olivos'],
                    'scheduled_at' => '2026-10-13T09:00:00+00:00',
                    'driver' => ['id' => $s['driver']->id, 'name' => 'Rubén Mora'],
                ],
                [
                    'id' => $s['third']->id, 'code' => 'ALB-2026-0003', 'status' => 'pending',
                    'center' => ['id' => $s['mar']->id, 'name' => 'Residencia Mar Azul'],
                    'scheduled_at' => '2026-10-13T11:00:00+00:00',
                    'driver' => null,
                ],
            ],
        ],
        'incidents' => [
            'open' => 1,
            'in_progress' => 1,
            'pending' => [
                [
                    'id' => $s['i1']->id, 'code' => 'INC-2026-0001', 'title' => 'Nevera de la planta 2 sin frío', 'status' => 'open',
                    'center' => ['id' => $s['olivos']->id, 'name' => 'Residencia Los Olivos'],
                    'created_at' => '2026-10-10T09:00:00+00:00',
                ],
                [
                    'id' => $s['i2']->id, 'code' => 'INC-2026-0002', 'title' => 'Nevera de la planta 2 sin frío', 'status' => 'in_progress',
                    'center' => ['id' => $s['mar']->id, 'name' => 'Residencia Mar Azul'],
                    'created_at' => '2026-10-11T09:00:00+00:00',
                ],
            ],
        ],
        'counts' => ['centers' => 2, 'pharmacies' => 2, 'users' => 4],
    ]]);
});

it('el farmacéutico ve lo de su farmacia', function () {
    $s = dashboardApiScenario();

    dashboardFor($s['pharmacist'])->assertOk()
        ->assertJsonPath('data.shipments.today.draft', 1)
        ->assertJsonPath('data.shipments.today.pending', 1)
        ->assertJsonPath('data.shipments.upcoming.*.code', ['ALB-2026-0001'])
        ->assertJsonPath('data.incidents.open', 1)
        ->assertJsonPath('data.incidents.in_progress', 0)
        ->assertJsonPath('data.incidents.pending.*.code', ['INC-2026-0001'])
        ->assertJsonPath('data.counts', ['centers' => 1, 'pharmacies' => 1, 'users' => 3]);
});

it('la técnica no recibe albaranes y solo ve las incidencias y centros asignados', function () {
    $s = dashboardApiScenario();

    dashboardFor($s['technician'])->assertOk()
        ->assertJsonPath('data.shipments', null)
        ->assertJsonPath('data.incidents.open', 1)
        ->assertJsonPath('data.incidents.pending.*.code', ['INC-2026-0001'])
        ->assertJsonPath('data.counts', ['centers' => 1, 'pharmacies' => null, 'users' => null]);
});

it('el conductor solo ve sus albaranes, sin borradores, y ningún otro bloque', function () {
    $s = dashboardApiScenario();

    dashboardFor($s['driver'])->assertOk()
        ->assertJsonPath('data.shipments.today.draft', 0)
        ->assertJsonPath('data.shipments.today.pending', 1)
        ->assertJsonPath('data.shipments.upcoming.*.code', ['ALB-2026-0001'])
        ->assertJsonPath('data.incidents', null)
        ->assertJsonPath('data.counts', ['centers' => null, 'pharmacies' => null, 'users' => null]);
});

it('con solo dashboard.view todos los bloques van vacíos de permiso', function () {
    $s = dashboardApiScenario();
    $viewer = makeTenantUser($s['tenant'], ['dashboard.view']);

    dashboardFor($viewer)->assertOk()->assertExactJson(['data' => [
        'shipments' => null,
        'incidents' => null,
        'counts' => ['centers' => null, 'pharmacies' => null, 'users' => null],
    ]]);
});

it('sin dashboard.view es 403 y sin sesión 401', function () {
    $s = dashboardApiScenario();
    $user = makeTenantUser($s['tenant'], ['shipments.view', 'incidents.view']);

    // Primero sin sesión: Sanctum::actingAs deja el usuario fijado para el resto de la prueba.
    $this->getJson('/api/dashboard')->assertUnauthorized();

    dashboardFor($user)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
});

it('con el filtro de farmacia, cada bloque se limita a ella salvo las farmacias', function () {
    $s = dashboardApiScenario();

    dashboardFor($s['owner'], "filter[pharmacy_id]={$s['south']->id}")->assertOk()
        ->assertJsonPath('data.shipments.today.pending', 1)
        ->assertJsonPath('data.shipments.today.draft', 0)
        ->assertJsonPath('data.shipments.upcoming.*.code', ['ALB-2026-0003'])
        ->assertJsonPath('data.incidents.open', 0)
        ->assertJsonPath('data.incidents.in_progress', 1)
        ->assertJsonPath('data.incidents.pending.*.code', ['INC-2026-0002'])
        ->assertJsonPath('data.counts', ['centers' => 1, 'pharmacies' => 2, 'users' => 0]);

    // La técnica puede filtrar por su farmacia aunque no tenga pharmacies.view.
    dashboardFor($s['technician'], "filter[pharmacy_id]={$s['north']->id}")->assertOk()
        ->assertJsonPath('data.incidents.pending.*.code', ['INC-2026-0001'])
        ->assertJsonPath('data.counts.centers', 1);
});

it('una farmacia que no se ve, de otro cliente o en la papelera es 422 en pharmacy_id', function () {
    $s = dashboardApiScenario();
    $trashed = inTenant($s['tenant'], fn () => Pharmacy::factory()->create(['name' => 'Farmacia Antigua']));
    inTenant($s['tenant'], fn () => $trashed->delete());

    dashboardFor($s['pharmacist'], "filter[pharmacy_id]={$s['south']->id}")->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonValidationErrors('pharmacy_id');

    dashboardFor($s['technician'], "filter[pharmacy_id]={$s['south']->id}")->assertStatus(422)
        ->assertJsonValidationErrors('pharmacy_id');

    dashboardFor($s['owner'], "filter[pharmacy_id]={$trashed->id}")->assertStatus(422)
        ->assertJsonValidationErrors('pharmacy_id');

    $other = makeTenant();
    $intruder = makeTenantUser($other, role: BaseRole::OWNER);

    assertTenantIsolation($this, $intruder, $s['north']->id, [
        'link' => [['GET', '/api/dashboard?filter[pharmacy_id]={id}', [], 'pharmacy_id']],
    ]);
});

it('un filtro malformado es 422 si es texto y se ignora si está vacío o no es texto', function (string $query, int $status) {
    $s = dashboardApiScenario();
    $response = dashboardFor($s['owner'], $query)->assertStatus($status);

    if ($status === 422) {
        $response->assertJsonValidationErrors('pharmacy_id');
    } else {
        // Igual que sin filtro: los dos albaranes pendientes de hoy de ambas farmacias.
        $response->assertJsonPath('data.shipments.today.pending', 2)
            ->assertJsonPath('data.counts.centers', 2);
    }
})->with([
    'texto' => ['filter[pharmacy_id]=abc', 422],
    'cero' => ['filter[pharmacy_id]=0', 422],
    'negativo' => ['filter[pharmacy_id]=-1', 422],
    'enorme' => ['filter[pharmacy_id]=99999999999999999999', 422],
    'array' => ['filter[pharmacy_id][]=1', 200],
    'vacío' => ['filter[pharmacy_id]=', 200],
    'sin filter' => ['pharmacy_id=abc', 200],
]);

it('el farmacéutico sin farmacias recibe todo a cero y no puede filtrar', function () {
    $s = dashboardApiScenario();
    $lonely = makeTenantUser($s['tenant'], role: BaseRole::PHARMACIST);
    $zero = array_fill_keys(DashboardSummary::SHIPMENT_STATUSES, 0);

    dashboardFor($lonely)->assertOk()
        ->assertJsonPath('data.shipments.today', $zero)
        ->assertJsonPath('data.shipments.week', $zero)
        ->assertJsonPath('data.shipments.in_transit_now', 0)
        ->assertJsonPath('data.shipments.upcoming', [])
        ->assertJsonPath('data.incidents', ['open' => 0, 'in_progress' => 0, 'pending' => []])
        ->assertJsonPath('data.counts', ['centers' => 0, 'pharmacies' => 0, 'users' => 1]);

    dashboardFor($lonely, "filter[pharmacy_id]={$s['north']->id}")->assertStatus(422)
        ->assertJsonValidationErrors('pharmacy_id');
});

it('el Titular de otro cliente no ve nada de este', function () {
    dashboardApiScenario();
    $other = makeTenant();
    $intruder = makeTenantUser($other, role: BaseRole::OWNER);

    dashboardFor($intruder)->assertOk()
        ->assertJsonPath('data.shipments.today', array_fill_keys(DashboardSummary::SHIPMENT_STATUSES, 0))
        ->assertJsonPath('data.shipments.upcoming', [])
        ->assertJsonPath('data.incidents.pending', [])
        ->assertJsonPath('data.counts', ['centers' => 0, 'pharmacies' => 0, 'users' => 1]);
});

it('la ruta está en el grupo tenant y exige dashboard.view', function () {
    $route = collect(Route::getRoutes()->getRoutes())->first(fn (RouteDefinition $r): bool => $r->uri() === 'api/dashboard');

    expect($route)->not->toBeNull()
        ->and($route->methods())->toContain('GET')
        ->and($route->gatherMiddleware())->toContain('auth:sanctum', 'tenant', 'can:dashboard.view');
});
```

- [ ] **Step 2: Ejecutar la prueba y ver que falla**

Run: `./vendor/bin/pest tests/Feature/Dashboard/DashboardApiTest.php`
Expected: FAIL: las peticiones a `/api/dashboard` responden 404 (ruta inexistente) y la última prueba falla con `$route` nulo.

- [ ] **Step 3: Añadir `for()` al servicio**

En `api/app/Services/Dashboard/DashboardSummary.php`, justo antes del método `shipments()`, añadir:

```php
    /**
     * Respuesta de GET /dashboard: cada bloque, null sin su permiso (§4). counts siempre es un objeto; sus recuentos
     * pueden ser null.
     *
     * @return array{shipments: array<string, mixed>|null, incidents: array<string, mixed>|null, counts: array{centers: int|null, pharmacies: int|null, users: int|null}}
     */
    public function for(User $user, ?Pharmacy $pharmacy = null): array
    {
        return [
            'shipments' => $user->checkPermissionTo('shipments.view') ? $this->shipments($user, $pharmacy) : null,
            'incidents' => $user->checkPermissionTo('incidents.view') ? $this->incidents($user, $pharmacy) : null,
            'counts' => $this->counts($user, $pharmacy),
        ];
    }
```

- [ ] **Step 4: Crear el FormRequest**

Crear `api/app/Http/Requests/DashboardRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Pharmacy;
use App\Models\User;
use App\Rules\TenantExists;
use App\Rules\VisibleTo;
use App\Support\Api\ListQuery;
use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /dashboard?filter[pharmacy_id]= (hito 6C, §4): la farmacia debe ser visible y viva para quien pide (VisibleTo usa
 * Pharmacy::visibleTo, sin papelera); si no, 422 en `pharmacy_id`. Un filtro vacío o que no es texto se ignora, como en
 * los listados (ListQuery::filter).
 */
class DashboardRequest extends FormRequest
{
    /**
     * La ruta ya autoriza con `can:dashboard.view`.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * El filtro se valida (y su error se devuelve) como `pharmacy_id`. Siempre se sobrescribe: un `?pharmacy_id=` suelto
     * no cuenta como filtro.
     */
    protected function prepareForValidation(): void
    {
        $this->merge(['pharmacy_id' => ListQuery::filter($this, 'pharmacy_id')]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'pharmacy_id' => ['bail', 'nullable', new TenantExists(Pharmacy::class), new VisibleTo(Pharmacy::class, $this->actor())],
        ];
    }

    public function actor(): User
    {
        $user = $this->user();
        assert($user instanceof User);

        return $user;
    }

    public function pharmacy(): ?Pharmacy
    {
        $id = $this->validated('pharmacy_id');

        return $id === null ? null : Pharmacy::query()->findOrFail((int) $id);
    }
}
```

- [ ] **Step 5: Crear el controlador**

Crear `api/app/Http/Controllers/DashboardController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\DashboardRequest;
use App\Services\Dashboard\DashboardSummary;
use Illuminate\Http\JsonResponse;

/**
 * Panel de inicio (hito 6C, §4): valida el filtro de farmacia y responde con lo que calcula DashboardSummary.
 */
class DashboardController extends Controller
{
    public function __invoke(DashboardRequest $request, DashboardSummary $summary): JsonResponse
    {
        return response()->json(['data' => $summary->for($request->actor(), $request->pharmacy())]);
    }
}
```

- [ ] **Step 6: Registrar la ruta**

En `api/routes/api.php`, añadir el import en orden alfabético, justo antes de `use App\Http\Controllers\Files\CenterFileController;`:

```php
use App\Http\Controllers\DashboardController;
```

Y, dentro del grupo `Route::middleware(['auth:sanctum', 'tenant'])`, sustituir:

```php
    Route::delete('/me/avatar', [ProfileController::class, 'destroyAvatar']);
```

por:

```php
    Route::delete('/me/avatar', [ProfileController::class, 'destroyAvatar']);

    Route::get('/dashboard', DashboardController::class)->can('dashboard.view');
```

- [ ] **Step 7: Ejecutar las pruebas del panel y la auditoría de rutas**

Run: `./vendor/bin/pest tests/Feature/Dashboard tests/Feature/Security/RouteAuditTest.php`
Expected: PASS. `RouteAuditTest` acepta la ruta nueva sin cambios (autenticada, grupo `tenant`, `EnsureSubscriptionActive` antes del binding y `can:dashboard.view`).

- [ ] **Step 8: Análisis estático**

Run: `composer analyse`
Expected: `[OK] No errors`.

- [ ] **Step 9: Commit**

```bash
git add app/Services/Dashboard/DashboardSummary.php app/Http/Requests/DashboardRequest.php app/Http/Controllers/DashboardController.php routes/api.php tests/Feature/Dashboard/DashboardApiTest.php
git commit -m "$(cat <<'MSG'
feat(api): endpoint del panel de inicio con filtro de farmacia

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 6: CLAUDE.md y comprobaciones finales

**Files:**
- Modify: `CLAUDE.md` (raíz del repositorio)

**Interfaces:**
- Consumes: todo lo anterior.
- Produces: reglas del panel documentadas para 6C-3 y siguientes.

- [ ] **Step 1: Actualizar `CLAUDE.md`**

Añadir al final de «Reglas de arquitectura (no negociables)» (después de la última regla de esa sección, también si 6C-1 ya añadió las de auditoría):

```markdown
- **Panel de inicio (hito 6C):** `GET /dashboard` (`can:dashboard.view`, grupo `tenant`) lo calcula solo `App\Services\Dashboard\DashboardSummary::for($usuario, $farmacia)`, sin caché, con recuentos `GROUP BY status` y siempre sobre los scopes de visibilidad (`Shipment::visibleTo`, `Incident::visibleTo`, `Center::visibleTo`, `Pharmacy::visibleTo`, `User::visibleTo`), nunca con condiciones de visibilidad propias. `shipments` es `null` sin `shipments.view` e `incidents` sin `incidents.view`; `counts` siempre es un objeto y cada recuento es `null` sin `centers.view`/`pharmacies.view`/`users.view` (centros y usuarios, solo activos). «Hoy» y «esta semana» (lunes a domingo) salen de `App\Support\Dashboard\DashboardPeriod` (intervalos `[inicio, fin)` en UTC calculados en `display_timezone`, sobre `scheduled_at`, como `date_from`/`date_to` del listado de albaranes). `filter[pharmacy_id]` se valida en `DashboardRequest` como `pharmacy_id` (`TenantExists` + `VisibleTo`: visible y viva; si no, 422) y uno vacío o que no es texto se ignora; con él, incidencias y centros son los de los centros que atiende la farmacia y usuarios, los asignados a ella. Listas de `DashboardSummary::LIST_LIMIT` (5) con desempate por `id`. Un bloque nuevo del panel se añade en `DashboardSummary` con su permiso en `for()`.
```

- [ ] **Step 2: Formato**

Run: `composer format`
Expected: Pint corrige el estilo de los archivos nuevos o modificados (si cambia algo, revisar el diff).

- [ ] **Step 3: Lint**

Run: `composer lint`
Expected: PASS sin archivos pendientes.

- [ ] **Step 4: Análisis estático**

Run: `composer analyse`
Expected: `[OK] No errors`. No se añaden entradas a `phpstan.neon`.

- [ ] **Step 5: Suite completa**

Run: `composer test`
Expected: PASS (toda la suite, contra `gesfar_test`). No ejecutar `migrate`, `migrate:fresh`, `migrate:refresh`, `migrate:reset` ni `db:wipe` contra `gesfar`.

- [ ] **Step 6: Auditoría de dependencias**

Run: `composer audit`
Expected: `No security vulnerability advisories found.`

- [ ] **Step 7: Commit**

```bash
git add ../CLAUDE.md
git commit -m "$(cat <<'MSG'
docs: reglas del panel de inicio del hito 6C en CLAUDE.md

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

Si `composer format` cambió archivos de tareas anteriores, añadirlos antes en un commit `style(api): formato de Pint` con el mismo trailer.

---

## Cobertura de §4 y §6 («API, panel»)

| Requisito | Prueba |
|---|---|
| `GET /dashboard` con `can('dashboard.view')`, grupo `tenant`; `RouteAuditTest` | Tarea 5 (403, 401, ruta) y `RouteAuditTest` en la tarea 5 y en la suite final |
| Bloques `null` sin permiso | Tarea 4 (recuentos) y tarea 5 (`for()`: técnica, conductor, solo `dashboard.view`) |
| `today`/`week` por estado en `display_timezone`, bordes de hoy y semana | Tarea 1 (periodos, cambio de hora, otra zona) y tarea 2 (bordes 00:00 y 23:59:59, día de 25 h) |
| Borradores solo si la visibilidad los incluye; conductor solo los suyos | Tarea 2 (servicio) y tarea 5 (HTTP) |
| `in_transit_now` sin fecha | Tarea 2 |
| `upcoming` (5, por hora, forma) y `pending` (5, de la más antigua, forma) | Tareas 2 y 3 (límite, orden, desempate) y 5 (JSON exacto) |
| Técnica con centros asignados, farmacéutico de una farmacia, Titular | Tareas 3, 4 y 5 |
| Filtro de farmacia en cada bloque; farmacias no cambian | Tareas 2, 3, 4 y 5 |
| 422 en `pharmacy_id` con una no visible, ajena o en la papelera | Tarea 5 |
| Aislamiento entre clientes | Tarea 2 (dos clientes en el servicio) y tarea 5 (`assertTenantIsolation` y Titular de otro cliente) |
| Sin papelera; solo activos | Tareas 2, 3 y 4 |

## Autorrevisión

1. **Cobertura de la especificación:** §2 (panel sin gráficos ni caché; fechas en `display_timezone` sobre `scheduled_at`) → tareas 1, 2 y 5. §4 (ruta, filtro, bloques, listas, `GROUP BY`, servicio) → tareas 2 a 5. §6 «API, panel» → tabla anterior. §7 «6C-2» → las 6 tareas; ninguna toca la base `gesfar` ni crea migraciones. La auditoría (§3) y la web (§5) quedan fuera, como pide el encargo.
2. **Marcadores:** ningún «TBD», «TODO» ni «similar a la tarea N»; todo paso de código lleva el código completo. La única instrucción condicional (Larastan en la tarea 2) indica el cambio exacto.
3. **Coherencia de nombres y firmas:** `DashboardPeriod::{today, week}(): array{0: CarbonImmutable, 1: CarbonImmutable}` igual en las tareas 1 y 2; `DashboardSummary::{for, shipments, incidents, counts}(User, ?Pharmacy = null)`, `LIST_LIMIT` y `SHIPMENT_STATUSES` iguales en el servicio y en las pruebas; privados `shipmentQuery`, `shipmentCounts`, `incidentQuery`, `activeCenters`, `activeUsers` declarados una vez; `DashboardRequest::{actor, pharmacy}` usados tal cual en el controlador; helpers de prueba con nombres únicos (`panelRange`, `panelShipmentScenario`, `panelStatusCounts`, `panelShipments`, `panelIncidentScenario`, `panelIncidents`, `panelCountsScenario`, `panelCounts`, `dashboardApiScenario`, `dashboardFor`).
4. **Review Focus:** las cinco líneas tienen prueba en su tarea (5; 4 y 5; 1 y 2; 2, 3 y 4; 5).
