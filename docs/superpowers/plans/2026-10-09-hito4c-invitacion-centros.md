# Hito 4C: Plan de implementación de la invitación pública de centros (API y web)

> **Para agentes que ejecuten este plan:** usad obligatoriamente la sub-skill superpowers:subagent-driven-development (recomendada) o superpowers:executing-plans para ir tarea por tarea. Los pasos usan casillas (`- [ ]`) para el seguimiento.

**Objetivo:** que el cliente pueda invitar a un centro a rellenar su propia ficha sin usuario:
- quien tiene `centers.create` crea una invitación (farmacias que atenderán el centro y, si quiere, el email del centro) y recibe un enlace que solo se ve una vez;
- la gestiona después en `/centros/invitaciones` (revocar, reenviar con enlace nuevo);
- el centro abre `/invitacion-centro/{token}`, rellena los 7 pasos del asistente, acepta la política de privacidad y su ficha llega como centro **pendiente** con las farmacias de la invitación;
- quien invitó recibe un email cuando el centro termina.

Todo respeta el aislamiento entre clientes: el token es la única credencial de la ruta pública, se guarda solo como hash y resuelve el cliente sin mirar la sesión.

**Arquitectura:**
- API: tabla `center_invitations` (modelo `CenterInvitation` con `BelongsToTenant`) y servicio `CenterInvitationService` (crear, revocar, reenviar y completar). Rutas de cliente en el grupo `tenant` con `CenterInvitationPolicy`. Las rutas públicas pasan por el middleware `ResolveCenterInvitation`, que busca la invitación por el hash del token **sin** scope de cliente, comprueba el cliente y ejecuta el resto de la petición dentro de `TenantContext::runAs($tenant)`. Completar la invitación bloquea su fila (`lockForUpdate`) dentro de una transacción y crea el centro con el `CenterService` de 4A.
- Correo: dos notificaciones en cola con `SetTenantContext` (`CenterInvitationMail`, a la dirección del centro por ruta bajo demanda, y `CenterInvitationCompletedMail`, al usuario que invitó).
- Web: feature `src/features/centerInvitations/` con el diálogo «Invitar centro» (enlace con «Copiar» que solo se muestra una vez), el listado `/centros/invitaciones` y la página pública `/invitacion-centro/[token]` en el grupo `(public)`, que reutiliza los pasos y esquemas del asistente de 4B en modo `public`.

**Stack técnico:** Laravel 12, PHP 8.4, Pest, Pint, Larastan nivel 6 · Next.js 16, React 19, MUI 7 y MUI X DataGrid 8, TanStack Query 5, React Hook Form, Zod 4, Vitest y Testing Library.

**Especificación:** `docs/superpowers/specs/2026-10-09-gesfar-hito4-centros-design.md` (§3.5, las viñetas de invitaciones y página pública de §4, las pruebas de invitación de §5 y §6 «4C»). Campos del centro: anexo `docs/superpowers/specs/2026-10-09-gesfar-hito4-centros-campos.md` (regla condicional 22: `consentimiento`). Este plan se ejecuta **después** de 4A (API de centros) y 4B (web de centros), en la misma rama `feature/hito4-centros`.

## Restricciones globales

- Se mantienen todas las reglas de CLAUDE.md:
  - `declare(strict_types=1)` en todos los archivos PHP nuevos; `tenant_id` nunca en `$fillable`;
  - errores con `ApiException`; listados con `ListQuery` (`stringParam`, `filter`, `applySort`) y `ApiResponse::paginated()`;
  - toda ruta de cliente con `->can(...)`; las Policies niegan con 404 si el recurso no es visible y 403 si falta el permiso;
  - fuera del ciclo HTTP de cliente se usa `TenantContext::runAs()`; los jobs y notificaciones en cola de un cliente llevan `SetTenantContext`;
  - un `DELETE` correcto responde 204 sin cuerpo; un alta responde 201 con `{data}`;
  - web: TS estricto sin `any`, textos en `src/i18n/es.ts`, TanStack Query con claves por feature, RHF + Zod, 422 con `applyFieldErrors`, `useServerList` + `DataTable`;
  - commits convencionales en español con el trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- **El token nunca se guarda en claro.** Se guarda `hash('sha256', $token)` en `token_hash`. La URL con el token solo sale en la respuesta de `POST /center-invitations` y de `POST /center-invitations/{id}/resend`, y en el email.
- **La ruta pública no confía en la sesión.** El cliente sale solo de la invitación encontrada por su hash. Es el único sitio del código que consulta `center_invitations` sin el scope de cliente (`CenterInvitation::findByPlainToken`).
- Errores de la ruta pública (spec §3.5):
  - token inexistente o revocado, o cliente suspendido, cancelado o sin suscripción vigente → 404 `NOT_FOUND` («Esta invitación no existe o se ha anulado.»);
  - caducada o usada, o sin ninguna farmacia viva → 410 `INVITATION_EXPIRED` («Esta invitación ya no es válida. Pide a la farmacia un enlace nuevo.»).
- Código de error nuevo: `INVITATION_EXPIRED` (410). Se reutilizan `NOT_FOUND`, `FORBIDDEN`, `VALIDATION_FAILED`, `INVALID_TRANSITION` (422) y `TOO_MANY_REQUESTS` (429).
- Limitadores: `throttle:center-invitation` (30 por minuto e IP) en las rutas públicas; `throttle:center-invitations-create` (20 por hora y cliente) en crear y reenviar.
- URL del enlace: `config('gesfar.app.front_url').'/invitacion-centro/'.$token` (la spec la llama `{FRONTEND_URL}`; en el código es `FRONT_URL` → `gesfar.app.front_url`).
- Caducidad: 14 días desde la creación o el último reenvío (`CenterInvitation::TTL_DAYS`).
- Pest no admite dos funciones globales con el mismo nombre: los helpers de prueba de este plan (`invitationsScenario`, `publicInvitation`, `submissionScenario`, `publicCenterBody`) son únicos y no se usan helpers de otros archivos de prueba, salvo `tests/Pest.php` y `tests/Support/*`.
- Los comandos de la API se ejecutan desde `api/` y los de la web desde `web/`; los de git, desde la raíz (`cd ..`).

## Dependencias de 4A y 4B (verificadas)

Este plan se escribió en paralelo con 4A y 4B. Los nombres siguientes se han **verificado** contra los planes 4A (`2026-10-09-hito4a-centros-api.md`) y 4B (`2026-10-09-hito4b-centros-web.md`) en la conciliación del 2026-10-09, y el código y las pruebas de este plan ya los usan. Antes de la tarea 1 basta con confirmar con los comandos del final que la ejecución de 4A y 4B no los cambió.

**De 4A (API):**

| # | Pieza de 4A | Dónde se usa |
|---|---|---|
| A1 | `App\Models\Center` con `BelongsToTenant`, `SoftDeletes`, `HasFactory` y `HasFiles`; constantes `STATUS_ACTIVE`, `STATUS_PENDING`, `STATUS_INACTIVE`; `$fillable = CenterFields::COLUMNS` (sin `consent_at` ni `center_invitation_id`); relación `pharmacies()` (pivote `center_pharmacy`). Columnas: `nombre_centro`, `status` (texto), `consentimiento` (boolean, por defecto `false`), `consent_at` (timestamp null), `created_by` (FK null) y `center_invitation_id` (`unsignedBigInteger` null con índice normal `centers_center_invitation_id_index` y **sin** FK). `Center::factory()` crea una ficha completa válida. | Tareas 1, 2, 3, 5 |
| A2 | Migración `2026_10_09_000000_create_centers_tables.php` (anterior a la `2026_10_09_300000_…` de este plan). | Tarea 1 |
| A3 | `App\Http\Requests\Centers\CenterRules`: `forCreate(array $data): array` (reglas de los 7 pasos sobre el cuerpo completo; incluye `status` y `consentimiento` `['nullable', 'boolean']`; **no** incluye `pharmacy_ids`), `normalizeAll(array $validated): array` (columnas listas para crear; sin `status` validado, `status` sale `null`) y `pharmacyIds(User $actor, bool $required = true): array` (`TenantExists` + `VisibleTo`). Las reglas por paso viven en `Steps\CenterStep1Rules` … `CenterStep7Rules` (instancias con `rules(array $data, ?Center $editing = null)`), pero este plan solo usa `CenterRules`. | Tareas 3 y 5 |
| A4 | `App\Services\Centers\CenterService::create(array $attributes, array $pharmacyIds, ?User $actor): Center`: transacción propia con `TenantLock` (anidable), plaza solo si `status = active`, `created_by = $actor?->id` y `sync($pharmacyIds)` sin comprobar visibilidad. | Tarea 5 |
| A5 | `App\Support\Centers\CenterOptions::forApi(): array` (la forma de `GET /centers/options`). | Tarea 4 |
| A6 | `App\Services\Purge\CentersPurger` (borra `center_user`, `center_pharmacy` y `centers` con `DB::table`; ya importa `DB`), registrado en el `tag([FilesPurger::class, CentersPurger::class, CoreTenantPurger::class], 'gesfar.purgers')`; `fullTenant()` de `PurgeTenantsTest` ya crea centros. | Tarea 2 |
| A7 | `Database\Factories\CenterFactory::payload(): array` (ficha completa y válida de los 7 pasos con `status` y `consentimiento: false`, sin `pharmacy_ids`) y los helpers de `tests/Pest.php` `makeCenter(Tenant $tenant, array $pharmacies = [], array $attributes = [])` y `centerPayload(array $pharmacyIds, array $overrides = [])`. 4A define en sus pruebas los helpers globales `centersScenario`, `stepBody`, `centerPharmacyIds`, `techniciansScenario`…: este plan no los repite. | Tarea 5 |
| A8 | `ErrorCode::GeocoderUnavailable` justo después de `PlanBelowUsage`; este plan añade `InvitationExpired` tras él. Rutas de centros de 4A en el grupo `tenant`; la última del grupo es `Route::post('/centers/{center}/restore', …)->withTrashed()->can('restore', 'center');` (tras `/geocode`); los controladores de centros viven en `App\Http\Controllers\Centers\`; `RouteAuditTest::PUBLIC_API_ROUTES` sin cambios en 4A. | Tareas 1, 3 y 4 |

**De 4B (web):**

| # | Pieza de 4B | Dónde se usa |
|---|---|---|
| B1 | `web/src/features/centers/steps/CenterStepFields.tsx` exporta `<CenterStepFields step mode options pharmacyOptions? />` (props `StepFieldsProps & { step: CenterStep }`, `StepFieldsProps = { mode: CenterFormMode; options: CenterOptions; pharmacyOptions?: PharmacyOption[] }` en `steps/types.ts`). Va dentro de un `FormProvider` de `CenterForm` y no consulta nada. Con `mode="public"`, el paso 1 oculta el estado, el paso 6 oculta el selector de farmacias y **el paso 7 pinta la casilla de consentimiento** (`consentimiento` del formulario, con el enlace `/legal/privacidad`). | Tarea 8 |
| B2 | `web/src/features/centers/schemas/form.ts`: `CENTER_STEPS = [1, …, 7]`, `type CenterStep`, `type CenterFormMode = 'internal' \| 'public'`, `type CenterForm` (incluye `consentimiento: boolean`) y `emptyCenterForm()`. `schemas/index.ts`: `stepIssues(step, values, ctx)`, `firstInvalidStep(values, ctx)`, `showIssues(issues, setError)`, `toCenterPayload(values, mode)` (en `public` sin `status` ni `pharmacy_ids` y con `consentimiento` del formulario) y `type StepContext = { mode }`; en `public`, el esquema del paso 7 exige `consentimiento` (`es.centers.validation.consentRequired`). `schemas/errors.ts`: `applyCenterErrors(error, setError, onlyStep?) → CenterStep \| null` (1–7; `consentimiento` es del paso 7). | Tarea 8 |
| B3 | Tipos `CenterOptions` (`Record<CenterOptionList, OptionItem[]>`) en `web/src/lib/api/types.ts`; `makeCenterOptions()` en `@/test/fixtures`. | Tareas 6 y 8 |
| B4 | `web/src/features/centers/CentersTable.tsx`: cabecera `Stack` con el título y, con `can('centers.create')`, el botón «Nuevo centro» (`component={Link} href="/centros/nuevo"`); ya importa `Button`, `Stack`, `Link` y `usePermissions`. Su prueba `CentersTable.test.tsx` prepara la sesión con `let account` y `vi.mock('next-auth/react', …)`. Ficha en `/centros/[id]` y entrada «Centros» de `tenantNav`. | Tareas 6 y 7 |
| B5 | `es.centers` existe en `es.ts` (con `steps`, `stepTitles`, `fields.consentimiento`, `fields.privacyLink` y `validation.consentRequired`); este plan añade la clave aparte `es.centerInvitations` al final del objeto. | Tareas 6 y 8 |

Comprobación (desde la raíz):

```bash
grep -n "center_invitation_id\|consent_at\|consentimiento" api/database/migrations/2026_10_09_000000_create_centers_tables.php
grep -n "public static function forCreate\|public static function normalizeAll\|public static function pharmacyIds" api/app/Http/Requests/Centers/CenterRules.php
grep -n "public function create(array \$attributes, array \$pharmacyIds, ?User \$actor)" api/app/Services/Centers/CenterService.php
grep -n "public static function forApi" api/app/Support/Centers/CenterOptions.php
grep -n "class CentersPurger" -r api/app/Services/Purge
grep -n "public static function payload" api/database/factories/CenterFactory.php
grep -n "case GeocoderUnavailable" api/app/Support/Api/ErrorCode.php
grep -n "export function CenterStepFields" web/src/features/centers/steps/CenterStepFields.tsx
grep -n "export function stepIssues\|export function firstInvalidStep\|export function showIssues\|export function toCenterPayload" web/src/features/centers/schemas/index.ts
grep -n "export function applyCenterErrors" web/src/features/centers/schemas/errors.ts
grep -n "export function emptyCenterForm\|export const CENTER_STEPS" web/src/features/centers/schemas/form.ts
grep -n "export type CenterOptions" web/src/lib/api/types.ts
```

## Contrato de la API (lo consume la web de este mismo plan)

Las rutas de cliente cuelgan de `/api`, exigen `Authorization: Bearer {token}` y usan el grupo `tenant` (pueden responder también 401, 402 `SUBSCRIPTION_REQUIRED`, 403 `TENANT_SUSPENDED` y 403 `USER_DISABLED`). Las públicas no llevan sesión.

| Método y ruta | Autorización | Entrada | Respuesta correcta | Errores propios |
|---|---|---|---|---|
| `GET /center-invitations` | `centers.create` | `filter[status]` (`pending\|used\|expired\|revoked`), `sort` (`created_at`, `expires_at`; por defecto `-created_at`), `page`, `per_page` | 200 `{data: CenterInvitation[], meta}`; solo las visibles (creador visible o `pharmacies.access_all`) | 403 |
| `POST /center-invitations` | `centers.create` | `{pharmacy_ids: number[] (mín. 1, visibles), email: string \| null}` | 201 `{data: CenterInvitation & {url}}` | 403, 422 (`errors.pharmacy_ids`, `errors.pharmacy_ids.N`, `errors.email`), 429 |
| `DELETE /center-invitations/{id}` | `centers.create` y visible | — | 204 (también si ya estaba revocada) | 403, 404, 422 `INVALID_TRANSITION` (usada) |
| `POST /center-invitations/{id}/resend` | `centers.create` y visible | — | 200 `{data: CenterInvitation & {url}}` (token y caducidad nuevos) | 403, 404, 422 `INVALID_TRANSITION` (usada o revocada), 429 |
| `GET /public/center-invitations/{token}` | token | — | 200 `{data: PublicCenterInvitation}` | 404 `NOT_FOUND`, 410 `INVITATION_EXPIRED`, 429 |
| `POST /public/center-invitations/{token}` | token | cuerpo de los 7 pasos sin `status` ni `pharmacy_ids` (si llegan, se ignoran) + `consentimiento: true` | 201 `{data: {nombre_centro}}` | 404, 410, 422 (campos del anexo y `errors.consentimiento`), 429 |

```ts
type CenterInvitation = {
  id: number
  status: 'pending' | 'used' | 'expired' | 'revoked'
  email: string | null
  pharmacies: { id: number; name: string }[] // vivas y visibles para quien consulta, por nombre
  expires_at: string
  used_at: string | null
  revoked_at: string | null
  created_at: string
  created_by: { id: number; name: string } | null
  center: { id: number; nombre_centro: string } | null // null si no hay centro, está en la papelera o quien consulta no lo ve
}
type PublicCenterInvitation = {
  tenant_name: string
  pharmacies: { name: string; city: string | null }[] // solo las vivas
  expires_at: string
  options: CenterOptions // la misma forma que GET /centers/options
}
```

## Puntos de atención en la revisión

1. **Dos envíos simultáneos del mismo enlace.** Solo uno crea el centro: el otro bloquea la fila de la invitación, la encuentra usada y recibe 410. El índice único en `centers.center_invitation_id` es la segunda barrera. Lo prueba la tarea 5.
2. **El token no aparece en claro en ningún sitio guardado** salvo el email: ni en `center_invitations` ni en `GET /center-invitations`. Reenviar anula el enlace anterior. Lo prueba la tarea 3. (Residuo aceptado, igual que `SetPasswordNotification`: la URL viaja en el job de la cola hasta que se envía el email y en los logs de acceso del proxy; no se registra en logs de la aplicación.)
3. **Cliente suspendido o sin suscripción.** La página pública responde 404 (no 402 ni 410): no revela que la invitación existe. Lo prueba la tarea 4.
4. **Contexto de cliente.** Tras una petición pública, `TenantContext` queda vacío; la sesión de otro cliente en el navegador no influye en dónde se crea el centro. Lo prueban las tareas 4 y 5.
5. **El centro no elige su estado ni sus farmacias.** `status` y `pharmacy_ids` del cuerpo se ignoran; el centro queda `pending` (no consume plaza del plan) con las farmacias vivas de la invitación. Lo prueba la tarea 5.
6. **MariaDB y `TIMESTAMP NOT NULL`.** `expires_at` es `dateTime`: un primer `TIMESTAMP NOT NULL` recibiría `ON UPDATE CURRENT_TIMESTAMP` y usar o revocar la invitación movería su caducidad. Lo prueba la tarea 1.
7. **El token viaja en la URL de la página pública.** La página declara `referrer: 'no-referrer'` y `noindex`. Lo cubre la tarea 8.

## Mapa de archivos

| Archivo | Responsabilidad | Tarea |
|---|---|---|
| `api/database/migrations/2026_10_09_300000_create_center_invitations_table.php` | Tabla, FK e índice único en `centers.center_invitation_id` | 1 |
| `api/app/Enums/CenterInvitationStatus.php`, `api/app/Models/CenterInvitation.php`, `api/database/factories/CenterInvitationFactory.php` | Modelo, estado derivado, token y visibilidad | 1 |
| `api/app/Support/Api/ErrorCode.php` | `INVITATION_EXPIRED` | 1 |
| `api/app/Services/Purge/CentersPurger.php` (de 4A) | Purga de `center_invitations` | 2 |
| `api/app/Services/Centers/CenterInvitationService.php` | Crear, revocar, reenviar, comprobar y completar | 3, 4, 5 |
| `api/app/Policies/CenterInvitationPolicy.php`, `api/app/Http/Requests/Centers/StoreCenterInvitationRequest.php`, `api/app/Http/Resources/CenterInvitationResource.php`, `api/app/Http/Controllers/Centers/CenterInvitationController.php` | Rutas de cliente | 3 |
| `api/app/Notifications/Centers/CenterInvitationMail.php`, `api/app/Notifications/Centers/CenterInvitationCompletedMail.php` | Emails en cola | 3, 5 |
| `api/app/Http/Middleware/ResolveCenterInvitation.php`, `api/app/Http/Controllers/Public/PublicCenterInvitationController.php`, `api/app/Http/Requests/Centers/SubmitCenterInvitationRequest.php` | Rutas públicas | 4, 5 |
| `api/app/Providers/AppServiceProvider.php`, `api/routes/api.php`, `api/tests/Feature/Security/RouteAuditTest.php` | Limitadores, rutas y auditoría | 3, 4, 5 |
| `web/src/features/centerInvitations/{api.ts,schemas.ts,InvitationLink.tsx,InviteCenterDialog.tsx,InviteCenterButton.tsx}` | Invitar y mostrar el enlace | 6 |
| `web/src/features/centerInvitations/CenterInvitationsTable.tsx`, `web/src/app/(app)/(main)/centros/invitaciones/page.tsx` | Listado con revocar y reenviar | 7 |
| `web/src/features/centerInvitations/{publicApi.ts,PublicCenterWizard.tsx,PublicCenterInvitation.tsx}`, `web/src/app/(public)/invitacion-centro/[token]/page.tsx`, `web/next.config.ts` | Página pública (y cabeceras `Referrer-Policy: no-referrer` y `X-Robots-Tag` de su ruta) | 8 |
| `web/src/lib/api/types.ts`, `web/src/i18n/es.ts`, `web/src/test/fixtures.ts`, `web/src/features/centers/CentersTable.tsx` (de 4B) | Tipos, textos, datos de prueba y botones en el listado de centros | 6 |
| `CLAUDE.md`, `docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md` | Reglas y pendientes | 9 |

---

### Tarea 1: Modelo `CenterInvitation`, migración y código `INVITATION_EXPIRED`

**Archivos:**
- Crear:
  - `api/database/migrations/2026_10_09_300000_create_center_invitations_table.php`
  - `api/app/Enums/CenterInvitationStatus.php`
  - `api/app/Models/CenterInvitation.php`
  - `api/database/factories/CenterInvitationFactory.php`
- Modificar: `api/app/Support/Api/ErrorCode.php`
- Test: `api/tests/Feature/Centers/CenterInvitationModelTest.php`

**Interfaces:**
- Consume: `BelongsToTenant`, `TenantScope`, `Pharmacy::visibleTo()`, `User::visibleTo()`, `User::hasAllPharmacies()`, `Center` y su factory (A1).
- Produce:
  - `CenterInvitationStatus` (`pending|used|expired|revoked`).
  - `CenterInvitation::TTL_DAYS = 14`, `hashToken(string): string`, `findByPlainToken(string): ?CenterInvitation` (sin scope de cliente), `issueToken(): string` (token nuevo de 64 caracteres alfanuméricos y caducidad nueva; no guarda), `status(): CenterInvitationStatus`.
  - Scopes `withStatus(CenterInvitationStatus)` y `visibleTo(User)`.
  - `livePharmacies(): Collection<Pharmacy>` (vivas, por nombre, con `id`, `name` y `city`), `livePharmacyIds(): list<int>` y `hydratePharmacies(iterable, User $viewer)` (relación `pharmacies` con las vivas y visibles, en una consulta).
  - Relaciones `creator()` (incluye usuarios borrados) y `center()`.
  - Factory con estados `withToken($token)`, `expired()`, `used()` y `revoked()`.
  - `ErrorCode::InvitationExpired` (`INVITATION_EXPIRED`).

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Centers/CenterInvitationModelTest.php`:

```php
<?php

declare(strict_types=1);

use App\Enums\CenterInvitationStatus;
use App\Models\Center;
use App\Models\CenterInvitation;
use App\Models\Pharmacy;
use App\Support\Permissions\BaseRole;
use App\Support\Tenancy\MissingTenantContextException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('deriva el estado: revocada, usada, caducada o pendiente, en ese orden', function () {
    inTenant(makeTenant(), function (): void {
        expect(CenterInvitation::factory()->create()->status())->toBe(CenterInvitationStatus::Pending)
            ->and(CenterInvitation::factory()->expired()->create()->status())->toBe(CenterInvitationStatus::Expired)
            ->and(CenterInvitation::factory()->expired()->used()->create()->status())->toBe(CenterInvitationStatus::Used)
            ->and(CenterInvitation::factory()->used()->revoked()->create()->status())->toBe(CenterInvitationStatus::Revoked);
    });
});

it('filtra por estado con la misma regla que status()', function () {
    inTenant(makeTenant(), function (): void {
        $pending = CenterInvitation::factory()->create();
        $expired = CenterInvitation::factory()->expired()->create();
        $used = CenterInvitation::factory()->expired()->used()->create();
        $revoked = CenterInvitation::factory()->used()->revoked()->create();
        $ids = fn (CenterInvitationStatus $status): array => CenterInvitation::query()->withStatus($status)->pluck('id')->all();

        expect($ids(CenterInvitationStatus::Pending))->toBe([$pending->id])
            ->and($ids(CenterInvitationStatus::Expired))->toBe([$expired->id])
            ->and($ids(CenterInvitationStatus::Used))->toBe([$used->id])
            ->and($ids(CenterInvitationStatus::Revoked))->toBe([$revoked->id]);
    });
});

it('genera tokens de 64 caracteres, guarda solo su hash y caduca a los 14 días', function () {
    $this->freezeTime();
    $tenant = makeTenant();

    [$invitation, $token] = inTenant($tenant, function (): array {
        $invitation = new CenterInvitation(['pharmacy_ids' => [], 'email' => null]);
        $token = $invitation->issueToken();
        $invitation->save();

        return [$invitation, $token];
    });

    expect($token)->toMatch('/^[A-Za-z0-9]{64}$/')
        ->and($invitation->token_hash)->toBe(hash('sha256', $token))
        ->and($invitation->expires_at->equalTo(now()->addDays(14)))->toBeTrue()
        ->and($invitation->toArray())->not->toHaveKey('token_hash')
        ->and(DB::table('center_invitations')->where('token_hash', $token)->exists())->toBeFalse();
});

it('usar o revocar la invitación no cambia su caducidad', function () {
    $tenant = makeTenant();
    $invitation = inTenant($tenant, fn () => CenterInvitation::factory()->create(['expires_at' => now()->addDays(3)->startOfSecond()]));
    $expiresAt = DB::table('center_invitations')->where('id', $invitation->id)->value('expires_at');

    $this->travel(1)->hours();
    inTenant($tenant, fn () => $invitation->forceFill(['used_at' => now()])->save());

    expect(DB::table('center_invitations')->where('id', $invitation->id)->value('expires_at'))->toBe($expiresAt);
});

it('encuentra la invitación por token sin contexto de cliente y en cualquier cliente', function () {
    inTenant(makeTenant(), fn () => CenterInvitation::factory()->create());
    $invitation = inTenant(makeTenant(), fn () => CenterInvitation::factory()->withToken(str_repeat('x', 64))->create());

    expect(CenterInvitation::findByPlainToken(str_repeat('x', 64))?->id)->toBe($invitation->id)
        ->and(CenterInvitation::findByPlainToken(str_repeat('y', 64)))->toBeNull()
        ->and(fn () => CenterInvitation::query()->count())->toThrow(MissingTenantContextException::class);
});

it('las farmacias vivas excluyen las borradas', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);

    inTenant($tenant, function () use ($owner): void {
        $a = Pharmacy::factory()->create(['name' => 'Farmacia B']);
        $b = Pharmacy::factory()->create(['name' => 'Farmacia A']);
        $gone = Pharmacy::factory()->create();
        $gone->delete();
        $invitation = CenterInvitation::factory()->create(['pharmacy_ids' => [$a->id, $b->id, $gone->id]]);

        expect($invitation->livePharmacies()->pluck('name')->all())->toBe(['Farmacia A', 'Farmacia B'])
            ->and($invitation->livePharmacyIds())->toBe([$a->id, $b->id]);

        CenterInvitation::hydratePharmacies([$invitation], $owner);
        expect($invitation->getRelation('pharmacies')->pluck('id')->all())->toBe([$b->id, $a->id]);
    });
});

it('enlaza centro e invitación en los dos sentidos y una invitación crea como mucho un centro', function () {
    inTenant(makeTenant(), function (): void {
        $invitation = CenterInvitation::factory()->used()->create();
        $center = Center::factory()->create();
        $center->forceFill(['center_invitation_id' => $invitation->id])->save();
        $invitation->forceFill(['center_id' => $center->id])->save();

        $other = Center::factory()->create();
        expect(fn () => $other->forceFill(['center_invitation_id' => $invitation->id])->save())->toThrow(QueryException::class);

        // Borrar en firme la invitación deja el centro sin referencia.
        DB::table('center_invitations')->where('id', $invitation->id)->delete();
        expect($center->fresh()?->center_invitation_id)->toBeNull();
    });
});

it('borrar en firme el centro deja la invitación sin centro', function () {
    inTenant(makeTenant(), function (): void {
        $center = Center::factory()->create();
        $invitation = CenterInvitation::factory()->used()->create(['center_id' => $center->id]);

        $center->forceDelete();

        expect($invitation->fresh()?->center_id)->toBeNull();
    });
});
```

- [ ] **Paso 2: Ejecutar las pruebas y ver que fallan**

Run: `./vendor/bin/pest tests/Feature/Centers/CenterInvitationModelTest.php`
Expected: FAIL (`Class "App\Models\CenterInvitation" not found`).

- [ ] **Paso 3: Migración**

`api/database/migrations/2026_10_09_300000_create_center_invitations_table.php` (va después de la de 4A, `2026_10_09_000000_create_centers_tables.php`):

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
        Schema::create('center_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            // Solo el hash SHA-256 del token: el token en claro no se guarda nunca.
            $table->char('token_hash', 64)->unique();
            $table->json('pharmacy_ids');
            $table->string('email')->nullable();
            // dateTime y no timestamp: en MariaDB el primer TIMESTAMP NOT NULL recibe ON UPDATE CURRENT_TIMESTAMP
            // y cada cambio de la fila (usarla, revocarla) movería la caducidad.
            $table->dateTime('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('center_id')->nullable()->constrained('centers')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'created_at']);
        });

        // 4A crea centers.center_invitation_id con un índice normal y sin FK porque esta tabla aún no existía.
        Schema::table('centers', function (Blueprint $table) {
            // Una invitación crea como mucho un centro, aunque fallara el bloqueo. El único sustituye al índice normal
            // de 4A (centers_center_invitation_id_index) y la FK lo reutiliza.
            $table->dropIndex(['center_invitation_id']);
            $table->unique('center_invitation_id');
            $table->foreign('center_invitation_id')->references('id')->on('center_invitations')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('centers', function (Blueprint $table) {
            $table->dropForeign(['center_invitation_id']);
            $table->dropUnique(['center_invitation_id']);
            $table->index('center_invitation_id');
        });

        Schema::dropIfExists('center_invitations');
    }
};
```

- [ ] **Paso 4: Enum, modelo y factory**

`api/app/Enums/CenterInvitationStatus.php`:

```php
<?php

declare(strict_types=1);

namespace App\Enums;

enum CenterInvitationStatus: string
{
    case Pending = 'pending';
    case Used = 'used';
    case Expired = 'expired';
    case Revoked = 'revoked';
}
```

`api/app/Models/CenterInvitation.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CenterInvitationStatus;
use App\Support\Tenancy\BelongsToTenant;
use App\Support\Tenancy\TenantScope;
use Database\Factories\CenterInvitationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Invitación pública para que un centro rellene su ficha (spec del hito 4, §3.5).
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $token_hash
 * @property list<int> $pharmacy_ids
 * @property string|null $email
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 * @property Carbon|null $revoked_at
 * @property int|null $created_by
 * @property int|null $center_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CenterInvitation extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<CenterInvitationFactory> */
    use HasFactory;

    public const TTL_DAYS = 14;

    protected $fillable = ['pharmacy_ids', 'email'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'pharmacy_ids' => 'array',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'revoked_at' => 'datetime',
            'created_by' => 'integer',
            'center_id' => 'integer',
        ];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Busca por el token en claro SIN el scope de cliente: la ruta pública aún no sabe de qué cliente es.
     * Es el único acceso a esta tabla sin scope; lo que siga se ejecuta en TenantContext::runAs($invitation->tenant).
     */
    public static function findByPlainToken(string $token): ?self
    {
        return static::query()->withoutGlobalScope(TenantScope::class)->where('token_hash', self::hashToken($token))->first();
    }

    /**
     * Genera un token nuevo, lo devuelve en claro (una sola vez) y reinicia la caducidad. No guarda.
     */
    public function issueToken(): string
    {
        $token = Str::random(64);
        $this->token_hash = self::hashToken($token);
        $this->expires_at = now()->addDays(self::TTL_DAYS);

        return $token;
    }

    public function status(): CenterInvitationStatus
    {
        return match (true) {
            $this->revoked_at !== null => CenterInvitationStatus::Revoked,
            $this->used_at !== null => CenterInvitationStatus::Used,
            $this->expires_at->isPast() => CenterInvitationStatus::Expired,
            default => CenterInvitationStatus::Pending,
        };
    }

    /**
     * La misma regla que status(), en SQL.
     *
     * @param  Builder<CenterInvitation>  $query
     */
    public function scopeWithStatus(Builder $query, CenterInvitationStatus $status): void
    {
        if ($status === CenterInvitationStatus::Revoked) {
            $query->whereNotNull('revoked_at');

            return;
        }

        $query->whereNull('revoked_at');

        if ($status === CenterInvitationStatus::Used) {
            $query->whereNotNull('used_at');

            return;
        }

        $query->whereNull('used_at')->where('expires_at', $status === CenterInvitationStatus::Expired ? '<' : '>=', now());
    }

    /**
     * Visibles (§3.5): todas con pharmacies.access_all; si no, las creadas por usuarios que quien consulta ve.
     *
     * @param  Builder<CenterInvitation>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->hasAllPharmacies()) {
            return;
        }

        $query->whereIn($this->qualifyColumn('created_by'), User::query()->visibleTo($user)->select('users.id'));
    }

    /**
     * Farmacias de la invitación que siguen vivas, por nombre.
     *
     * @return Collection<int, Pharmacy>
     */
    public function livePharmacies(): Collection
    {
        return Pharmacy::query()->whereIn('id', $this->pharmacy_ids)->orderBy('name')->get(['id', 'name', 'city']);
    }

    /**
     * @return list<int>
     */
    public function livePharmacyIds(): array
    {
        return $this->livePharmacies()->pluck('id')->map(fn (mixed $id): int => (int) $id)->sort()->values()->all();
    }

    /**
     * Carga en cada invitación la relación `pharmacies` con sus farmacias vivas que ve $viewer, en una sola consulta.
     *
     * @param  iterable<CenterInvitation>  $invitations
     */
    public static function hydratePharmacies(iterable $invitations, User $viewer): void
    {
        $list = collect($invitations);
        $ids = $list->flatMap(fn (self $invitation): array => $invitation->pharmacy_ids)->unique()->values()->all();
        $pharmacies = Pharmacy::query()->visibleTo($viewer)->whereIn('id', $ids)->orderBy('name')->get(['id', 'name']);

        $list->each(fn (self $invitation) => $invitation->setRelation('pharmacies', $pharmacies->only($invitation->pharmacy_ids)->values()));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    /**
     * @return BelongsTo<Center, $this>
     */
    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }
}
```

`api/database/factories/CenterInvitationFactory.php`:

```php
<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\CenterInvitation;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Se crea dentro de un cliente (inTenant): tenant_id sale del contexto.
 *
 * @extends Factory<CenterInvitation>
 */
class CenterInvitationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'token_hash' => CenterInvitation::hashToken(Str::random(64)),
            'pharmacy_ids' => [],
            'email' => null,
            'expires_at' => now()->addDays(CenterInvitation::TTL_DAYS),
        ];
    }

    public function withToken(string $token): static
    {
        return $this->state(['token_hash' => CenterInvitation::hashToken($token)]);
    }

    public function expired(): static
    {
        return $this->state(['expires_at' => now()->subMinute()]);
    }

    public function used(): static
    {
        return $this->state(['used_at' => now()]);
    }

    public function revoked(): static
    {
        return $this->state(['revoked_at' => now()]);
    }
}
```

- [ ] **Paso 5: Código de error**

En `api/app/Support/Api/ErrorCode.php`, justo después de `case GeocoderUnavailable = 'GEOCODER_UNAVAILABLE';` (lo añade 4A tras `PlanBelowUsage`), añadir:

```php
    case InvitationExpired = 'INVITATION_EXPIRED';
```

- [ ] **Paso 6: Ejecutar las pruebas y ver que pasan**

Run: `./vendor/bin/pest tests/Feature/Centers/CenterInvitationModelTest.php`
Expected: PASS (8 pruebas).

- [ ] **Paso 7: Calidad y commit**

```bash
composer lint && composer analyse && composer test
cd .. && git add api/database/migrations/2026_10_09_300000_create_center_invitations_table.php api/app/Enums/CenterInvitationStatus.php api/app/Models/CenterInvitation.php api/database/factories/CenterInvitationFactory.php api/app/Support/Api/ErrorCode.php api/tests/Feature/Centers/CenterInvitationModelTest.php
git commit -m "feat(api): modelo de invitaciones a centros

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 2: Purga de las invitaciones

**Archivos:**
- Modificar: `api/app/Services/Purge/CentersPurger.php` (de 4A)
- Test: `api/tests/Feature/Billing/PurgeTenantsTest.php`

**Interfaces:**
- Consume: `CentersPurger` (A6), `CenterInvitation` (tarea 1).
- Produce: la purga de un cliente borra también sus `center_invitations`; las de otros clientes quedan intactas.

- [ ] **Paso 1: Escribir la prueba que falla**

En `api/tests/Feature/Billing/PurgeTenantsTest.php`:

1. Añadir `use App\Models\CenterInvitation;` a los `use`.
2. En `fullTenant()`, justo después de `$center->technicians()->attach($owner->id);`, añadir (la invitación usada y su centro se apuntan entre sí, para cubrir las dos FK `nullOnDelete` al purgar):

```php
    inTenant($tenant, function () use ($pharmacy, $owner, $center): void {
        $invitation = CenterInvitation::factory()->used()->create(['pharmacy_ids' => [$pharmacy->id], 'created_by' => $owner->id, 'center_id' => $center->id]);
        $center->forceFill(['center_invitation_id' => $invitation->id])->save();
    });
```

3. En la prueba «borra todos los datos del cliente vencido y deja intactos los demás», añadir a la cadena de `expect($survivor('pharmacies'))…`:

```php
        ->and($survivor('center_invitations'))->toBe(1)
```

- [ ] **Paso 2: Ejecutar la prueba y ver que falla**

Run: `./vendor/bin/pest tests/Feature/Billing/PurgeTenantsTest.php`
Expected: FAIL. La purga no borra `center_invitations` y la FK `tenant_id` (`restrictOnDelete`) impide borrar el cliente, o el bucle de `tablesWith('tenant_id')` informa «Quedan filas en center_invitations».

- [ ] **Paso 3: Borrar las invitaciones en `CentersPurger`**

En `api/app/Services/Purge/CentersPurger.php`, dentro de `purge()` y **antes** de la sentencia que borra las filas de `centers`, añadir:

```php
        // Invitaciones públicas (4C). Sus FK con centers son nullOnDelete en los dos sentidos: el orden no bloquea.
        DB::table('center_invitations')->where('tenant_id', $tenant->id)->delete();
```

(Si el archivo no importa `Illuminate\Support\Facades\DB`, añadir el `use`.)

- [ ] **Paso 4: Ejecutar la prueba y ver que pasa**

Run: `./vendor/bin/pest tests/Feature/Billing/PurgeTenantsTest.php`
Expected: PASS.

- [ ] **Paso 5: Calidad y commit**

```bash
composer lint && composer analyse && composer test
cd .. && git add api/app/Services/Purge/CentersPurger.php api/tests/Feature/Billing/PurgeTenantsTest.php
git commit -m "feat(api): purga de invitaciones a centros

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 3: Gestión de invitaciones del cliente (`/center-invitations`) y email de invitación

**Archivos:**
- Crear:
  - `api/app/Services/Centers/CenterInvitationService.php`
  - `api/app/Policies/CenterInvitationPolicy.php`
  - `api/app/Http/Requests/Centers/StoreCenterInvitationRequest.php`
  - `api/app/Http/Resources/CenterInvitationResource.php`
  - `api/app/Http/Controllers/Centers/CenterInvitationController.php` (los controladores de centros de 4A viven en `App\Http\Controllers\Centers`)
  - `api/app/Notifications/Centers/CenterInvitationMail.php`
- Modificar: `api/routes/api.php`, `api/app/Providers/AppServiceProvider.php`
- Test: `api/tests/Feature/Centers/CenterInvitationsTest.php`

**Interfaces:**
- Consume: `CenterInvitation` (tarea 1), `CenterRules::pharmacyIds()` (A3: `TenantExists` + `VisibleTo`), `Pharmacy::visibleTo()`, `SetTenantContext`, `assertTenantIsolation()`.
- Produce:
  - `CenterInvitationService::create(list<int> $pharmacyIds, ?string $email, User $actor): array{0: CenterInvitation, 1: string}` (invitación y token en claro), `revoke(CenterInvitation): void`, `resend(CenterInvitation): array{0: CenterInvitation, 1: string}`, `url(string $token): string`.
  - `CenterInvitationPolicy`: `viewAny`, `create`, `delete`, `resend`.
  - `CenterInvitationResource` con `withUrl(string)`; JSON `CenterInvitation` del contrato (`center` solo si quien consulta lo ve: `Center::visibleTo`).
  - `CenterInvitationMail(int $tenantId, string $tenantName, string $url, Carbon $expiresAt)`, notificación en cola con `SetTenantContext`.
  - Limitador `center-invitations-create`: 20 por hora y cliente, compartido por crear y reenviar.
  - Rutas `GET|POST /center-invitations`, `DELETE /center-invitations/{centerInvitation}`, `POST /center-invitations/{centerInvitation}/resend`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Centers/CenterInvitationsTest.php`:

```php
<?php

declare(strict_types=1);

use App\Enums\CenterInvitationStatus;
use App\Jobs\Middleware\SetTenantContext;
use App\Models\Center;
use App\Models\CenterInvitation;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\Centers\CenterInvitationMail;
use App\Support\Permissions\BaseRole;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/**
 * Cliente con dos farmacias, su Titular (sin farmacias asignadas), dos farmacéuticos en A y un técnico.
 *
 * @return array{tenant: Tenant, owner: User, pharmacist: User, colleague: User, technician: User, a: Pharmacy, b: Pharmacy}
 */
function invitationsScenario(): array
{
    $tenant = makeTenant(['name' => 'Farmacias Ruzafa']);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $colleague = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $technician = makeTenantUser($tenant, role: BaseRole::TECHNICIAN);
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $pharmacist->pharmacies()->attach($a->id);
    $colleague->pharmacies()->attach($a->id);

    return compact('tenant', 'owner', 'pharmacist', 'colleague', 'technician', 'a', 'b');
}

it('crea una invitación: 201 con la url, que solo se devuelve al crearla, y envía el email en cola', function () {
    Notification::fake();
    $this->freezeTime();
    $s = invitationsScenario();
    Sanctum::actingAs($s['owner']);

    $response = $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$s['b']->id, $s['a']->id], 'email' => 'Direccion@Resi.es'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.email', 'direccion@resi.es')
        ->assertJsonPath('data.pharmacies', [['id' => $s['a']->id, 'name' => 'Farmacia A'], ['id' => $s['b']->id, 'name' => 'Farmacia B']])
        ->assertJsonPath('data.expires_at', now()->addDays(14)->toIso8601String())
        ->assertJsonPath('data.created_by.id', $s['owner']->id)
        ->assertJsonPath('data.center', null);

    $url = (string) $response->json('data.url');
    $token = Str::after($url, config('gesfar.app.front_url').'/invitacion-centro/');
    $invitation = inTenant($s['tenant'], fn () => CenterInvitation::query()->sole());

    expect($token)->toMatch('/^[A-Za-z0-9]{64}$/')
        ->and($invitation->token_hash)->toBe(hash('sha256', $token))
        ->and($invitation->pharmacy_ids)->toEqualCanonicalizing([$s['a']->id, $s['b']->id]);

    $this->getJson('/api/center-invitations')->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonMissingPath('data.0.url');

    Notification::assertSentOnDemand(
        CenterInvitationMail::class,
        function (CenterInvitationMail $mail, array $channels, AnonymousNotifiable $notifiable) use ($url, $s): bool {
            $middleware = $mail->middleware($notifiable, 'mail');

            return $notifiable->routes['mail'] === 'direccion@resi.es'
                && $mail->url === $url
                && $mail->toMail($notifiable)->actionUrl === $url
                && $mail->tenantName === 'Farmacias Ruzafa'
                && $middleware[0] instanceof SetTenantContext
                && $middleware[0]->tenantId === $s['tenant']->id;
        }
    );
});

it('sin email no envía nada', function () {
    Notification::fake();
    $s = invitationsScenario();
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$s['a']->id]])->assertCreated()->assertJsonPath('data.email', null);

    Notification::assertNothingSent();
});

it('exige al menos una farmacia del cliente que vea quien invita, y un email válido', function () {
    $s = invitationsScenario();
    $foreign = inTenant(makeTenant(), fn () => Pharmacy::factory()->create());
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson('/api/center-invitations', ['pharmacy_ids' => []])->assertStatus(422)->assertJsonValidationErrors('pharmacy_ids');
    $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$s['b']->id]])->assertStatus(422)->assertJsonValidationErrors('pharmacy_ids.0');
    $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$foreign->id]])->assertStatus(422)->assertJsonValidationErrors('pharmacy_ids.0');
    $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$s['a']->id, $s['a']->id]])->assertStatus(422)->assertJsonValidationErrors('pharmacy_ids.0');
    $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$s['a']->id], 'email' => 'no-es-un-email'])->assertStatus(422)->assertJsonValidationErrors('email');
    $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$s['a']->id]])->assertCreated();
});

it('sin centers.create no se listan, crean, revocan ni reenvían invitaciones (403)', function () {
    $s = invitationsScenario();
    $s['technician']->pharmacies()->attach($s['a']->id);
    $own = inTenant($s['tenant'], fn () => CenterInvitation::factory()->create(['pharmacy_ids' => [$s['a']->id], 'created_by' => $s['technician']->id]));
    Sanctum::actingAs($s['technician']);

    $this->getJson('/api/center-invitations')->assertForbidden();
    $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$s['a']->id]])->assertForbidden();
    $this->deleteJson("/api/center-invitations/{$own->id}")->assertForbidden();
    $this->postJson("/api/center-invitations/{$own->id}/resend")->assertForbidden();
});

it('lista por fecha de creación descendente, con estado y centro, y filtra por estado', function () {
    $s = invitationsScenario();
    $attributes = fn (int $daysAgo): array => ['pharmacy_ids' => [$s['a']->id], 'created_by' => $s['owner']->id, 'created_at' => now()->subDays($daysAgo)];
    [$pending, $expired, $used, $revoked] = inTenant($s['tenant'], function () use ($attributes): array {
        $center = Center::factory()->create(['nombre_centro' => 'Residencia Los Olivos']);

        return [
            CenterInvitation::factory()->create($attributes(4)),
            CenterInvitation::factory()->expired()->create($attributes(3)),
            CenterInvitation::factory()->used()->create([...$attributes(2), 'center_id' => $center->id]),
            CenterInvitation::factory()->revoked()->create($attributes(1)),
        ];
    });
    Sanctum::actingAs($s['owner']);

    $this->getJson('/api/center-invitations')->assertOk()
        ->assertJsonPath('data.*.id', [$revoked->id, $used->id, $expired->id, $pending->id])
        ->assertJsonPath('data.*.status', ['revoked', 'used', 'expired', 'pending'])
        ->assertJsonPath('data.1.center.nombre_centro', 'Residencia Los Olivos');
    $this->getJson('/api/center-invitations?filter[status]=expired')->assertOk()->assertJsonPath('data.*.id', [$expired->id]);
    $this->getJson('/api/center-invitations?sort=created_at')->assertOk()->assertJsonPath('data.0.id', $pending->id);
});

it('sin acceso a todas las farmacias solo ve las invitaciones de usuarios que ve, con sus farmacias visibles; las demás dan 404', function () {
    $s = invitationsScenario();
    [$mine, $colleagues, $owners] = inTenant($s['tenant'], fn (): array => [
        CenterInvitation::factory()->create(['pharmacy_ids' => [$s['a']->id], 'created_by' => $s['pharmacist']->id]),
        CenterInvitation::factory()->create(['pharmacy_ids' => [$s['a']->id, $s['b']->id], 'created_by' => $s['colleague']->id]),
        CenterInvitation::factory()->create(['pharmacy_ids' => [$s['b']->id], 'created_by' => $s['owner']->id]),
    ]);
    // Centro atendido solo por B (que el farmacéutico no ve): la invitación se lista, pero sin su centro.
    $hidden = makeCenter($s['tenant'], [$s['b']], ['nombre_centro' => 'Residencia oculta']);
    inTenant($s['tenant'], fn () => $mine->forceFill(['center_id' => $hidden->id])->save());
    Sanctum::actingAs($s['pharmacist']);

    $response = $this->getJson('/api/center-invitations')->assertOk();
    expect($response->json('data.*.id'))->toEqualCanonicalizing([$mine->id, $colleagues->id]);
    $row = collect($response->json('data'))->firstWhere('id', $colleagues->id);
    expect($row['pharmacies'])->toBe([['id' => $s['a']->id, 'name' => 'Farmacia A']])
        ->and(collect($response->json('data'))->firstWhere('id', $mine->id)['center'])->toBeNull();

    $this->deleteJson("/api/center-invitations/{$owners->id}")->assertNotFound();
    $this->postJson("/api/center-invitations/{$owners->id}/resend")->assertNotFound();
    $this->deleteJson("/api/center-invitations/{$colleagues->id}")->assertNoContent();
});

it('revoca una invitación pendiente o caducada (204, también dos veces) pero no una usada (422)', function () {
    $s = invitationsScenario();
    [$pending, $expired, $used] = inTenant($s['tenant'], fn (): array => [
        CenterInvitation::factory()->create(['created_by' => $s['owner']->id]),
        CenterInvitation::factory()->expired()->create(['created_by' => $s['owner']->id]),
        CenterInvitation::factory()->used()->create(['created_by' => $s['owner']->id]),
    ]);
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/center-invitations/{$pending->id}")->assertNoContent();
    $this->deleteJson("/api/center-invitations/{$pending->id}")->assertNoContent();
    $this->deleteJson("/api/center-invitations/{$expired->id}")->assertNoContent();
    $this->deleteJson("/api/center-invitations/{$used->id}")->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');

    inTenant($s['tenant'], function () use ($pending, $expired, $used): void {
        expect($pending->fresh()?->status())->toBe(CenterInvitationStatus::Revoked)
            ->and($expired->fresh()?->status())->toBe(CenterInvitationStatus::Revoked)
            ->and($used->fresh()?->status())->toBe(CenterInvitationStatus::Used);
    });
});

it('reenviar una caducada genera token y caducidad nuevos, anula el enlace anterior y vuelve a enviar el email', function () {
    Notification::fake();
    $this->freezeTime();
    $s = invitationsScenario();
    $old = str_repeat('a', 64);
    $invitation = inTenant($s['tenant'], fn () => CenterInvitation::factory()->expired()->withToken($old)->create([
        'pharmacy_ids' => [$s['a']->id], 'email' => 'resi@centro.es', 'created_by' => $s['owner']->id,
    ]));
    Sanctum::actingAs($s['owner']);

    $url = (string) $this->postJson("/api/center-invitations/{$invitation->id}/resend")->assertOk()
        ->assertJsonPath('data.id', $invitation->id)
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.expires_at', now()->addDays(14)->toIso8601String())
        ->json('data.url');
    $token = Str::afterLast($url, '/');

    expect($token)->not->toBe($old)
        ->and(CenterInvitation::findByPlainToken($old))->toBeNull()
        ->and(CenterInvitation::findByPlainToken($token)?->id)->toBe($invitation->id);
    Notification::assertSentOnDemand(CenterInvitationMail::class, fn (CenterInvitationMail $mail): bool => $mail->url === $url);
});

it('solo se reenvían invitaciones pendientes o caducadas', function () {
    $s = invitationsScenario();
    [$pending, $used, $revoked] = inTenant($s['tenant'], fn (): array => [
        CenterInvitation::factory()->create(['created_by' => $s['owner']->id]),
        CenterInvitation::factory()->used()->create(['created_by' => $s['owner']->id]),
        CenterInvitation::factory()->revoked()->create(['created_by' => $s['owner']->id]),
    ]);
    Sanctum::actingAs($s['owner']);

    $this->postJson("/api/center-invitations/{$pending->id}/resend")->assertOk();
    $this->postJson("/api/center-invitations/{$used->id}/resend")->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
    $this->postJson("/api/center-invitations/{$revoked->id}/resend")->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
});

it('limita a 20 invitaciones por hora y cliente, contando los reenvíos; otro cliente no se ve afectado', function () {
    $s = invitationsScenario();
    Sanctum::actingAs($s['owner']);

    foreach (range(1, 20) as $i) {
        $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$s['a']->id]])->assertCreated();
    }
    $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$s['a']->id]])
        ->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
    $first = inTenant($s['tenant'], fn () => CenterInvitation::query()->orderBy('id')->firstOrFail());
    $this->postJson("/api/center-invitations/{$first->id}/resend")->assertStatus(429);

    // Otro usuario del mismo cliente comparte el cupo.
    Sanctum::actingAs($s['pharmacist']);
    $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$s['a']->id]])->assertStatus(429);

    $other = makeTenant();
    $otherPharmacy = inTenant($other, fn () => Pharmacy::factory()->create());
    Sanctum::actingAs(makeTenantUser($other, role: BaseRole::OWNER));
    $this->postJson('/api/center-invitations', ['pharmacy_ids' => [$otherPharmacy->id]])->assertCreated();
});

it('aísla las invitaciones entre clientes', function () {
    Notification::fake();
    $s = invitationsScenario();
    $victim = inTenant($s['tenant'], fn () => CenterInvitation::factory()->create(['pharmacy_ids' => [$s['a']->id], 'created_by' => $s['owner']->id]));
    $intruderTenant = makeTenant();
    inTenant($intruderTenant, fn () => Pharmacy::factory()->create());
    $intruder = makeTenantUser($intruderTenant, role: BaseRole::OWNER);

    assertTenantIsolation($this, $intruder, $victim->id, [
        'list' => '/api/center-invitations',
        'delete' => '/api/center-invitations/{id}',
        'post' => ['/api/center-invitations/{id}/resend'],
        'link' => [['POST', '/api/center-invitations', ['pharmacy_ids' => [$s['a']->id]], 'pharmacy_ids.0']],
    ]);

    expect(inTenant($s['tenant'], fn () => $victim->fresh()?->status()))->toBe(CenterInvitationStatus::Pending);
    Notification::assertNothingSent();
});
```

- [ ] **Paso 2: Ejecutar las pruebas y ver que fallan**

Run: `./vendor/bin/pest tests/Feature/Centers/CenterInvitationsTest.php`
Expected: FAIL (404 en `/api/center-invitations` y clases inexistentes).

- [ ] **Paso 3: Email de invitación**

`api/app/Notifications/Centers/CenterInvitationMail.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Centers;

use App\Jobs\Middleware\SetTenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * Enlace de la invitación pública, a la dirección del centro (ruta bajo demanda: el centro no es usuario).
 */
class CenterInvitationMail extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $tenantId,
        public readonly string $tenantName,
        public readonly string $url,
        public readonly Carbon $expiresAt,
    ) {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Se ejecuta en la cola dentro del cliente que invita; si el cliente se ha purgado, se descarta.
     *
     * @return list<object>
     */
    public function middleware(object $notifiable, string $channel): array
    {
        return [new SetTenantContext($this->tenantId)];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("{$this->tenantName} te invita a completar la ficha de tu centro")
            ->greeting('Hola')
            ->line("{$this->tenantName} usa Gesfar para organizar la atención farmacéutica de los centros que atiende y te pide que completes la ficha de tu centro.")
            ->line('No necesitas usuario ni contraseña: basta con el enlace.')
            ->action('Completar la ficha', $this->url)
            ->line('El enlace es personal y caduca el '.$this->expiresAt->copy()->timezone('Europe/Madrid')->format('d/m/Y').'. Si caduca, pide a la farmacia uno nuevo.');
    }
}
```

- [ ] **Paso 4: Servicio**

`api/app/Services/Centers/CenterInvitationService.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Centers;

use App\Enums\CenterInvitationStatus;
use App\Exceptions\ApiException;
use App\Models\CenterInvitation;
use App\Models\User;
use App\Notifications\Centers\CenterInvitationMail;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Invitación pública de centros (spec del hito 4, §3.5). Las operaciones que cambian el estado bloquean la fila
 * de la invitación: revocar, reenviar y completar compiten entre sí.
 */
final class CenterInvitationService
{
    public function __construct(private readonly TenantContext $context) {}

    /**
     * @param  list<int>  $pharmacyIds
     * @return array{0: CenterInvitation, 1: string} la invitación y su token en claro (no se guarda)
     */
    public function create(array $pharmacyIds, ?string $email, User $actor): array
    {
        $invitation = new CenterInvitation(['pharmacy_ids' => $pharmacyIds, 'email' => $email]);
        $token = $invitation->issueToken();
        $invitation->created_by = $actor->id;
        $invitation->save();

        $this->sendEmail($invitation, $token);

        return [$invitation->refresh(), $token];
    }

    /**
     * Revocar es idempotente; una invitación usada ya no se puede revocar.
     */
    public function revoke(CenterInvitation $invitation): void
    {
        DB::transaction(function () use ($invitation): void {
            $locked = $this->lockFresh($invitation);

            if ($locked->used_at !== null) {
                throw ApiException::invalidTransition('Esta invitación ya se ha usado y no se puede revocar.');
            }

            if ($locked->revoked_at === null) {
                $locked->revoked_at = now();
                $locked->save();
            }
        });
    }

    /**
     * Token y caducidad nuevos: el enlace anterior deja de servir.
     *
     * @return array{0: CenterInvitation, 1: string}
     */
    public function resend(CenterInvitation $invitation): array
    {
        [$fresh, $token] = DB::transaction(function () use ($invitation): array {
            $locked = $this->lockFresh($invitation);

            if (! in_array($locked->status(), [CenterInvitationStatus::Pending, CenterInvitationStatus::Expired], true)) {
                throw ApiException::invalidTransition('Solo se pueden reenviar las invitaciones pendientes o caducadas.');
            }

            $token = $locked->issueToken();
            $locked->save();

            return [$locked, $token];
        });

        $this->sendEmail($fresh, $token);

        return [$fresh, $token];
    }

    public function url(string $token): string
    {
        return config('gesfar.app.front_url').'/invitacion-centro/'.$token;
    }

    private function lockFresh(CenterInvitation $invitation): CenterInvitation
    {
        return CenterInvitation::query()->whereKey($invitation->id)->lockForUpdate()->firstOrFail();
    }

    private function sendEmail(CenterInvitation $invitation, string $token): void
    {
        if ($invitation->email === null) {
            return;
        }

        Notification::route('mail', $invitation->email)->notify(new CenterInvitationMail(
            $invitation->tenant_id,
            $this->context->tenant()->name,
            $this->url($token),
            $invitation->expires_at,
        ));
    }
}
```

- [ ] **Paso 5: Policy, FormRequest y Resource**

`api/app/Policies/CenterInvitationPolicy.php`:

```php
<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\CenterInvitation;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * `centers.create` cubre crear e invitar (spec §2). Una invitación no visible responde 404; visible sin permiso, 403.
 */
final class CenterInvitationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->checkPermissionTo('centers.create');
    }

    public function create(User $user): bool
    {
        return $user->checkPermissionTo('centers.create');
    }

    public function delete(User $user, CenterInvitation $invitation): Response
    {
        return $this->authorizeOn($user, $invitation);
    }

    public function resend(User $user, CenterInvitation $invitation): Response
    {
        return $this->authorizeOn($user, $invitation);
    }

    private function authorizeOn(User $user, CenterInvitation $invitation): Response
    {
        if (! CenterInvitation::query()->visibleTo($user)->whereKey($invitation->id)->exists()) {
            return Response::denyAsNotFound();
        }

        return $user->checkPermissionTo('centers.create') ? Response::allow() : Response::deny();
    }
}
```

`api/app/Http/Requests/Centers/StoreCenterInvitationRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

final class StoreCenterInvitationRequest extends FormRequest
{
    /**
     * La autorización la declara la ruta (`can:create`).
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
        $actor = $this->user();
        assert($actor instanceof User);

        return [
            // Las mismas reglas que las farmacias del centro (4A): al menos una, del cliente, visibles para quien
            // invita (spec §3.5) y sin repetir.
            ...CenterRules::pharmacyIds($actor),
            'email' => ['nullable', 'string', 'email', 'max:255'],
        ];
    }

    /**
     * @return list<int>
     */
    public function pharmacyIds(): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->validated('pharmacy_ids');

        return array_values(array_unique(array_map('intval', $ids)));
    }

    public function invitationEmail(): ?string
    {
        $email = $this->validated('email');

        return is_string($email) && $email !== '' ? mb_strtolower($email) : null;
    }
}
```

`api/app/Http/Resources/CenterInvitationResource.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\CenterInvitation;
use App\Models\Pharmacy;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CenterInvitation
 */
class CenterInvitationResource extends JsonResource
{
    private ?string $plainUrl = null;

    /**
     * La URL con el token solo se añade al crear o reenviar (spec §3.5).
     */
    public function withUrl(string $url): static
    {
        $this->plainUrl = $url;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $invitation = $this->resource;
        assert($invitation instanceof CenterInvitation);

        /** @var Collection<int, Pharmacy> $pharmacies */
        $pharmacies = $invitation->relationLoaded('pharmacies') ? $invitation->getRelation('pharmacies') : new Collection;
        $creator = $invitation->creator;
        $center = $invitation->center;

        return [
            'id' => $invitation->id,
            'status' => $invitation->status()->value,
            'email' => $invitation->email,
            'pharmacies' => $pharmacies->map(fn (Pharmacy $pharmacy): array => ['id' => $pharmacy->id, 'name' => $pharmacy->name])->values()->all(),
            'expires_at' => $invitation->expires_at->toIso8601String(),
            'used_at' => $invitation->used_at?->toIso8601String(),
            'revoked_at' => $invitation->revoked_at?->toIso8601String(),
            'created_at' => $invitation->created_at?->toIso8601String(),
            'created_by' => $creator !== null ? ['id' => $creator->id, 'name' => trim($creator->name.' '.$creator->last_name)] : null,
            'center' => $center !== null ? ['id' => $center->id, 'nombre_centro' => $center->nombre_centro] : null,
            $this->mergeWhen($this->plainUrl !== null, ['url' => $this->plainUrl]),
        ];
    }
}
```

- [ ] **Paso 6: Controlador**

`api/app/Http/Controllers/Centers/CenterInvitationController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Centers;

use App\Enums\CenterInvitationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Centers\StoreCenterInvitationRequest;
use App\Http\Resources\CenterInvitationResource;
use App\Models\CenterInvitation;
use App\Models\User;
use App\Services\Centers\CenterInvitationService;
use App\Support\Api\ApiResponse;
use App\Support\Api\ListQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class CenterInvitationController extends Controller
{
    public function __construct(private readonly CenterInvitationService $invitations) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $status = CenterInvitationStatus::tryFrom(ListQuery::filter($request, 'status') ?? '');
        $query = CenterInvitation::query()->visibleTo($actor)->with(['creator', 'center' => fn ($center) => $center->visibleTo($actor)]);

        if ($status !== null) {
            $query->withStatus($status);
        }

        ListQuery::applySort($query, $request, ['created_at', 'expires_at'], '-created_at');
        $page = $query->paginate(ListQuery::perPage($request));
        CenterInvitation::hydratePharmacies($page->getCollection(), $actor);

        return ApiResponse::paginated($page, CenterInvitationResource::class);
    }

    public function store(StoreCenterInvitationRequest $request): JsonResponse
    {
        $actor = $this->actor($request);
        [$invitation, $token] = $this->invitations->create($request->pharmacyIds(), $request->invitationEmail(), $actor);

        return $this->withUrl($invitation, $token, $actor)->response()->setStatusCode(201);
    }

    public function destroy(CenterInvitation $centerInvitation): Response
    {
        $this->invitations->revoke($centerInvitation);

        return response()->noContent();
    }

    public function resend(Request $request, CenterInvitation $centerInvitation): CenterInvitationResource
    {
        [$invitation, $token] = $this->invitations->resend($centerInvitation);

        return $this->withUrl($invitation, $token, $this->actor($request));
    }

    private function withUrl(CenterInvitation $invitation, string $token, User $actor): CenterInvitationResource
    {
        // El centro creado solo se enseña a quien lo ve (Center::visibleTo); si no, `center` es null.
        $invitation->load(['creator', 'center' => fn ($center) => $center->visibleTo($actor)]);
        CenterInvitation::hydratePharmacies([$invitation], $actor);

        return (new CenterInvitationResource($invitation))->withUrl($this->invitations->url($token));
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
```

- [ ] **Paso 7: Rutas y limitador**

En `api/routes/api.php`:

1. Añadir los `use`:

```php
use App\Http\Controllers\Centers\CenterInvitationController;
use App\Models\CenterInvitation;
```

2. Dentro del grupo `Route::middleware(['auth:sanctum', 'tenant'])`, al final del grupo, tras la última ruta de 4A (`Route::post('/centers/{center}/restore', [CenterController::class, 'restore'])->withTrashed()->can('restore', 'center');`), añadir:

```php
    Route::get('/center-invitations', [CenterInvitationController::class, 'index'])->can('viewAny', CenterInvitation::class);
    Route::post('/center-invitations', [CenterInvitationController::class, 'store'])
        ->can('create', CenterInvitation::class)->middleware('throttle:center-invitations-create');
    Route::delete('/center-invitations/{centerInvitation}', [CenterInvitationController::class, 'destroy'])
        ->can('delete', 'centerInvitation');
    Route::post('/center-invitations/{centerInvitation}/resend', [CenterInvitationController::class, 'resend'])
        ->can('resend', 'centerInvitation')->middleware('throttle:center-invitations-create');
```

En `api/app/Providers/AppServiceProvider.php`, dentro de `boot()` y tras el limitador `signup`, añadir:

```php
        // Invitaciones a centros: 20 por hora y cliente entre altas y reenvíos (spec del hito 4, §3.5).
        RateLimiter::for('center-invitations-create', fn (Request $request) => Limit::perHour(20)
            ->by('center-invitations-create|'.self::tenantKey($request)));
```

y, junto a `loginKey()`, el método:

```php
    private static function tenantKey(Request $request): string
    {
        $user = $request->user();

        return $user instanceof User && $user->tenant_id !== null ? 'tenant:'.$user->tenant_id : 'ip:'.$request->ip();
    }
```

- [ ] **Paso 8: Ejecutar las pruebas y ver que pasan**

Run: `./vendor/bin/pest tests/Feature/Centers/CenterInvitationsTest.php tests/Feature/Security/RouteAuditTest.php`
Expected: PASS (las rutas nuevas llevan `can:` y el grupo `tenant`).

- [ ] **Paso 9: Calidad y commit**

```bash
composer lint && composer analyse && composer test
cd .. && git add api/app/Services/Centers/CenterInvitationService.php api/app/Policies/CenterInvitationPolicy.php api/app/Http/Requests/Centers/StoreCenterInvitationRequest.php api/app/Http/Resources/CenterInvitationResource.php api/app/Http/Controllers/Centers/CenterInvitationController.php api/app/Notifications/Centers/CenterInvitationMail.php api/routes/api.php api/app/Providers/AppServiceProvider.php api/tests/Feature/Centers/CenterInvitationsTest.php
git commit -m "feat(api): gestión de invitaciones a centros

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 4: Consulta pública de la invitación (`GET /public/center-invitations/{token}`)

**Archivos:**
- Crear:
  - `api/app/Http/Middleware/ResolveCenterInvitation.php`
  - `api/app/Http/Controllers/Public/PublicCenterInvitationController.php`
- Modificar: `api/app/Services/Centers/CenterInvitationService.php`, `api/routes/api.php`, `api/app/Providers/AppServiceProvider.php`, `api/tests/Feature/Security/RouteAuditTest.php`
- Test: `api/tests/Feature/Centers/PublicCenterInvitationTest.php`

**Interfaces:**
- Consume: `CenterInvitation::findByPlainToken()`, `livePharmacies()` (tarea 1), `CenterOptions::forApi()` (A5), `TenantContext::runAs()`, `Tenant::isActive()` y `billingAllowsAccess()`.
- Produce:
  - `CenterInvitationService::EXPIRED_MESSAGE`, `notFound(): ApiException` (404), `expired(): ApiException` (410 `INVITATION_EXPIRED`) y `assertUsable(CenterInvitation): void` (revocada → 404; usada o caducada → 410).
  - Middleware `ResolveCenterInvitation`: resuelve el token, comprueba el cliente y la invitación, y ejecuta la petición en `runAs($tenant)`. `ResolveCenterInvitation::from(Request): CenterInvitation` la recupera en el controlador.
  - Limitador `center-invitation` (30 por minuto e IP).
  - `GET /public/center-invitations/{token}` → `{data: PublicCenterInvitation}`.
  - `PUBLIC_API_ROUTES` con `api/public/center-invitations/{token}`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Centers/PublicCenterInvitationTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\CenterInvitation;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Centers\CenterOptions;
use App\Support\Permissions\BaseRole;
use App\Support\Tenancy\TenantContext;
use Database\Factories\CenterInvitationFactory;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Cliente «Farmacias Ruzafa» con dos farmacias y una invitación a ambas creada por su Titular.
 *
 * @param  array<string, mixed>  $tenantAttributes
 * @param  (callable(CenterInvitationFactory): CenterInvitationFactory)|null  $state
 * @return array{tenant: Tenant, owner: User, a: Pharmacy, b: Pharmacy, token: string, invitation: CenterInvitation}
 */
function publicInvitation(array $tenantAttributes = [], ?callable $state = null): array
{
    $tenant = makeTenant(['name' => 'Farmacias Ruzafa', ...$tenantAttributes]);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A', 'city' => 'Valencia']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B', 'city' => 'Alicante']));
    $token = Str::random(64);
    $factory = CenterInvitation::factory()->withToken($token);
    $factory = $state !== null ? $state($factory) : $factory;
    $invitation = inTenant($tenant, fn () => $factory->create(['pharmacy_ids' => [$a->id, $b->id], 'created_by' => $owner->id]));

    return compact('tenant', 'owner', 'a', 'b', 'token', 'invitation');
}

it('sin sesión devuelve el cliente, las farmacias vivas, la caducidad y las opciones, y no deja contexto de cliente', function () {
    $s = publicInvitation();
    inTenant($s['tenant'], fn () => $s['b']->delete());

    $this->getJson("/api/public/center-invitations/{$s['token']}")->assertOk()
        ->assertExactJson(['data' => [
            'tenant_name' => 'Farmacias Ruzafa',
            'pharmacies' => [['name' => 'Farmacia A', 'city' => 'Valencia']],
            'expires_at' => $s['invitation']->expires_at->toIso8601String(),
            'options' => CenterOptions::forApi(),
        ]]);

    expect(app(TenantContext::class)->has())->toBeFalse();
});

it('un token inexistente o con formato inválido responde 404', function () {
    publicInvitation();

    $this->getJson('/api/public/center-invitations/'.Str::random(64))->assertNotFound()
        ->assertExactJson(['message' => 'Esta invitación no existe o se ha anulado.', 'code' => 'NOT_FOUND']);
    $this->getJson('/api/public/center-invitations/corto')->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
});

it('una invitación revocada responde 404 aunque además esté caducada', function () {
    $s = publicInvitation(state: fn (CenterInvitationFactory $f) => $f->revoked()->expired());

    $this->getJson("/api/public/center-invitations/{$s['token']}")->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
});

it('una invitación caducada o usada responde 410 INVITATION_EXPIRED', function (string $state) {
    $s = publicInvitation(state: fn (CenterInvitationFactory $f) => $f->{$state}());

    $this->getJson("/api/public/center-invitations/{$s['token']}")->assertStatus(410)
        ->assertExactJson(['message' => 'Esta invitación ya no es válida. Pide a la farmacia un enlace nuevo.', 'code' => 'INVITATION_EXPIRED']);
})->with(['expired', 'used']);

it('si ya no queda ninguna farmacia viva responde 410', function () {
    $s = publicInvitation();
    inTenant($s['tenant'], function () use ($s): void {
        $s['a']->delete();
        $s['b']->delete();
    });

    $this->getJson("/api/public/center-invitations/{$s['token']}")->assertStatus(410)->assertJsonPath('code', 'INVITATION_EXPIRED');
});

it('un cliente suspendido, cancelado o sin suscripción vigente responde 404', function (array $tenantAttributes) {
    $s = publicInvitation($tenantAttributes);

    $this->getJson("/api/public/center-invitations/{$s['token']}")->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
})->with([
    'suspendido' => [['status' => 'suspended']],
    'cancelado' => [['status' => 'cancelled']],
    'suscripción caducada' => [['billing_status' => 'expired']],
]);

it('limita las rutas públicas a 30 peticiones por minuto e IP, también con tokens inexistentes', function () {
    foreach (range(1, 30) as $i) {
        $this->getJson('/api/public/center-invitations/'.Str::random(64))->assertNotFound();
    }

    $this->getJson('/api/public/center-invitations/'.Str::random(64))
        ->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});

it('la ruta pública no exige sesión y lleva su limitador', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RouteDefinition $route): bool => $route->uri() === 'api/public/center-invitations/{token}');

    expect($routes)->not->toBeEmpty();
    foreach ($routes as $route) {
        expect($route->gatherMiddleware())->toContain('throttle:center-invitation')->not->toContain('auth:sanctum');
    }
});
```

- [ ] **Paso 2: Ejecutar las pruebas y ver que fallan**

Run: `./vendor/bin/pest tests/Feature/Centers/PublicCenterInvitationTest.php`
Expected: FAIL (404 genérico de ruta inexistente, `Recurso no encontrado.`, y la prueba de la ruta encuentra la colección vacía).

- [ ] **Paso 3: Comprobaciones en el servicio**

En `api/app/Services/Centers/CenterInvitationService.php`:

1. Añadir los `use`:

```php
use App\Support\Api\ErrorCode;
```

2. Tras la apertura de la clase, añadir la constante y los métodos:

```php
    public const EXPIRED_MESSAGE = 'Esta invitación ya no es válida. Pide a la farmacia un enlace nuevo.';

    public static function notFound(): ApiException
    {
        return new ApiException(ErrorCode::NotFound, 'Esta invitación no existe o se ha anulado.', 404);
    }

    public static function expired(): ApiException
    {
        return new ApiException(ErrorCode::InvitationExpired, self::EXPIRED_MESSAGE, 410);
    }

    /**
     * Revocada → 404 (como si no existiera); usada o caducada → 410 (spec §3.5).
     */
    public function assertUsable(CenterInvitation $invitation): void
    {
        $status = $invitation->status();

        if ($status === CenterInvitationStatus::Revoked) {
            throw self::notFound();
        }

        if ($status !== CenterInvitationStatus::Pending) {
            throw self::expired();
        }
    }
```

- [ ] **Paso 4: Middleware**

`api/app/Http/Middleware/ResolveCenterInvitation.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\CenterInvitation;
use App\Services\Centers\CenterInvitationService;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rutas públicas de la invitación de centros: el cliente sale SOLO del token (nunca de la sesión, la URL ni el
 * cuerpo). Busca la invitación sin scope de cliente, comprueba el cliente y la invitación, y ejecuta el resto de la
 * petición (validación incluida) dentro de TenantContext::runAs($tenant).
 */
final class ResolveCenterInvitation
{
    private const ATTRIBUTE = 'centerInvitation';

    public function __construct(
        private readonly TenantContext $context,
        private readonly CenterInvitationService $invitations,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->route('token');
        $invitation = is_string($token) ? CenterInvitation::findByPlainToken($token) : null;
        $tenant = $invitation?->tenant;

        // Un cliente suspendido, cancelado o sin suscripción vigente no revela que la invitación existe.
        if ($invitation === null || $tenant === null || ! $tenant->isActive() || ! $tenant->billingAllowsAccess()) {
            throw CenterInvitationService::notFound();
        }

        $this->invitations->assertUsable($invitation);
        $request->attributes->set(self::ATTRIBUTE, $invitation);

        $response = $this->context->runAs($tenant, fn (): mixed => $next($request));
        assert($response instanceof Response);

        return $response;
    }

    public static function from(Request $request): CenterInvitation
    {
        $invitation = $request->attributes->get(self::ATTRIBUTE);

        if (! $invitation instanceof CenterInvitation) {
            throw new LogicException('La ruta no pasa por ResolveCenterInvitation.');
        }

        return $invitation;
    }
}
```

- [ ] **Paso 5: Controlador público**

`api/app/Http/Controllers/Public/PublicCenterInvitationController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveCenterInvitation;
use App\Models\Pharmacy;
use App\Services\Centers\CenterInvitationService;
use App\Support\Centers\CenterOptions;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Se ejecuta siempre dentro del cliente de la invitación (middleware ResolveCenterInvitation).
 */
class PublicCenterInvitationController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    public function show(Request $request): JsonResponse
    {
        $invitation = ResolveCenterInvitation::from($request);
        $pharmacies = $invitation->livePharmacies();

        if ($pharmacies->isEmpty()) {
            throw CenterInvitationService::expired();
        }

        return response()->json(['data' => [
            'tenant_name' => $this->context->tenant()->name,
            'pharmacies' => $pharmacies->map(fn (Pharmacy $pharmacy): array => ['name' => $pharmacy->name, 'city' => $pharmacy->city])->values()->all(),
            'expires_at' => $invitation->expires_at->toIso8601String(),
            'options' => CenterOptions::forApi(),
        ]]);
    }
}
```


- [ ] **Paso 6: Ruta, limitador y auditoría**

En `api/routes/api.php`, añadir los `use`:

```php
use App\Http\Controllers\Public\PublicCenterInvitationController;
use App\Http\Middleware\ResolveCenterInvitation;
```

y, tras la ruta `/public/signup`, el grupo (el limitador va antes que el middleware de resolución para que los tokens inexistentes también cuenten):

```php
Route::middleware(['throttle:center-invitation', ResolveCenterInvitation::class])
    ->prefix('public/center-invitations')
    ->controller(PublicCenterInvitationController::class)
    ->group(function (): void {
        Route::get('/{token}', 'show')->where('token', '[A-Za-z0-9]{64}');
    });
```

En `api/app/Providers/AppServiceProvider.php`, dentro de `boot()` y tras el limitador `center-invitations-create`:

```php
        RateLimiter::for('center-invitation', fn (Request $request) => Limit::perMinute(30)->by('center-invitation|'.$request->ip()));
```

En `api/tests/Feature/Security/RouteAuditTest.php`, añadir a `PUBLIC_API_ROUTES`, tras `'api/public/signup',`:

```php
    'api/public/center-invitations/{token}',
```

- [ ] **Paso 7: Ejecutar las pruebas y ver que pasan**

Run: `./vendor/bin/pest tests/Feature/Centers/PublicCenterInvitationTest.php tests/Feature/Security/RouteAuditTest.php`
Expected: PASS.

- [ ] **Paso 8: Calidad y commit**

```bash
composer lint && composer analyse && composer test
cd .. && git add api/app/Http/Middleware/ResolveCenterInvitation.php api/app/Http/Controllers/Public/PublicCenterInvitationController.php api/app/Services/Centers/CenterInvitationService.php api/routes/api.php api/app/Providers/AppServiceProvider.php api/tests/Feature/Security/RouteAuditTest.php api/tests/Feature/Centers/PublicCenterInvitationTest.php
git commit -m "feat(api): consulta pública de la invitación a centros

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 5: Alta pública del centro (`POST /public/center-invitations/{token}`)

**Archivos:**
- Crear:
  - `api/app/Http/Requests/Centers/SubmitCenterInvitationRequest.php`
  - `api/app/Notifications/Centers/CenterInvitationCompletedMail.php`
- Modificar: `api/app/Services/Centers/CenterInvitationService.php`, `api/app/Http/Controllers/Public/PublicCenterInvitationController.php`, `api/routes/api.php`
- Test: `api/tests/Feature/Centers/PublicCenterSubmissionTest.php`

**Interfaces:**
- Consume: `CenterRules::forCreate()` y `CenterRules::normalizeAll()` (A3), `CenterService::create(array $attributes, array $pharmacyIds, ?User $actor)` (A4), `CenterFactory::payload()` (A7), `ResolveCenterInvitation` y `assertUsable()` (tarea 4).
- Produce:
  - `SubmitCenterInvitationRequest`: `Arr::except(CenterRules::forCreate($this->all()), ['status'])` (sin `pharmacy_ids`: `forCreate` no las incluye) con `consentimiento` `required|accepted`; `centerAttributes(): array` = `CenterRules::normalizeAll($this->validated())` con `status = Center::STATUS_PENDING` y `consentimiento = true` fijado aquí (`accepted` admite `yes`/`on`/`true`, que `normalize()` convertiría en `false`).
  - `CenterInvitationService::complete(CenterInvitation $invitation, array $attributes): Center`: transacción con `lockForUpdate` sobre la invitación; crea el centro con `CenterService::create($attributes, farmacias vivas, null)` (pendiente, sin autor), le pone `consent_at = now` y `center_invitation_id` con `forceFill`; marca `used_at` y `center_id`; avisa al creador si sigue activo.
  - `CenterInvitationCompletedMail(int $centerId, string $centerName)`, notificación en cola al `User` creador con `SetTenantContext`.
  - `POST /public/center-invitations/{token}` → 201 `{data: {nombre_centro}}`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Centers/PublicCenterSubmissionTest.php`:

```php
<?php

declare(strict_types=1);

use App\Enums\CenterInvitationStatus;
use App\Exceptions\ApiException;
use App\Http\Requests\Centers\CenterRules;
use App\Models\Center;
use App\Models\CenterInvitation;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\Centers\CenterInvitationCompletedMail;
use App\Services\Centers\CenterInvitationService;
use App\Support\Api\ErrorCode;
use App\Support\Permissions\BaseRole;
use Database\Factories\CenterFactory;
use Database\Factories\CenterInvitationFactory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use App\Jobs\Middleware\SetTenantContext;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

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
        ['nombre_centro' => 'Residencia Los Olivos', 'consentimiento' => true],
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

    $this->postJson($s['url'], publicCenterBody(['status' => 'active', 'pharmacy_ids' => [$s['b']->id]]))->assertCreated();

    inTenant($s['tenant'], function () use ($s): void {
        $center = Center::query()->sole();
        expect(DB::table('centers')->where('id', $center->id)->value('status'))->toBe('pending')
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

it('de dos envíos simultáneos solo uno crea el centro: el segundo ve la invitación usada al bloquearla', function () {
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
```

- [ ] **Paso 2: Ejecutar las pruebas y ver que fallan**

Run: `./vendor/bin/pest tests/Feature/Centers/PublicCenterSubmissionTest.php`
Expected: FAIL (405 `Method Not Allowed` en el `POST` y clases inexistentes).

- [ ] **Paso 3: Email al creador**

`api/app/Notifications/Centers/CenterInvitationCompletedMail.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Centers;

use App\Jobs\Middleware\SetTenantContext;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Aviso a quien creó la invitación: el centro ha enviado su ficha y queda pendiente de revisión.
 */
class CenterInvitationCompletedMail extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $centerId,
        public readonly string $centerName,
    ) {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    /**
     * @return list<object>
     */
    public function middleware(User $notifiable, string $channel): array
    {
        return $notifiable->tenant_id !== null ? [new SetTenantContext($notifiable->tenant_id)] : [];
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("{$this->centerName} ha completado su ficha")
            ->greeting('Hola, '.$notifiable->name)
            ->line("El centro {$this->centerName} ha rellenado su ficha con la invitación que enviaste.")
            ->line('Queda en estado «Pendiente» hasta que la revises y la actives.')
            ->action('Ver el centro', config('gesfar.app.front_url').'/centros/'.$this->centerId);
    }
}
```

- [ ] **Paso 4: Completar la invitación en el servicio**

En `api/app/Services/Centers/CenterInvitationService.php`:

1. Añadir los `use`:

```php
use App\Models\Center;
use App\Notifications\Centers\CenterInvitationCompletedMail;
```

2. Sustituir el constructor por (Larastan no admite propiedades que no se leen, por eso entra ahora):

```php
    public function __construct(
        private readonly TenantContext $context,
        private readonly CenterService $centers,
    ) {}
```

3. Añadir los métodos públicos (tras `resend()`) y el privado `notifyCreator()` (junto a `sendEmail()`):

```php
    /**
     * Crea el centro de la invitación pública (§3.5). Se llama dentro del cliente de la invitación.
     * Bloquea la invitación: de dos envíos simultáneos, el segundo la encuentra usada (410).
     *
     * @param  array<string, mixed>  $attributes  columnas de CenterRules::normalizeAll() con status pendiente y
     *                                             consentimiento aceptado (SubmitCenterInvitationRequest::centerAttributes)
     */
    public function complete(CenterInvitation $invitation, array $attributes): Center
    {
        $center = DB::transaction(function () use ($invitation, $attributes): Center {
            $locked = $this->lockFresh($invitation);
            $this->assertUsable($locked);

            $pharmacyIds = $locked->livePharmacyIds();

            if ($pharmacyIds === []) {
                throw self::expired();
            }

            // Pendiente: no consume plaza del plan. Sin autor ($actor = null): created_by queda null.
            $center = $this->centers->create([...$attributes, 'status' => Center::STATUS_PENDING], $pharmacyIds, null);
            // Fuera de $fillable: solo los pone este flujo.
            $center->forceFill(['consent_at' => now(), 'center_invitation_id' => $locked->id])->save();
            $locked->forceFill(['used_at' => now(), 'center_id' => $center->id])->save();

            return $center;
        });

        $this->notifyCreator($invitation, $center);

        return $center;
    }
```

```php
    private function notifyCreator(CenterInvitation $invitation, Center $center): void
    {
        if ($invitation->created_by === null) {
            return;
        }

        // Sin borrados (scope de SoftDeletes) y solo si sigue activo.
        $creator = User::query()->inCurrentTenant()->whereKey($invitation->created_by)->where('active', true)->first();
        $creator?->notify(new CenterInvitationCompletedMail($center->id, $center->nombre_centro));
    }
```

- [ ] **Paso 5: FormRequest público**

`api/app/Http/Requests/Centers/SubmitCenterInvitationRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers;

use App\Models\Center;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;

/**
 * Cuerpo del flujo público (spec §3.5 y regla 22 del anexo): las mismas reglas que el alta interna, sin los campos
 * que fija la invitación y con el consentimiento obligatorio. Se valida dentro del cliente de la invitación.
 */
final class SubmitCenterInvitationRequest extends FormRequest
{
    private const CONSENT_MESSAGE = 'Debes aceptar la política de privacidad para enviar la ficha.';

    /**
     * La autorización es el propio token (ResolveCenterInvitation).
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
        // Las reglas del alta interna (4A) sobre el cuerpo completo, sin `status` (lo fija la invitación). `forCreate`
        // no incluye `pharmacy_ids`: si el centro los envía, no se validan ni llegan a validated().
        return [
            ...Arr::except(CenterRules::forCreate($this->all()), ['status']),
            'consentimiento' => ['required', 'accepted'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'consentimiento.required' => self::CONSENT_MESSAGE,
            'consentimiento.accepted' => self::CONSENT_MESSAGE,
        ];
    }

    /**
     * Columnas listas para CenterService::create(): sin `status` validado, normalizeAll() lo deja en null y aquí se
     * fija en pendiente. `consentimiento` se fija en true: `accepted` admite también `yes`, `on` o `true`, que
     * normalize() (solo true, 1 y '1') guardaría como false.
     *
     * @return array<string, mixed>
     */
    public function centerAttributes(): array
    {
        return [...CenterRules::normalizeAll($this->validated()), 'status' => Center::STATUS_PENDING, 'consentimiento' => true];
    }
}
```

- [ ] **Paso 6: Controlador y ruta**

En `api/app/Http/Controllers/Public/PublicCenterInvitationController.php`, añadir el `use App\Http\Requests\Centers\SubmitCenterInvitationRequest;`, sustituir el constructor por:

```php
    public function __construct(
        private readonly CenterInvitationService $invitations,
        private readonly TenantContext $context,
    ) {}
```

y añadir el método:

```php
    public function store(SubmitCenterInvitationRequest $request): JsonResponse
    {
        $center = $this->invitations->complete(ResolveCenterInvitation::from($request), $request->centerAttributes());

        return response()->json(['data' => ['nombre_centro' => $center->nombre_centro]], 201);
    }
```

En `api/routes/api.php`, dentro del grupo `public/center-invitations` de la tarea 4, tras la ruta `GET`:

```php
        Route::post('/{token}', 'store')->where('token', '[A-Za-z0-9]{64}');
```

- [ ] **Paso 7: Ejecutar las pruebas y ver que pasan**

Run: `./vendor/bin/pest tests/Feature/Centers tests/Feature/Security/RouteAuditTest.php`
Expected: PASS.

- [ ] **Paso 8: Calidad y commit**

```bash
composer lint && composer analyse && composer test
cd .. && git add api/app/Http/Requests/Centers/SubmitCenterInvitationRequest.php api/app/Notifications/Centers/CenterInvitationCompletedMail.php api/app/Services/Centers/CenterInvitationService.php api/app/Http/Controllers/Public/PublicCenterInvitationController.php api/routes/api.php api/tests/Feature/Centers/PublicCenterSubmissionTest.php
git commit -m "feat(api): alta pública del centro por invitación

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 6: Web: tipos, textos y diálogo «Invitar centro» con el enlace de un solo uso

**Archivos:**
- Crear:
  - `web/src/features/centerInvitations/api.ts`
  - `web/src/features/centerInvitations/schemas.ts`
  - `web/src/features/centerInvitations/InvitationLink.tsx`
  - `web/src/features/centerInvitations/InviteCenterDialog.tsx`
  - `web/src/features/centerInvitations/InviteCenterButton.tsx`
- Modificar: `web/src/lib/api/types.ts`, `web/src/i18n/es.ts`, `web/src/test/fixtures.ts`, `web/src/features/centers/CentersTable.tsx` (de 4B)
- Test: `web/src/features/centerInvitations/schemas.test.ts`, `web/src/features/centerInvitations/InviteCenterDialog.test.tsx`

**Interfaces:**
- Consume: contrato de la API (sección anterior), `useApi`, `toListQuery`, `applyFieldErrors`, `optionalEmail`, `emptyToNull`, `usePermissions`, `CenterOptions` (B3), `CentersTable` (B4).
- Produce:
  - Tipos `CenterInvitationStatus`, `CenterInvitation`, `CenterInvitationWithUrl`, `CenterInvitationPayload`, `PublicCenterInvitation`.
  - `centerInvitationKeys`, `useCenterInvitations(params)`, `useCreateCenterInvitation()`, `useRevokeCenterInvitation()`, `useResendCenterInvitation()`; tipos `CenterInvitationFilters` y `CenterInvitationListParams`.
  - `inviteSchema`, `InviteInput`, `INVITE_FIELDS`, `emptyInvite(pharmacies)`, `toInvitePayload(values)`, `collapseIndexedErrors(errors)`.
  - `<InvitationLink url email />` (aviso de un solo uso, campo de solo lectura y «Copiar») y `<InvitationLinkDialog invitation onClose />`.
  - `<InviteCenterDialog onClose />` y `<InviteCenterButton />` (solo con `centers.create`; monta el diálogo al abrirlo).
  - `es.centerInvitations` y `makeCenterInvitation()` en las fixtures.

- [ ] **Paso 1: Tipos, textos y fixture**

Al final de `web/src/lib/api/types.ts`:

```ts
export type CenterInvitationStatus = 'pending' | 'used' | 'expired' | 'revoked'

export type CenterInvitation = {
  id: number
  status: CenterInvitationStatus
  email: string | null
  pharmacies: { id: number; name: string }[]
  expires_at: string
  used_at: string | null
  revoked_at: string | null
  created_at: string
  created_by: { id: number; name: string } | null
  center: { id: number; nombre_centro: string } | null
}

/** Solo al crear o reenviar: la URL con el token no se vuelve a mostrar. */
export type CenterInvitationWithUrl = CenterInvitation & { url: string }

export type CenterInvitationPayload = { pharmacy_ids: number[]; email: string | null }

export type PublicCenterInvitation = {
  tenant_name: string
  pharmacies: { name: string; city: string | null }[]
  expires_at: string
  options: CenterOptions
}
```

En `web/src/i18n/es.ts`, al final del objeto (antes de `} as const`), añadir:

```ts
  centerInvitations: {
    title: 'Invitaciones a centros',
    invite: 'Invitar centro',
    manage: 'Invitaciones',
    backToCenters: 'Volver a centros',
    dialogTitle: 'Invitar a un centro',
    dialogIntro:
      'El centro recibirá un enlace para rellenar su ficha sin usuario ni contraseña. La ficha llegará como «Pendiente».',
    pharmacies: 'Farmacias que atenderán el centro',
    pharmacyRequired: 'Elige al menos una farmacia.',
    email: 'Email del centro (opcional)',
    emailHelp: 'Si lo indicas, le enviamos el enlace por email.',
    create: 'Crear invitación',
    linkTitle: 'Enlace de invitación',
    linkOnce:
      'Copia el enlace ahora: por seguridad no se volverá a mostrar. Si lo pierdes, usa «Reenviar» para generar otro.',
    linkEmailed: (email: string) => `También lo hemos enviado a ${email}.`,
    linkLabel: 'Enlace',
    copy: 'Copiar',
    copied: 'Enlace copiado.',
    copyFailed: 'No se ha podido copiar. Selecciona el enlace y cópialo a mano.',
    close: 'Cerrar',
    tooMany: 'Has creado demasiadas invitaciones en la última hora. Espera un poco e inténtalo de nuevo.',
    status: { pending: 'Pendiente', used: 'Usada', expired: 'Caducada', revoked: 'Revocada' },
    fields: {
      status: 'Estado',
      pharmacies: 'Farmacias',
      email: 'Email',
      center: 'Centro',
      expiresAt: 'Caduca',
      createdAt: 'Creada',
    },
    noEmail: 'Sin email',
    revoke: 'Revocar',
    revokeTitle: 'Revocar invitación',
    revokeConfirm: 'El enlace dejará de funcionar y el centro no podrá enviar su ficha. ¿Continuar?',
    revoked: 'Invitación revocada.',
    resend: 'Reenviar',
    public: {
      title: 'Ficha del centro',
      intro: (tenant: string) =>
        `${tenant} te pide que completes la ficha de tu centro. Solo la verán las farmacias que te atienden.`,
      pharmacies: 'Farmacias que atienden el centro',
      expiresAt: (date: string) => `El enlace caduca el ${date}.`,
      // La navegación entre pasos usa los textos del asistente de 4B (`es.centers.stepCaption`, `next`, `back`).
      submit: 'Enviar ficha',
      consentText: (tenant: string) =>
        `${tenant} tratará los datos de esta ficha para prestar al centro el servicio de atención farmacéutica. Puedes ejercer tus derechos de acceso, rectificación, supresión, oposición, limitación y portabilidad dirigiéndote a la farmacia.`,
      doneTitle: '¡Gracias!',
      doneBody: (name: string) =>
        `Hemos recibido la ficha de ${name}. La farmacia la revisará y se pondrá en contacto contigo si necesita algo más.`,
      notFoundTitle: 'Enlace no válido',
      notFoundBody: 'Este enlace no existe o se ha anulado. Pide a la farmacia un enlace nuevo.',
      expiredTitle: 'Invitación caducada',
      expiredBody: 'Esta invitación ya no es válida. Pide a la farmacia un enlace nuevo.',
      tooMany: 'Demasiadas peticiones desde tu conexión. Espera un minuto e inténtalo de nuevo.',
    },
  },
```

En `web/src/test/fixtures.ts`, añadir `CenterInvitationWithUrl` al `import type` y al final:

```ts
export function makeCenterInvitation(overrides: Partial<CenterInvitationWithUrl> = {}): CenterInvitationWithUrl {
  return {
    id: 3,
    status: 'pending',
    email: 'direccion@resi.es',
    pharmacies: [{ id: 10, name: 'Farmacia Centro' }],
    expires_at: '2026-10-23T10:00:00+00:00',
    used_at: null,
    revoked_at: null,
    created_at: '2026-10-09T10:00:00+00:00',
    created_by: { id: 1, name: 'Ana López' },
    center: null,
    url: `http://localhost:3000/invitacion-centro/${'a'.repeat(64)}`,
    ...overrides,
  }
}
```

- [ ] **Paso 2: Escribir las pruebas que fallan**

`web/src/features/centerInvitations/schemas.test.ts`:

```ts
import { es } from '@/i18n/es'

import { collapseIndexedErrors, emptyInvite, inviteSchema, toInvitePayload } from './schemas'

const t = es.centerInvitations

describe('inviteSchema', () => {
  it('exige al menos una farmacia', () => {
    const result = inviteSchema.safeParse({ pharmacy_ids: [], email: '' })

    expect(result.success).toBe(false)
    expect(result.error?.issues[0]?.message).toBe(t.pharmacyRequired)
  })

  it('acepta el email vacío o válido y rechaza uno inválido', () => {
    expect(inviteSchema.safeParse({ pharmacy_ids: [10], email: '' }).success).toBe(true)
    expect(inviteSchema.safeParse({ pharmacy_ids: [10], email: 'resi@centro.es' }).success).toBe(true)
    expect(inviteSchema.safeParse({ pharmacy_ids: [10], email: 'no-es-un-email' }).success).toBe(false)
  })
})

describe('emptyInvite', () => {
  it('preselecciona la farmacia si solo hay una', () => {
    expect(emptyInvite([{ id: 10 }])).toEqual({ pharmacy_ids: [10], email: '' })
    expect(emptyInvite([{ id: 10 }, { id: 20 }])).toEqual({ pharmacy_ids: [], email: '' })
  })
})

describe('toInvitePayload', () => {
  it('envía el email vacío como null', () => {
    expect(toInvitePayload({ pharmacy_ids: [10], email: '  ' })).toEqual({ pharmacy_ids: [10], email: null })
    expect(toInvitePayload({ pharmacy_ids: [10], email: 'resi@centro.es' })).toEqual({
      pharmacy_ids: [10],
      email: 'resi@centro.es',
    })
  })
})

describe('collapseIndexedErrors', () => {
  it('agrupa los errores de cada farmacia (pharmacy_ids.N) en el campo pharmacy_ids', () => {
    expect(collapseIndexedErrors({ 'pharmacy_ids.0': ['a'], 'pharmacy_ids.2': ['b'], email: ['c'] })).toEqual({
      pharmacy_ids: ['a', 'b'],
      email: ['c'],
    })
  })
})
```

`web/src/features/centerInvitations/InviteCenterDialog.test.tsx`:

```tsx
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makeCenterInvitation } from '@/test/fixtures'

import { InvitationLink } from './InvitationLink'
import { InviteCenterButton } from './InviteCenterButton'
import { InviteCenterDialog } from './InviteCenterDialog'

const create = vi.fn()
const enqueueSnackbar = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account } }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({ useCreateCenterInvitation: () => ({ mutateAsync: create, isPending: false }) }))

const t = es.centerInvitations
const label = (text: string) => new RegExp(`^${text}`)
const URL = `http://localhost:3000/invitacion-centro/${'b'.repeat(64)}`

describe('InviteCenterDialog', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    account = makeAccount({ permissions: ['centers.create'] })
  })

  it('con una sola farmacia la preselecciona, crea la invitación y muestra el enlace con el aviso de un solo uso', async () => {
    create.mockResolvedValue(makeCenterInvitation({ url: URL, email: null }))
    render(<InviteCenterDialog onClose={vi.fn()} />)

    await userEvent.click(screen.getByRole('button', { name: t.create }))

    expect(create).toHaveBeenCalledWith({ pharmacy_ids: [10], email: null })
    expect(await screen.findByDisplayValue(URL)).toBeInTheDocument()
    expect(screen.getByText(t.linkOnce)).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: t.linkTitle })).toBeInTheDocument()
  })

  it('con varias farmacias exige elegir al menos una y envía las elegidas con el email', async () => {
    account = makeAccount({
      permissions: ['centers.create'],
      pharmacies: [
        { id: 10, name: 'Farmacia Centro' },
        { id: 20, name: 'Farmacia Norte' },
      ],
    })
    create.mockResolvedValue(makeCenterInvitation({ email: 'resi@centro.es' }))
    render(<InviteCenterDialog onClose={vi.fn()} />)

    await userEvent.click(screen.getByRole('button', { name: t.create }))
    expect(await screen.findByText(t.pharmacyRequired)).toBeInTheDocument()
    expect(create).not.toHaveBeenCalled()

    await userEvent.click(screen.getByRole('combobox', { name: label(t.pharmacies) }))
    await userEvent.click(screen.getByRole('option', { name: 'Farmacia Norte' }))
    await userEvent.keyboard('{Escape}')
    await userEvent.type(screen.getByLabelText(t.email), 'resi@centro.es')
    await userEvent.click(screen.getByRole('button', { name: t.create }))

    expect(create).toHaveBeenCalledWith({ pharmacy_ids: [20], email: 'resi@centro.es' })
    expect(await screen.findByText(t.linkEmailed('resi@centro.es'))).toBeInTheDocument()
  })

  it('valida el email antes de enviar', async () => {
    render(<InviteCenterDialog onClose={vi.fn()} />)

    await userEvent.type(screen.getByLabelText(t.email), 'no-es-un-email')
    await userEvent.click(screen.getByRole('button', { name: t.create }))

    expect(await screen.findByText(es.validation.email)).toBeInTheDocument()
    expect(create).not.toHaveBeenCalled()
  })

  it('pinta en el selector el 422 de una farmacia concreta (pharmacy_ids.N)', async () => {
    create.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'Los datos enviados no son válidos.', {
        'pharmacy_ids.0': ['El valor seleccionado no es válido.'],
      })
    )
    render(<InviteCenterDialog onClose={vi.fn()} />)

    await userEvent.click(screen.getByRole('button', { name: t.create }))

    expect(await screen.findByText('El valor seleccionado no es válido.')).toBeInTheDocument()
    expect(enqueueSnackbar).not.toHaveBeenCalled()
  })

  it('al pasar el límite de invitaciones (429) avisa con un mensaje legible', async () => {
    create.mockRejectedValue(new ApiError(429, 'TOO_MANY_REQUESTS', 'Demasiadas peticiones.'))
    render(<InviteCenterDialog onClose={vi.fn()} />)

    await userEvent.click(screen.getByRole('button', { name: t.create }))

    await waitFor(() => expect(enqueueSnackbar).toHaveBeenCalledWith(t.tooMany, { variant: 'error' }))
  })
})

describe('InvitationLink', () => {
  beforeEach(() => vi.clearAllMocks())

  it('copia el enlace al portapapeles', async () => {
    const writeText = vi.fn().mockResolvedValue(undefined)
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true })
    render(<InvitationLink url={URL} email={null} />)

    fireEvent.click(screen.getByRole('button', { name: t.copy }))

    await waitFor(() => expect(writeText).toHaveBeenCalledWith(URL))
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.copied, { variant: 'success' })
  })

  it('si no puede copiar, pide copiarlo a mano', async () => {
    Object.defineProperty(navigator, 'clipboard', { value: undefined, configurable: true })
    render(<InvitationLink url={URL} email={null} />)

    fireEvent.click(screen.getByRole('button', { name: t.copy }))

    await waitFor(() => expect(enqueueSnackbar).toHaveBeenCalledWith(t.copyFailed, { variant: 'warning' }))
    expect(screen.getByDisplayValue(URL)).toBeInTheDocument()
  })
})

describe('InviteCenterButton', () => {
  it('no aparece sin centers.create', () => {
    account = makeAccount({ permissions: ['centers.view'] })
    render(<InviteCenterButton />)

    expect(screen.queryByRole('button', { name: t.invite })).not.toBeInTheDocument()
  })

  it('abre el diálogo de invitación', async () => {
    account = makeAccount({ permissions: ['centers.create'] })
    render(<InviteCenterButton />)

    await userEvent.click(screen.getByRole('button', { name: t.invite }))

    expect(screen.getByRole('heading', { name: t.dialogTitle })).toBeInTheDocument()
  })
})
```

- [ ] **Paso 3: Ejecutar las pruebas y ver que fallan**

Run: `pnpm test src/features/centerInvitations`
Expected: FAIL (`Failed to resolve import "./schemas"`).

- [ ] **Paso 4: API y esquemas**

`web/src/features/centerInvitations/api.ts`:

```ts
'use client'

import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import { toListQuery, type ListParams } from '@/lib/api/list'
import type {
  CenterInvitation,
  CenterInvitationPayload,
  CenterInvitationStatus,
  CenterInvitationWithUrl,
  Paginated,
} from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

export type CenterInvitationFilters = { status: '' | CenterInvitationStatus }
export type CenterInvitationListParams = ListParams<CenterInvitationFilters>

export const centerInvitationKeys = {
  all: ['center-invitations'] as const,
  lists: ['center-invitations', 'list'] as const,
  list: (params: CenterInvitationListParams) => [...centerInvitationKeys.lists, params] as const,
}

export function useCenterInvitations(params: CenterInvitationListParams) {
  const api = useApi()

  return useQuery({
    queryKey: centerInvitationKeys.list(params),
    queryFn: async () =>
      (await api.get<Paginated<CenterInvitation>>('/center-invitations', { params: toListQuery(params) })).data,
    placeholderData: keepPreviousData,
  })
}

export function useCreateCenterInvitation() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (payload: CenterInvitationPayload) =>
      (await api.post<{ data: CenterInvitationWithUrl }>('/center-invitations', payload)).data.data,
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: centerInvitationKeys.lists }),
  })
}

export function useRevokeCenterInvitation() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (id: number) => {
      await api.delete(`/center-invitations/${id}`)
    },
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: centerInvitationKeys.lists }),
  })
}

/** Token y caducidad nuevos: devuelve la URL nueva, que solo se muestra esta vez. */
export function useResendCenterInvitation() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (id: number) =>
      (await api.post<{ data: CenterInvitationWithUrl }>(`/center-invitations/${id}/resend`)).data.data,
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: centerInvitationKeys.lists }),
  })
}
```

`web/src/features/centerInvitations/schemas.ts`:

```ts
import type { Path } from 'react-hook-form'
import { z } from 'zod'

import { es } from '@/i18n/es'
import type { FieldErrors } from '@/lib/api/errors'
import type { CenterInvitationPayload } from '@/lib/api/types'
import { emptyToNull, optionalEmail } from '@/lib/forms/fields'

export const inviteSchema = z.object({
  pharmacy_ids: z.array(z.number().int().positive()).min(1, es.centerInvitations.pharmacyRequired),
  email: optionalEmail,
})

export type InviteInput = z.infer<typeof inviteSchema>

export const INVITE_FIELDS = ['pharmacy_ids', 'email'] as const satisfies readonly Path<InviteInput>[]

/** Con una sola farmacia visible, viene elegida. */
export function emptyInvite(pharmacies: readonly { id: number }[]): InviteInput {
  const [only] = pharmacies

  return { pharmacy_ids: pharmacies.length === 1 && only ? [only.id] : [], email: '' }
}

export function toInvitePayload(values: InviteInput): CenterInvitationPayload {
  return { pharmacy_ids: values.pharmacy_ids, email: emptyToNull(values.email) }
}

/** La API valida cada farmacia como `pharmacy_ids.N`: el error se pinta en el selector (`pharmacy_ids`). */
export function collapseIndexedErrors(errors: FieldErrors): FieldErrors {
  const result: FieldErrors = {}

  for (const [key, messages] of Object.entries(errors)) {
    const field = key.replace(/\.\d+$/, '')
    result[field] = [...(result[field] ?? []), ...messages]
  }

  return result
}
```

- [ ] **Paso 5: Componentes**

`web/src/features/centerInvitations/InvitationLink.tsx`:

```tsx
'use client'

import ContentCopyOutlined from '@mui/icons-material/ContentCopyOutlined'
import {
  Alert,
  Button,
  Dialog,
  DialogActions,
  DialogContent,
  DialogTitle,
  Stack,
  TextField,
  Typography,
} from '@mui/material'
import { useSnackbar } from 'notistack'

import { es } from '@/i18n/es'
import type { CenterInvitationWithUrl } from '@/lib/api/types'

const t = es.centerInvitations

/** URL de la invitación: solo se ve al crearla o reenviarla, así que se ofrece copiarla en el momento. */
export function InvitationLink({ url, email }: { url: string; email: string | null }) {
  const { enqueueSnackbar } = useSnackbar()

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(url)
      enqueueSnackbar(t.copied, { variant: 'success' })
    } catch {
      // Sin permiso, sin contexto seguro (http) o sin API de portapapeles: el campo deja copiarlo a mano.
      enqueueSnackbar(t.copyFailed, { variant: 'warning' })
    }
  }

  return (
    <Stack spacing={2}>
      <Alert severity="warning">{t.linkOnce}</Alert>
      {email && <Typography variant="body2">{t.linkEmailed(email)}</Typography>}
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} alignItems={{ sm: 'center' }}>
        <TextField
          label={t.linkLabel}
          value={url}
          fullWidth
          slotProps={{ htmlInput: { readOnly: true, onFocus: event => event.currentTarget.select() } }}
        />
        <Button variant="contained" startIcon={<ContentCopyOutlined />} onClick={() => void copy()}>
          {t.copy}
        </Button>
      </Stack>
    </Stack>
  )
}

export function InvitationLinkDialog({
  invitation,
  onClose,
}: {
  invitation: CenterInvitationWithUrl | null
  onClose: () => void
}) {
  return (
    <Dialog open={invitation !== null} onClose={onClose} maxWidth="sm" fullWidth>
      <DialogTitle>{t.linkTitle}</DialogTitle>
      <DialogContent>{invitation && <InvitationLink url={invitation.url} email={invitation.email} />}</DialogContent>
      <DialogActions>
        <Button onClick={onClose}>{t.close}</Button>
      </DialogActions>
    </Dialog>
  )
}
```

`web/src/features/centerInvitations/InviteCenterDialog.tsx`:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import {
  Button,
  Dialog,
  DialogActions,
  DialogContent,
  DialogContentText,
  DialogTitle,
  MenuItem,
  Stack,
  TextField,
} from '@mui/material'
import { useSession } from 'next-auth/react'
import { useSnackbar } from 'notistack'
import { useState } from 'react'
import { Controller, useForm } from 'react-hook-form'

import { es } from '@/i18n/es'
import { ApiError, toApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'
import type { CenterInvitationWithUrl } from '@/lib/api/types'

import { useCreateCenterInvitation } from './api'
import { InvitationLink } from './InvitationLink'
import {
  collapseIndexedErrors,
  emptyInvite,
  INVITE_FIELDS,
  inviteSchema,
  toInvitePayload,
  type InviteInput,
} from './schemas'

const t = es.centerInvitations

/** Se monta al abrirlo (InviteCenterButton): al cerrarlo se desmonta y el enlace mostrado desaparece. */
export function InviteCenterDialog({ onClose }: { onClose: () => void }) {
  const { data: session } = useSession()
  const pharmacies = session?.account?.pharmacies ?? []
  const create = useCreateCenterInvitation()
  const { enqueueSnackbar } = useSnackbar()
  const [created, setCreated] = useState<CenterInvitationWithUrl | null>(null)
  const { control, register, handleSubmit, setError, formState } = useForm<InviteInput>({
    resolver: zodResolver(inviteSchema),
    defaultValues: emptyInvite(pharmacies),
  })
  const pharmacyName = (id: number) => pharmacies.find(pharmacy => pharmacy.id === id)?.name ?? es.common.idRef(id)

  const onSubmit = handleSubmit(async values => {
    try {
      setCreated(await create.mutateAsync(toInvitePayload(values)))
    } catch (error) {
      const apiError = toApiError(error)
      const byField = new ApiError(
        apiError.status,
        apiError.code,
        apiError.message,
        collapseIndexedErrors(apiError.fieldErrors)
      )

      if (!applyFieldErrors(byField, setError, INVITE_FIELDS)) {
        enqueueSnackbar(apiError.status === 429 ? t.tooMany : apiError.message, { variant: 'error' })
      }
    }
  })

  return (
    <Dialog open onClose={formState.isSubmitting ? undefined : onClose} maxWidth="sm" fullWidth>
      <DialogTitle>{created ? t.linkTitle : t.dialogTitle}</DialogTitle>
      {created ? (
        <>
          <DialogContent>
            <InvitationLink url={created.url} email={created.email} />
          </DialogContent>
          <DialogActions>
            <Button onClick={onClose}>{t.close}</Button>
          </DialogActions>
        </>
      ) : (
        <form onSubmit={onSubmit} noValidate>
          <DialogContent>
            <Stack spacing={2}>
              <DialogContentText>{t.dialogIntro}</DialogContentText>
              <Controller
                name="pharmacy_ids"
                control={control}
                render={({ field, fieldState }) => (
                  <TextField
                    select
                    label={t.pharmacies}
                    value={field.value}
                    onChange={event => {
                      const value: unknown = event.target.value
                      field.onChange(
                        Array.isArray(value) ? value.map(Number) : String(value).split(',').filter(Boolean).map(Number)
                      )
                    }}
                    onBlur={field.onBlur}
                    inputRef={field.ref}
                    error={!!fieldState.error}
                    helperText={fieldState.error?.message}
                    slotProps={{
                      select: {
                        multiple: true,
                        renderValue: selected => (selected as number[]).map(pharmacyName).join(', '),
                      },
                    }}
                  >
                    {pharmacies.map(pharmacy => (
                      <MenuItem key={pharmacy.id} value={pharmacy.id}>
                        {pharmacy.name}
                      </MenuItem>
                    ))}
                  </TextField>
                )}
              />
              <TextField
                label={t.email}
                type="email"
                {...register('email')}
                error={!!formState.errors.email}
                helperText={formState.errors.email?.message ?? t.emailHelp}
              />
            </Stack>
          </DialogContent>
          <DialogActions>
            <Button onClick={onClose} disabled={formState.isSubmitting}>
              {es.common.cancel}
            </Button>
            <Button type="submit" variant="contained" disabled={formState.isSubmitting}>
              {t.create}
            </Button>
          </DialogActions>
        </form>
      )}
    </Dialog>
  )
}
```

`web/src/features/centerInvitations/InviteCenterButton.tsx`:

```tsx
'use client'

import ForwardToInboxOutlined from '@mui/icons-material/ForwardToInboxOutlined'
import { Button } from '@mui/material'
import { useState } from 'react'

import { es } from '@/i18n/es'
import { usePermissions } from '@/lib/auth/usePermissions'

import { InviteCenterDialog } from './InviteCenterDialog'

/** «Invitar centro» (`centers.create`). El diálogo solo existe mientras está abierto. */
export function InviteCenterButton() {
  const { can } = usePermissions()
  const [open, setOpen] = useState(false)

  if (!can('centers.create')) return null

  return (
    <>
      <Button variant="outlined" startIcon={<ForwardToInboxOutlined />} onClick={() => setOpen(true)}>
        {es.centerInvitations.invite}
      </Button>
      {open && <InviteCenterDialog onClose={() => setOpen(false)} />}
    </>
  )
}
```

- [ ] **Paso 6: Botones en el listado de centros (4B)**

En `web/src/features/centers/CentersTable.tsx` (4B, tarea 9):

1. Añadir el import (tras el de `PlanLimitNotice`):

```tsx
import { InviteCenterButton } from '@/features/centerInvitations/InviteCenterButton'
```

2. Sustituir el bloque del botón «Nuevo centro» de la cabecera:

```tsx
        {can('centers.create') && (
          <Button component={Link} href="/centros/nuevo" variant="contained" startIcon={<AddOutlined />}>
            {t.new}
          </Button>
        )}
```

por:

```tsx
        {can('centers.create') && (
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1}>
            <Button component={Link} href="/centros/invitaciones">
              {es.centerInvitations.manage}
            </Button>
            <InviteCenterButton />
            <Button component={Link} href="/centros/nuevo" variant="contained" startIcon={<AddOutlined />}>
              {t.new}
            </Button>
          </Stack>
        )}
```

(`Button`, `Stack`, `Link`, `es` y `can` ya los usa el archivo.) En `web/src/features/centers/CentersTable.test.tsx` (4B), añadir dentro del `describe('CentersTable', …)`:

```tsx
  it('con centers.create ofrece invitar un centro y ver las invitaciones', () => {
    account = makeAccount({ permissions: ['centers.view', 'centers.create'] })
    render(<CentersTable />)

    expect(screen.getByRole('button', { name: es.centerInvitations.invite })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: es.centerInvitations.manage })).toHaveAttribute(
      'href',
      '/centros/invitaciones'
    )
  })
```

- [ ] **Paso 7: Ejecutar las pruebas y ver que pasan**

Run: `pnpm test src/features/centerInvitations src/features/centers`
Expected: PASS.

- [ ] **Paso 8: Calidad y commit**

```bash
pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web/src/lib/api/types.ts web/src/i18n/es.ts web/src/test/fixtures.ts web/src/features/centerInvitations web/src/features/centers/CentersTable.tsx web/src/features/centers/CentersTable.test.tsx
git commit -m "feat(web): diálogo para invitar a un centro

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 7: Web: listado de invitaciones (`/centros/invitaciones`) con revocar y reenviar

**Archivos:**
- Crear:
  - `web/src/features/centerInvitations/CenterInvitationsTable.tsx`
  - `web/src/app/(app)/(main)/centros/invitaciones/page.tsx`
- Test: `web/src/features/centerInvitations/CenterInvitationsTable.test.tsx`

**Interfaces:**
- Consume: `useCenterInvitations`, `useRevokeCenterInvitation`, `useResendCenterInvitation`, `InvitationLinkDialog`, `InviteCenterButton` (tarea 6); `useServerList`, `DataTable`, `FilterSelect`, `LinkCell`, `StatusChip`, `ConfirmDialog`, `formatDate`, `requireTenantPermission`.
- Produce: `<CenterInvitationsTable />` (columnas Estado, Farmacias, Email, Centro, Caduca, Creada y Acciones; ordenables solo `expires_at` y `created_at`; filtro de estado; «Reenviar» y «Revocar» en pendientes y caducadas) y la página `/centros/invitaciones` (`centers.create`).

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/centerInvitations/CenterInvitationsTable.test.tsx`:

```tsx
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makeCenterInvitation } from '@/test/fixtures'

import type { CenterInvitationListParams } from './api'
import { CenterInvitationsTable } from './CenterInvitationsTable'

const useCenterInvitations = vi.fn()
const revoke = vi.fn()
const resend = vi.fn()
const enqueueSnackbar = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account } }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useCenterInvitations: (params: CenterInvitationListParams) => useCenterInvitations(params),
  useRevokeCenterInvitation: () => ({ mutateAsync: revoke, isPending: false }),
  useResendCenterInvitation: () => ({ mutateAsync: resend, isPending: false }),
  useCreateCenterInvitation: () => ({ mutateAsync: vi.fn(), isPending: false }),
}))

const t = es.centerInvitations
const lastParams = () => useCenterInvitations.mock.calls.at(-1)?.[0] as CenterInvitationListParams
const label = (text: string) => new RegExp(`^${text}`)

describe('CenterInvitationsTable', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    account = makeAccount({ permissions: ['centers.view', 'centers.create'] })
    useCenterInvitations.mockReturnValue({
      data: {
        data: [
          makeCenterInvitation({ id: 3 }),
          makeCenterInvitation({
            id: 4,
            status: 'used',
            email: null,
            center: { id: 40, nombre_centro: 'Residencia Los Olivos' },
          }),
        ],
        meta: { current_page: 1, per_page: 25, total: 2, last_page: 1 },
      },
      isFetching: false,
      error: null,
      refetch: vi.fn(),
    })
  })

  it('muestra estado, farmacias, email y el centro creado con enlace; las usadas no tienen acciones', () => {
    render(<CenterInvitationsTable />)

    expect(screen.getByRole('heading', { name: t.title })).toBeInTheDocument()
    expect(screen.getByText(t.status.pending)).toBeInTheDocument()
    expect(screen.getByText(t.status.used)).toBeInTheDocument()
    expect(screen.getAllByText('Farmacia Centro')).toHaveLength(2)
    expect(screen.getByText(t.noEmail)).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Residencia Los Olivos' })).toHaveAttribute('href', '/centros/40')
    expect(screen.getAllByRole('button', { name: t.resend })).toHaveLength(1)
    expect(screen.getAllByRole('button', { name: t.revoke })).toHaveLength(1)
  })

  it('pide la lista por fecha de creación descendente y solo ordena por las columnas que admite la API', () => {
    render(<CenterInvitationsTable />)

    expect(lastParams().sort).toBe('-created_at')
    const sortable = screen
      .getAllByRole('columnheader')
      .filter(header => header.classList.contains('MuiDataGrid-columnHeader--sortable'))
      .map(header => header.getAttribute('data-field'))
    expect(sortable).toEqual(['expires_at', 'created_at'])
  })

  it('filtra por estado en el servidor y vuelve a la página 1', async () => {
    render(<CenterInvitationsTable />)

    await userEvent.click(screen.getByRole('combobox', { name: label(t.fields.status) }))
    await userEvent.click(screen.getByRole('option', { name: t.status.expired }))

    expect(lastParams()).toMatchObject({ page: 1, filters: { status: 'expired' } })
  })

  it('revoca tras confirmar', async () => {
    revoke.mockResolvedValue(undefined)
    render(<CenterInvitationsTable />)

    await userEvent.click(screen.getByRole('button', { name: t.revoke }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: t.revoke }))

    expect(revoke).toHaveBeenCalledWith(3)
    await waitFor(() => expect(enqueueSnackbar).toHaveBeenCalledWith(t.revoked, { variant: 'success' }))
  })

  it('reenvía y muestra la URL nueva una sola vez', async () => {
    const url = `http://localhost:3000/invitacion-centro/${'n'.repeat(64)}`
    resend.mockResolvedValue(makeCenterInvitation({ id: 3, url }))
    render(<CenterInvitationsTable />)

    await userEvent.click(screen.getByRole('button', { name: t.resend }))

    expect(resend).toHaveBeenCalledWith(3)
    expect(await screen.findByDisplayValue(url)).toBeInTheDocument()
    expect(screen.getByText(t.linkOnce)).toBeInTheDocument()
  })

  it('al pasar el límite de reenvíos (429) avisa con un mensaje legible', async () => {
    resend.mockRejectedValue(new ApiError(429, 'TOO_MANY_REQUESTS', 'Demasiadas peticiones.'))
    render(<CenterInvitationsTable />)

    await userEvent.click(screen.getByRole('button', { name: t.resend }))

    await waitFor(() => expect(enqueueSnackbar).toHaveBeenCalledWith(t.tooMany, { variant: 'error' }))
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y ver que fallan**

Run: `pnpm test src/features/centerInvitations/CenterInvitationsTable.test.tsx`
Expected: FAIL (`Failed to resolve import "./CenterInvitationsTable"`).

- [ ] **Paso 3: Listado**

`web/src/features/centerInvitations/CenterInvitationsTable.tsx`:

```tsx
'use client'

import ArrowBackOutlined from '@mui/icons-material/ArrowBackOutlined'
import { Button, Stack, Typography } from '@mui/material'
import type { GridColDef } from '@mui/x-data-grid'
import Link from 'next/link'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { DataTable } from '@/components/data/DataTable'
import { FilterSelect } from '@/components/data/FilterSelect'
import { LinkCell } from '@/components/data/LinkCell'
import { StatusChip, type ChipColor } from '@/components/data/StatusChip'
import { useServerList } from '@/components/data/useServerList'
import { ConfirmDialog } from '@/components/feedback/ConfirmDialog'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { CenterInvitation, CenterInvitationStatus, CenterInvitationWithUrl } from '@/lib/api/types'
import { formatDate } from '@/lib/format'

import {
  useCenterInvitations,
  useResendCenterInvitation,
  useRevokeCenterInvitation,
  type CenterInvitationFilters,
} from './api'
import { InvitationLinkDialog } from './InvitationLink'
import { InviteCenterButton } from './InviteCenterButton'

const t = es.centerInvitations

const STATUS_COLORS: Record<CenterInvitationStatus, ChipColor> = {
  pending: 'info',
  used: 'success',
  expired: 'warning',
  revoked: 'default',
}

const STATUS_OPTIONS = (['pending', 'used', 'expired', 'revoked'] as const).map(value => ({
  value,
  label: t.status[value],
}))

/** Revocar y reenviar solo tienen sentido mientras el centro no ha enviado su ficha. */
const isOpen = (status: CenterInvitationStatus) => status === 'pending' || status === 'expired'

export function CenterInvitationsTable() {
  const { enqueueSnackbar } = useSnackbar()
  const list = useServerList<CenterInvitationFilters>({ filters: { status: '' } })
  const query = useCenterInvitations(list.params)
  const revoke = useRevokeCenterInvitation()
  const resend = useResendCenterInvitation()
  const [toRevoke, setToRevoke] = useState<CenterInvitation | null>(null)
  const [link, setLink] = useState<CenterInvitationWithUrl | null>(null)

  const confirmRevoke = async () => {
    if (!toRevoke) return

    try {
      await revoke.mutateAsync(toRevoke.id)
      enqueueSnackbar(t.revoked, { variant: 'success' })
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    } finally {
      setToRevoke(null)
    }
  }

  const runResend = async (invitation: CenterInvitation) => {
    try {
      setLink(await resend.mutateAsync(invitation.id))
    } catch (error) {
      const apiError = toApiError(error)
      enqueueSnackbar(apiError.status === 429 ? t.tooMany : apiError.message, { variant: 'error' })
    }
  }

  const columns: GridColDef<CenterInvitation>[] = [
    {
      field: 'status',
      headerName: t.fields.status,
      width: 130,
      sortable: false,
      renderCell: ({ row }) => <StatusChip label={t.status[row.status]} color={STATUS_COLORS[row.status]} />,
    },
    {
      field: 'pharmacies',
      headerName: t.fields.pharmacies,
      flex: 1,
      minWidth: 180,
      sortable: false,
      valueGetter: (_value, row) => row.pharmacies.map(pharmacy => pharmacy.name).join(', '),
    },
    {
      field: 'email',
      headerName: t.fields.email,
      flex: 1,
      minWidth: 180,
      sortable: false,
      valueFormatter: (value: string | null) => value ?? t.noEmail,
    },
    {
      field: 'center',
      headerName: t.fields.center,
      flex: 1,
      minWidth: 180,
      sortable: false,
      renderCell: ({ row }) =>
        row.center ? (
          <LinkCell href={`/centros/${row.center.id}`}>{row.center.nombre_centro}</LinkCell>
        ) : (
          es.common.empty
        ),
    },
    {
      field: 'expires_at',
      headerName: t.fields.expiresAt,
      width: 130,
      valueFormatter: (value: string) => formatDate(value),
    },
    {
      field: 'created_at',
      headerName: t.fields.createdAt,
      width: 130,
      valueFormatter: (value: string) => formatDate(value),
    },
    {
      field: 'actions',
      headerName: es.common.actions,
      width: 210,
      sortable: false,
      renderCell: ({ row }) =>
        isOpen(row.status) ? (
          <Stack direction="row" spacing={1} alignItems="center" height="100%">
            <Button size="small" onClick={() => void runResend(row)} disabled={resend.isPending}>
              {t.resend}
            </Button>
            <Button size="small" color="error" onClick={() => setToRevoke(row)}>
              {t.revoke}
            </Button>
          </Stack>
        ) : null,
    },
  ]

  return (
    <Stack spacing={2}>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2}>
        <Stack spacing={0.5} alignItems="flex-start">
          <Button component={Link} href="/centros" startIcon={<ArrowBackOutlined />}>
            {t.backToCenters}
          </Button>
          <Typography variant="h1">{t.title}</Typography>
        </Stack>
        <InviteCenterButton />
      </Stack>
      <DataTable
        label={t.title}
        list={list}
        query={query}
        columns={columns}
        searchable={false}
        toolbar={
          <FilterSelect
            label={t.fields.status}
            value={list.filters.status}
            options={STATUS_OPTIONS}
            onChange={value => list.setFilter('status', value)}
          />
        }
      />
      <ConfirmDialog
        open={toRevoke !== null}
        title={t.revokeTitle}
        message={t.revokeConfirm}
        confirmLabel={t.revoke}
        color="error"
        loading={revoke.isPending}
        onConfirm={() => void confirmRevoke()}
        onClose={() => setToRevoke(null)}
      />
      <InvitationLinkDialog invitation={link} onClose={() => setLink(null)} />
    </Stack>
  )
}
```

- [ ] **Paso 4: Página**

`web/src/app/(app)/(main)/centros/invitaciones/page.tsx`:

```tsx
import type { Metadata } from 'next'

import { CenterInvitationsTable } from '@/features/centerInvitations/CenterInvitationsTable'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.centerInvitations.title }

export default async function CenterInvitationsPage() {
  await requireTenantPermission('centers.create')

  return <CenterInvitationsTable />
}
```

(El segmento estático `invitaciones` tiene prioridad sobre el `[id]` de 4B.)

- [ ] **Paso 5: Ejecutar las pruebas y ver que pasan**

Run: `pnpm test src/features/centerInvitations`
Expected: PASS.

- [ ] **Paso 6: Calidad y commit**

```bash
pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web/src/features/centerInvitations/CenterInvitationsTable.tsx web/src/features/centerInvitations/CenterInvitationsTable.test.tsx "web/src/app/(app)/(main)/centros/invitaciones/page.tsx"
git commit -m "feat(web): listado de invitaciones a centros

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 8: Web: página pública `/invitacion-centro/[token]`

**Archivos:**
- Crear:
  - `web/src/features/centerInvitations/publicApi.ts`
  - `web/src/features/centerInvitations/PublicCenterWizard.tsx`
  - `web/src/features/centerInvitations/PublicCenterInvitation.tsx`
  - `web/src/app/(public)/invitacion-centro/[token]/page.tsx`
- Modificar: `web/next.config.ts` (cabeceras de `/invitacion-centro/:path*`)
- Test: `web/src/features/centerInvitations/PublicCenterInvitation.test.tsx`

**Interfaces:**
- Consume: `publicApi`; de 4B: `CenterStepFields` (B1), `emptyCenterForm`, `CenterForm`, `CenterStep`, `stepIssues`, `firstInvalidStep`, `showIssues`, `toCenterPayload`, `StepContext` y `applyCenterErrors` (B2), `useStepFocus` (`fieldsRef`, `headingRef`, `focusFirstError`, `focusStep`; `web/src/features/centers/useStepFocus.ts`) y `useUnsavedChangesGuard`, `es.centers.steps`/`stepTitles`/`stepCaption`/`next`/`back`/`unsavedConfirm` (B5); `PublicCenterInvitation` (tarea 6), `LoadError`, `formatDate`.
- Produce:
  - `isInvitationToken(token)`, `usePublicCenterInvitation(token)` (sin reintentos; desactivada si el token no tiene formato), `useSubmitPublicCenter(token)`.
  - `<PublicCenterWizard token invitation onDone onGone />`: los 7 pasos de 4B con `mode="public"` (sin estado ni farmacias; el paso 7 pinta la casilla de consentimiento de 4B, que forma parte del formulario) y la misma navegación que `CenterWizard`: `stepCaption` en móvil y `Stepper` desde `md`, título del paso en un `h2` con `tabIndex={-1}` (`headingRef`), campos dentro de `fieldsRef`, `focusStep()` al cambiar de paso y `focusFirstError()` tras pintar errores; «Continuar» valida el paso con `stepIssues`, «Atrás» (solo desde el paso 2) conserva lo escrito, aviso de cambios sin guardar (`useUnsavedChangesGuard`), el cuerpo sale de `toCenterPayload(values, 'public')` (sin `status` ni `pharmacy_ids`, con `consentimiento: true`), 422 → primer paso con error (`applyCenterErrors`), 404/410 → `onGone`.
  - `<PublicCenterInvitation token />`: cabecera (cliente, farmacias, caducidad), asistente, agradecimiento y estados de error (404, 410, otros con «Reintentar»).
  - Página pública con `robots: noindex` y `referrer: 'no-referrer'` en `metadata`, y las mismas reglas como cabeceras HTTP (`Referrer-Policy: no-referrer`, `X-Robots-Tag: noindex, nofollow`) para `/invitacion-centro/:path*` en `next.config.ts`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/centerInvitations/PublicCenterInvitation.test.tsx`:

```tsx
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { PublicCenterInvitation as Invitation } from '@/lib/api/types'
import { makeCenterOptions } from '@/test/fixtures'

import { PublicCenterInvitation } from './PublicCenterInvitation'

const get = vi.fn()
const post = vi.fn()

vi.mock('@/lib/api/client', () => ({
  publicApi: { get: (...a: unknown[]) => get(...a), post: (...a: unknown[]) => post(...a) },
}))

// Los pasos y esquemas reales los prueba 4B: aquí cada paso es un único campo obligatorio `campo_N`, y el paso 7
// en modo público añade la casilla de consentimiento del formulario, como `Step7Fields`.
vi.mock('@/features/centers/steps/CenterStepFields', async () => {
  const { useFormContext } = await import('react-hook-form')

  return {
    CenterStepFields: function StepStub({ step, mode }: { step: number; mode: string }) {
      const { register, formState } = useFormContext<Record<string, unknown>>()
      const message = formState.errors[`campo_${step}`]?.message
      const consentMessage = formState.errors.consentimiento?.message

      return (
        <div>
          <label>
            {`Campo ${step} (${mode})`}
            <input {...register(`campo_${step}`)} />
          </label>
          {message ? <p>{String(message)}</p> : null}
          {step === 7 && mode === 'public' ? (
            <>
              <label>
                <input type="checkbox" {...register('consentimiento')} />
                Consentimiento
              </label>
              {consentMessage ? <p>{String(consentMessage)}</p> : null}
            </>
          ) : null}
        </div>
      )
    },
  }
})

vi.mock('@/features/centers/schemas', () => {
  type Values = Record<string, unknown>
  type Issue = { path: string; message: string }
  type SetError = (path: string, error: { type: string; message: string }) => void

  const stepIssues = (step: number, values: Values, ctx: { mode: string }): Issue[] => {
    if (ctx.mode !== 'public') throw new Error(`modo inesperado: ${ctx.mode}`)
    const issues: Issue[] = values[`campo_${step}`] ? [] : [{ path: `campo_${step}`, message: 'Campo obligatorio' }]
    if (step === 7 && values.consentimiento !== true) issues.push({ path: 'consentimiento', message: 'Acepta la política' })

    return issues
  }

  return {
    stepIssues,
    firstInvalidStep: (values: Values, ctx: { mode: string }) =>
      [1, 2, 3, 4, 5, 6, 7].find(step => stepIssues(step, values, ctx).length > 0) ?? null,
    showIssues: (issues: Issue[], setError: SetError) => {
      for (const issue of issues) setError(issue.path, { type: 'validate', message: issue.message })
    },
    // Como el real en modo público: sin `status` ni `pharmacy_ids`, con el consentimiento del formulario.
    toCenterPayload: (values: Values, mode: string) => {
      if (mode !== 'public') throw new Error(`modo inesperado: ${mode}`)

      return {
        ...Object.fromEntries(Object.entries(values).filter(([key]) => key.startsWith('campo_'))),
        consentimiento: values.consentimiento,
      }
    },
  }
})

vi.mock('@/features/centers/schemas/errors', () => ({
  applyCenterErrors: (
    error: { fieldErrors: Record<string, string[]> },
    setError: (path: string, error: { type: string; message: string }) => void
  ) => {
    let first: number | null = null

    for (const [key, messages] of Object.entries(error.fieldErrors)) {
      const step = key === 'consentimiento' ? 7 : key.startsWith('campo_') ? Number(key.replace('campo_', '')) : null
      if (step === null) continue
      setError(key, { type: 'server', message: messages[0] ?? '' })
      if (first === null || step < first) first = step
    }

    return first
  },
}))

const t = es.centerInvitations.public
const c = es.centers
const TOKEN = 'a'.repeat(64)
const URL = `/public/center-invitations/${TOKEN}`
const invitation: Invitation = {
  tenant_name: 'Farmacias Ruzafa',
  pharmacies: [{ name: 'Farmacia Centro', city: 'Valencia' }],
  expires_at: '2026-10-23T10:00:00+00:00',
  options: makeCenterOptions(),
}

function renderPage(token = TOKEN) {
  return render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <PublicCenterInvitation token={token} />
    </QueryClientProvider>
  )
}

async function fillUntilLastStep() {
  for (let n = 1; n <= 7; n++) {
    await userEvent.type(await screen.findByLabelText(`Campo ${n} (public)`), `valor ${n}`)
    if (n < 7) await userEvent.click(screen.getByRole('button', { name: c.next }))
  }
}

describe('PublicCenterInvitation', () => {
  beforeEach(() => {
    get.mockReset().mockResolvedValue({ data: { data: invitation } })
    post.mockReset()
  })

  it('muestra el cliente, las farmacias, la caducidad y el primer paso en modo público', async () => {
    renderPage()

    expect(await screen.findByText(t.intro('Farmacias Ruzafa'))).toBeInTheDocument()
    expect(screen.getByText('Farmacia Centro (Valencia)')).toBeInTheDocument()
    expect(screen.getByText(t.expiresAt('23/10/2026'))).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: es.centers.stepTitles[0] })).toBeInTheDocument()
    expect(screen.getByLabelText('Campo 1 (public)')).toBeInTheDocument()
    expect(get).toHaveBeenCalledWith(URL)
  })

  it('no avanza si el paso no es válido y «Atrás» conserva lo escrito', async () => {
    renderPage()
    await screen.findByLabelText('Campo 1 (public)')

    await userEvent.click(screen.getByRole('button', { name: c.next }))
    expect(screen.getByText('Campo obligatorio')).toBeInTheDocument()
    expect(screen.queryByLabelText('Campo 2 (public)')).not.toBeInTheDocument()

    expect(screen.queryByRole('button', { name: c.back })).not.toBeInTheDocument()

    await userEvent.type(screen.getByLabelText('Campo 1 (public)'), 'Residencia')
    await userEvent.click(screen.getByRole('button', { name: c.next }))
    expect(screen.getByLabelText('Campo 2 (public)')).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: c.stepTitles[1] })).toHaveFocus()

    await userEvent.click(screen.getByRole('button', { name: c.back }))
    expect(screen.getByLabelText('Campo 1 (public)')).toHaveValue('Residencia')
  })

  it('exige el consentimiento del paso 7 y envía la ficha sin estado ni farmacias; después da las gracias', async () => {
    post.mockResolvedValue({ data: { data: { nombre_centro: 'Residencia Los Olivos' } } })
    renderPage()
    await fillUntilLastStep()

    await userEvent.click(screen.getByRole('button', { name: t.submit }))
    expect(screen.getByText('Acepta la política')).toBeInTheDocument()
    expect(post).not.toHaveBeenCalled()

    await userEvent.click(screen.getByLabelText('Consentimiento'))
    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(post).toHaveBeenCalledWith(URL, {
      ...Object.fromEntries(Array.from({ length: 7 }, (_, i) => [`campo_${i + 1}`, `valor ${i + 1}`])),
      consentimiento: true,
    })
    expect(await screen.findByText(t.doneBody('Residencia Los Olivos'))).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.submit })).not.toBeInTheDocument()
  })

  it('un 422 lleva al primer paso con error y lo pinta', async () => {
    post.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'Los datos enviados no son válidos.', { campo_2: ['Revisa este campo.'] })
    )
    renderPage()
    await fillUntilLastStep()
    await userEvent.click(screen.getByLabelText('Consentimiento'))

    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(await screen.findByText('Revisa este campo.')).toBeInTheDocument()
    expect(screen.getByLabelText('Campo 2 (public)')).toBeInTheDocument()
  })

  it('si la invitación caduca mientras se rellena (410 al enviar), muestra el aviso de caducada', async () => {
    post.mockRejectedValue(new ApiError(410, 'INVITATION_EXPIRED', 'Esta invitación ya no es válida.'))
    renderPage()
    await fillUntilLastStep()
    await userEvent.click(screen.getByLabelText('Consentimiento'))

    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(await screen.findByText(t.expiredTitle)).toBeInTheDocument()
  })

  it('un enlace inexistente o anulado (404) muestra su aviso', async () => {
    get.mockRejectedValue(new ApiError(404, 'NOT_FOUND', 'Esta invitación no existe o se ha anulado.'))
    renderPage()

    expect(await screen.findByText(t.notFoundTitle)).toBeInTheDocument()
    expect(screen.getByText(t.notFoundBody)).toBeInTheDocument()
  })

  it('una invitación caducada o usada (410) muestra su aviso', async () => {
    get.mockRejectedValue(new ApiError(410, 'INVITATION_EXPIRED', 'Esta invitación ya no es válida.'))
    renderPage()

    expect(await screen.findByText(t.expiredTitle)).toBeInTheDocument()
    expect(screen.getByText(t.expiredBody)).toBeInTheDocument()
  })

  it('un token sin formato válido no llama a la API', async () => {
    renderPage('corto')

    expect(await screen.findByText(t.notFoundTitle)).toBeInTheDocument()
    expect(get).not.toHaveBeenCalled()
  })

  it('otros errores se pueden reintentar', async () => {
    get.mockRejectedValue(new ApiError(0, 'NETWORK_ERROR', es.errors.network))
    renderPage()

    expect(await screen.findByText(es.errors.network)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: es.common.retry })).toBeInTheDocument()
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y ver que fallan**

Run: `pnpm test src/features/centerInvitations/PublicCenterInvitation.test.tsx`
Expected: FAIL (`Failed to resolve import "./PublicCenterInvitation"`).

- [ ] **Paso 3: API pública**

`web/src/features/centerInvitations/publicApi.ts`:

```ts
'use client'

import { useMutation, useQuery } from '@tanstack/react-query'

import { publicApi } from '@/lib/api/client'
import type { CenterStepPayload, PublicCenterInvitation } from '@/lib/api/types'

const TOKEN_PATTERN = /^[A-Za-z0-9]{64}$/

/** El mismo formato que exige la ruta de la API: con otro, ni se pregunta. */
export function isInvitationToken(token: string): boolean {
  return TOKEN_PATTERN.test(token)
}

export const publicInvitationKeys = {
  detail: (token: string) => ['public-center-invitation', token] as const,
}

export function usePublicCenterInvitation(token: string) {
  return useQuery({
    queryKey: publicInvitationKeys.detail(token),
    queryFn: async () =>
      (await publicApi.get<{ data: PublicCenterInvitation }>(`/public/center-invitations/${token}`)).data.data,
    enabled: isInvitationToken(token),
    // 404 y 410 son definitivos; el resto se reintenta a mano («Reintentar»).
    retry: false,
    staleTime: Infinity,
  })
}

export function useSubmitPublicCenter(token: string) {
  return useMutation({
    /** `toCenterPayload(values, 'public')` de 4B: sin `status` ni `pharmacy_ids`, con `consentimiento`. */
    mutationFn: async (payload: CenterStepPayload) =>
      (await publicApi.post<{ data: { nombre_centro: string } }>(`/public/center-invitations/${token}`, payload)).data
        .data,
  })
}
```

- [ ] **Paso 4: Asistente público**

Reutiliza el asistente de 4B tal cual: el mismo `CenterForm`, los mismos pasos (`CenterStepFields` con `mode="public"`) y los mismos esquemas, cuerpos y errores. El consentimiento es un campo más del formulario (lo pinta y lo exige el paso 7 en modo público) y viaja como `consentimiento: true` en `toCenterPayload(values, 'public')`, que tampoco envía `status` ni `pharmacy_ids`.

`web/src/features/centerInvitations/PublicCenterWizard.tsx`:

```tsx
'use client'

import { Alert, Button, Stack, Step, StepLabel, Stepper, Typography } from '@mui/material'
import { useState } from 'react'
import { FormProvider, useForm } from 'react-hook-form'

import {
  firstInvalidStep,
  showIssues,
  stepIssues,
  toCenterPayload,
  type StepContext,
} from '@/features/centers/schemas'
import { applyCenterErrors } from '@/features/centers/schemas/errors'
import { emptyCenterForm, type CenterForm, type CenterStep } from '@/features/centers/schemas/form'
import { CenterStepFields } from '@/features/centers/steps/CenterStepFields'
import { useStepFocus } from '@/features/centers/useStepFocus'
import { useUnsavedChangesGuard } from '@/features/centers/useUnsavedChangesGuard'
import { es } from '@/i18n/es'
import { toApiError, type ApiError } from '@/lib/api/errors'
import type { PublicCenterInvitation } from '@/lib/api/types'

import { useSubmitPublicCenter } from './publicApi'

const t = es.centerInvitations.public
const c = es.centers
const CTX: StepContext = { mode: 'public' }
const LAST: CenterStep = 7

type Props = {
  token: string
  invitation: PublicCenterInvitation
  onDone: (centerName: string) => void
  /** 404 o 410 al enviar: el enlace ya no sirve. */
  onGone: (error: ApiError) => void
}

/**
 * Los 7 pasos del asistente de 4B en modo público: sin estado ni farmacias (los fija la invitación) y con el
 * consentimiento RGPD en el paso 7. Misma navegación, validación y foco que `CenterWizard` (`useStepFocus`). Solo se
 * monta el paso actual; React Hook Form conserva los valores de los demás.
 */
export function PublicCenterWizard({ token, invitation, onDone, onGone }: Props) {
  const form = useForm<CenterForm>({ defaultValues: emptyCenterForm() })
  const { getValues, setError, clearErrors, formState } = form
  const submit = useSubmitPublicCenter(token)
  const [step, setStep] = useState<CenterStep>(1)
  const [formError, setFormError] = useState<string | null>(null)
  const { fieldsRef, headingRef, focusFirstError, focusStep } = useStepFocus()

  // Al terminar (o si el enlace deja de servir) el asistente se desmonta y el aviso desaparece con él.
  useUnsavedChangesGuard(formState.isDirty, c.unsavedConfirm)

  const goTo = (next: CenterStep) => {
    setStep(next)
    focusStep()
  }

  const validate = (target: CenterStep): boolean => {
    clearErrors()
    const issues = stepIssues(target, getValues(), CTX)
    showIssues(issues, setError)
    if (issues.length > 0) focusFirstError()

    return issues.length === 0
  }

  const next = () => {
    if (validate(step)) goTo((step + 1) as CenterStep)
  }

  const send = async () => {
    setFormError(null)
    const invalid = firstInvalidStep(getValues(), CTX)

    if (invalid !== null) {
      goTo(invalid)
      validate(invalid)

      return
    }

    try {
      const result = await submit.mutateAsync(toCenterPayload(getValues(), 'public'))
      onDone(result.nombre_centro)
    } catch (error) {
      const apiError = toApiError(error)

      if (apiError.status === 404 || apiError.status === 410) {
        onGone(apiError)

        return
      }

      // Un único POST con los 7 pasos: se vuelve al primer paso con errores (el consentimiento es del 7).
      const first = applyCenterErrors(apiError, setError)
      if (first !== null) {
        goTo(first)
        focusFirstError()

        return
      }

      setFormError(apiError.status === 429 ? t.tooMany : apiError.message)
    }
  }

  return (
    <FormProvider {...form}>
      <Stack
        component="form"
        spacing={3}
        noValidate
        onSubmit={event => {
          event.preventDefault()
          if (step === LAST) void send()
          else next()
        }}
      >
        <Typography variant="caption" color="text.secondary" sx={{ display: { xs: 'block', md: 'none' } }}>
          {c.stepCaption(step, c.steps.length, c.steps[step - 1])}
        </Typography>
        <Stepper activeStep={step - 1} alternativeLabel sx={{ display: { xs: 'none', md: 'flex' } }}>
          {c.steps.map(label => (
            <Step key={label}>
              <StepLabel>{label}</StepLabel>
            </Step>
          ))}
        </Stepper>
        <Typography variant="h2" component="h2" tabIndex={-1} ref={headingRef} sx={{ outline: 'none' }}>
          {c.stepTitles[step - 1]}
        </Typography>
        {formError && <Alert severity="error">{formError}</Alert>}

        <div ref={fieldsRef}>
          <CenterStepFields step={step} mode="public" options={invitation.options} />
        </div>

        {step === LAST && (
          <Typography variant="body2" color="text.secondary">
            {t.consentText(invitation.tenant_name)}
          </Typography>
        )}

        <Stack direction="row" justifyContent="flex-end" spacing={1}>
          {step > 1 && <Button onClick={() => goTo((step - 1) as CenterStep)}>{c.back}</Button>}
          <Button type="submit" variant="contained" disabled={submit.isPending}>
            {step === LAST ? t.submit : c.next}
          </Button>
        </Stack>
      </Stack>
    </FormProvider>
  )
}
```

- [ ] **Paso 5: Contenedor con estados**

`web/src/features/centerInvitations/PublicCenterInvitation.tsx`:

```tsx
'use client'

import { Alert, AlertTitle, Box, CircularProgress, Stack, Typography } from '@mui/material'
import { useState } from 'react'

import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'
import { toApiError, type ApiError } from '@/lib/api/errors'
import { formatDate } from '@/lib/format'

import { isInvitationToken, usePublicCenterInvitation } from './publicApi'
import { PublicCenterWizard } from './PublicCenterWizard'

const t = es.centerInvitations.public

type Problem = 'notFound' | 'expired'

function problemOf(error: ApiError | null): Problem | null {
  if (error?.status === 404) return 'notFound'
  if (error?.status === 410) return 'expired'

  return null
}

function InvitationProblem({ kind }: { kind: Problem }) {
  return (
    <Alert severity={kind === 'expired' ? 'warning' : 'error'}>
      <AlertTitle>{kind === 'expired' ? t.expiredTitle : t.notFoundTitle}</AlertTitle>
      {kind === 'expired' ? t.expiredBody : t.notFoundBody}
    </Alert>
  )
}

export function PublicCenterInvitation({ token }: { token: string }) {
  const query = usePublicCenterInvitation(token)
  const [done, setDone] = useState<string | null>(null)
  const [gone, setGone] = useState<ApiError | null>(null)

  if (done !== null) {
    return (
      <Alert severity="success">
        <AlertTitle>{t.doneTitle}</AlertTitle>
        {t.doneBody(done)}
      </Alert>
    )
  }

  const problem = isInvitationToken(token)
    ? problemOf(gone ?? (query.error ? toApiError(query.error) : null))
    : 'notFound'

  if (problem) return <InvitationProblem kind={problem} />
  if (query.error) return <LoadError error={query.error} onRetry={query.refetch} />
  if (!query.data) {
    return (
      <Box display="flex" justifyContent="center" py={6}>
        <CircularProgress aria-label={es.common.loading} />
      </Box>
    )
  }

  const invitation = query.data

  return (
    <Stack spacing={3}>
      <Stack spacing={1}>
        <Typography variant="h1">{t.title}</Typography>
        <Typography>{t.intro(invitation.tenant_name)}</Typography>
        <Typography variant="subtitle2">{t.pharmacies}</Typography>
        <Box component="ul" sx={{ m: 0, pl: 3 }}>
          {invitation.pharmacies.map(pharmacy => (
            <li key={`${pharmacy.name}-${pharmacy.city ?? ''}`}>
              {pharmacy.city ? `${pharmacy.name} (${pharmacy.city})` : pharmacy.name}
            </li>
          ))}
        </Box>
        <Typography variant="body2" color="text.secondary">
          {t.expiresAt(formatDate(invitation.expires_at))}
        </Typography>
      </Stack>
      <PublicCenterWizard token={token} invitation={invitation} onDone={setDone} onGone={setGone} />
    </Stack>
  )
}
```

- [ ] **Paso 6: Página pública**

`web/src/app/(public)/invitacion-centro/[token]/page.tsx`:

```tsx
import { Box, Card, CardContent, Stack, Typography } from '@mui/material'
import type { Metadata } from 'next'

import { PublicCenterInvitation } from '@/features/centerInvitations/PublicCenterInvitation'
import { es } from '@/i18n/es'

export const metadata: Metadata = {
  title: es.centerInvitations.public.title,
  robots: { index: false, follow: false },
  // El token va en la URL: que no viaje en el Referer a otros sitios.
  referrer: 'no-referrer',
}

/** Sin sesión: no redirige aunque haya un usuario conectado en el navegador (puede probar el enlace). */
export default async function CenterInvitationPage({ params }: { params: Promise<{ token: string }> }) {
  const { token } = await params

  return (
    <Box sx={{ minHeight: '100vh', display: 'grid', placeItems: 'center', p: 2, bgcolor: 'background.default' }}>
      <Card sx={{ width: '100%', maxWidth: 960 }}>
        <CardContent sx={{ p: { xs: 2, sm: 4 } }}>
          <Stack spacing={3}>
            <Typography variant="overline" color="primary" fontWeight={700}>
              {es.app.name}
            </Typography>
            <PublicCenterInvitation token={token} />
          </Stack>
        </CardContent>
      </Card>
    </Box>
  )
}
```

En `web/next.config.ts`, sustituir:

```ts
    return [{ source: '/:path*', headers: securityHeaders }]
```

por (la regla posterior gana para la misma cabecera; la `metadata` cubre el HTML y esto, además, cualquier respuesta de la ruta):

```ts
    return [
      { source: '/:path*', headers: securityHeaders },
      // El token va en la URL de la invitación pública: ni Referer ni indexación.
      {
        source: '/invitacion-centro/:path*',
        headers: [
          { key: 'Referrer-Policy', value: 'no-referrer' },
          { key: 'X-Robots-Tag', value: 'noindex, nofollow' },
        ],
      },
    ]
```

- [ ] **Paso 7: Ejecutar las pruebas y ver que pasan**

Run: `pnpm test src/features/centerInvitations`
Expected: PASS.

- [ ] **Paso 8: Calidad y commit**

```bash
pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web/src/features/centerInvitations "web/src/app/(public)/invitacion-centro" web/next.config.ts
git commit -m "feat(web): página pública de invitación a centros

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 9: Documentación (CLAUDE.md y pendientes)

**Archivos:**
- Modificar: `CLAUDE.md`, `docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md`

**Interfaces:**
- Consume: las tareas 1 a 8.
- Produce: las reglas de rutas públicas con token, para los hitos siguientes.

- [ ] **Paso 1: CLAUDE.md**

Al final de «Reglas de arquitectura (no negociables)», añadir:

```markdown
- **Rutas públicas con token** (invitación de centros, `api/public/center-invitations/{token}`): el token solo se guarda como hash SHA-256 y la URL en claro solo sale al crear o reenviar la invitación (y en su email). El middleware `ResolveCenterInvitation` busca el registro sin scope de cliente (`CenterInvitation::findByPlainToken`, el único acceso así), responde 404 si no existe, está revocado o el cliente está suspendido o sin suscripción, 410 `INVITATION_EXPIRED` si está caducado o usado, y ejecuta el resto de la petición en `TenantContext::runAs`. Consumir el token va en `DB::transaction` con `lockForUpdate` sobre su fila. Toda ruta pública nueva lleva su limitador (`throttle:...` en `AppServiceProvider`) y entra en `PUBLIC_API_ROUTES` de `RouteAuditTest`.
```

Al final de «Reglas de la web», añadir:

```markdown
- Páginas públicas en `src/app/(public)`: sin sesión ni redirección; llaman a la API con `publicApi`. Si llevan un token en la URL, declaran en `metadata` `referrer: 'no-referrer'` y `robots: { index: false, follow: false }`, y su ruta añade en `next.config.ts` `Referrer-Policy: no-referrer` y `X-Robots-Tag: noindex, nofollow`. La invitación de centros (`/invitacion-centro/[token]`) reutiliza el asistente de centros en modo `public` (`CenterStepFields`, `stepIssues`, `toCenterPayload(values, 'public')`, `applyCenterErrors`, `useStepFocus` y `useUnsavedChangesGuard`; el consentimiento es el campo `consentimiento` del paso 7): un cambio en los pasos o en su navegación se prueba también allí.
- Un enlace que solo se muestra una vez (invitaciones) se enseña con `InvitationLink` (aviso, campo de solo lectura y «Copiar»).
```

- [ ] **Paso 2: Pendientes**

Al final de `docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md`, añadir:

```markdown
## Tras el hito 4 (invitación pública de centros)

- Borrador en `sessionStorage` en `/invitacion-centro/[token]` (el asistente interno ya lo tiene; el aviso de cambios sin guardar ya está).
- Enlace, en la ficha del centro, a la invitación de la que viene (`center_invitation_id`).
- `trustProxies` (hito 7) es requisito antes de producción también para `throttle:center-invitation`: sin él, todas las peticiones públicas comparten la IP del proxy y el cupo de 30/min. (El CAPTCHA del envío ya está apuntado en el hito 7.)
```

- [ ] **Paso 3: Commit**

```bash
git add CLAUDE.md docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md
git commit -m "docs: reglas de la invitación pública de centros

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 10: Verificación final de API y web, y prueba en el navegador

**Archivos:**
- Ninguno nuevo. Solo se tocan archivos si la verificación encuentra un fallo (con su prueba y su commit `fix(api|web): …`).

**Interfaces:**
- Consume: todo lo anterior, con 4A y 4B fusionados en `feature/hito4-centros`.
- Produce: API y web en verde y el flujo completo comprobado en el navegador.

- [ ] **Paso 1: API completa**

```bash
cd api && php artisan migrate:fresh --force && php artisan gesfar:sync-permissions
composer test && composer lint && composer analyse
```

Expected: todo en verde; `RouteAuditTest` incluido.

- [ ] **Paso 2: Web completa**

```bash
cd web && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
```

Expected: todo en verde.

- [ ] **Paso 3: Prueba en el navegador**

Preparar (cada orden en su terminal, desde `api/` o `web/`):

```bash
php artisan migrate:fresh --force && php artisan gesfar:sync-permissions && php artisan db:seed --class=LocalDemoSeeder
php artisan serve --port=8001
php artisan queue:work            # con MAIL_MAILER=log, los emails quedan en storage/logs/laravel.log
pnpm dev
```

Comprobar, con el Titular del cliente de prueba:

1. `/centros` muestra «Invitaciones» e «Invitar centro». «Invitar centro» con una farmacia y un email → aparece el enlace con el aviso de un solo uso; «Copiar» lo copia. El email llega al log con el mismo enlace.
2. Cerrar el diálogo y abrir `/centros/invitaciones`: la invitación está «Pendiente», con su farmacia y su email, sin el enlace.
3. Abrir el enlace en una ventana privada (sin sesión): cabecera con el nombre del cliente, la farmacia y la caducidad; el paso 1 no tiene «Estado» y el paso 6 no tiene selector de farmacias. «Continuar» con un paso incompleto marca los errores; «Atrás» conserva lo escrito.
4. En el paso 7, «Enviar ficha» sin marcar el consentimiento muestra el aviso; al marcarlo y enviar aparece «¡Gracias!».
5. Volver a abrir el mismo enlace → «Invitación caducada».
6. En la aplicación: `/centros/invitaciones` la muestra «Usada» con el enlace al centro; el centro está «Pendiente», con la farmacia de la invitación, y no ha gastado plaza del plan. El aviso al Titular está en el log.
7. Crear otra invitación y «Revocar» → su enlace muestra «Enlace no válido». «Reenviar» una pendiente → enlace nuevo; el anterior muestra «Enlace no válido».
8. Con un usuario Técnico (sin `centers.create`): no ve «Invitar centro» ni «Invitaciones», y `/centros/invitaciones` responde 404.
9. En las herramientas del navegador, la página `/invitacion-centro/{token}` responde con `Referrer-Policy: no-referrer` y `X-Robots-Tag: noindex, nofollow`, y su HTML lleva `<meta name="referrer" content="no-referrer">` y `<meta name="robots" content="noindex, nofollow">`. En móvil se ve «Paso N de 7 · …» y, al pasar de paso, el foco va al título.

- [ ] **Paso 4: Commit (solo si hubo arreglos)**

```bash
git status
# Si la verificación obligó a cambiar algo: cada arreglo con su prueba y su commit, p. ej.
# git commit -m "fix(web): …" con el trailer Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
```

---

## Autorrevisión

**1. Cobertura de la especificación:**

| Requisito | Tarea |
|---|---|
| §3.5 Tabla `center_invitations` (`token_hash` único, `pharmacy_ids`, `email`, `expires_at` +14 días, `used_at`, `revoked_at`, `created_by` y `center_id` con `nullOnDelete`) y FK `centers.center_invitation_id` | 1 |
| §3.5 Estado derivado (`revoked` > `used` > `expired` > `pending`) | 1 |
| §3.5 Rutas de cliente con `centers.create` y `CenterInvitationPolicy`; visibles por creador visible o `pharmacies.access_all`; filtro `filter[status]` y orden `-created_at` | 3 |
| §3.5 `POST` con farmacias visibles (mín. 1) y email opcional, `url` solo en la respuesta, `CenterInvitationMail` en cola con `SetTenantContext`, 20/hora por cliente | 3 |
| §3.5 Revocar (204; usada → 422) y reenviar (token y caducidad nuevos, solo pendiente o caducada, reenvía el email) | 3 |
| §3.5 `GET` público (`tenant_name`, farmacias con ciudad, `expires_at`, `options`), `throttle:center-invitation` 30/min por IP | 4 |
| §3.5 Resolución por hash sin scope y `runAs`; 404 (inexistente, revocada, cliente suspendido o sin suscripción); 410 `INVITATION_EXPIRED` (caducada o usada) | 4 |
| §3.5 `POST` público: 7 pasos sin `status`, `pharmacy_ids`, foto ni documentos; `consentimiento` `accepted`; centro `pending`, farmacias vivas (ninguna → 410), `consent_at`, `center_invitation_id`; transacción con `lockForUpdate`; `used_at` y `center_id`; `CenterInvitationCompletedMail` al creador activo; 201 `{data: {nombre_centro}}` | 5 |
| §3.7 `CentersPurger` borra `center_invitations`; `RouteAuditTest` con la ruta pública | 2, 4 |
| §3.8 `INVITATION_EXPIRED` (410) | 1, 4 |
| §4 Diálogo «Invitar centro» (farmacias, email opcional, URL con «Copiar» y aviso de una sola vez) | 6 |
| §4 `/centros/invitaciones`: estado, farmacias, email, caducidad, centro creado con enlace; Revocar y Reenviar (muestra la URL nueva) | 7 |
| §4 Página pública en `(public)`: cabecera con cliente y farmacias, 7 pasos reutilizados sin estado ni farmacias, consentimiento RGPD en el paso 7, agradecimiento, errores 404 y 410 propios, opciones de la respuesta del `GET` | 8 |
| §4 Textos en `es.ts` | 6 |
| §5 Pruebas de invitación: token de otro cliente, reutilización, dos envíos simultáneos, caducada, revocada, farmacias forzadas, cliente suspendido, consentimiento, limitadores; aislamiento con `assertTenantIsolation`; purgador y auditoría | 2, 3, 4, 5 |
| §5 Web: invitaciones y página pública | 6, 7, 8 |
| §5 Prueba del flujo completo en el navegador | 10 |
| Reglas en CLAUDE.md | 9 |

**Decisiones donde la especificación no concreta:**
- **Correo.** `CenterInvitationMail` y `CenterInvitationCompletedMail` son notificaciones en cola (`MailMessage`), no `Mailable`: el proyecto no tiene vistas ni `app/Mail`. La de la invitación va por ruta bajo demanda (`Notification::route('mail', …)`).
- **URL.** `{FRONTEND_URL}` de la spec es `config('gesfar.app.front_url')` (`FRONT_URL`).
- **`GET` público sin farmacias vivas** → 410, igual que el `POST`, para que el centro no rellene 7 pasos que no podrá enviar.
- **Revocar** es idempotente (204 también si ya estaba revocada) y se permite sobre una caducada; usada → 422 `INVALID_TRANSITION`. Reenviar una usada o revocada → 422 `INVALID_TRANSITION`.
- **Limitador de creación** (20/hora y cliente) compartido por crear y reenviar, porque los dos generan un enlace y pueden enviar un email.
- **Autor del centro.** El centro creado por invitación queda con `created_by = null`; su origen se ve en `center_invitation_id`.
- **Columna `consentimiento`** del anexo: la exige la regla `accepted` y `SubmitCenterInvitationRequest::centerAttributes()` la fija en `true` (normalize() convertiría `yes`/`on` en `false`); `consent_at` se pone con `forceFill`.
- **Barrera en BD.** Índice único en `centers.center_invitation_id` además del bloqueo; FK `nullOnDelete` en los dos sentidos.
- **`expires_at` como `dateTime`** por el `ON UPDATE CURRENT_TIMESTAMP` implícito de MariaDB.
- **Cliente válido para la ruta pública:** `status = active` y `billing_status` que permite acceso (`trialing`, `active`, `past_due`, `complimentary`); `expired` → 404.
- **Token:** 64 caracteres alfanuméricos (`Str::random(64)`) y restricción de formato en la ruta; con otro formato, 404 sin consultar.
- **Listado:** farmacias vivas y visibles para quien consulta; orden por `created_at` o `expires_at`; sin búsqueda; `center` es null si el centro está en la papelera.
- **Email del creador** solo si sigue activo y no borrado.
- **Web:** el consentimiento es el campo `consentimiento` del formulario de 4B (casilla del paso 7 en modo `public`) y viaja en `toCenterPayload(values, 'public')` como `consentimiento: true`; la página pública no guarda borrador (pendiente apuntado) y declara `referrer: 'no-referrer'` y `noindex`; el diálogo de invitación se monta solo al abrirlo para que el enlace no sobreviva al cierre.

**2. Marcadores pendientes:** no hay «TBD», «TODO» ni pasos sin código. Los pasos que modifican un archivo existente indican el punto exacto e incluyen el código que se añade. Los nombres de 4A y 4B están verificados en «Dependencias de 4A y 4B (verificadas)», con sus comandos de comprobación.

**3. Coherencia de tipos y nombres:**
- **Tarea 1:** `CenterInvitation::hashToken`, `findByPlainToken`, `issueToken`, `status`, `withStatus`, `visibleTo`, `livePharmacies`, `livePharmacyIds`, `hydratePharmacies`, `creator`, `center`; los usan las tareas 2 a 5 con esos nombres.
- **Tareas 3 a 5:** `CenterInvitationService` crece: `create`/`revoke`/`resend`/`url` (3), `EXPIRED_MESSAGE`/`notFound`/`expired`/`assertUsable` (4), `complete` (5). Su constructor recibe `TenantContext` desde la tarea 3 y `CenterService` desde la 5; el de `PublicCenterInvitationController`, `TenantContext` en la 4 y `CenterInvitationService` en la 5 (Larastan rechaza propiedades que no se leen).
- **Limitadores:** `center-invitations-create` (tarea 3) y `center-invitation` (tarea 4), con esos nombres en `routes/api.php` y en las pruebas.
- **Web:** `CenterInvitationWithUrl` lo devuelven `useCreateCenterInvitation` y `useResendCenterInvitation` y lo consumen `InviteCenterDialog`, `InvitationLinkDialog` y `makeCenterInvitation`. `es.centerInvitations.public.*` se usa igual en `PublicCenterWizard`, `PublicCenterInvitation` y sus pruebas.
- **Helpers de prueba con nombres únicos:** `invitationsScenario`, `publicInvitation`, `submissionScenario`, `publicCenterBody` y `submittedPharmacyIds`. Ninguno coincide con los existentes (`fullTenant`, `tablesWith`, `pharmacyScenario`, `usersScenario`…) ni con los de 4A (`centersScenario`, `stepBody`, `centerPharmacyIds`, `techniciansScenario`…).

**4. Puntos de atención:** cada uno tiene su prueba: 1 (tarea 5, «dos envíos simultáneos» y tarea 1, índice único), 2 (tarea 3, alta y reenvío), 3 (tarea 4, dataset de clientes y tarea 5), 4 (tareas 4 y 5, contexto vacío y sesión de otro cliente), 5 (tarea 5, campos forzados y plan sin plazas), 6 (tarea 1, «usar o revocar no cambia su caducidad») y 7 (tarea 8, `metadata` de la página).

## Conciliación entre planes (2026-10-09)

- **R3/R4 Dependencias verificadas:** la sección pasa a «Dependencias de 4A y 4B (verificadas)» con los nombres reales: `CenterRules::forCreate`/`normalizeAll`/`pharmacyIds` en vez de `CenterStepNRules::rules()`, `CenterService::create($attributes, $pharmacyIds, ?User)`, `CenterOptions::forApi()`, `CenterFactory::payload()` en vez de `Tests\Support\CenterPayload::valid()`, `CenterStepFields`/`stepIssues`/`toCenterPayload(values, 'public')`/`applyCenterErrors` en vez de `CENTER_STEPS` de componentes, `centerStepSchemas` y `applyCenterFieldErrors` / manda 4A (API) y 4B (web).
- **R4 Alta pública:** `SubmitCenterInvitationRequest` hace `Arr::except(CenterRules::forCreate($this->all()), ['status'])` + `consentimiento` `required|accepted`, y `centerAttributes()` = `normalizeAll()` con `status = pending`; `complete()` llama a `CenterService::create(…, null)` y solo pone `consent_at` y `center_invitation_id` con `forceFill` / es exactamente lo que 4A deja preparado.
- **R3 Otros ajustes:** `StoreCenterInvitationRequest` reutiliza `CenterRules::pharmacyIds()`; el helper `centerPharmacyIds` pasa a `submittedPharmacyIds` (4A ya define uno con ese nombre en Pest); la migración sustituye el índice normal de 4A por el único / evitar duplicados y choques de nombres globales en Pest.
- **R5 Consentimiento en el formulario:** la página pública usa la casilla del paso 7 de 4B en modo `public` (campo `consentimiento` del formulario, exigido por el esquema del paso 7 y enviado como `consentimiento: true`); desaparecen `publicPayload.ts`, su prueba y los textos `public.consent*`/`privacyLink` / una sola casilla y una sola validación, las de 4B.
- **R6 Emails:** `CenterInvitationMail` y `CenterInvitationCompletedMail` siguen siendo notificaciones en cola (la spec dice «Mail») / permiten `SetTenantContext`, el envío bajo demanda y `afterCommit` como el resto del proyecto.
- **R8 Archivos compartidos:** las ediciones sobre `CentersTable.tsx` (bloque exacto de 4B), `CentersTable.test.tsx`, `es.ts`, `fixtures.ts`, `CentersPurger`, `ErrorCode` (tras `GeocoderUnavailable`), `routes/api.php` (tras `/centers/{center}/restore`, la última ruta del grupo `tenant`), `AppServiceProvider` (tras `signup`), `RouteAuditTest` (tras `api/public/signup`) y la migración `2026_10_09_300000` (posterior a la de 4A) se aplican encima del contenido final de 4A y 4B / se ejecuta después de ambos.

## Rulings de la revisión previa (2026-10-09)

- **F1 (tarea 3):** `CenterInvitationController` vive en `App\Http\Controllers\Centers` (`api/app/Http/Controllers/Centers/CenterInvitationController.php`), como los controladores de centros de 4A.
- **F2 (tarea 3, A8, R8):** las rutas de invitaciones van al final del grupo `tenant`, tras `Route::post('/centers/{center}/restore', …)`. La última ruta real ya no es `/centers/{center}/report`.
- **F3 (tarea 3):** `center` del listado y de crear/reenviar se carga con `visibleTo($actor)`: es null si quien consulta no ve el centro. Lo prueba el test de visibilidad.
- **F4 (tarea 5):** `SubmitCenterInvitationRequest::centerAttributes()` fija `consentimiento => true`: `accepted` admite `yes`/`on`/`true`, que `normalize()` guardaría como `false`. Lo prueba un test con dataset.
- **F5 (tarea 5):** `PublicCenterSubmissionTest` importa `TenantContext` y `SetTenantContext` en vez de usar FQN en línea (Pint).
- **F6 (tarea 2):** en `fullTenant()`, la invitación se crea tras `$center->technicians()->attach(...)`, usada y enlazada con el centro en los dos sentidos, para cubrir el ciclo de FK `nullOnDelete` al purgar.
- **F7 (tareas 6 y 8):** `PublicCenterWizard` sigue el patrón de `CenterWizard`: `useStepFocus` (`h2` con `tabIndex={-1}`, `fieldsRef`, `focusStep`, `focusFirstError`), `es.centers.stepCaption` en móvil y `Stepper` desde `md`, `es.centers.next`/`back` (Atrás solo desde el paso 2) y `useUnsavedChangesGuard`. Se quitan `es.centerInvitations.public.stepOf/next/back`.
- **F8 (tareas 8 y 10):** `next.config.ts` añade para `/invitacion-centro/:path*` las cabeceras `Referrer-Policy: no-referrer` y `X-Robots-Tag: noindex, nofollow`, además de la `metadata`. Se comprueban en el navegador.
- **F9 (tarea 9):** en los pendientes queda solo el borrador de la página pública; el aviso de cambios sin guardar ya está hecho. El CAPTCHA duplicado se sustituye por la nota de que `trustProxies` es requisito del limitador por IP. La regla de CLAUDE.md menciona `useStepFocus`, el aviso y las cabeceras.
- **F10 (punto de atención 2):** se acepta como residuo que el token esté en claro en el job de la cola hasta enviar el email y en los logs de acceso del proxy, igual que en `SetPasswordNotification`.
