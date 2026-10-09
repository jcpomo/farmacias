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
php artisan serve --port=8001          # http://localhost:8001 (el 8000 suele estar ocupado en local)
php artisan queue:work                 # en otra terminal: sin worker no se envía ningún email/notificación (todos van en cola; composer dev solo sirve). En producción es OBLIGATORIO (ver runbook de Stripe)
composer test                          # Pest (BD gesfar_test en MariaDB local)
./vendor/bin/pest --filter="texto"     # una prueba
composer lint / composer format        # Pint
composer analyse                       # Larastan nivel 6
php artisan gesfar:sync-permissions    # tras cambiar config/gesfar/permissions.php
php artisan migrate --force && php artisan gesfar:sync-permissions   # despliegue/instalación: sin esto no se pueden dar de alta clientes
php artisan gesfar:create-superadmin   # usuario de plataforma
php artisan db:seed --class=LocalDemoSeeder   # cliente de prueba (solo local)
php artisan schedule:work              # ejecuta gesfar:expire-trials, gesfar:billing-reminders y gesfar:purge-tenants en local
stripe listen --forward-to localhost:8001/api/stripe/webhook   # webhooks en local (ver docs/superpowers/runbooks/stripe-modo-test.md)
```

## Reglas de arquitectura (no negociables)

- **Multi-cliente con BD compartida.** Todo modelo de cliente usa el trait `App\Support\Tenancy\BelongsToTenant`: scope global fail-closed (sin cliente en el contexto, lanza `MissingTenantContextException`) y `tenant_id` autorrellenado. `tenant_id` nunca va en `$fillable`.
- `tenant_id` es inmutable tras crear el registro (el trait lanza `LogicException` si se intenta cambiar).
- Prohibido `insert()`/`upsert()` masivos en modelos de cliente: saltan el autorrellenado de `tenant_id`.
- El cliente actual sale **solo** de `auth()->user()->tenant_id`, a través del grupo de middleware `tenant` (`ResolveTenant` + `EnsureTenantActive`). Nunca de la URL, cabeceras ni body.
- `User` **no** lleva el scope global, porque el login busca por email. Para consultar usuarios de un cliente se usa `User::inCurrentTenant()`.
- Plataforma (Super-administrador, `users.is_superadmin`, `tenant_id = null`): rutas `api/platform/*` con el middleware `platform`. No ve datos operativos de los clientes.
- Fuera del ciclo HTTP (jobs, comandos, seeders) se usa `app(TenantContext::class)->runAs($tenant, fn () => ...)`.
- Permisos: Spatie en modo teams (`team_id = tenant_id`). El catálogo vive en `config/gesfar/permissions.php` y los roles base en `config/gesfar/default_roles.php`. El rol `Titular` está protegido y siempre tiene todos los permisos.
- Organización del código: Controller fino → FormRequest → Policy → Service → Model → Resource. Sin repositorios.
- Errores: lanzar `App\Exceptions\ApiException(ErrorCode::X, 'mensaje', status)`. El renderer produce `{message, code, errors?}`. Respuestas correctas `{data}` y listados `ApiResponse::paginated()` (`{data, meta}`).
- Listados: leer parámetros con `ListQuery::stringParam()` (nunca castear `$request->string()` sobre query params), buscar con `ListQuery::like()` y comprobar filtros con `!== null`.
- Filtros: `?filter[campo]=` leídos con `ListQuery::filter()`.
- Toda ruta nueva queda cubierta por `tests/Feature/Security/RouteAuditTest.php`. Cada módulo de cliente añade pruebas de aislamiento: un usuario del cliente A no ve, edita, borra ni enlaza recursos del cliente B (404/422).
- Helpers de prueba (`tests/Pest.php`): `makeTenant()`, `makeTenantUser($tenant, $permissions, $role)`, `inTenant($tenant, fn)`, `uploadWithContent($nombre, $contenido)`, `pdfUpload()`, `makeCenter($tenant, $farmacias, $atributos)` (ficha completa de `CenterFactory`), `centerPayload($pharmacyIds, $overrides)` y `geocoder()` (el `FakeGeocoder`). El aislamiento se prueba con `assertTenantIsolation($this, $intruso, $idVictima, [...])` (`tests/Support/TenantIsolation.php`). `TestCase` falsea el disco `files` y enlaza `FakeGeocoder` en todas las pruebas.
- **Facturación:** toda llamada a Stripe pasa por `App\Contracts\BillingGateway` (real: `StripeBillingGateway`; pruebas: `Tests\Support\FakeBillingGateway`, enlazado en `TestCase`). Nunca llamar a Cashier/Stripe directamente desde controladores.
- `billing_status` solo lo cambian `BillingLifecycle` y `TenantBillingSync` (recomputa desde todas las suscripciones locales, nunca desde un único evento). Ambos bloquean la fila del cliente (`lockForUpdate`) y revalidan sobre su estado actual, porque webhooks, comandos y acciones de plataforma compiten; no escribir `billing_status` con un modelo cargado antes. Las reglas de qué puede hacer el cliente (Checkout, cambiar plan) viven en `BillingActions` y las comparten los endpoints y `GET /billing` (`can_checkout`, `can_change_plan`). Las rutas de cliente usan el grupo `tenant` (exige suscripción, 402 `SUBSCRIPTION_REQUIRED`); las de `api/billing/*` usan `tenant.billing`. El webhook de Stripe rechaza requests (500) si `STRIPE_WEBHOOK_SECRET` está vacío fuera de local/testing.
- Al crear farmacias, centros o usuarios llamar a `assertCanAdd($tenant, 'pharmacies'|'centers'|'users')` sobre una instancia de `PlanLimits` (inyectada, o `app(PlanLimits::class)->assertCanAdd(...)`; no es estático). Cada recurso nuevo registra su contador con `PlanUsage::registerCounter()`.
- Cada módulo con datos de cliente registra un `TenantDataPurger` en el tag `gesfar.purgers` ANTES de `CoreTenantPurger` (en AppServiceProvider se añaden al mismo `tag([...])` array). `TenantPurger::purge()` retorna `PurgeResult` y nunca purga un cliente con suscripción activa en Stripe (BillingGateway::prepareForPurge lo valida). Cada purger debe pasar `PurgeTenantsTest` (no quedan filas con su `tenant_id`).
- **Autorización de rutas:** toda ruta del grupo `tenant` declara `->can(...)` (Policy del modelo o permiso) y `RouteAuditTest` lo exige. Solo se libran las que actúan sobre el propio usuario (`/account`, `/me*`), listadas en `SELF_SCOPED_TENANT_ROUTES`. Las Policies responden 404 (`Response::denyAsNotFound()`) si el recurso existe pero no es visible, y 403 si es visible pero falta el permiso.
- **Visibilidad:** `Pharmacy::visibleTo($user)` y `User::visibleTo($user)`. Con `pharmacies.access_all` se ve todo el cliente; sin él, las farmacias asignadas y los usuarios que comparten alguna. Los módulos que cuelgan de farmacias (centros, albaranes…) parten de estos scopes.
- Los FormRequest que reciben ids de cliente usan `new TenantExists(Modelo::class)`, nunca `exists:` sin scope de tenant. `User` y `Role` no llevan scope global: su route binding (`resolveRouteBinding`) y sus consultas filtran por cliente (`inCurrentTenant()`).
- Las operaciones que dependen de contadores (límites del plan, última farmacia, último Titular) van en `DB::transaction` con `TenantLock::acquire()`.
- **Techo de privilegios:** quien no tiene el rol Titular solo asigna un rol (alta o edición) y solo gestiona a un usuario (editar, cambiar email, activar, desactivar, borrar, reenviar invitación, documentos) si tiene todos los permisos de ese rol: el nuevo y el actual del usuario. Si no, 403 `FORBIDDEN`. Las restricciones `*_assigned_only` no cuentan (tenerlas resta alcance): un Farmacéutico con `users.update` asigna el rol Técnico y gestiona a un técnico aunque no tenga `centers.view_assigned_only`. Los permisos `*_assigned_only` solo restringen: nunca conceden acceso por sí mismos (el techo de privilegios los ignora; ver `PermissionCatalog::isRestriction`). Solo un Titular gestiona a otro Titular. En los técnicos de un centro, el techo solo se exige a los que se añaden; los ya asignados que quien edita no ve o no puede gestionar se conservan y no puede quitarlos (`TechnicianAssignments::syncForCenter`). La comprobación vive solo en `App\Support\Permissions\RoleCeiling` (`canAssign`, `manageDenial`; la usan `UserAssignmentRules`, `UserPolicy` y `TechnicianAssignments`). Una Policy que quiera mostrar su motivo niega con `Response::deny('mensaje', ErrorCode::Forbidden->value)`.
- **`roles.manage` equivale a administrador:** quien lo tiene puede poner cualquier permiso en un rol (también en el suyo) y con ello subir su propio techo; solo el rol Titular queda fuera de su alcance. El Titular debe delegarlo a conciencia. `GET /roles` marca con `assignable` los roles que quien pide puede asignar (`RoleCeiling::canAssign`).
- **Usuarios:** las plazas del plan cuentan solo usuarios activos. Borrar es lógico: el email pasa a `deleted+{id}@gesfar.invalid`, se revocan tokens, rol y farmacias, y se borran sus enlaces de contraseña pendientes. `active` no está en `$fillable`.
- **Centros:** la ficha sigue el anexo `docs/superpowers/specs/2026-10-09-gesfar-hito4-centros-campos.md`. Las columnas por paso y sus tipos viven solo en `App\Support\Centers\CenterFields`; las opciones (`slug => etiqueta`), en `config/gesfar/center_options.php` (`CenterOptions`). Cada paso tiene su `CenterStepNRules` (validación y `normalize()`), y las comparten el alta (`CenterRules::forCreate`), la edición de un paso (`CenterRules::forStep`, con lo guardado de los demás pasos) y la normalización bulk (`CenterRules::normalizeAll`). Un campo oculto por su condición lleva `exclude` y se guarda `null` o `[]`. En la ficha (`CenterResource::detail`), `technicians` va vacío sin `users.view` (sus emails son datos personales) y cada técnico trae `removable` (quien consulta puede quitarlo: `RoleCeiling::manageDenial` nulo); `pharmacies` lista las visibles sin exigir `pharmacies.view`. El informe sigue la misma regla (técnicos con `users.view`, farmacias visibles siempre). Los 422 de asignación (`user_ids.N`, `center_ids.N`) se devuelven todos a la vez; el 403 del techo va antes. Quitar una farmacia no borra `center_user`: `syncForUser` solo exige que atienda los centros nuevos. Cambiar un campo: anexo → `CenterFields`/`center_options.php` → regla del paso → informe (`CenterReport::LABELS`) → web.
- `Center::visibleTo($user)` / `isVisibleTo($user)`: sin `pharmacies.access_all`, los centros que atiende alguna farmacia visible y viva; con `centers.view_assigned_only` (salvo el Titular), solo los de `center_user`. Todo centro no borrado tiene al menos una farmacia viva: `PharmacyService::delete` responde 409 si es la única de alguno. Las plazas de «centros» cuentan solo los `active`: crear, activar o restaurar uno activo exige plaza con `TenantLock`.
- Al sustituir una lista de otra persona (farmacias del paso 6, técnicos de un centro, `center_ids` de un usuario), quien no ve todo conserva lo que no ve. `center_ids` en `POST/PUT /users` se ignora (no se valida ni cambia nada) si quien edita no tiene `centers.view` (`SaveUserRequest`).
- **Geocodificado:** siempre por `App\Contracts\Geocoder` (real `NominatimGeocoder`; pruebas `Tests\Support\FakeGeocoder`, enlazado en `TestCase`). La caché y el 503 `GEOCODER_UNAVAILABLE` viven en `GeocodeSearch`. En producción, `APP_URL` debe ser la URL real (va en el User-Agent que exige Nominatim).
- **PDF:** `barryvdh/laravel-dompdf` con vistas Blade en `resources/views/reports`. Las pruebas comprueban la cabecera del PDF y el contenido sobre el HTML de la vista, no sobre el PDF. CORS expone `Content-Disposition` (`config/cors.php`) para que la web lea el nombre del archivo.
- La sesión (`/auth/login`, `/auth/me`) trae `billing.usage` (`PlanUsage`, todo el cliente) junto a `billing.limits`: la web adelanta los límites con ellos. `GET /roles` marca `centers_assigned_only` y `GET /users` admite `filter[centers_assigned_only]=true` (candidatos a técnico; el Titular nunca cuenta como restringido).
- **Archivos:** tabla `files` (modelo `File`, polimórfico con el trait `HasFiles`) y servicio `FileStorage` sobre el disco privado `files` (`FILES_DISK=local|s3`). La descarga es siempre `GET /files/{id}/url` (URL firmada de 5 minutos) tras `FilePolicy`, que delega en la Policy de la ficha dueña. El tipo se valida por el contenido (`mimetypes:`), nunca por la extensión.
- Los jobs y notificaciones en cola de un cliente usan el middleware `App\Jobs\Middleware\SetTenantContext`.
- Un `DELETE` correcto responde 204 sin cuerpo.
- **Rutas públicas con token** (invitación de centros, `api/public/center-invitations/{token}`): el token solo se guarda como hash SHA-256 y la URL en claro solo sale al crear o reenviar la invitación (y en su email). El middleware `ResolveCenterInvitation` busca el registro sin scope de cliente (`CenterInvitation::findByPlainToken`, el único acceso así), responde 404 si no existe, está revocado o el cliente está suspendido o sin suscripción, 410 `INVITATION_EXPIRED` si está caducado o usado, y ejecuta el resto de la petición en `TenantContext::runAs`. Consumir el token va en `DB::transaction` con `lockForUpdate` sobre su fila. Toda ruta pública nueva lleva su limitador (`throttle:...` en `AppServiceProvider`) y entra en `PUBLIC_API_ROUTES` de `RouteAuditTest`.

## Convenciones

- Textos al usuario en español; código en inglés.
- Commits convencionales en español: `feat(api): …`, `fix(web): …`.
- Las ramas `main` (producción) y `develop` (staging) solo reciben PR.

## Comandos (web/)

```bash
pnpm dev                 # http://localhost:3000 (necesita la API en :8001; su URL sale de NEXT_PUBLIC_API_URL en web/.env.local)
pnpm test                # Vitest
pnpm test src/lib/api    # una carpeta o archivo
pnpm lint && pnpm typecheck && pnpm build
pnpm format              # Prettier (en CI corre pnpm format:check)
```

## Reglas de la web

- Grupos de rutas: `(auth)` (login, contraseñas), `(app)` (cliente, protegido por `requireTenantSession` en su layout) y `(platform)/platform` (Super-administrador, `requirePlatformSession`). La protección se hace en los layouts de servidor, no en middleware/proxy.
- Las páginas de servidor que pintan datos de la sesión o del servidor llaman a `requireTenantSession()`/`requirePlatformSession()`; las que solo montan componentes cliente que consultan la API pueden apoyarse en el guard del layout + Sanctum.
- Datos: TanStack Query con `useApi()` (Axios con el token de Sanctum de la sesión). Las claves de query se agrupan por feature (`tenantKeys`). Sin Redux.
- Errores: todo rechazo es `ApiError`. Los 422 se pintan con `applyFieldErrors(error, setError, FIELDS)`; si no corresponden a ningún campo, se muestran como aviso con notistack.
- Sesión: el callback `jwt` refresca `account` contra `/auth/me` cada 5 min (`REFRESH_INTERVAL_MS`) y con `useSession().update()`; `SessionProvider` usa `refetchInterval` de 300 s (y refresca al volver a la pestaña) para que el refresco se persista en la cookie, ya que `getServerSession()` en componentes de servidor no puede reescribirla. Un 401 o un 403 `TENANT_SUSPENDED`/`USER_DISABLED` de `/auth/me` anula la sesión (sin `accessToken` ni `account`) y `SessionGuard` lleva al login; un fallo transitorio conserva la cuenta y reintenta en ~60 s. Llamar a `update()` tras guardar el perfil, crear/editar/borrar farmacias (la sesión lista las farmacias), guardar un rol que tiene el propio usuario y crear, borrar, restaurar o cambiar el estado de un centro (la sesión trae `billing.usage`; lo hacen los hooks de `features/centers/api.ts`). `session.accessToken` y `session.account` (user, tenant, roles, permissions, pharmacies, billing) son opcionales en el cliente (`data?.account?.…`); en el servidor `getSession()`/`require*Session()` devuelven `AuthenticatedSession` con ambos garantizados. Si cambia la respuesta de `/auth/login` en la API, actualizar `src/lib/api/types.ts` (`SessionData`) y `src/lib/auth/options.ts`.
- Suscripción: `account.billing` en la sesión. Toda página nueva de cliente va dentro de `(app)/(main)`; si no, se salta el bloqueo por caducidad. `/suscripcion` queda fuera del bloqueo. Un 402 `SUBSCRIPTION_REQUIRED` refresca la sesión y la ruta.
- El cálculo de precio (`features/billing/calculator.ts`) es copia exacta de `PlanCalculator` de la API: cambiar ambos a la vez.
- Listados: `useServerList` + `DataTable` (`src/components/data/`). Paginación y ordenación en servidor, `sortingOrder={['asc','desc']}` y `-created_at` por defecto; búsqueda con debounce real (300 ms) y filtros con `FilterSelect` (sus claves son los nombres de `filter[...]` de la API), que vuelven a la página 0. La query de cada feature recibe `list.params` (que forman parte de la clave) y los envía con `toListQuery()`. Solo son ordenables las columnas que admite la API (el resto con `sortable: false`). La columna principal es un `LinkCell` a la ficha (teclado); el clic en la fila queda para el ratón. Errores con `LoadError` (Reintentar). Excepción: catálogos cortos que la API no pagina (roles) usan una `Table` simple.
- Menú: `src/features/navigation/nav.ts`. Cada módulo nuevo añade su entrada a `tenantNav` con `permission`.
- Textos: siempre en `src/i18n/es.ts`.
- Organización por feature: `src/features/<feature>/{schemas,api,Componentes}.ts(x)` y páginas finas en `src/app`.
- En componentes de servidor nunca `component={Link}` de `next/link` en un componente de MUI (Next lanza un 500 al pasar una función a un componente cliente): usar `RouterLink` (`src/components/navigation/RouterLink.tsx`) o marcar el componente con `'use client'`. Las pruebas de Vitest no lo detectan; `pnpm build` tampoco.
- Páginas de cliente: todas en `src/app/(app)/(main)`; las que exigen permiso llaman a `requireTenantPermission(permiso)` (404 sin él, como la API) y leen los ids con `parseId()`.
- Documentos: `FileList` con el endpoint de la colección (`/pharmacies/{id}/files`, `/users/{id}/files`); quien la monta decide `canUpload`/`canDelete` con los permisos de la ficha dueña. La descarga pide la URL firmada (`GET /files/{id}/url`) y la abre con `openUrl()`.
- Límites del plan: un 422 `PLAN_LIMIT_REACHED` se muestra con `PlanLimitNotice` (enlace a `/suscripcion` solo con `billing.manage`). El límite de farmacias se adelanta con `pharmacyLimitReached(account)` y el de centros activos con `centerLimitReached(account)` (`billing.usage.centers` de la sesión, que la API calcula con `PlanUsage` para todo el cliente). Los centros pendientes o inactivos no ocupan plaza: «Nuevo centro» nunca se desactiva.
- Formularios: helpers de Zod en `src/lib/forms/fields.ts` (`requiredString`, `optionalString`, `requiredEmail`/`optionalEmail` con `z.email()`, `integerString`, `decimalString`) y paso al payload con `emptyToNull`/`toNumberOrNull`; `fieldError()` para rutas con puntos. Nunca `z.string().email()`.
- Errores: `ApiError.details` trae el `errors` de la respuesta tal cual (p. ej. `USER_EXISTS_INACTIVE` → `{user_id, name}`); una petición abortada es `CANCELED`, no `NETWORK_ERROR`, y no se reintenta (`shouldRetry`).
- Pruebas: datos de ejemplo en `src/test/fixtures.ts` (`makeAccount`, `makePharmacy`, `makeUser`). Los `select` de MUI se buscan por `combobox` con `^Etiqueta` (con `name`, su nombre accesible incluye el valor mostrado).
- CI (`.github/workflows/web.yml`): lint, `pnpm format:check`, typecheck, test y build.
- Centros (`src/features/centers/`): un esquema por paso en `schemas/` (`defineStep`, que valida todo el paso a la vez y no valida lo oculto) y un componente por paso en `steps/`. Cada regla condicional del anexo vive una sola vez en `schemas/visibility.ts` y la usan los pasos, los esquemas, los cuerpos (lo oculto viaja como `null` o `[]`) y el resumen. Los *slugs* que intervienen en condiciones van en `options.ts`; las etiquetas, siempre de `GET /centers/options` (`useCenterOptions`). Los pasos no consultan nada: reciben `mode` (`internal`/`public`), `options` y `pharmacyOptions`, para que la invitación pública los reutilice.
- React Compiler (lint de `react-hooks`): nada de `watch()` de `useForm` (usar `useWatch`, con `compute` si hace falta el formulario entero, o `subscribe`) ni `setState` síncrono dentro de un `useEffect` (los efectos llaman a `setValue`/`reset` de RHF o a APIs externas).
- Mapas: `LocationMap` (react-leaflet) solo se importa con `next/dynamic` y `ssr: false`; teselas de OpenStreetMap con su atribución; el geocodificado siempre por `GET /geocode`.
- Pestañas de las fichas: `TabPanel` y `tabProps(idPrefix, value)` de `src/components/navigation/TabPanel.tsx` (farmacia y centro); no copiar paneles locales.
- Técnicos del centro: la pestaña solo existe con `users.view` (sin él la API envía `technicians: []`); un técnico con `removable: false` se muestra desactivado y se reenvía (la API lo conserva). Guardar técnicos descarta las fichas de usuario en caché, y guardar un usuario con `center_ids` invalida `centerKeys.all`, porque los dos sustituyen la lista entera.
- Descargas que exigen el token (informe PDF del centro): pedir el `blob` con `useApi()` y guardarlo con `saveBlob()` (`src/features/files/download.ts`); los documentos siguen yendo por URL firmada.
- Borradores de formularios largos en `sessionStorage` (`features/centers/draft.ts`): el componente que los lee se monta solo en el cliente (`next/dynamic` con `ssr: false`) y no pisa un borrador anterior hasta que el usuario decide. Aviso de cambios sin guardar con `useUnsavedChangesGuard`.
- Páginas públicas en `src/app/(public)`: sin sesión ni redirección; llaman a la API con `publicApi`. Si llevan un token en la URL, declaran en `metadata` `referrer: 'no-referrer'` y `robots: { index: false, follow: false }`, y su ruta añade en `next.config.ts` `Referrer-Policy: no-referrer` y `X-Robots-Tag: noindex, nofollow`. La invitación de centros (`/invitacion-centro/[token]`) reutiliza el asistente de centros en modo `public` (`CenterStepFields`, `stepIssues`, `toCenterPayload(values, 'public')`, `applyCenterErrors`, `useStepFocus` y `useUnsavedChangesGuard`; el consentimiento es el campo `consentimiento` del paso 7): un cambio en los pasos o en su navegación se prueba también allí.
- Un enlace que solo se muestra una vez (invitaciones) se enseña con `InvitationLink` (aviso, campo de solo lectura y «Copiar»).
- `useStepFocus` localiza el primer control inválido con `[aria-invalid="true"]`: todo control de formulario propio debe poner `aria-invalid` en su `input` cuando tiene error.
