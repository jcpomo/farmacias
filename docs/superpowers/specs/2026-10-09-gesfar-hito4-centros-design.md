# Gesfar — Hito 4: centros

> Amplía la especificación de fase 1 (`2026-10-06-gesfar-fase1-design.md`, §4.5, §5.2 y §5.4) y la del hito 3 (`2026-10-08-gesfar-hito3-farmacias-usuarios-design.md`). Donde este documento concreta o cambia algo, manda este documento. El catálogo de campos, tipos, validación y opciones del centro vive en su anexo: `2026-10-09-gesfar-hito4-centros-campos.md`.

## 1. Objetivo

El cliente gestiona los centros (residencias, centros de día y sociosanitarios) que atienden sus farmacias:
- la ficha completa con el asistente de 7 pasos de Activadosis;
- las farmacias que atienden cada centro y los técnicos asignados;
- foto, ubicación en mapa, documentos privados e informe PDF;
- papelera con restauración;
- una invitación pública para que el propio centro rellene su ficha.

Todo respeta el aislamiento entre clientes, la visibilidad por farmacias y los límites del plan.

**Fuera de este hito:**
- **Hito 5:** la pestaña «Albaranes» del centro y la regla «no se borra un centro con albaranes activos».
- **Hito 6:** la pestaña «Incidencias» del centro y las notificaciones dentro de la aplicación.
- **Hito 7:** CAPTCHA (Turnstile) en la invitación pública.

## 2. Decisiones de este hito

| Tema | Decisión |
|---|---|
| Visibilidad del técnico (`centers.view_assigned_only`) | Ve los centros que tiene asignados en `center_user` **y** que atiende alguna farmacia que ve (o cualquiera, si tiene `pharmacies.access_all`). La restricción se suma a la visibilidad por farmacias. |
| Farmacias del centro | Todo centro tiene **al menos una** farmacia (`center_pharmacy`). Solo se enlazan farmacias que quien edita puede ver. |
| Borrar una farmacia | 409 `RESOURCE_IN_USE` si es la **única** farmacia de algún centro no borrado: «Esta farmacia atiende en exclusiva a N centros. Asígnales otra farmacia o bórralos antes.» Si no, se borra y se quita de `center_pharmacy`. |
| Plazas de «centros» del plan | Cuentan **solo los centros activos** (`status = active`) no borrados. Crear un centro activo, pasarlo a activo o restaurar uno activo exige plaza. Pendiente o inactivo no consume plaza. |
| Almacenamiento de la ficha | Tabla `centers` plana con los nombres de columna de Activadosis (en español). Multivalor en JSON con cast a array; sí/no como booleanos; valores de opción como *slugs* ASCII estables con su etiqueta en `config/gesfar/center_options.php`. |
| Validación | Las mismas reglas al crear (cuerpo completo) y al editar un paso (los campos de ese paso). Los campos ocultos por una condición se guardan como `null` (o `[]`). |
| Permisos | Sin permisos nuevos. `centers.update` cubre editar, ubicación, foto y técnicos; `centers.delete` cubre borrar, ver la papelera y restaurar; `centers.create` cubre crear e invitar. |
| Extras sobre la spec de fase 1 | Foto del centro, ubicación en mapa, papelera con restauración e invitación pública. |
| Mapa | Leaflet con teselas de OpenStreetMap. El geocodificado pasa por la API (Nominatim detrás), para cumplir su política de uso y poder cambiar de proveedor. |

## 3. API

Rutas de cliente en el grupo `tenant` con su Policy (`CenterPolicy`). Respuestas `{data}`, listados `{data, meta}` y errores `{message, code, errors?}`.

### 3.1 Modelo

- **`Center`** con `BelongsToTenant`, `SoftDeletes` y `HasFiles`. Columnas según el anexo, más:
  - `status` (`active|pending|inactive`), `latitude` y `longitude` (`decimal(10,7)`, null), `consent_at` (timestamp, null), `center_invitation_id` (null, FK a `center_invitations`), `created_by` (null, FK a `users`, `nullOnDelete`).
  - Índices: `(tenant_id, status)`, `(tenant_id, nombre_centro)`.
- **Pivotes** (sin `tenant_id`, `cascadeOnDelete` en los dos lados, `unique` en la pareja):
  - `center_pharmacy (center_id, pharmacy_id)`.
  - `center_user (center_id, user_id)`: técnicos asignados.
- **Relaciones:** `Center::pharmacies()`, `Center::technicians()`, `Pharmacy::centers()`, `User::centers()`.
- **Foto:** un `File` de categoría `avatar` (como el avatar de usuario). `FileStorage::store`, `replaceAvatar` y `deleteAvatar` aceptan `Center` además de `Pharmacy` y `User`.
- **Opciones:** `config/gesfar/center_options.php` con cada lista `slug => etiqueta` del anexo. La validación usa `Rule::in(array_keys(...))` y el informe PDF pinta las etiquetas.
- **Contador del plan:** `PlanUsage::registerCounter('centers', ...)` cuenta `Center::where('status', 'active')` (sin borrados).

### 3.2 Visibilidad

`Center::scopeVisibleTo(Builder $q, User $user)`:
1. Sin `pharmacies.access_all`: `whereHas('pharmacies', fn ($p) => $p->visibleTo($user))`.
2. Con `centers.view_assigned_only`: además `whereHas('technicians', fn ($u) => $u->whereKey($user->id))`.

`CenterPolicy`: un centro no visible responde 404 (`denyAsNotFound`); visible pero sin permiso, 403. `viewAny` exige `centers.view`.

`Center::isVisibleTo(User $user): bool` aplica el mismo scope sobre la fila (lo usan la Policy y la asignación de técnicos).

### 3.3 Centros (`/centers`)

| Ruta | Permiso | Notas |
|---|---|---|
| `GET /centers` | `centers.view` | Búsqueda `search` (nombre y ciudad, `ListQuery::like`), orden `nombre_centro|ciudad|status|created_at` (por defecto `-created_at`), filtros `filter[status]`, `filter[pharmacy]`, `filter[trashed]=only` (este último exige `centers.delete`; si no, 403). Cada fila: `id, nombre_centro, ciudad, provincia, status, plazas_autorizadas, plazas_ocupadas, avatar_url, pharmacies [{id,name}], deleted_at`. |
| `GET /centers/options` | `centers.view` | Catálogo `{lista: [{value, label}]}` de `center_options.php`. Lo usa la web para las etiquetas. |
| `POST /centers` | `centers.create` | Cuerpo completo de los 7 pasos (anexo) + `pharmacy_ids` (mín. 1, `TenantExists` + visibles). `StoreCenterRequest` compone las reglas de los 7 `CenterStepNRules`. Si `status = active`, `assertCanAdd('centers')` dentro de `DB::transaction` + `TenantLock`. Responde 201 con la ficha. |
| `GET /centers/{center}` | `view` | Ficha completa: todos los campos, `pharmacies`, `technicians [{id, name, email}]`, `avatar_url`, `latitude`, `longitude`, `created_at`, `updated_at`, `can` (`update`, `delete`, `manage_documents`, `download_report`). |
| `PUT /centers/{center}/steps/{step}` | `update` | `step` ∈ 1..7 (otro → 404). Valida y guarda solo los campos del paso. Paso 1: cambiar `status` a `active` desde otro estado exige plaza (con lock). Paso 6: `pharmacy_ids` sustituye la lista (mín. 1). Responde la ficha. |
| `DELETE /centers/{center}` | `delete` | Borrado lógico. 204. |
| `POST /centers/{center}/restore` | `restore` (= `centers.delete` + visible, resuelve con `withTrashed`) | Si `status = active`, exige plaza (con lock). Cuerpo opcional `{pharmacy_ids}`: si al centro no le queda ninguna farmacia viva (se borraron mientras estaba en la papelera), es obligatorio (mín. 1, visibles); si falta, 422 en `pharmacy_ids`: «Este centro ya no tiene farmacias. Elige al menos una para restaurarlo.» Si se envía y el centro aún tiene farmacias, se ignora. Responde la ficha. |
| `PUT /centers/{center}/location` | `update` | `{latitude, longitude}` (rangos −90..90 / −180..180) o ambos `null` para quitarla. |
| `POST /centers/{center}/avatar` · `DELETE …/avatar` | `update` | Imagen jpeg/png/webp, máx. 2 MB (validación por contenido). |
| `PUT /centers/{center}/technicians` | `update` | `{user_ids: []}` sustituye la lista. Ver §3.4. |
| `GET /centers/{center}/files` · `POST …/files` | `view` · `manageDocuments` | Igual que farmacias (`HandlesOwnerDocuments`). `FilePolicy` delega en `CenterPolicy` (`ownerAbility`). |
| `GET /centers/{center}/report` | `downloadReport` | PDF (barryvdh/laravel-dompdf, A4 vertical), `informe-centro-{slug}-{Y-m-d}.pdf`. Secciones: los 7 pasos con etiquetas (sí/no reales), farmacias y técnicos vinculados (estos dos solo si quien descarga puede ver farmacias/usuarios). |
| `GET /pharmacies/{pharmacy}/centers` | `view` de la farmacia + `centers.view` | Centros visibles que atiende esa farmacia, paginado como `GET /centers`. |
| `GET /geocode?q=` | `centers.update` | Ver §3.6. |

### 3.4 Técnicos (`center_user`)

- Se asignan en `PUT /centers/{id}/technicians` y desde usuarios (`center_ids` en `POST/PUT /users`, que sustituye la lista).
- Cada usuario debe existir en el cliente (`TenantExists`), ser visible para quien asigna (`User::visibleTo`) y pasar `RoleCeiling` (quien asigna puede gestionar a ese usuario). Si no, 422 en `user_ids.N` / 403 según el caso del hito 3.
- Cada pareja debe cumplir que el centro es visible para el técnico (`Center::isVisibleTo($tecnico)` ignorando la condición de `center_user` que se está escribiendo). Si no: 422 en `user_ids.N` (o `center_ids.N`): «Ninguna farmacia de {nombre} atiende este centro.»
- `center_ids` desde usuarios: cada centro `TenantExists` + visible para quien asigna.
- Borrar un usuario (`UserService::delete`) vacía sus `center_user`.
- Quitar una farmacia a un usuario o a un centro **no** borra `center_user`: el centro deja de serle visible por la regla general y vuelve a serlo si se restituye.

### 3.5 Invitación pública

- **Tabla `center_invitations`** (`BelongsToTenant`): `token_hash` (SHA-256, único), `pharmacy_ids` (JSON), `email` (null), `expires_at` (creación + 14 días), `used_at`, `revoked_at`, `created_by` (FK users, `nullOnDelete`), `center_id` (null, FK centers, `nullOnDelete`), timestamps.
- **Estado derivado:** `revoked` si `revoked_at`; `used` si `used_at`; `expired` si `expires_at < now`; si no, `pending`.
- **Rutas de cliente** (`centers.create`, `CenterInvitationPolicy`; visibles las invitaciones cuyo creador es visible o con `pharmacies.access_all`):
  - `GET /center-invitations` (filtro `filter[status]`, orden `-created_at`).
  - `POST /center-invitations` `{pharmacy_ids (mín. 1, visibles), email?}` → 201 con la invitación y `url` (`{FRONTEND_URL}/invitacion-centro/{token}`), que solo se devuelve aquí. Si hay email, `CenterInvitationMail` en cola (con `SetTenantContext`). Limitador: 20/hora por cliente.
  - `DELETE /center-invitations/{id}` revoca (204). Una usada no se puede revocar (422).
  - `POST /center-invitations/{id}/resend` genera token nuevo y nueva caducidad, devuelve `url` y reenvía el email si lo hay. Solo en `pending` o `expired`.
- **Rutas públicas** (sin sesión, `throttle:center-invitation`: 30/min por IP):
  - `GET /public/center-invitations/{token}` → `{tenant_name, pharmacies: [{name, city}], expires_at, options}`.
  - `POST /public/center-invitations/{token}` → cuerpo de los 7 pasos **sin** `status`, `pharmacy_ids`, foto ni documentos; `consentimiento` obligatorio (`accepted`). Crea el centro con `status = pending`, las farmacias de la invitación que sigan vivas (si no queda ninguna → 410), `consent_at = now`, `center_invitation_id`. Todo en `DB::transaction` con `lockForUpdate` sobre la invitación; marca `used_at` y `center_id`. Envía `CenterInvitationCompletedMail` al creador (si sigue activo). 201 `{data: {nombre_centro}}`.
  - La resolución del token busca por hash sin scope de cliente y luego ejecuta en `TenantContext::runAs($tenant)`.
- **Errores:** token inexistente o revocado → 404 `NOT_FOUND`; caducado o usado → 410 `INVITATION_EXPIRED` («Esta invitación ya no es válida. Pide a la farmacia un enlace nuevo.»); cliente sin suscripción vigente o suspendido → 404.

### 3.6 Geocodificado

- `GET /geocode?q=` (mín. 3 caracteres) devuelve hasta 5 resultados `{label, latitude, longitude}`.
- `App\Contracts\Geocoder` con `NominatimGeocoder` (User-Agent `Gesfar/1.0 (+{APP_URL})`, `countrycodes=es`, `accept-language=es`, timeout 5 s) y `FakeGeocoder` enlazado en `TestCase`.
- Caché 30 días por consulta normalizada. Limitador global 1 petición/segundo hacia Nominatim (`RateLimiter` con clave fija) y `throttle:30,1` por usuario. Si el proveedor falla o el limitador corta: 503 `GEOCODER_UNAVAILABLE` («No se ha podido buscar la dirección. Coloca el punto en el mapa.»).
- `config('gesfar.geocoder.url')` permite apuntar a otra instancia de Nominatim.

### 3.7 Purga y cambios en lo existente

- `CentersPurger` (antes de `CoreTenantPurger`): borra `center_user`, `center_pharmacy`, `center_invitations` y `centers` (con borrados), y registra los ficheros para `TenantFilesPurger`. Pasa `PurgeTenantsTest`.
- `PharmacyService::delete`: comprobación de exclusividad (§2) dentro del lock existente.
- `RouteAuditTest`: las rutas públicas de invitación se añaden a la lista de rutas públicas permitidas.

### 3.8 Códigos de error nuevos

| Código | HTTP | Cuándo |
|---|---|---|
| `INVITATION_EXPIRED` | 410 | Invitación caducada o usada. |
| `GEOCODER_UNAVAILABLE` | 503 | Falla el proveedor de geocodificado o se supera su límite. |

Se reutilizan `RESOURCE_IN_USE`, `PLAN_LIMIT_REACHED`, `VALIDATION_FAILED`, `FORBIDDEN` y `NOT_FOUND`.

## 4. Web

- **Menú:** «Centros» (`centers.view`) tras «Farmacias».
- **Opciones:** `useCenterOptions()` consulta `GET /centers/options` (`staleTime: Infinity`). Los esquemas Zod usan constantes con los *slugs* que intervienen en condiciones (`features/centers/options.ts`).
- **Listado `/centros`:** `useServerList` + `DataTable`. Columnas: Centro (foto + `LinkCell`), Ciudad, Farmacias, Plazas (ocupadas/autorizadas), Estado (chip). Búsqueda; filtros Estado y Farmacia; con `centers.delete`, interruptor «Ver eliminados» (`filter[trashed]=only`) con acción «Restaurar» por fila (si la API pide `pharmacy_ids`, abre un diálogo para elegir farmacias y reintenta). Botones «Nuevo centro» (`centers.create`) e «Invitar centro» (`centers.create`).
- **Asistente `/centros/nuevo`:** `Stepper` de MUI con los 7 pasos; un componente y un esquema Zod por paso (`features/centers/steps/`, `schemas/`) con las reglas condicionales del anexo. «Continuar» valida el paso; «Atrás» no pierde datos. El último paso hace un único `POST`; un 422 lleva al primer paso con error y lo pinta. Borrador en `sessionStorage` (se borra al crear) y aviso de cambios sin guardar al salir. El estado empieza en «Activo», salvo que `centerLimitReached(account)` lo ponga en «Pendiente» con `PlanLimitNotice`. Paso 6: selector múltiple de farmacias visibles (preseleccionada si solo hay una).
- **Edición `/centros/[id]/editar?paso=N`:** el mismo asistente, con navegación libre entre pasos y «Guardar paso» (`PUT /steps/{n}`). Aviso si se cambia de paso con cambios sin guardar.
- **Ficha `/centros/[id]`:**
  - Cabecera: foto (cambiar/quitar con `centers.update`), nombre, chip de estado, ocupación, botones Editar, Descargar informe y Eliminar (con confirmación).
  - Pestañas: **Resumen** (7 secciones en lectura con `DetailItem` y enlace «Editar» a cada paso; tarjeta **Ubicación**), **Farmacias** (lista con enlaces), **Técnicos** (lista; «Asignar técnicos» abre un diálogo con los usuarios visibles cuyo rol tiene `centers.view_assigned_only`; los 422 por técnico se muestran junto a su nombre), **Documentos** (`FileList` con `/centers/{id}/files`).
- **Mapa:** `react-leaflet` cargado con `dynamic(..., { ssr: false })`, teselas OSM con atribución. Marcador con clic o arrastre; «Buscar dirección» llama a `/geocode` con la dirección del paso 1 (editable) y muestra los resultados; «Guardar ubicación» y «Quitar». Sin `centers.update`, solo lectura. Sin ubicación: mensaje y botón para añadirla.
- **Invitaciones:** diálogo «Invitar centro» (farmacias, email opcional) que muestra la URL con botón «Copiar» y aviso de que solo se ve una vez; página `/centros/invitaciones` con listado (estado, farmacias, email, caducidad, centro creado con enlace) y acciones Revocar y Reenviar (esta muestra la URL nueva).
- **Página pública `/invitacion-centro/[token]`** en el grupo `(public)`: cabecera con el cliente y las farmacias; los 7 pasos reutilizando los componentes del asistente sin estado ni farmacias; consentimiento RGPD obligatorio en el paso 7; pantalla final de agradecimiento. Estados de error (410 y 404) con mensaje propio. Las opciones vienen en la respuesta del `GET`.
- **Integraciones:** pestaña «Centros» en la ficha de farmacia (`GET /pharmacies/{id}/centers`); campo «Centros asignados» en el formulario de usuario cuando el rol elegido tiene `centers.view_assigned_only`; el 409 al borrar una farmacia muestra el mensaje de la API.
- **Textos:** todos en `es.ts`; las etiquetas de opciones vienen de la API.

## 5. Pruebas

- **API:**
  - aislamiento (`assertTenantIsolation`) en centros, archivos de centro, técnicos, invitaciones y `GET /pharmacies/{id}/centers`;
  - visibilidad: farmacéutico de A no ve centros solo de B; técnico ve solo sus asignados atendidos por sus farmacias; titular ve todo;
  - validación por paso: cada regla condicional del anexo (oculto → `null`), opciones fuera de catálogo, `horario` con `fin > inicio`, y que crear y editar comparten reglas;
  - plan: crear activo al límite (422), crear pendiente al límite (201), pasar a activo al límite (422), restaurar activo al límite (422);
  - papelera: listar borrados sin `centers.delete` (403), restaurar con farmacias vivas, restaurar sin farmacias vivas con y sin `pharmacy_ids`;
  - farmacias: centro sin farmacias (422), farmacia no visible (422), borrar farmacia exclusiva (409) y no exclusiva (204 y pivote limpio);
  - técnicos: técnico no visible, `RoleCeiling`, centro no visible para el técnico, borrado de usuario limpia `center_user`;
  - invitación: token de otro cliente, reutilización, dos envíos simultáneos, caducada, revocada, farmacias forzadas por la invitación, cliente suspendido, consentimiento obligatorio, limitadores;
  - geocoder con `FakeGeocoder` (caché, fallo → 503);
  - informe PDF: 200 con `application/pdf`, sí/no correctos (prueba sobre el HTML de la vista);
  - purgador y auditoría de rutas.
- **Web:** esquemas de los 7 pasos (condicionales), navegación y envío del asistente, edición por pasos, ficha según permisos, diálogo de técnicos, mapa (con Leaflet simulado), invitaciones y página pública, aviso de límite. Al final, prueba en el navegador del flujo completo.

## 6. Planes

- **4A, API:** modelo y migraciones (con el anexo); visibilidad y Policy; CRUD por pasos y límites; farmacias del centro y regla de borrado de farmacias; técnicos (centro y usuarios); archivos y foto; papelera; ubicación y geocoder; informe PDF; purgador.
- **4B, web:** opciones y esquemas; asistente; listado y papelera; ficha y pestañas; mapa; integraciones con farmacias y usuarios.
- **4C, invitación pública (API + web).**

Los tres planes van en la rama `feature/hito4-centros` y se fusionan juntos.
