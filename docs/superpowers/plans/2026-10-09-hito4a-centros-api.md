# Hito 4A: Plan de implementación de centros en la API

> **Para agentes que ejecuten este plan:** usad obligatoriamente la sub-skill superpowers:subagent-driven-development (recomendada) o superpowers:executing-plans para ir tarea por tarea. Los pasos usan casillas (`- [ ]`) para el seguimiento.

**Objetivo:** que la API de Gesfar permita al cliente gestionar sus centros (residencias, centros de día y sociosanitarios):
- la ficha completa de los 7 pasos de Activadosis, con alta de una vez y edición paso a paso;
- las farmacias que atienden cada centro y los técnicos asignados;
- foto, ubicación (con geocodificado), documentos privados e informe PDF;
- papelera con restauración.

Todo respeta el aislamiento entre clientes, la visibilidad por farmacias y los límites del plan. La invitación pública (§3.5 de la especificación) es el plan 4C; este plan solo deja preparadas las columnas `consentimiento`, `consent_at` y `center_invitation_id`.

**Arquitectura:**
- Patrón del proyecto: Controller fino → FormRequest → Policy → Service → Model → Resource. Toda ruta de cliente lleva `->can(...)`.
- El catálogo de campos del anexo vive en código en tres sitios, y solo en ellos: `App\Support\Centers\CenterFields` (columnas por paso y tipos), `config/gesfar/center_options.php` (listas `slug => etiqueta`, leídas con `CenterOptions`) y las 7 clases `CenterStepNRules` (validación y normalización de cada paso).
- Alta y edición de un paso usan **las mismas** clases de reglas: `CenterRules::forCreate($cuerpo)` las compone todas; `CenterRules::forStep($paso, $centro, $cuerpo)` usa solo las del paso, con los valores guardados de los demás pasos para las condiciones que cruzan pasos.
- Un campo oculto por su condición lleva la regla `exclude` (no se valida lo que envíe el cliente) y `normalize()` lo guarda como `null` (escalar) o `[]` (lista).
- La visibilidad de centros parte de la de farmacias: `Center::visibleTo($user)` e `isVisibleTo($user)`. Lo no visible responde 404.
- Las plazas de «centros» cuentan solo los activos. Crear, activar o restaurar un centro activo se hace en `DB::transaction` con `TenantLock`.
- El geocodificado pasa por el contrato `App\Contracts\Geocoder` (Nominatim en producción, `FakeGeocoder` en las pruebas), con caché y limitador.

**Stack técnico:** Laravel 12, PHP 8.4, Sanctum, Spatie Permission (teams), barryvdh/laravel-dompdf (nuevo), Pest, Pint y Larastan nivel 6.

**Especificación:** `docs/superpowers/specs/2026-10-09-gesfar-hito4-centros-design.md` (§3 salvo §3.5, la parte de API de §5 y §6 «4A») y su anexo `docs/superpowers/specs/2026-10-09-gesfar-hito4-centros-campos.md`, fuente única de columnas, validación y opciones. La web (4B) y la invitación pública (4C) se planifican aparte y consumen el contrato de la sección «Contrato de la API para los planes 4B y 4C».

## Restricciones globales

- Se mantienen todas las reglas de CLAUDE.md:
  - `declare(strict_types=1)` en todos los archivos PHP nuevos;
  - `tenant_id` nunca en `$fillable`;
  - errores con `ApiException`;
  - listados con `ListQuery` (`stringParam`, `filter`, `like` y `applySort`);
  - ids de cliente en FormRequest con `new TenantExists(Modelo::class)`;
  - pruebas de aislamiento en cada módulo (`assertTenantIsolation`);
  - commits convencionales en español con el trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Todas las rutas nuevas van dentro de `Route::middleware(['auth:sanctum', 'tenant'])` y llevan `->can(...)`. No hay rutas públicas nuevas en este plan.
- **Sin permisos nuevos.** `centers.update` cubre editar, ubicación, foto, técnicos y geocodificado; `centers.delete` cubre borrar, ver la papelera y restaurar; `centers.manage_documents` cubre subir y borrar documentos; `centers.download_report` el informe.
- Visibilidad de centros:
  - sin `pharmacies.access_all`, solo los centros que atiende alguna farmacia visible (viva);
  - con `centers.view_assigned_only`, además, solo los asignados en `center_user`. **El Titular queda fuera de esta restricción** (su rol tiene todos los permisos, también las restricciones, y la especificación pide que vea todo);
  - lo no visible responde 404; visible sin permiso, 403.
- Al sustituir una lista de otra persona (farmacias del centro en el paso 6, técnicos del centro, centros de un usuario), quien no ve todo **conserva** lo que no ve, como las farmacias de un usuario en el hito 3.
- Plazas de «centros»: cuentan solo los centros `status = active` no borrados.
- Los valores de opción se guardan como *slugs* ASCII; las etiquetas salen de `config/gesfar/center_options.php`. Los sí/no son booleanos nullable (`null` = sin responder u oculto).
- Códigos de error nuevos: `GEOCODER_UNAVAILABLE` (503). `INVITATION_EXPIRED` lo añade el plan 4C. Se reutilizan `RESOURCE_IN_USE` (409), `PLAN_LIMIT_REACHED` (422), `VALIDATION_FAILED` (422), `FORBIDDEN` (403), `NOT_FOUND` (404) y `TOO_MANY_REQUESTS` (429).
- Un `DELETE` correcto responde **204 sin cuerpo** (también `DELETE /centers/{id}/avatar`). Un alta responde 201 con `{data}`.
- Pest no admite dos funciones globales con el mismo nombre: cada archivo de prueba nuevo usa helpers con nombres propios. Solo se comparten los de `tests/Pest.php` y `tests/Support/*`.
- Todos los comandos se ejecutan desde `api/`, salvo que se indique otra cosa.

## Puntos de atención en la revisión

1. **El Titular tiene `centers.view_assigned_only`** (su rol lleva todos los permisos). Si el scope no lo excluye, el Titular dejaría de ver los centros que no tiene asignados. Lo prueba la tarea 2.
2. **Campos ocultos con valores antiguos o basura.** Un campo oculto por su condición no se valida (`exclude`) y se guarda `null`/`[]` aunque el cliente lo envíe. Lo prueban las tareas 3 y 4.
3. **Reglas que cruzan pasos al editar un paso suelto.** Reducir `numero_plantas` (paso 3) no puede dejar `ubicacion_farmacia` (paso 6) en una planta que ya no existe, y el paso 6 valida sus plantas con el `numero_plantas` guardado. Lo prueba la tarea 4.
4. **Quien no ve todo no borra lo que no ve.** El paso 6, `PUT /centers/{id}/technicians` y `center_ids` de usuarios conservan las farmacias, técnicos y centros fuera del alcance de quien guarda. Lo prueban las tareas 4 y 7.
5. **Borrar una farmacia exclusiva.** Solo cuentan los centros **no borrados** cuya **única farmacia viva** es esa; un centro en la papelera no bloquea, pero pierde la farmacia y al restaurarlo pide `pharmacy_ids`. Lo prueban las tareas 5 y 6.
6. **Técnicos y techo de privilegios.** `RoleCeiling` deja de contar las restricciones `*_assigned_only` (tenerlas resta alcance, no lo suma): si no, un Farmacéutico (sin `centers.view_assigned_only`) no podría asignar nunca a un Técnico. Lo prueba la tarea 7.
7. **Geocodificado.** Un fallo del proveedor no se guarda en caché; el limitador global corta a 1 petición por segundo hacia Nominatim. Lo prueba la tarea 9.
8. **Documentos de un centro borrado.** `GET /files/{id}/url` responde 404. Lo prueba la tarea 8.

## Mapa de archivos

| Archivo | Responsabilidad | Tarea |
|---|---|---|
| `database/migrations/2026_10_09_000000_create_centers_tables.php` | Tablas `centers`, `center_pharmacy` y `center_user` | 1 |
| `config/gesfar/center_options.php` | Listas de opciones del anexo (`slug => etiqueta`) | 1 |
| `app/Support/Centers/CenterFields.php`, `CenterOptions.php`, `CenterFloors.php` | Columnas por paso y tipos, lectura de opciones, plantas válidas | 1 |
| `app/Models/Center.php`, `database/factories/CenterFactory.php` | Modelo, relaciones, visibilidad y ficha completa de ejemplo | 1, 2 |
| `app/Policies/CenterPolicy.php` | 404 / 403 sobre centros | 2 |
| `app/Rules/VisibleTo.php` | Id visible para quien guarda (farmacias, usuarios, centros) | 3 |
| `app/Http/Requests/Centers/Steps/CenterStep{1..7}Rules.php`, `CenterStepRules.php`, `app/Http/Requests/Centers/CenterRules.php` | Reglas y normalización de los 7 pasos | 3 |
| `app/Http/Requests/Centers/StoreCenterRequest.php`, `UpdateCenterStepRequest.php`, `RestoreCenterRequest.php` | Alta, edición de un paso y restauración | 4, 5 |
| `app/Services/Centers/CenterService.php` | Alta, pasos, borrado, restauración y ubicación con plazas del plan | 4, 5, 9 |
| `app/Http/Resources/CenterResource.php`, `CenterListResource.php` | Ficha y fila de listado | 4, 5 |
| `app/Http/Controllers/Centers/CenterController.php`, `CenterOptionsController.php` | Rutas `/centers` y `/pharmacies/{id}/centers` | 4, 5, 6 |
| `app/Services/Pharmacies/PharmacyService.php` | Farmacia exclusiva de algún centro → 409 | 6 |
| `app/Services/Centers/TechnicianAssignments.php`, `app/Http/Controllers/Centers/CenterTechnicianController.php`, `app/Http/Requests/Centers/UpdateCenterTechniciansRequest.php` | Técnicos del centro y centros de un usuario | 7 |
| `app/Services/Auth/SessionPayload.php` | `billing.usage` en la sesión (límite de centros en la web) | 4 |
| `app/Support/Permissions/RoleCeiling.php`, `app/Policies/UserPolicy.php`, `app/Services/Users/UserService.php`, `app/Http/Requests/Users/SaveUserRequest.php`, `app/Http/Resources/UserResource.php`, `app/Http/Resources/RoleResource.php`, `app/Http/Controllers/UserController.php` | Techo sin restricciones, `center_ids`, limpieza al borrar, `Role.centers_assigned_only` y `filter[centers_assigned_only]` | 7 |
| `app/Services/Files/FileStorage.php`, `app/Policies/FilePolicy.php`, `app/Http/Controllers/Files/*`, `app/Http/Controllers/Centers/CenterAvatarController.php` | Documentos y foto del centro | 8 |
| `app/Contracts/Geocoder.php`, `app/Services/Geocoding/*`, `app/Http/Controllers/GeocodeController.php`, `app/Http/Controllers/Centers/CenterLocationController.php`, `config/gesfar/geocoder.php`, `tests/Support/FakeGeocoder.php` | Ubicación y geocodificado | 9 |
| `app/Services/Centers/CenterReport.php`, `resources/views/reports/center.blade.php`, `app/Http/Controllers/Centers/CenterReportController.php`, `config/cors.php` | Informe PDF y `Content-Disposition` expuesta por CORS | 10 |
| `app/Services/Purge/CentersPurger.php` | Purga de centros | 11 |

## Contrato de la API para los planes 4B y 4C

Todas las rutas cuelgan de `/api`, exigen `Authorization: Bearer {token}` y usan el grupo `tenant`. Por tanto, también pueden responder 401 `UNAUTHENTICATED`, 402 `SUBSCRIPTION_REQUIRED`, 403 `TENANT_SUSPENDED` y 403 `USER_DISABLED`. Un 422 de validación tiene la forma `{message: 'Los datos enviados no son válidos.', code: 'VALIDATION_FAILED', errors: {campo: string[]}}`; los campos anidados usan puntos (`horario.lunes.fin`, `medicos.0.nombre`, `pharmacy_ids.0`).

| Método y ruta | Autorización | Entrada | Respuesta correcta | Errores propios |
|---|---|---|---|---|
| `GET /centers` | `centers.view` | `search` (nombre y ciudad), `sort` (`nombre_centro`, `ciudad`, `status`, `created_at`; `-` delante para descendente; por defecto `-created_at`), `filter[status]` (`active`/`pending`/`inactive`), `filter[pharmacy]` (id; solo farmacias visibles), `filter[trashed]=only`, `page`, `per_page` | 200 `{data: CenterListItem[], meta}` | 403; 403 `FORBIDDEN` «No tienes permiso para ver los centros eliminados.» si `filter[trashed]=only` sin `centers.delete` |
| `GET /centers/options` | `centers.view` | — | 200 `{data: CenterOptions}` | 403 |
| `POST /centers` | `centers.create` | `CenterInput` + `pharmacy_ids` (JSON) | 201 `{data: Center}` | 403, 422 `VALIDATION_FAILED`, 422 `PLAN_LIMIT_REACHED` (solo si `status = active`) |
| `GET /centers/{id}` | `centers.view` y visible | — | 200 `{data: Center}` | 403, 404 |
| `PUT /centers/{id}/steps/{n}` | `centers.update` y visible | campos del paso `n` (1–7; otro valor → 404); en el paso 6, además `pharmacy_ids` | 200 `{data: Center}` | 403, 404, 422, 422 `PLAN_LIMIT_REACHED` (paso 1, pasar a `active`) |
| `DELETE /centers/{id}` | `centers.delete` y visible | — | 204 | 403, 404 |
| `POST /centers/{id}/restore` | `centers.delete` y visible (también si está en la papelera) | `{pharmacy_ids?: number[]}` | 200 `{data: Center}` | 403, 404, 422 en `pharmacy_ids` «Este centro ya no tiene farmacias. Elige al menos una para restaurarlo.», 422 `PLAN_LIMIT_REACHED` (si es `active`) |
| `PUT /centers/{id}/location` | `centers.update` y visible | `{latitude: number \| null, longitude: number \| null}` (los dos presentes; los dos `null` quitan la ubicación) | 200 `{data: Center}` | 403, 404, 422 (`errors.latitude`, `errors.longitude`) |
| `POST /centers/{id}/avatar` | `centers.update` y visible | multipart, campo `avatar` (JPG, PNG o WEBP, máx. 2 MB) | 200 `{data: Center}` | 403, 404, 422 `errors.avatar`: «El avatar debe ser una imagen JPG, PNG o WEBP.» / «La imagen no puede superar los 2 MB.» |
| `DELETE /centers/{id}/avatar` | `centers.update` y visible | — | 204 | 403, 404 |
| `PUT /centers/{id}/technicians` | `centers.update` y visible | `{user_ids: number[]}` (sustituye la lista; `[]` la vacía) | 200 `{data: Center}` | 403, 403 `FORBIDDEN` (techo, ver abajo), 404, 422 en `user_ids.N` |
| `GET /centers/{id}/files` | ver el centro | — | 200 `{data: FileItem[]}` (más reciente primero, sin paginar) | 403, 404 |
| `POST /centers/{id}/files` | `centers.manage_documents` y visible | multipart, campo `file` | 201 `{data: FileItem}` | 403, 404, 422 (`errors.file`) |
| `GET /files/{id}/url` | documento o foto de un centro: ver el centro | — | 200 `{data: {url, expires_at}}` | 403, 404 |
| `DELETE /files/{id}` | documento de un centro: `centers.manage_documents` y visible. La foto del centro solo se borra con `DELETE /centers/{id}/avatar` (aquí 403) | — | 204 | 403, 404 |
| `GET /centers/{id}/report` | `centers.download_report` y visible | — | 200 `application/pdf`, `Content-Disposition: attachment; filename="informe-centro-{slug}-{Y-m-d}.pdf"`; CORS expone la cabecera (`exposed_headers: ['Content-Disposition']` en `config/cors.php`) para que la web lea el nombre | 403, 404 |
| `GET /pharmacies/{id}/centers` | ver la farmacia (`pharmacies.view` y visible) y `centers.view` | los mismos parámetros que `GET /centers` salvo `filter[pharmacy]` | 200 `{data: CenterListItem[], meta}` (centros visibles que atiende esa farmacia) | 403, 404 |
| `GET /geocode?q=` | `centers.update` | `q` (texto, 3–200 caracteres) | 200 `{data: GeocodeResult[]}` (hasta 5) | 403, 422 (`errors.q`), 429 `TOO_MANY_REQUESTS` (más de 30 por minuto y usuario), 503 `GEOCODER_UNAVAILABLE` «No se ha podido buscar la dirección. Coloca el punto en el mapa.» |
| `DELETE /pharmacies/{id}` (cambia) | como en el hito 3 | — | 204 | además: 409 `RESOURCE_IN_USE` «Esta farmacia atiende en exclusiva a 1 centro. Asígnale otra farmacia o bórralo antes.» / «Esta farmacia atiende en exclusiva a {N} centros. Asígnales otra farmacia o bórralos antes.» |
| `POST /users`, `PUT /users/{id}` (cambia) | como en el hito 3 | además `center_ids?: number[]` (si se envía, sustituye los centros asignados; si no, no cambian; los que quien edita no ve se conservan) | `User` con `centers` | además 422 en `center_ids.N` |
| `GET /users` (cambia) | como en el hito 3 | además `filter[centers_assigned_only]=true`: solo usuarios cuyo rol tiene `centers.view_assigned_only`, salvo el Titular (candidatos a técnico) | 200 `{data: User[], meta}` (cada `User` con `centers`) | — |
| `GET /roles` (cambia) | como en el hito 3 | — | cada `Role` gana `centers_assigned_only: boolean` (tiene `centers.view_assigned_only` y no es el Titular), también sin `roles.manage` | — |
| `POST /auth/login`, `GET /auth/me` (cambia) | como en el hito 1 | — | `billing` gana `usage: {pharmacies: number, centers: number, users: number}` (mismo `PlanUsage` que `GET /billing`; `centers` = activos de todo el cliente). `billing` sigue siendo `null` para el Super-administrador | — |

Mensajes propios de validación (texto exacto en `errors`):

| Campo | Mensaje |
|---|---|
| `numero_plantas` (al editar el paso 3) | «Quita antes esa planta de la ubicación de la farmacia.» |
| `camas_por_planta` | «Indica las camas de cada planta del centro, de la planta baja a la última.» |
| `horario` | «El horario solo admite días de la semana.» |
| `horario.{dia}.fin` | «La hora de fin debe ser posterior a la de inicio.» |
| `pharmacy_ids` (restaurar) | «Este centro ya no tiene farmacias. Elige al menos una para restaurarlo.» |
| `user_ids.N` / `center_ids.N` | «Ninguna farmacia de {nombre y apellidos del técnico} atiende este centro.» |
| `pharmacy_ids.N`, `user_ids.N`, `center_ids.N` (id de otro cliente o no visible para quien guarda) | el `validation.exists` de Laravel en español («El campo … seleccionado no existe.») |

Los 422 de asignación (`user_ids.N` en `PUT /centers/{id}/technicians`, `center_ids.N` en `POST/PUT /users`) se devuelven todos a la vez, uno por posición. Reenviar un centro ya asignado no se revalida: quitar una farmacia no borra la asignación; solo se exige que atienda los centros nuevos.

Techo de privilegios en `PUT /centers/{id}/technicians` (403 `FORBIDDEN`, con el `message` exacto): «Solo un Titular puede gestionar a otro Titular.» y «No puedes gestionar a un usuario con permisos que tú no tienes.». Las restricciones `*_assigned_only` no cuentan para el techo.

Plazas del plan (422 `PLAN_LIMIT_REACHED`): «Has alcanzado el máximo de centros de tu plan. Amplía tu plan en Mi suscripción.»

Formas JSON (fechas en ISO 8601):

```ts
type CenterStatus = 'active' | 'pending' | 'inactive';
type Contact = { nombre: string; telefono: string; email: string };
type StaffRow = { nombre: string; telefono: string | null; email: string | null };
type TimeSlot = { inicio: string; fin: string }; // "HH:MM" 24 h; fin > inicio

// Los 7 pasos. Elección única = slug; múltiple = slugs sin repetir; Sí/No = boolean (null = sin responder u oculto).
// Las listas ocultas por su condición llegan como []; los escalares ocultos, como null.
type CenterSteps = {
  // Paso 1 (CenterFields::STEP_1)
  nombre_centro: string; status: CenterStatus;
  direccion: string | null; ciudad: string | null; provincia: string | null; zip: string | null; pais: string | null;
  tipos_centro: string[]; gestion: string | null; titularidad: string | null;
  plazas_autorizadas: number | null; media_ocupacion: number | null; plazas_ocupadas: number | null;
  actividad_sanitaria: boolean | null; deposito_medicamentos: boolean | null; servicio_farmacia: boolean | null;
  // Paso 2 (STEP_2)
  tipologia: string[]; tipologia_especificar: string | null;
  // Paso 3 (STEP_3). camas_por_planta: claves planta_baja … planta_{numero_plantas}, en ese orden.
  numero_plantas: number | null; camas_por_planta: Record<string, number> | null;
  numero_comedores: number | null; ubicacion_comedores: string[];
  // Paso 4 (STEP_4)
  director: Contact | null; supervisor: Contact | null; miembros_equipo_profesional: string[];
  cantidad_medicos: number | null; medicos: StaffRow[];
  cantidad_enfermeros: number | null; enfermeros: StaffRow[];
  cantidad_fisioterapeutas: number | null; fisioterapeutas: StaffRow[];
  cantidad_terapeutas: number | null; terapeutas: StaffRow[];
  cantidad_trabajadores_sociales: number | null; trabajadores_sociales: StaffRow[];
  cantidad_dietistas: number | null; dietistas: StaffRow[];
  cantidad_otros: number | null; otros: StaffRow[];
  otros_profesionales_descripcion: string | null;
  miembros_equipo: string[]; otros_miembros: string | null;
  periodicidad_reuniones: string | null; periodicidad_otras: string | null; dias_semana: string[];
  // Paso 5 (STEP_5). horario: claves de dias_semana, en el orden lunes … domingo.
  horario: Record<string, TimeSlot> | null;
  sistema_informatico_recetas: boolean | null; recetas_centro_salud: boolean | null;
  nombre_centro_salud: string | null; nivel_coordinacion: string | null;
  // Paso 6 (STEP_6; las farmacias van aparte en pharmacy_ids / pharmacies)
  tiene_espacio_farmacia: boolean | null; ubicacion_farmacia: string[]; superficie_farmacia: number | null;
  acceso_sanitario: boolean | null; senalizado: boolean | null;
  nevera: boolean | null; estanterias: boolean | null; armario_estupefacientes: boolean | null; libro_estupefacientes: boolean | null;
  termometro_ambiente: boolean | null; termometro_nevera: boolean | null; mesa_preparacion: boolean | null;
  ordenador: boolean | null; carros_medicacion: boolean | null;
  custodia: string[]; sistema_distribucion: string[]; otro_almacen: boolean | null; donde_otro_almacen: string | null;
  // Paso 7 (STEP_7)
  periodicidad_solicitud: string | null; cada_cuantos_dias: number | null; urgencia_medicacion: boolean | null;
  nombre_responsable_pedidos: string | null; cargo_responsable_pedidos: string | null;
  facturacion_prestacion: string | null; solicitud_oficina: string | null; especificar_solicitud: string | null;
  entrega_medicamentos: string | null; cuantos_dias_entrega: number | null;
  control_medicacion: string[]; especificar_control_medicacion: string | null;
  almacenamiento: string | null; descripcion_almacenamiento: string | null;
  distribucion_descripcion: string | null; distribucion_sistema_correcto: boolean | null; medicamentos_identificados: boolean | null;
  medicacion_prepara: string | null; dias_especificar: string[]; quien_prepara: string | null; revision_medicacion: string | null;
  sistemas_liquidas: boolean | null; admin_realiza: string[];
  registro_admin: boolean | null; especificar_registro_admin: string | null; especificar_registro_admin_valor: string | null;
  info_registro_admin: string[];
  auto_admin: boolean | null; especificar_auto_admin: string | null; especificar_auto_admin_valor: string | null;
  destruccion_medicacion: string | null; procedimiento: string | null; tiempo_meses: number | null; doc_archivo: string[];
  consentimiento: boolean;
};

type Center = CenterSteps & {
  id: number;
  consent_at: string | null;                 // lo rellena el flujo público (4C)
  latitude: number | null; longitude: number | null;
  avatar_url: string | null;                 // URL firmada, caduca a los 5 minutos
  pharmacies: { id: number; name: string }[];                 // solo las que ve quien consulta, por nombre
  technicians: { id: number; name: string; email: string; removable: boolean }[]; // [] sin users.view; si no, solo los que ve quien consulta; name = nombre y apellidos; removable = quien consulta puede quitarlo (si es false, PUT /centers/{id}/technicians lo conserva)
  created_at: string; updated_at: string; deleted_at: string | null;
  can: { update: boolean; delete: boolean; manage_documents: boolean; download_report: boolean };
};

type CenterListItem = {
  id: number; nombre_centro: string; ciudad: string | null; provincia: string | null; status: CenterStatus;
  plazas_autorizadas: number | null; plazas_ocupadas: number | null; avatar_url: string | null;
  pharmacies: { id: number; name: string }[]; // solo las visibles, por nombre
  deleted_at: string | null;
};

// POST /centers: CenterSteps (los campos ocultos pueden omitirse o ir a null) + pharmacy_ids (mín. 1, visibles, sin repetir).
// consentimiento es opcional en el asistente interno (si no se envía: false en el alta y sin cambios al editar).
type CenterInput = Partial<CenterSteps> & Pick<CenterSteps, 'nombre_centro' | 'status'> & { pharmacy_ids: number[] };
// PUT /centers/{id}/steps/{n}: solo las claves de STEP_n (el resto se ignora); en el paso 6, además pharmacy_ids.

// GET /centers/options: las 29 listas del anexo, en el orden del anexo.
type OptionList =
  | 'estados_centro' | 'tipos_centro' | 'publica_privada' | 'tipologias' | 'plantas' | 'profesiones_centro'
  | 'miembros_equipo_interdisciplinar' | 'periodicidades_reunion' | 'dias_laborables' | 'dias_semana' | 'niveles_coordinacion'
  | 'lugares_custodia' | 'sistemas_distribucion' | 'periodicidades_solicitud' | 'facturaciones_prestacion' | 'medios_solicitud'
  | 'frecuencias_entrega' | 'controles_medicacion' | 'criterios_almacenamiento' | 'frecuencias_preparacion'
  | 'preparadores_medicacion' | 'revisiones_medicacion' | 'administradores_medicacion' | 'tipos_registro_admin'
  | 'info_registro_admin' | 'tipos_auto_admin' | 'destinos_caducada' | 'procedimientos_archivo' | 'documentacion_archivo';
type CenterOptions = Record<OptionList, { value: string; label: string }[]>;

type GeocodeResult = { label: string; latitude: number; longitude: number };

// Sin cambios respecto al hito 3:
type FileItem = { id: number; category: 'document' | 'avatar'; original_name: string; mime: string; size: number;
  uploaded_by: { id: number; name: string } | null; created_at: string };

// User (respuestas de /users, /users/{id}, POST y PUT /users) gana:
//   centers: { id: number; nombre_centro: string }[]  // centros asignados (center_user) que ve quien consulta; [] sin centers.view
// GET /me no trae la clave centers.
```

Campos de cada paso (`PUT /centers/{id}/steps/{n}`): los de `CenterFields::STEP_n`, en el mismo orden que el tipo `CenterSteps`. `status` está en el paso 1 y `consentimiento` en el paso 7.

Ficha de ejemplo (`Database\Factories\CenterFactory::payload()`, válida tal cual para `POST /centers` añadiendo `pharmacy_ids`; la web puede copiarla como *fixture*):

```json
{
  "nombre_centro": "Residencia Los Olivos", "status": "active", "direccion": "Calle Mayor, 1", "ciudad": "Valencia",
  "provincia": "Valencia", "zip": "46001", "pais": "España", "tipos_centro": ["residencia"], "gestion": "privada",
  "titularidad": "privada", "plazas_autorizadas": 120, "media_ocupacion": 100, "plazas_ocupadas": 110,
  "actividad_sanitaria": true, "deposito_medicamentos": true, "servicio_farmacia": false,
  "tipologia": ["mayores_autonomos", "mayores_diversidad_funcional"], "tipologia_especificar": null,
  "numero_plantas": 1, "camas_por_planta": {"planta_baja": 20, "planta_1": 25}, "numero_comedores": 1,
  "ubicacion_comedores": ["planta_baja"],
  "director": {"nombre": "Ana López", "telefono": "961000000", "email": "direccion@losolivos.es"},
  "supervisor": {"nombre": "Luis Pérez", "telefono": "961000001", "email": "supervision@losolivos.es"},
  "miembros_equipo_profesional": ["medico", "enfermero"],
  "cantidad_medicos": 1, "medicos": [{"nombre": "Elena Sanz", "telefono": "600000001", "email": "sanz@losolivos.es"}],
  "cantidad_enfermeros": 2, "enfermeros": [{"nombre": "Marta Gil", "telefono": null, "email": null}, {"nombre": "Jorge Ruiz", "telefono": "600000002", "email": null}],
  "cantidad_fisioterapeutas": null, "fisioterapeutas": [], "cantidad_terapeutas": null, "terapeutas": [],
  "cantidad_trabajadores_sociales": null, "trabajadores_sociales": [], "cantidad_dietistas": null, "dietistas": [],
  "cantidad_otros": null, "otros": [], "otros_profesionales_descripcion": null,
  "miembros_equipo": ["medico", "farmaceutico", "enfermero"], "otros_miembros": null,
  "periodicidad_reuniones": "semanal", "periodicidad_otras": null, "dias_semana": ["lunes"],
  "horario": {"lunes": {"inicio": "09:00", "fin": "14:00"}, "miercoles": {"inicio": "16:00", "fin": "19:00"}},
  "sistema_informatico_recetas": true, "recetas_centro_salud": true, "nombre_centro_salud": "Centro de Salud Ruzafa",
  "nivel_coordinacion": "bueno",
  "tiene_espacio_farmacia": true, "ubicacion_farmacia": ["planta_baja"], "superficie_farmacia": 12,
  "acceso_sanitario": true, "senalizado": false, "nevera": true, "estanterias": true, "armario_estupefacientes": true,
  "libro_estupefacientes": false, "termometro_ambiente": true, "termometro_nevera": true, "mesa_preparacion": true,
  "ordenador": false, "carros_medicacion": true, "custodia": ["farmacia", "enfermeria"],
  "sistema_distribucion": ["blisters_sellados"], "otro_almacen": false, "donde_otro_almacen": null,
  "periodicidad_solicitud": "semanal", "cada_cuantos_dias": null, "urgencia_medicacion": true,
  "nombre_responsable_pedidos": "Carmen Vidal", "cargo_responsable_pedidos": "Supervisora de enfermería",
  "facturacion_prestacion": "a_los_usuarios", "solicitud_oficina": "correo_electronico", "especificar_solicitud": null,
  "entrega_medicamentos": "semanal", "cuantos_dias_entrega": null,
  "control_medicacion": ["revisa_conforma", "responsable_asignado"], "especificar_control_medicacion": null,
  "almacenamiento": "paciente_alfabetico", "descripcion_almacenamiento": null,
  "distribucion_descripcion": "Carros por planta con dosis unitarias.", "distribucion_sistema_correcto": true,
  "medicamentos_identificados": true, "medicacion_prepara": "semanal", "dias_especificar": ["viernes"],
  "quien_prepara": "enfermeria", "revision_medicacion": "persona_distinta", "sistemas_liquidas": false,
  "admin_realiza": ["enfermeria"], "registro_admin": true, "especificar_registro_admin": "paciente_toma_medicamento",
  "especificar_registro_admin_valor": null, "info_registro_admin": ["persona", "fecha", "hora"],
  "auto_admin": false, "especificar_auto_admin": null, "especificar_auto_admin_valor": null,
  "destruccion_medicacion": "devuelve_farmacia", "procedimiento": "archivan_ordenes_meses", "tiempo_meses": 24,
  "doc_archivo": ["obtencion", "administracion"], "consentimiento": false
}
```

Piezas de PHP que reutiliza el plan 4C (invitación pública):
- Migración: `centers.center_invitation_id` es `unsignedBigInteger` nullable con índice y **sin** clave foránea; 4C crea `center_invitations` y añade la FK (`nullOnDelete`). `centers.consent_at` (timestamp nullable) y `centers.consentimiento` (boolean, por defecto `false`) ya existen.
- `App\Http\Requests\Centers\CenterRules::forCreate(array $data): array` devuelve las reglas de los 7 pasos (incluye `status` y `consentimiento` como `['nullable', 'boolean']`; no incluye `pharmacy_ids`). `$data` es el cuerpo completo (`$request->all()`): las condiciones que cruzan pasos lo leen. El flujo público hace `Arr::except($reglas, ['status'])` y añade `'consentimiento' => ['required', 'accepted']`.
- `CenterRules::normalizeAll(array $validated): array` devuelve las columnas listas para `CenterService::create()` (incluye `consentimiento = true` si se validó `accepted`). Sin `status` validado, la clave `status` sale `null`: el flujo público la sustituye por `Center::STATUS_PENDING` antes de crear. `consent_at` y `center_invitation_id` no están en `$fillable`: se asignan con `forceFill`.
- `App\Services\Centers\CenterService::create(array $attributes, array $pharmacyIds, ?User $actor): Center`: abre su propia `DB::transaction` con `TenantLock` (anidable en la de 4C), exige plaza solo si `status = active`, guarda `created_by = $actor?->id` (con `null`, sin autor) y enlaza `$pharmacyIds` (no comprueba visibilidad: eso lo hace el FormRequest). Devuelve el centro refrescado.
- `CenterRules::pharmacyIds(User $actor, bool $required = true): array` (reglas de `pharmacy_ids` con `TenantExists` + `VisibleTo`).
- `App\Support\Centers\CenterOptions::forApi(): array` (la misma forma que `GET /centers/options`).
- `App\Support\Api\ErrorCode::GeocoderUnavailable` va justo después de `case PlanBelowUsage`; 4C añade `InvitationExpired` después de `GeocoderUnavailable`.
- Migración de 4A: `2026_10_09_000000_create_centers_tables.php`; la de 4C debe tener un prefijo posterior (`2026_10_09_300000_…`). El índice normal de `centers.center_invitation_id` se llama `centers_center_invitation_id_index`.
- `App\Services\Purge\CentersPurger`: 4C añade el borrado de `center_invitations` antes del de `centers`.
- Un centro `pending` no ocupa plaza (`PlanUsage` cuenta solo `active`).
- Helpers de prueba en `tests/Pest.php`: `makeCenter(Tenant $tenant, array $pharmacies = [], array $attributes = []): Center` y `centerPayload(array $pharmacyIds, array $overrides = []): array`.

---

### Tarea 1: Tablas de centros, catálogo de opciones y campos, modelo `Center` y factoría

**Archivos:**
- Crear: `api/database/migrations/2026_10_09_000000_create_centers_tables.php`, `api/config/gesfar/center_options.php`, `api/app/Support/Centers/CenterFields.php`, `api/app/Support/Centers/CenterOptions.php`, `api/app/Support/Centers/CenterFloors.php`, `api/app/Models/Center.php`, `api/database/factories/CenterFactory.php`
- Modificar: `api/app/Models/Pharmacy.php`, `api/app/Models/User.php`, `api/tests/Pest.php`
- Test: `api/tests/Feature/Centers/CenterModelTest.php`

**Interfaces:**
- Consume: `BelongsToTenant`, `HasFiles`, `File::CATEGORY_AVATAR`, `makeTenant()`, `inTenant()`.
- Produce:
  - Tablas `centers` (columnas del anexo + `latitude`, `longitude`, `consent_at`, `center_invitation_id` sin FK, `created_by`, timestamps y `deleted_at`), `center_pharmacy` y `center_user` (sin `tenant_id`, `cascadeOnDelete` en los dos lados, `unique` en la pareja).
  - `config('gesfar.center_options')`: las 29 listas del anexo, `slug => etiqueta`.
  - `App\Support\Centers\CenterFields`: constantes `STEP_1` … `STEP_7`, `STEPS` (`[1 => STEP_1, …]`), `COLUMNS` (las 103 columnas de los pasos, en orden), `BOOLEANS`, `INTEGERS`, `LISTS`, `OBJECTS`, `OPTION_LISTS` (campo → lista de opciones) y `PROFESSIONS` (profesión → `[columna de cantidad, columna de filas]`).
  - `App\Support\Centers\CenterOptions`: `list(string $list): array<string, string>`, `values(string $list): list<string>`, `label(string $list, string $value): string`, `forApi(): array<string, list<array{value: string, label: string}>>` y `orderByList(string $list, array $byValue): array`.
  - `App\Support\Centers\CenterFloors`: `MAX = 10`, `valid(mixed $numeroPlantas): list<string>`, `sameFloors(array $keys, array $floors): bool` y `ordered(array $byFloor): array`.
  - `App\Models\Center` con `STATUS_ACTIVE|STATUS_PENDING|STATUS_INACTIVE`, `$fillable = CenterFields::COLUMNS`, relaciones `pharmacies()`, `technicians()` y `avatar()`. `Pharmacy::centers()` y `User::centers()`.
  - `Database\Factories\CenterFactory::payload(): array` (ficha completa válida; ver el contrato), estados `pending()` e `inactive()`. La definición por defecto es esa ficha con un nombre aleatorio.
  - Helpers en `tests/Pest.php`: `makeCenter(Tenant $tenant, array $pharmacies = [], array $attributes = []): Center` y `centerPayload(array $pharmacyIds, array $overrides = []): array`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Centers/CenterModelTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Support\Centers\CenterFields;
use App\Support\Centers\CenterFloors;
use App\Support\Centers\CenterOptions;
use App\Support\Permissions\BaseRole;
use Database\Factories\CenterFactory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Schema;

it('guarda la ficha completa de la factoría con sus tipos', function () {
    $tenant = makeTenant();
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $center = makeCenter($tenant, [$pharmacy], ['nombre_centro' => 'Residencia Los Olivos']);

    $fresh = inTenant($tenant, fn () => Center::query()->findOrFail($center->id));

    expect($fresh->tenant_id)->toBe($tenant->id)
        ->and($fresh->status)->toBe(Center::STATUS_ACTIVE)
        ->and($fresh->actividad_sanitaria)->toBeTrue()
        ->and($fresh->servicio_farmacia)->toBeFalse()
        ->and($fresh->plazas_autorizadas)->toBe(120)
        ->and($fresh->tipos_centro)->toBe(['residencia'])
        ->and($fresh->camas_por_planta)->toEqual(['planta_baja' => 20, 'planta_1' => 25])
        ->and($fresh->consentimiento)->toBeFalse()
        ->and($fresh->latitude)->toBeNull()
        ->and(Arr::only($fresh->attributesToArray(), CenterFields::COLUMNS))->toEqual(CenterFactory::payload());
});

it('cada columna del anexo existe en la tabla, además de las de ubicación, consentimiento y autoría', function () {
    expect(CenterFields::COLUMNS)->toHaveCount(103)
        ->and(array_unique(CenterFields::COLUMNS))->toHaveCount(103)
        ->and(Schema::hasColumns('centers', [
            ...CenterFields::COLUMNS, 'tenant_id', 'latitude', 'longitude', 'consent_at', 'center_invitation_id', 'created_by', 'deleted_at',
        ]))->toBeTrue()
        ->and(Schema::hasColumns('center_pharmacy', ['center_id', 'pharmacy_id']))->toBeTrue()
        ->and(Schema::hasColumns('center_user', ['center_id', 'user_id']))->toBeTrue();
});

it('el catálogo de opciones tiene las 29 listas del anexo y cada campo de opción apunta a una lista', function () {
    expect(array_keys(config('gesfar.center_options')))->toHaveCount(29)
        ->and(CenterOptions::forApi()['estados_centro'])->toBe([
            ['value' => 'active', 'label' => 'Activo'],
            ['value' => 'pending', 'label' => 'Pendiente'],
            ['value' => 'inactive', 'label' => 'Inactivo'],
        ])
        ->and(CenterOptions::values('plantas'))->toHaveCount(11)
        ->and(CenterOptions::label('tipos_centro', 'centro_dia'))->toBe('Centro de Día')
        ->and(CenterOptions::label('tipos_centro', 'desconocido'))->toBe('desconocido');

    foreach (CenterFields::OPTION_LISTS as $field => $list) {
        expect(in_array($field, CenterFields::COLUMNS, true))->toBeTrue("{$field} no es una columna")
            ->and(CenterOptions::values($list))->not->toBeEmpty();
    }
});

it('calcula las plantas válidas de un centro y las ordena', function () {
    expect(CenterFloors::valid(0))->toBe(['planta_baja'])
        ->and(CenterFloors::valid('2'))->toBe(['planta_baja', 'planta_1', 'planta_2'])
        ->and(CenterFloors::valid(null))->toBe(['planta_baja'])
        ->and(CenterFloors::valid(15))->toHaveCount(11)
        ->and(CenterFloors::sameFloors(['planta_1', 'planta_baja'], ['planta_baja', 'planta_1']))->toBeTrue()
        ->and(CenterFloors::sameFloors(['planta_baja'], ['planta_baja', 'planta_1']))->toBeFalse()
        ->and(array_keys(CenterFloors::ordered(['planta_1' => 3, 'planta_baja' => 2])))->toBe(['planta_baja', 'planta_1']);
});

it('relaciona centros con farmacias y técnicos en los dos sentidos', function () {
    $tenant = makeTenant();
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $technician = makeTenantUser($tenant, role: BaseRole::TECHNICIAN);
    $center = makeCenter($tenant, [$pharmacy]);
    $center->technicians()->attach($technician->id);

    inTenant($tenant, function () use ($center, $pharmacy, $technician): void {
        expect($center->pharmacies()->pluck('pharmacies.id')->all())->toEqual([$pharmacy->id])
            ->and($center->technicians()->pluck('users.id')->all())->toEqual([$technician->id])
            ->and($pharmacy->centers()->pluck('centers.id')->all())->toEqual([$center->id])
            ->and($technician->centers()->pluck('centers.id')->all())->toEqual([$center->id]);
    });
});

it('el borrado es lógico y aísla por cliente', function () {
    $tenant = makeTenant();
    $center = makeCenter($tenant);
    $other = makeCenter(makeTenant());

    inTenant($tenant, function () use ($center, $other): void {
        $center->delete();

        expect(Center::query()->count())->toBe(0)
            ->and(Center::withTrashed()->findOrFail($center->id)->trashed())->toBeTrue()
            ->and(Center::withTrashed()->find($other->id))->toBeNull();
    });
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Centers/CenterModelTest.php`
Resultado esperado: FAIL con `Call to undefined function makeCenter()` / `Class "App\Models\Center" not found`.

- [ ] **Paso 3: Implementar**

`api/database/migrations/2026_10_09_000000_create_centers_tables.php`:

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Centros (anexo del hito 4: docs/superpowers/specs/2026-10-09-gesfar-hito4-centros-campos.md). Todas las columnas son
 * nullable salvo nombre_centro, status y consentimiento: lo obligatorio lo impone la validación, porque los campos ocultos
 * por una condición se guardan como null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('centers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();

            // Paso 1: Datos del Centro
            $table->string('nombre_centro');
            $table->string('status', 20)->default('active');
            $table->string('direccion')->nullable();
            $table->string('ciudad')->nullable();
            $table->string('provincia')->nullable();
            $table->string('zip', 10)->nullable();
            $table->string('pais')->nullable();
            $table->json('tipos_centro')->nullable();
            $table->string('gestion', 20)->nullable();
            $table->string('titularidad', 20)->nullable();
            $table->unsignedSmallInteger('plazas_autorizadas')->nullable();
            $table->unsignedSmallInteger('media_ocupacion')->nullable();
            $table->unsignedSmallInteger('plazas_ocupadas')->nullable();
            $table->boolean('actividad_sanitaria')->nullable();
            $table->boolean('deposito_medicamentos')->nullable();
            $table->boolean('servicio_farmacia')->nullable();

            // Paso 2: Tipología
            $table->json('tipologia')->nullable();
            $table->string('tipologia_especificar')->nullable();

            // Paso 3: Camas y Comedores
            $table->unsignedSmallInteger('numero_plantas')->nullable();
            $table->json('camas_por_planta')->nullable();
            $table->unsignedSmallInteger('numero_comedores')->nullable();
            $table->json('ubicacion_comedores')->nullable();

            // Paso 4: Equipo
            $table->json('director')->nullable();
            $table->json('supervisor')->nullable();
            $table->json('miembros_equipo_profesional')->nullable();
            foreach ([
                'cantidad_medicos' => 'medicos',
                'cantidad_enfermeros' => 'enfermeros',
                'cantidad_fisioterapeutas' => 'fisioterapeutas',
                'cantidad_terapeutas' => 'terapeutas',
                'cantidad_trabajadores_sociales' => 'trabajadores_sociales',
                'cantidad_dietistas' => 'dietistas',
                'cantidad_otros' => 'otros',
            ] as $count => $rows) {
                $table->unsignedSmallInteger($count)->nullable();
                $table->json($rows)->nullable();
            }
            $table->text('otros_profesionales_descripcion')->nullable();
            $table->json('miembros_equipo')->nullable();
            $table->text('otros_miembros')->nullable();
            $table->string('periodicidad_reuniones', 20)->nullable();
            $table->string('periodicidad_otras')->nullable();
            $table->json('dias_semana')->nullable();

            // Paso 5: Atención Médica
            $table->json('horario')->nullable();
            $table->boolean('sistema_informatico_recetas')->nullable();
            $table->boolean('recetas_centro_salud')->nullable();
            $table->string('nombre_centro_salud')->nullable();
            $table->string('nivel_coordinacion', 20)->nullable();

            // Paso 6: Farmacia (las farmacias que atienden el centro van en center_pharmacy)
            $table->boolean('tiene_espacio_farmacia')->nullable();
            $table->json('ubicacion_farmacia')->nullable();
            $table->unsignedSmallInteger('superficie_farmacia')->nullable();
            $table->boolean('acceso_sanitario')->nullable();
            $table->boolean('senalizado')->nullable();
            foreach (['nevera', 'estanterias', 'armario_estupefacientes', 'libro_estupefacientes', 'termometro_ambiente',
                'termometro_nevera', 'mesa_preparacion', 'ordenador', 'carros_medicacion'] as $equipment) {
                $table->boolean($equipment)->nullable();
            }
            $table->json('custodia')->nullable();
            $table->json('sistema_distribucion')->nullable();
            $table->boolean('otro_almacen')->nullable();
            $table->string('donde_otro_almacen')->nullable();

            // Paso 7: Procedimientos
            $table->string('periodicidad_solicitud', 40)->nullable();
            $table->unsignedSmallInteger('cada_cuantos_dias')->nullable();
            $table->boolean('urgencia_medicacion')->nullable();
            $table->string('nombre_responsable_pedidos')->nullable();
            $table->string('cargo_responsable_pedidos')->nullable();
            $table->string('facturacion_prestacion', 40)->nullable();
            $table->string('solicitud_oficina', 40)->nullable();
            $table->string('especificar_solicitud')->nullable();
            $table->string('entrega_medicamentos', 40)->nullable();
            $table->unsignedSmallInteger('cuantos_dias_entrega')->nullable();
            $table->json('control_medicacion')->nullable();
            $table->string('especificar_control_medicacion')->nullable();
            $table->string('almacenamiento', 40)->nullable();
            $table->text('descripcion_almacenamiento')->nullable();
            $table->text('distribucion_descripcion')->nullable();
            $table->boolean('distribucion_sistema_correcto')->nullable();
            $table->boolean('medicamentos_identificados')->nullable();
            $table->string('medicacion_prepara', 40)->nullable();
            $table->json('dias_especificar')->nullable();
            $table->string('quien_prepara', 40)->nullable();
            $table->string('revision_medicacion', 40)->nullable();
            $table->boolean('sistemas_liquidas')->nullable();
            $table->json('admin_realiza')->nullable();
            $table->boolean('registro_admin')->nullable();
            $table->string('especificar_registro_admin', 40)->nullable();
            $table->string('especificar_registro_admin_valor')->nullable();
            $table->json('info_registro_admin')->nullable();
            $table->boolean('auto_admin')->nullable();
            $table->string('especificar_auto_admin', 40)->nullable();
            $table->string('especificar_auto_admin_valor')->nullable();
            $table->string('destruccion_medicacion', 40)->nullable();
            $table->string('procedimiento', 40)->nullable();
            $table->unsignedSmallInteger('tiempo_meses')->nullable();
            $table->json('doc_archivo')->nullable();
            $table->boolean('consentimiento')->default(false);

            // Fuera del asistente
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->timestamp('consent_at')->nullable();
            // La FK a center_invitations la añade el plan 4C, que crea esa tabla.
            $table->unsignedBigInteger('center_invitation_id')->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'nombre_centro']);
        });

        Schema::create('center_pharmacy', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pharmacy_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['center_id', 'pharmacy_id']);
        });

        // Técnicos asignados al centro.
        Schema::create('center_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['center_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('center_user');
        Schema::dropIfExists('center_pharmacy');
        Schema::dropIfExists('centers');
    }
};
```

`api/config/gesfar/center_options.php` (copiado del anexo; las etiquetas sin asterisco):

```php
<?php

declare(strict_types=1);

/*
 * Listas de opciones de la ficha del centro: slug => etiqueta. Fuente: anexo del hito 4
 * (docs/superpowers/specs/2026-10-09-gesfar-hito4-centros-campos.md). Si cambia algo, se cambia primero allí.
 * La validación usa los slugs (Rule::in) y el informe PDF y la web pintan las etiquetas.
 */
return [
    'estados_centro' => [
        'active' => 'Activo',
        'pending' => 'Pendiente',
        'inactive' => 'Inactivo',
    ],
    'tipos_centro' => [
        'residencia' => 'Residencia',
        'centro_dia' => 'Centro de Día',
        'centro_sociosanitario' => 'Centro Sociosanitario',
    ],
    'publica_privada' => [
        'publica' => 'Pública',
        'privada' => 'Privada',
    ],
    'tipologias' => [
        'mayores_autonomos' => 'Personas mayores autónomas',
        'mayores_diversidad_funcional' => 'Personas mayores con diversidad funcional',
        'dano_cerebral_adquirido' => 'Personas con daño cerebral adquirido',
        'menores_65_diversidad_funcional' => 'Personas menores de 65 con diversidad funcional intelectual o DCA',
        'otros' => 'Otros',
    ],
    'plantas' => [
        'planta_baja' => 'Planta Baja',
        'planta_1' => 'Planta 1',
        'planta_2' => 'Planta 2',
        'planta_3' => 'Planta 3',
        'planta_4' => 'Planta 4',
        'planta_5' => 'Planta 5',
        'planta_6' => 'Planta 6',
        'planta_7' => 'Planta 7',
        'planta_8' => 'Planta 8',
        'planta_9' => 'Planta 9',
        'planta_10' => 'Planta 10',
    ],
    'profesiones_centro' => [
        'medico' => 'Médico',
        'enfermero' => 'Enfermero',
        'fisioterapeuta' => 'Fisioterapeuta',
        'terapeuta_ocupacional' => 'Terapeuta Ocupacional',
        'trabajador_social' => 'Trabajador/a Social',
        'dietista' => 'Dietista',
        'otros' => 'Otros',
    ],
    'miembros_equipo_interdisciplinar' => [
        'medico' => 'Médico',
        'farmaceutico' => 'Farmacéutico',
        'enfermero' => 'Enfermero',
        'psicologo' => 'Psicólogo',
        'trabajador_social' => 'Trabajador social',
        'dietista' => 'Dietista',
        'auxiliar_enfermeria' => 'Auxiliar de enfermería',
        'fisioterapeuta' => 'Fisioterapeuta',
        'otros' => 'Otros',
    ],
    'periodicidades_reunion' => [
        'semanal' => 'Semanal',
        'quincenal' => 'Quincenal',
        'mensual' => 'Mensual',
        'otras' => 'Otras',
    ],
    'dias_laborables' => [
        'lunes' => 'Lunes',
        'martes' => 'Martes',
        'miercoles' => 'Miércoles',
        'jueves' => 'Jueves',
        'viernes' => 'Viernes',
    ],
    'dias_semana' => [
        'lunes' => 'Lunes',
        'martes' => 'Martes',
        'miercoles' => 'Miércoles',
        'jueves' => 'Jueves',
        'viernes' => 'Viernes',
        'sabado' => 'Sábado',
        'domingo' => 'Domingo',
    ],
    'niveles_coordinacion' => [
        'muy_bueno' => 'Muy Bueno',
        'bueno' => 'Bueno',
        'regular' => 'Regular',
        'malo' => 'Malo',
    ],
    'lugares_custodia' => [
        'farmacia' => 'Farmacia',
        'enfermeria' => 'Enfermería',
        'comedor' => 'Comedor',
        'en_planta' => 'En planta',
        'otros' => 'Otros',
    ],
    'sistemas_distribucion' => [
        'dosis_unitarias_24h' => 'Dosis Unitarias c/24 horas',
        'dosis_unitarias_semanal' => 'Dosis Unitarias semanal',
        'blisters_sellados' => 'Blisters de medicación sellados (sistema Venalink)',
        'estuches' => 'Estuches de medicación',
        'bandejas' => 'Bandejas de medicación',
    ],
    'periodicidades_solicitud' => [
        'varias_veces_dia' => 'Varias veces al día',
        'diaria' => 'Diaria',
        'semanal' => 'Semanal',
        'cada_cierta_cantidad_dias' => 'Cada cierta cantidad de días',
    ],
    'facturaciones_prestacion' => [
        'al_centro' => 'Se facturan como tal al centro',
        'a_los_usuarios' => 'Se facturan como tal a los usuarios',
    ],
    'medios_solicitud' => [
        'telefono' => 'Se realiza por teléfono',
        'correo_electronico' => 'Correo electrónico',
        'sistema_informatico' => 'Sistema informático',
        'otros_medios' => 'Otros medios',
    ],
    'frecuencias_entrega' => [
        'varias_veces_dia' => 'Varias veces al día',
        'diaria' => 'Diaria',
        'semanal' => 'Semanal',
        'varios_dias_semana' => 'Varios días a la semana',
    ],
    'controles_medicacion' => [
        'revisa_conforma' => 'El centro revisa y conforma la medicación recibida',
        'responsable_asignado' => 'Existe un responsable asignado a la función de revisión y validación de la medicación recibida',
        'registra_incidencias' => 'Se registran por escrito las incidencias en el proceso de obtención de medicamentos',
        'sistema_archivo' => 'Existe un sistema de archivo de pedidos emitidos y recibidos con la oficina de farmacia',
        'otros_medios' => 'Otros medios',
    ],
    'criterios_almacenamiento' => [
        'especialidades_alfabetico' => 'Especialidades farmacéuticas, orden alfabético',
        'paciente_alfabetico' => 'Paciente, por orden alfabético y especialidades farmacéuticas (cajas individuales por paciente)',
        'otro' => 'Otro',
    ],
    'frecuencias_preparacion' => [
        'varias_veces_dia' => 'Varias veces al día',
        'diaria' => 'Diaria',
        'semanal' => 'Semanal',
        'varias_veces_semana' => 'Varias veces a la semana',
    ],
    'preparadores_medicacion' => [
        'enfermeria' => 'Enfermería',
        'auxiliar_enfermeria' => 'Auxiliar de enfermería',
        'tecnico_farmacia' => 'Técnico en farmacia',
    ],
    'revisiones_medicacion' => [
        'persona_distinta' => 'La medicación se revisa previamente a la distribución por una persona distinta a la que la prepara',
        'misma_persona' => 'La medicación se revisa previamente a la distribución por la misma persona que la prepara',
        'no_se_revisa' => 'No se revisa la medicación preparada',
    ],
    'administradores_medicacion' => [
        'enfermeria' => 'Enfermería',
        'auxiliar_enfermeria' => 'Auxiliar de enfermería',
    ],
    'tipos_registro_admin' => [
        'paciente_toma_medicamento' => 'El registro es por paciente, toma y medicamento',
        'paciente_toma' => 'El registro es por paciente y toma',
        'general_por_toma' => 'El registro es general por toma',
        'otros' => 'Otros',
    ],
    'info_registro_admin' => [
        'persona' => 'Persona que la ha realizado',
        'fecha' => 'Fecha',
        'hora' => 'Hora de la administración',
        'dosis_no_administradas' => 'Dosis no administradas',
        'dosis_no_administradas_causa' => 'Dosis no administradas especificando causa o razón',
    ],
    'tipos_auto_admin' => [
        'registro' => 'Existe un registro de pacientes en esta situación',
        'dispositivo' => 'La medicación se prepara en algún dispositivo especial de dosis unitarias',
        'orden' => 'El médico indica en la orden esta situación',
        'otro' => 'Otro',
    ],
    'destinos_caducada' => [
        'devuelve_farmacia' => 'Se devuelve a la oficina de farmacia',
        'tira_directamente' => 'Se tira directamente',
        'procedimientos_destruccion' => 'Existen procedimientos para la destrucción de medicamentos caducados',
        'empresa_especializada' => 'El centro tiene contratada con empresa especializada la recogida de residuos sanitarios y medicación caducada',
    ],
    'procedimientos_archivo' => [
        'no_se_archivan' => 'No se archivan los registros generados en los procedimientos en relación al medicamento',
        'archivan_ordenes_meses' => 'Se archivan las órdenes médicas durante cierta cantidad de meses',
        'archiva_documentacion' => 'Se archiva la documentación generada en los procedimientos de:',
    ],
    'documentacion_archivo' => [
        'obtencion' => 'Obtención (hojas de pedido, incidencias, ...)',
        'almacenamiento' => 'Almacenamiento (gestión de stocks)',
        'distribucion' => 'Distribución (hojas de elaboración de dosis unitarias, hojas de revisión)',
        'administracion' => 'Administración (hojas de registro de la administración)',
    ],
];
```

`api/app/Support/Centers/CenterFields.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Centers;

/**
 * Columnas de la ficha del centro por paso del asistente y su tipo (anexo del hito 4). Es la única lista de columnas en
 * código: el modelo, las reglas, el Resource y el informe salen de aquí.
 */
final class CenterFields
{
    public const STEP_1 = [
        'nombre_centro', 'status', 'direccion', 'ciudad', 'provincia', 'zip', 'pais', 'tipos_centro', 'gestion', 'titularidad',
        'plazas_autorizadas', 'media_ocupacion', 'plazas_ocupadas', 'actividad_sanitaria', 'deposito_medicamentos', 'servicio_farmacia',
    ];

    public const STEP_2 = ['tipologia', 'tipologia_especificar'];

    public const STEP_3 = ['numero_plantas', 'camas_por_planta', 'numero_comedores', 'ubicacion_comedores'];

    public const STEP_4 = [
        'director', 'supervisor', 'miembros_equipo_profesional',
        'cantidad_medicos', 'medicos', 'cantidad_enfermeros', 'enfermeros', 'cantidad_fisioterapeutas', 'fisioterapeutas',
        'cantidad_terapeutas', 'terapeutas', 'cantidad_trabajadores_sociales', 'trabajadores_sociales',
        'cantidad_dietistas', 'dietistas', 'cantidad_otros', 'otros', 'otros_profesionales_descripcion',
        'miembros_equipo', 'otros_miembros', 'periodicidad_reuniones', 'periodicidad_otras', 'dias_semana',
    ];

    public const STEP_5 = ['horario', 'sistema_informatico_recetas', 'recetas_centro_salud', 'nombre_centro_salud', 'nivel_coordinacion'];

    public const STEP_6 = [
        'tiene_espacio_farmacia', 'ubicacion_farmacia', 'superficie_farmacia', 'acceso_sanitario', 'senalizado',
        'nevera', 'estanterias', 'armario_estupefacientes', 'libro_estupefacientes', 'termometro_ambiente', 'termometro_nevera',
        'mesa_preparacion', 'ordenador', 'carros_medicacion', 'custodia', 'sistema_distribucion', 'otro_almacen', 'donde_otro_almacen',
    ];

    public const STEP_7 = [
        'periodicidad_solicitud', 'cada_cuantos_dias', 'urgencia_medicacion', 'nombre_responsable_pedidos', 'cargo_responsable_pedidos',
        'facturacion_prestacion', 'solicitud_oficina', 'especificar_solicitud', 'entrega_medicamentos', 'cuantos_dias_entrega',
        'control_medicacion', 'especificar_control_medicacion', 'almacenamiento', 'descripcion_almacenamiento',
        'distribucion_descripcion', 'distribucion_sistema_correcto', 'medicamentos_identificados', 'medicacion_prepara',
        'dias_especificar', 'quien_prepara', 'revision_medicacion', 'sistemas_liquidas', 'admin_realiza', 'registro_admin',
        'especificar_registro_admin', 'especificar_registro_admin_valor', 'info_registro_admin', 'auto_admin',
        'especificar_auto_admin', 'especificar_auto_admin_valor', 'destruccion_medicacion', 'procedimiento', 'tiempo_meses',
        'doc_archivo', 'consentimiento',
    ];

    public const STEPS = [
        1 => self::STEP_1, 2 => self::STEP_2, 3 => self::STEP_3, 4 => self::STEP_4,
        5 => self::STEP_5, 6 => self::STEP_6, 7 => self::STEP_7,
    ];

    public const COLUMNS = [
        ...self::STEP_1, ...self::STEP_2, ...self::STEP_3, ...self::STEP_4, ...self::STEP_5, ...self::STEP_6, ...self::STEP_7,
    ];

    /** Sí/No: boolean nullable (null = sin responder u oculto). */
    public const BOOLEANS = [
        'actividad_sanitaria', 'deposito_medicamentos', 'servicio_farmacia', 'sistema_informatico_recetas', 'recetas_centro_salud',
        'tiene_espacio_farmacia', 'acceso_sanitario', 'senalizado', 'nevera', 'estanterias', 'armario_estupefacientes',
        'libro_estupefacientes', 'termometro_ambiente', 'termometro_nevera', 'mesa_preparacion', 'ordenador', 'carros_medicacion',
        'otro_almacen', 'urgencia_medicacion', 'distribucion_sistema_correcto', 'medicamentos_identificados', 'sistemas_liquidas',
        'registro_admin', 'auto_admin', 'consentimiento',
    ];

    public const INTEGERS = [
        'plazas_autorizadas', 'media_ocupacion', 'plazas_ocupadas', 'numero_plantas', 'numero_comedores',
        'cantidad_medicos', 'cantidad_enfermeros', 'cantidad_fisioterapeutas', 'cantidad_terapeutas',
        'cantidad_trabajadores_sociales', 'cantidad_dietistas', 'cantidad_otros', 'superficie_farmacia',
        'cada_cuantos_dias', 'cuantos_dias_entrega', 'tiempo_meses',
    ];

    /** Listas (elección múltiple y filas de profesionales): se guardan [] cuando no aplican. */
    public const LISTS = [
        'tipos_centro', 'tipologia', 'ubicacion_comedores', 'miembros_equipo_profesional',
        'medicos', 'enfermeros', 'fisioterapeutas', 'terapeutas', 'trabajadores_sociales', 'dietistas', 'otros',
        'miembros_equipo', 'dias_semana', 'ubicacion_farmacia', 'custodia', 'sistema_distribucion', 'control_medicacion',
        'dias_especificar', 'admin_realiza', 'info_registro_admin', 'doc_archivo',
    ];

    /** Objetos JSON: {nombre, telefono, email}, {planta: camas} y {dia: {inicio, fin}}. */
    public const OBJECTS = ['camas_por_planta', 'director', 'supervisor', 'horario'];

    /** Campo de opción (único o múltiple) → lista de config/gesfar/center_options.php. */
    public const OPTION_LISTS = [
        'status' => 'estados_centro',
        'tipos_centro' => 'tipos_centro',
        'gestion' => 'publica_privada',
        'titularidad' => 'publica_privada',
        'tipologia' => 'tipologias',
        'ubicacion_comedores' => 'plantas',
        'miembros_equipo_profesional' => 'profesiones_centro',
        'miembros_equipo' => 'miembros_equipo_interdisciplinar',
        'periodicidad_reuniones' => 'periodicidades_reunion',
        'dias_semana' => 'dias_laborables',
        'nivel_coordinacion' => 'niveles_coordinacion',
        'ubicacion_farmacia' => 'plantas',
        'custodia' => 'lugares_custodia',
        'sistema_distribucion' => 'sistemas_distribucion',
        'periodicidad_solicitud' => 'periodicidades_solicitud',
        'facturacion_prestacion' => 'facturaciones_prestacion',
        'solicitud_oficina' => 'medios_solicitud',
        'entrega_medicamentos' => 'frecuencias_entrega',
        'control_medicacion' => 'controles_medicacion',
        'almacenamiento' => 'criterios_almacenamiento',
        'medicacion_prepara' => 'frecuencias_preparacion',
        'dias_especificar' => 'dias_semana',
        'quien_prepara' => 'preparadores_medicacion',
        'revision_medicacion' => 'revisiones_medicacion',
        'admin_realiza' => 'administradores_medicacion',
        'especificar_registro_admin' => 'tipos_registro_admin',
        'info_registro_admin' => 'info_registro_admin',
        'especificar_auto_admin' => 'tipos_auto_admin',
        'destruccion_medicacion' => 'destinos_caducada',
        'procedimiento' => 'procedimientos_archivo',
        'doc_archivo' => 'documentacion_archivo',
    ];

    /** Profesión de miembros_equipo_profesional → [columna de cantidad, columna de filas]. */
    public const PROFESSIONS = [
        'medico' => ['cantidad_medicos', 'medicos'],
        'enfermero' => ['cantidad_enfermeros', 'enfermeros'],
        'fisioterapeuta' => ['cantidad_fisioterapeutas', 'fisioterapeutas'],
        'terapeuta_ocupacional' => ['cantidad_terapeutas', 'terapeutas'],
        'trabajador_social' => ['cantidad_trabajadores_sociales', 'trabajadores_sociales'],
        'dietista' => ['cantidad_dietistas', 'dietistas'],
        'otros' => ['cantidad_otros', 'otros'],
    ];
}
```

`api/app/Support/Centers/CenterOptions.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Centers;

use InvalidArgumentException;

/**
 * Lectura de config/gesfar/center_options.php (listas slug => etiqueta del anexo del hito 4).
 */
final class CenterOptions
{
    /**
     * @return array<string, string>
     */
    public static function list(string $list): array
    {
        $options = config('gesfar.center_options.'.$list);

        if (! is_array($options)) {
            throw new InvalidArgumentException("No existe la lista de opciones de centros «{$list}».");
        }

        /** @var array<string, string> $options */
        return $options;
    }

    /**
     * @return list<string>
     */
    public static function values(string $list): array
    {
        return array_map('strval', array_keys(self::list($list)));
    }

    /**
     * Etiqueta de un slug; si no está en la lista (dato antiguo), el propio slug.
     */
    public static function label(string $list, string $value): string
    {
        return self::list($list)[$value] ?? $value;
    }

    /**
     * Catálogo para GET /centers/options (y la página pública de 4C): {lista: [{value, label}]}.
     *
     * @return array<string, list<array{value: string, label: string}>>
     */
    public static function forApi(): array
    {
        $catalog = [];

        foreach (array_keys((array) config('gesfar.center_options')) as $list) {
            $catalog[(string) $list] = array_map(
                fn (string $value): array => ['value' => $value, 'label' => self::label((string) $list, $value)],
                self::values((string) $list),
            );
        }

        return $catalog;
    }

    /**
     * Ordena un objeto cuyas claves son valores de la lista (p. ej. el horario por días) en el orden de la lista.
     *
     * @template T
     *
     * @param  array<array-key, T>  $byValue
     * @return array<string, T>
     */
    public static function orderByList(string $list, array $byValue): array
    {
        $ordered = [];

        foreach (self::values($list) as $value) {
            if (array_key_exists($value, $byValue)) {
                $ordered[$value] = $byValue[$value];
            }
        }

        return $ordered;
    }
}
```

`api/app/Support/Centers/CenterFloors.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Centers;

/**
 * Plantas de un centro: planta_baja … planta_{numero_plantas} (anexo, pasos 3 y 6).
 */
final class CenterFloors
{
    public const MAX = 10;

    /**
     * Plantas válidas para un número de plantas sobre la baja. Un valor que no es un número cuenta como 0 y se limita a 0–10.
     *
     * @return list<string>
     */
    public static function valid(mixed $numeroPlantas): array
    {
        $count = is_numeric($numeroPlantas) ? max(0, min(self::MAX, (int) $numeroPlantas)) : 0;
        $floors = ['planta_baja'];

        for ($i = 1; $i <= $count; $i++) {
            $floors[] = 'planta_'.$i;
        }

        return $floors;
    }

    /**
     * ¿Las claves recibidas son exactamente estas plantas (en cualquier orden)?
     *
     * @param  array<int, int|string>  $keys
     * @param  list<string>  $floors
     */
    public static function sameFloors(array $keys, array $floors): bool
    {
        $given = array_map('strval', $keys);
        sort($given);
        sort($floors);

        return $given === $floors;
    }

    /**
     * Objeto {planta: valor} en el orden planta_baja, planta_1 … (la BD puede devolver las claves en otro orden).
     *
     * @template T
     *
     * @param  array<array-key, T>  $byFloor
     * @return array<string, T>
     */
    public static function ordered(array $byFloor): array
    {
        $ordered = [];

        foreach (self::valid(self::MAX) as $floor) {
            if (array_key_exists($floor, $byFloor)) {
                $ordered[$floor] = $byFloor[$floor];
            }
        }

        return $ordered;
    }
}
```

`api/app/Models/Center.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasFiles;
use App\Support\Centers\CenterFields;
use App\Support\Tenancy\BelongsToTenant;
use Database\Factories\CenterFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Centro (residencia, centro de día o sociosanitario). Las columnas de la ficha están en CenterFields.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $nombre_centro
 * @property string $status
 * @property string|null $ciudad
 * @property string|null $provincia
 * @property int|null $plazas_autorizadas
 * @property int|null $plazas_ocupadas
 * @property int|null $numero_plantas
 * @property list<string>|null $ubicacion_farmacia
 * @property bool $consentimiento
 * @property numeric-string|null $latitude
 * @property numeric-string|null $longitude
 * @property Carbon|null $consent_at
 * @property int|null $center_invitation_id
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
class Center extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<CenterFactory> */
    use HasFactory;

    use HasFiles;
    use SoftDeletes;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PENDING = 'pending';

    public const STATUS_INACTIVE = 'inactive';

    /**
     * Solo las columnas de los 7 pasos. latitude/longitude, consent_at, center_invitation_id y created_by se asignan
     * con forceFill desde los servicios.
     */
    protected $fillable = CenterFields::COLUMNS;

    protected $attributes = ['status' => self::STATUS_ACTIVE, 'consentimiento' => false];

    protected function casts(): array
    {
        $casts = [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'consent_at' => 'datetime',
            'center_invitation_id' => 'integer',
            'created_by' => 'integer',
        ];

        foreach (CenterFields::BOOLEANS as $column) {
            $casts[$column] = 'boolean';
        }

        foreach (CenterFields::INTEGERS as $column) {
            $casts[$column] = 'integer';
        }

        foreach ([...CenterFields::LISTS, ...CenterFields::OBJECTS] as $column) {
            $casts[$column] = 'array';
        }

        return $casts;
    }

    /**
     * Farmacias que atienden el centro (al menos una).
     *
     * @return BelongsToMany<Pharmacy, $this>
     */
    public function pharmacies(): BelongsToMany
    {
        return $this->belongsToMany(Pharmacy::class, 'center_pharmacy')->withTimestamps();
    }

    /**
     * Técnicos asignados (center_user).
     *
     * @return BelongsToMany<User, $this>
     */
    public function technicians(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'center_user')->withTimestamps();
    }

    /**
     * Foto del centro: un único File de categoría avatar (FileStorage::replaceAvatar borra el anterior).
     *
     * @return MorphOne<File, $this>
     */
    public function avatar(): MorphOne
    {
        return $this->morphOne(File::class, 'fileable')->where('category', File::CATEGORY_AVATAR);
    }
}
```

`api/database/factories/CenterFactory.php`:

```php
<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Center;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Center>
 */
class CenterFactory extends Factory
{
    /**
     * Ficha completa y válida de los 7 pasos, ya normalizada (campos ocultos a null o []). Es el cuerpo de
     * POST /centers (añadiendo pharmacy_ids) y el fixture de la web (contrato del plan 4A).
     *
     * @return array<string, mixed>
     */
    public static function payload(): array
    {
        return [
            // Paso 1
            'nombre_centro' => 'Residencia Los Olivos',
            'status' => 'active',
            'direccion' => 'Calle Mayor, 1',
            'ciudad' => 'Valencia',
            'provincia' => 'Valencia',
            'zip' => '46001',
            'pais' => 'España',
            'tipos_centro' => ['residencia'],
            'gestion' => 'privada',
            'titularidad' => 'privada',
            'plazas_autorizadas' => 120,
            'media_ocupacion' => 100,
            'plazas_ocupadas' => 110,
            'actividad_sanitaria' => true,
            'deposito_medicamentos' => true,
            'servicio_farmacia' => false,
            // Paso 2
            'tipologia' => ['mayores_autonomos', 'mayores_diversidad_funcional'],
            'tipologia_especificar' => null,
            // Paso 3
            'numero_plantas' => 1,
            'camas_por_planta' => ['planta_baja' => 20, 'planta_1' => 25],
            'numero_comedores' => 1,
            'ubicacion_comedores' => ['planta_baja'],
            // Paso 4
            'director' => ['nombre' => 'Ana López', 'telefono' => '961000000', 'email' => 'direccion@losolivos.es'],
            'supervisor' => ['nombre' => 'Luis Pérez', 'telefono' => '961000001', 'email' => 'supervision@losolivos.es'],
            'miembros_equipo_profesional' => ['medico', 'enfermero'],
            'cantidad_medicos' => 1,
            'medicos' => [['nombre' => 'Elena Sanz', 'telefono' => '600000001', 'email' => 'sanz@losolivos.es']],
            'cantidad_enfermeros' => 2,
            'enfermeros' => [
                ['nombre' => 'Marta Gil', 'telefono' => null, 'email' => null],
                ['nombre' => 'Jorge Ruiz', 'telefono' => '600000002', 'email' => null],
            ],
            'cantidad_fisioterapeutas' => null,
            'fisioterapeutas' => [],
            'cantidad_terapeutas' => null,
            'terapeutas' => [],
            'cantidad_trabajadores_sociales' => null,
            'trabajadores_sociales' => [],
            'cantidad_dietistas' => null,
            'dietistas' => [],
            'cantidad_otros' => null,
            'otros' => [],
            'otros_profesionales_descripcion' => null,
            'miembros_equipo' => ['medico', 'farmaceutico', 'enfermero'],
            'otros_miembros' => null,
            'periodicidad_reuniones' => 'semanal',
            'periodicidad_otras' => null,
            'dias_semana' => ['lunes'],
            // Paso 5
            'horario' => [
                'lunes' => ['inicio' => '09:00', 'fin' => '14:00'],
                'miercoles' => ['inicio' => '16:00', 'fin' => '19:00'],
            ],
            'sistema_informatico_recetas' => true,
            'recetas_centro_salud' => true,
            'nombre_centro_salud' => 'Centro de Salud Ruzafa',
            'nivel_coordinacion' => 'bueno',
            // Paso 6
            'tiene_espacio_farmacia' => true,
            'ubicacion_farmacia' => ['planta_baja'],
            'superficie_farmacia' => 12,
            'acceso_sanitario' => true,
            'senalizado' => false,
            'nevera' => true,
            'estanterias' => true,
            'armario_estupefacientes' => true,
            'libro_estupefacientes' => false,
            'termometro_ambiente' => true,
            'termometro_nevera' => true,
            'mesa_preparacion' => true,
            'ordenador' => false,
            'carros_medicacion' => true,
            'custodia' => ['farmacia', 'enfermeria'],
            'sistema_distribucion' => ['blisters_sellados'],
            'otro_almacen' => false,
            'donde_otro_almacen' => null,
            // Paso 7
            'periodicidad_solicitud' => 'semanal',
            'cada_cuantos_dias' => null,
            'urgencia_medicacion' => true,
            'nombre_responsable_pedidos' => 'Carmen Vidal',
            'cargo_responsable_pedidos' => 'Supervisora de enfermería',
            'facturacion_prestacion' => 'a_los_usuarios',
            'solicitud_oficina' => 'correo_electronico',
            'especificar_solicitud' => null,
            'entrega_medicamentos' => 'semanal',
            'cuantos_dias_entrega' => null,
            'control_medicacion' => ['revisa_conforma', 'responsable_asignado'],
            'especificar_control_medicacion' => null,
            'almacenamiento' => 'paciente_alfabetico',
            'descripcion_almacenamiento' => null,
            'distribucion_descripcion' => 'Carros por planta con dosis unitarias.',
            'distribucion_sistema_correcto' => true,
            'medicamentos_identificados' => true,
            'medicacion_prepara' => 'semanal',
            'dias_especificar' => ['viernes'],
            'quien_prepara' => 'enfermeria',
            'revision_medicacion' => 'persona_distinta',
            'sistemas_liquidas' => false,
            'admin_realiza' => ['enfermeria'],
            'registro_admin' => true,
            'especificar_registro_admin' => 'paciente_toma_medicamento',
            'especificar_registro_admin_valor' => null,
            'info_registro_admin' => ['persona', 'fecha', 'hora'],
            'auto_admin' => false,
            'especificar_auto_admin' => null,
            'especificar_auto_admin_valor' => null,
            'destruccion_medicacion' => 'devuelve_farmacia',
            'procedimiento' => 'archivan_ordenes_meses',
            'tiempo_meses' => 24,
            'doc_archivo' => ['obtencion', 'administracion'],
            'consentimiento' => false,
        ];
    }

    public function definition(): array
    {
        return array_replace(self::payload(), ['nombre_centro' => 'Residencia '.fake()->lastName()]);
    }

    public function pending(): static
    {
        return $this->state(['status' => Center::STATUS_PENDING]);
    }

    public function inactive(): static
    {
        return $this->state(['status' => Center::STATUS_INACTIVE]);
    }
}
```

`api/app/Models/Pharmacy.php`: añadir este método después de `users()`:

```php
    /**
     * Centros que atiende la farmacia.
     *
     * @return BelongsToMany<Center, $this>
     */
    public function centers(): BelongsToMany
    {
        return $this->belongsToMany(Center::class, 'center_pharmacy')->withTimestamps();
    }
```

`api/app/Models/User.php`: añadir este método después de `pharmacies()`:

```php
    /**
     * Centros asignados como técnico (center_user).
     *
     * @return BelongsToMany<Center, $this>
     */
    public function centers(): BelongsToMany
    {
        return $this->belongsToMany(Center::class, 'center_user')->withTimestamps();
    }
```

`api/tests/Pest.php`:
- Añadir a los `use`: `use App\Models\Center;`, `use App\Models\Pharmacy;` y `use Database\Factories\CenterFactory;`.
- Añadir al final:

```php
/**
 * Centro con la ficha completa de la factoría (los 7 pasos válidos), atendido por las farmacias dadas.
 *
 * @param  list<Pharmacy>  $pharmacies
 * @param  array<string, mixed>  $attributes
 */
function makeCenter(Tenant $tenant, array $pharmacies = [], array $attributes = []): Center
{
    return inTenant($tenant, function () use ($pharmacies, $attributes): Center {
        $center = Center::factory()->create($attributes);
        $center->pharmacies()->attach(array_map(fn (Pharmacy $pharmacy): int => $pharmacy->id, $pharmacies));

        return $center;
    });
}

/**
 * Cuerpo válido de POST /centers: la ficha de CenterFactory::payload() con sus farmacias.
 *
 * @param  list<int>  $pharmacyIds
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function centerPayload(array $pharmacyIds, array $overrides = []): array
{
    return array_replace(CenterFactory::payload(), ['pharmacy_ids' => $pharmacyIds], $overrides);
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Centers/CenterModelTest.php`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): tablas, catálogo de opciones y modelo de centros

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 2: Visibilidad de centros y `CenterPolicy`

**Archivos:**
- Crear: `api/app/Policies/CenterPolicy.php`
- Modificar: `api/app/Models/Center.php`
- Test: `api/tests/Feature/Centers/CenterVisibilityTest.php`

**Interfaces:**
- Consume: `Pharmacy::scopeVisibleTo()`, `User::hasAllPharmacies()`, `User::isOwner()`, `makeCenter()`.
- Produce:
  - `Center::scopeVisibleTo(Builder $query, User $user, bool $ignoreAssignment = false)`:
    1. sin `pharmacies.access_all`: `whereHas('pharmacies', visibleTo($user))` (solo farmacias vivas);
    2. con `centers.view_assigned_only` y sin ser Titular: además `whereHas('technicians', whereKey($user->id))`, salvo que `$ignoreAssignment` sea `true`.
  - `Center::isVisibleTo(User $user, bool $ignoreAssignment = false): bool`: el mismo scope sobre la fila, incluida la papelera (`withTrashed`).
  - `CenterPolicy`: `viewAny` y `create` (bool, por permiso), y `view`, `update`, `delete`, `restore`, `manageDocuments`, `downloadReport` (`Response`: 404 si no es visible; 403 si falta `centers.view`, `centers.update`, `centers.delete`, `centers.delete`, `centers.manage_documents` o `centers.download_report`).

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Centers/CenterVisibilityTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Gate;

/**
 * Farmacias A y B. Farmacéutico y técnico en A. Centros: «Asignado A» y «Sin asignar A» (atendidos por A) y «Solo B».
 * El técnico está asignado a «Asignado A» y a «Solo B» (pero no ve B).
 *
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, owner: User, pharmacist: User, technician: User, driver: User, assigned: Center, unassigned: Center, onlyB: Center}
 */
function centerVisibilityScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $technician = makeTenantUser($tenant, role: BaseRole::TECHNICIAN);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER);
    $pharmacist->pharmacies()->attach($a->id);
    $technician->pharmacies()->attach($a->id);
    $assigned = makeCenter($tenant, [$a], ['nombre_centro' => 'Asignado A']);
    $unassigned = makeCenter($tenant, [$a], ['nombre_centro' => 'Sin asignar A']);
    $onlyB = makeCenter($tenant, [$b], ['nombre_centro' => 'Solo B']);
    $assigned->technicians()->attach($technician->id);
    $onlyB->technicians()->attach($technician->id);

    return compact('tenant', 'a', 'b', 'owner', 'pharmacist', 'technician', 'driver', 'assigned', 'unassigned', 'onlyB');
}

/**
 * @return list<string>
 */
function visibleCenterNames(Tenant $tenant, User $user): array
{
    return inTenant($tenant, fn () => Center::query()->visibleTo($user)->orderBy('nombre_centro')->pluck('nombre_centro')->all());
}

it('el titular ve todos los centros aunque su rol incluya centers.view_assigned_only', function () {
    $s = centerVisibilityScenario();

    expect(inTenant($s['tenant'], fn () => $s['owner']->checkPermissionTo('centers.view_assigned_only')))->toBeTrue()
        ->and(visibleCenterNames($s['tenant'], $s['owner']))->toBe(['Asignado A', 'Sin asignar A', 'Solo B']);
});

it('el farmacéutico ve los centros que atienden sus farmacias', function () {
    $s = centerVisibilityScenario();

    expect(visibleCenterNames($s['tenant'], $s['pharmacist']))->toBe(['Asignado A', 'Sin asignar A']);
});

it('el técnico ve solo sus centros asignados que atiende alguna de sus farmacias', function () {
    $s = centerVisibilityScenario();

    expect(visibleCenterNames($s['tenant'], $s['technician']))->toBe(['Asignado A']);
});

it('un técnico con acceso a todas las farmacias ve todos sus centros asignados', function () {
    $s = centerVisibilityScenario();
    inTenant($s['tenant'], fn () => $s['technician']->givePermissionTo('pharmacies.access_all'));

    expect(visibleCenterNames($s['tenant'], $s['technician']->fresh()))->toBe(['Asignado A', 'Solo B']);
});

it('un centro cuya única farmacia se borró solo lo ve quien tiene acceso a todas', function () {
    $s = centerVisibilityScenario();
    $s['pharmacist']->pharmacies()->attach($s['b']->id);
    inTenant($s['tenant'], fn () => $s['b']->delete());

    expect(visibleCenterNames($s['tenant'], $s['pharmacist']))->toBe(['Asignado A', 'Sin asignar A'])
        ->and(visibleCenterNames($s['tenant'], $s['owner']))->toContain('Solo B');
});

it('isVisibleTo puede ignorar la asignación (para comprobar si un técnico podría ver el centro)', function () {
    $s = centerVisibilityScenario();

    inTenant($s['tenant'], function () use ($s): void {
        expect($s['unassigned']->isVisibleTo($s['technician']))->toBeFalse()
            ->and($s['unassigned']->isVisibleTo($s['technician'], ignoreAssignment: true))->toBeTrue()
            ->and($s['onlyB']->isVisibleTo($s['technician'], ignoreAssignment: true))->toBeFalse();

        $s['assigned']->delete();
        expect($s['assigned']->isVisibleTo($s['technician']))->toBeTrue();
    });
});

it('la Policy responde 404 si no ve el centro y 403 si lo ve sin permiso', function () {
    $s = centerVisibilityScenario();
    $inspect = fn (User $user, string $ability, Center $center) => inTenant($s['tenant'], fn () => Gate::forUser($user)->inspect($ability, $center));

    expect($inspect($s['pharmacist'], 'view', $s['onlyB'])->status())->toBe(404)
        ->and($inspect($s['pharmacist'], 'update', $s['assigned'])->allowed())->toBeTrue()
        ->and($inspect($s['pharmacist'], 'manageDocuments', $s['assigned'])->allowed())->toBeTrue()
        ->and($inspect($s['pharmacist'], 'delete', $s['assigned'])->denied())->toBeTrue()
        ->and($inspect($s['pharmacist'], 'delete', $s['assigned'])->status())->toBeNull()
        ->and($inspect($s['pharmacist'], 'restore', $s['assigned'])->status())->toBeNull()
        ->and($inspect($s['technician'], 'view', $s['unassigned'])->status())->toBe(404)
        ->and($inspect($s['technician'], 'downloadReport', $s['assigned'])->allowed())->toBeTrue()
        ->and($inspect($s['technician'], 'update', $s['assigned'])->denied())->toBeTrue()
        ->and($inspect($s['technician'], 'update', $s['assigned'])->status())->toBeNull()
        ->and($inspect($s['owner'], 'delete', $s['onlyB'])->allowed())->toBeTrue();

    inTenant($s['tenant'], fn () => $s['onlyB']->delete());
    expect($inspect($s['owner'], 'restore', $s['onlyB'])->allowed())->toBeTrue();

    inTenant($s['tenant'], function () use ($s): void {
        expect(Gate::forUser($s['driver'])->allows('viewAny', Center::class))->toBeFalse()
            ->and(Gate::forUser($s['technician'])->allows('viewAny', Center::class))->toBeTrue()
            ->and(Gate::forUser($s['technician'])->allows('create', Center::class))->toBeFalse()
            ->and(Gate::forUser($s['pharmacist'])->allows('create', Center::class))->toBeTrue();
    });
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Centers/CenterVisibilityTest.php`
Resultado esperado: FAIL con `Call to undefined method Illuminate\Database\Eloquent\Builder::visibleTo()` y, en la prueba de la Policy, denegaciones sin `CenterPolicy`.

- [ ] **Paso 3: Implementar**

`api/app/Models/Center.php`:
- Añadir a los `use`: `use Illuminate\Database\Eloquent\Builder;`.
- Añadir estos métodos después de `avatar()`:

```php
    /**
     * Visibilidad (§3.2 del hito 4): sin pharmacies.access_all, los centros que atiende alguna farmacia visible (viva);
     * con centers.view_assigned_only, además, solo los asignados en center_user. El Titular tiene todos los permisos,
     * también esta restricción, y la especificación pide que vea todo: a él no se le aplica.
     * `$ignoreAssignment` omite la condición de center_user (para saber si un técnico podría ver el centro al asignarlo).
     *
     * @param  Builder<Center>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user, bool $ignoreAssignment = false): void
    {
        if (! $user->hasAllPharmacies()) {
            $query->whereHas('pharmacies', fn (Builder $pharmacies) => $pharmacies->visibleTo($user));
        }

        if (! $ignoreAssignment && ! $user->isOwner() && $user->checkPermissionTo('centers.view_assigned_only')) {
            $query->whereHas('technicians', fn (Builder $technicians) => $technicians->whereKey($user->id));
        }
    }

    /**
     * El mismo scope sobre esta fila, también si está en la papelera (lo usan la Policy, restaurar y la asignación de técnicos).
     */
    public function isVisibleTo(User $user, bool $ignoreAssignment = false): bool
    {
        return self::withTrashed()->visibleTo($user, $ignoreAssignment)->whereKey($this->id)->exists();
    }
```

`api/app/Policies/CenterPolicy.php`:

```php
<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Center;
use App\Models\User;
use Illuminate\Auth\Access\Response;

final class CenterPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->checkPermissionTo('centers.view');
    }

    public function view(User $user, Center $center): Response
    {
        return $this->authorizeOn($user, $center, 'centers.view');
    }

    public function create(User $user): bool
    {
        return $user->checkPermissionTo('centers.create');
    }

    /**
     * Editar los pasos, la ubicación, la foto y los técnicos.
     */
    public function update(User $user, Center $center): Response
    {
        return $this->authorizeOn($user, $center, 'centers.update');
    }

    public function delete(User $user, Center $center): Response
    {
        return $this->authorizeOn($user, $center, 'centers.delete');
    }

    /**
     * La papelera usa el mismo permiso que borrar.
     */
    public function restore(User $user, Center $center): Response
    {
        return $this->authorizeOn($user, $center, 'centers.delete');
    }

    public function manageDocuments(User $user, Center $center): Response
    {
        return $this->authorizeOn($user, $center, 'centers.manage_documents');
    }

    public function downloadReport(User $user, Center $center): Response
    {
        return $this->authorizeOn($user, $center, 'centers.download_report');
    }

    /**
     * Un centro no visible responde 404 (no se revela que existe); visible pero sin permiso, 403.
     */
    private function authorizeOn(User $user, Center $center, string $permission): Response
    {
        if (! $center->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        return $user->checkPermissionTo($permission) ? Response::allow() : Response::deny();
    }
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Centers`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): visibilidad de centros y CenterPolicy

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 3: Reglas de los 7 pasos (`CenterStepNRules`), normalización y regla `VisibleTo`

**Archivos:**
- Crear: `api/app/Rules/VisibleTo.php`, `api/app/Http/Requests/Centers/Steps/CenterStepRules.php`, `api/app/Http/Requests/Centers/Steps/CenterStep1Rules.php` … `CenterStep7Rules.php`, `api/app/Http/Requests/Centers/CenterRules.php`
- Test: `api/tests/Feature/Centers/CenterRulesTest.php`

**Interfaces:**
- Consume: `CenterFields`, `CenterOptions`, `CenterFloors`, `TenantExists`, los scopes `visibleTo` de `Pharmacy`, `User` y `Center`.
- Produce:
  - `new App\Rules\VisibleTo(class-string<Pharmacy|User|Center> $model, User $viewer)`: falla con `validation.exists` si el id no es un entero o no es visible para `$viewer`.
  - `abstract CenterStepRules`: `step(): int`, `fields(): list<string>`, `rules(array $data, ?Center $editing = null): array` y `normalize(array $validated): array`.
  - `CenterStep1Rules` … `CenterStep7Rules` (una por paso, con las reglas condicionales del anexo).
  - `App\Http\Requests\Centers\CenterRules`: `steps()`, `step(int)`, `forCreate(array $data)`, `forStep(int $step, Center $center, array $input)`, `effectiveData(int $step, Center $center, array $input)`, `normalizeAll(array $validated)` y `pharmacyIds(User $actor, bool $required = true)`.
  - Mensajes propios: los de la tabla del contrato.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Centers/CenterRulesTest.php`:

```php
<?php

declare(strict_types=1);

use App\Http\Requests\Centers\CenterRules;
use App\Models\Pharmacy;
use App\Rules\VisibleTo;
use App\Support\Permissions\BaseRole;
use Database\Factories\CenterFactory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

/**
 * Claves con error al validar el alta con la ficha de la factoría cambiada por $overrides.
 *
 * @param  array<string, mixed>  $overrides
 * @return list<string>
 */
function centerRuleErrors(array $overrides): array
{
    $data = array_replace(CenterFactory::payload(), $overrides);

    return Validator::make($data, CenterRules::forCreate($data))->errors()->keys();
}

/**
 * Columnas normalizadas del alta (lanza ValidationException si no es válida).
 *
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function normalizedCenter(array $data): array
{
    return CenterRules::normalizeAll(Validator::make($data, CenterRules::forCreate($data))->validate());
}

it('la ficha de la factoría es válida y se normaliza sin cambios', function () {
    expect(centerRuleErrors([]))->toBe([])
        ->and(normalizedCenter(CenterFactory::payload()))->toEqual(CenterFactory::payload());
});

it('rechaza lo que el anexo marca como obligatorio o fuera de rango', function (array $overrides, array $errors) {
    expect(centerRuleErrors($overrides))->toBe($errors);
})->with([
    'obligatorios de varios pasos' => [['nombre_centro' => 'A', 'zip' => '46', 'nombre_responsable_pedidos' => null], ['nombre_centro', 'zip', 'nombre_responsable_pedidos']],
    '1. tipología «otros» sin especificar' => [['tipologia' => ['otros']], ['tipologia_especificar']],
    '2. camas sin una planta' => [['numero_plantas' => 2], ['camas_por_planta']],
    '2. camas con una planta de más' => [['camas_por_planta' => ['planta_baja' => 1, 'planta_1' => 1, 'planta_2' => 1]], ['camas_por_planta']],
    '2. más de 10 plantas' => [['numero_plantas' => 11], ['numero_plantas', 'camas_por_planta']],
    '2. comedor en una planta que no existe' => [['ubicacion_comedores' => ['planta_2']], ['ubicacion_comedores.0']],
    '2. farmacia en una planta que no existe' => [['ubicacion_farmacia' => ['planta_3']], ['ubicacion_farmacia.0']],
    '3. comedores sin ubicación' => [['numero_comedores' => 2, 'ubicacion_comedores' => []], ['ubicacion_comedores']],
    '4. filas distintas de la cantidad' => [['cantidad_medicos' => 2], ['medicos']],
    '4. fila sin nombre' => [['medicos' => [['nombre' => '', 'telefono' => null, 'email' => null]]], ['medicos.0.nombre']],
    '4. cantidad por encima de 100' => [['miembros_equipo_profesional' => ['medico'], 'cantidad_medicos' => 101, 'medicos' => []], ['cantidad_medicos', 'medicos']],
    '4. email de fila no válido' => [['enfermeros' => [['nombre' => 'Marta', 'telefono' => null, 'email' => 'no-es-email'], ['nombre' => 'Jorge', 'telefono' => null, 'email' => null]]], ['enfermeros.0.email']],
    'director sin teléfono' => [['director' => ['nombre' => 'Ana', 'telefono' => '', 'email' => 'ana@centro.es']], ['director.telefono']],
    'director con email no válido' => [['director' => ['nombre' => 'Ana', 'telefono' => '960000000', 'email' => 'ana']], ['director.email']],
    '7. día de reunión no laborable' => [['dias_semana' => ['sabado']], ['dias_semana.0']],
    'horario vacío' => [['horario' => []], ['horario']],
    'horario con fin anterior al inicio' => [['horario' => ['lunes' => ['inicio' => '14:00', 'fin' => '09:00']]], ['horario.lunes.fin']],
    'horario con fin igual al inicio' => [['horario' => ['lunes' => ['inicio' => '09:00', 'fin' => '09:00']]], ['horario.lunes.fin']],
    'horario con un día que no existe' => [['horario' => ['festivo' => ['inicio' => '09:00', 'fin' => '10:00']]], ['horario']],
    'hora con formato no válido' => [['horario' => ['lunes' => ['inicio' => '9:00', 'fin' => '14:00']]], ['horario.lunes.inicio']],
    '8. recetas del centro de salud sin su nombre' => [['nombre_centro_salud' => null], ['nombre_centro_salud']],
    '9. espacio de farmacia sin ubicación ni respuestas' => [['ubicacion_farmacia' => [], 'acceso_sanitario' => null, 'senalizado' => null], ['ubicacion_farmacia', 'acceso_sanitario', 'senalizado']],
    '11. cada cuántos días obligatorio' => [['periodicidad_solicitud' => 'cada_cierta_cantidad_dias'], ['cada_cuantos_dias']],
    '11. cada cuántos días fuera de rango' => [['periodicidad_solicitud' => 'cada_cierta_cantidad_dias', 'cada_cuantos_dias' => 366], ['cada_cuantos_dias']],
    '13. días de entrega fuera de rango' => [['entrega_medicamentos' => 'varios_dias_semana', 'cuantos_dias_entrega' => 8], ['cuantos_dias_entrega']],
    '14. otros medios de control sin especificar' => [['control_medicacion' => ['otros_medios']], ['especificar_control_medicacion']],
    '16. preparación semanal sin días' => [['dias_especificar' => []], ['dias_especificar']],
    '19. autoadministración sin especificar' => [['auto_admin' => true], ['especificar_auto_admin']],
    '21. meses de archivo fuera de rango' => [['tiempo_meses' => 601], ['tiempo_meses']],
    'estado fuera de catálogo' => [['status' => 'borrador'], ['status']],
    'tipo de centro fuera de catálogo' => [['tipos_centro' => ['hospital']], ['tipos_centro.0']],
    'gestión fuera de catálogo' => [['gestion' => 'mixta'], ['gestion']],
    'opciones repetidas' => [['tipologia' => ['mayores_autonomos', 'mayores_autonomos']], ['tipologia.0', 'tipologia.1']],
    'lista que no es lista' => [['custodia' => 'farmacia'], ['custodia']],
    'nivel de coordinación fuera de catálogo' => [['nivel_coordinacion' => 'excelente'], ['nivel_coordinacion']],
    'tipo de registro fuera de catálogo' => [['especificar_registro_admin' => 'diario'], ['especificar_registro_admin']],
    'sí/no que no es booleano' => [['actividad_sanitaria' => 'si'], ['actividad_sanitaria']],
    'documentación de archivo vacía' => [['doc_archivo' => []], ['doc_archivo']],
]);

it('guarda null o [] en los campos que oculta una condición, aunque lleguen con valor', function (array $overrides, array $expected) {
    expect(normalizedCenter(array_replace(CenterFactory::payload(), $overrides)))->toMatchArray($expected);
})->with([
    '1. tipología sin «otros»' => [['tipologia_especificar' => 'Algo'], ['tipologia_especificar' => null]],
    '1. tipología con «otros»' => [['tipologia' => ['otros'], 'tipologia_especificar' => 'Personas sin hogar'], ['tipologia_especificar' => 'Personas sin hogar']],
    '3. sin comedores' => [['numero_comedores' => 0, 'ubicacion_comedores' => ['planta_baja']], ['ubicacion_comedores' => []]],
    '4. profesión no marcada' => [
        ['miembros_equipo_profesional' => ['enfermero'], 'cantidad_medicos' => 3, 'medicos' => [['nombre' => 'X']]],
        ['cantidad_medicos' => null, 'medicos' => [], 'cantidad_enfermeros' => 2],
    ],
    '4. cantidad omitida cuenta como 0' => [
        ['miembros_equipo_profesional' => ['dietista']],
        ['cantidad_dietistas' => 0, 'dietistas' => [], 'cantidad_medicos' => null, 'medicos' => [], 'cantidad_enfermeros' => null, 'enfermeros' => []],
    ],
    '5. descripción de otros profesionales sin «otros»' => [['otros_profesionales_descripcion' => 'Podólogo'], ['otros_profesionales_descripcion' => null]],
    '6. otros miembros sin «otros»' => [['otros_miembros' => 'Capellán'], ['otros_miembros' => null]],
    '7. periodicidad semanal' => [['periodicidad_otras' => 'Bimestral'], ['periodicidad_otras' => null, 'dias_semana' => ['lunes']]],
    '7. periodicidad «otras»' => [
        ['periodicidad_reuniones' => 'otras', 'periodicidad_otras' => 'Bimestral', 'dias_semana' => ['lunes']],
        ['periodicidad_otras' => 'Bimestral', 'dias_semana' => []],
    ],
    '8. recetas sin centro de salud' => [['recetas_centro_salud' => false, 'nombre_centro_salud' => 'CS Ruzafa'], ['nombre_centro_salud' => null]],
    '9. sin espacio de farmacia' => [
        ['tiene_espacio_farmacia' => false],
        ['ubicacion_farmacia' => [], 'superficie_farmacia' => null, 'acceso_sanitario' => null, 'senalizado' => null, 'nevera' => true],
    ],
    '10. sin otro almacén' => [['donde_otro_almacen' => 'Sótano'], ['donde_otro_almacen' => null]],
    '11. periodicidad semanal' => [['cada_cuantos_dias' => 5], ['cada_cuantos_dias' => null]],
    '11. cada cierta cantidad de días' => [['periodicidad_solicitud' => 'cada_cierta_cantidad_dias', 'cada_cuantos_dias' => 15], ['cada_cuantos_dias' => 15]],
    '12. solicitud por correo' => [['especificar_solicitud' => 'Fax'], ['especificar_solicitud' => null]],
    '13. entrega semanal' => [['cuantos_dias_entrega' => 3], ['cuantos_dias_entrega' => null]],
    '14. control sin otros medios' => [['especificar_control_medicacion' => 'Auditoría'], ['especificar_control_medicacion' => null]],
    '15. almacenamiento por paciente' => [['descripcion_almacenamiento' => 'Por planta'], ['descripcion_almacenamiento' => null]],
    '16. preparación diaria' => [['medicacion_prepara' => 'diaria', 'dias_especificar' => ['lunes']], ['dias_especificar' => []]],
    '17. sin registro de administración' => [
        ['registro_admin' => false, 'especificar_registro_admin_valor' => 'X'],
        ['especificar_registro_admin' => null, 'info_registro_admin' => [], 'especificar_registro_admin_valor' => null],
    ],
    '18. registro que no es «otros»' => [['especificar_registro_admin_valor' => 'Hoja propia'], ['especificar_registro_admin_valor' => null]],
    '19. sin autoadministración' => [['especificar_auto_admin' => 'registro'], ['especificar_auto_admin' => null]],
    '20. autoadministración que no es «otro»' => [
        ['auto_admin' => true, 'especificar_auto_admin' => 'registro', 'especificar_auto_admin_valor' => 'X'],
        ['especificar_auto_admin' => 'registro', 'especificar_auto_admin_valor' => null],
    ],
    '21. sin archivo por meses' => [['procedimiento' => 'no_se_archivan'], ['tiempo_meses' => null]],
]);

it('normaliza tipos y el orden de plantas y días', function () {
    $normalized = normalizedCenter(array_replace(CenterFactory::payload(), [
        'actividad_sanitaria' => '1',
        'plazas_autorizadas' => '120',
        'camas_por_planta' => ['planta_1' => '25', 'planta_baja' => 20],
        'horario' => ['miercoles' => ['inicio' => '16:00', 'fin' => '19:00'], 'lunes' => ['inicio' => '09:00', 'fin' => '14:00']],
        'enfermeros' => [['nombre' => 'Marta Gil'], ['nombre' => 'Jorge Ruiz', 'telefono' => '600000002']],
    ]));

    expect($normalized['actividad_sanitaria'])->toBeTrue()
        ->and($normalized['plazas_autorizadas'])->toBe(120)
        ->and($normalized['camas_por_planta'])->toBe(['planta_baja' => 20, 'planta_1' => 25])
        ->and(array_keys($normalized['horario']))->toBe(['lunes', 'miercoles'])
        ->and($normalized['enfermeros'])->toBe([
            ['nombre' => 'Marta Gil', 'telefono' => null, 'email' => null],
            ['nombre' => 'Jorge Ruiz', 'telefono' => '600000002', 'email' => null],
        ]);
});

it('22. el consentimiento es opcional en el asistente interno y sin enviarlo no se toca', function () {
    expect(normalizedCenter(Arr::except(CenterFactory::payload(), 'consentimiento')))->not->toHaveKey('consentimiento')
        ->and(normalizedCenter(array_replace(CenterFactory::payload(), ['consentimiento' => true]))['consentimiento'])->toBeTrue();
});

it('las reglas de un paso suelto solo validan sus campos y usan lo guardado de los demás pasos', function () {
    $tenant = makeTenant();
    $center = makeCenter($tenant, attributes: ['numero_plantas' => 2, 'camas_por_planta' => ['planta_baja' => 1, 'planta_1' => 1, 'planta_2' => 1]]);
    $step6 = Arr::only(array_replace(CenterFactory::payload(), ['ubicacion_farmacia' => ['planta_2'], 'numero_plantas' => 0]), CenterRules::step(6)->fields());

    $errors = Validator::make($step6, CenterRules::forStep(6, $center, $step6))->errors()->keys();

    expect($errors)->toBe([])
        ->and(array_keys(CenterRules::forStep(2, $center, [])))->toBe(['tipologia', 'tipologia.*', 'tipologia_especificar'])
        ->and(CenterRules::effectiveData(6, $center, ['numero_plantas' => 0, 'nevera' => false]))->toMatchArray(['numero_plantas' => 2, 'nevera' => false]);
});

it('VisibleTo acepta solo ids que ve el usuario', function () {
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $pharmacist->pharmacies()->attach($a->id);

    $errors = inTenant($tenant, fn () => Validator::make(
        ['ids' => [$a->id, (string) $a->id, $b->id, 'x']],
        ['ids.*' => [new VisibleTo(Pharmacy::class, $pharmacist)]],
    )->errors()->keys());

    expect($errors)->toBe(['ids.2', 'ids.3']);
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Centers/CenterRulesTest.php`
Resultado esperado: FAIL con `Class "App\Http\Requests\Centers\CenterRules" not found`.

- [ ] **Paso 3: Implementar**

`api/app/Rules/VisibleTo.php`:

```php
<?php

declare(strict_types=1);

namespace App\Rules;

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use LogicException;

/**
 * El id debe ser visible para quien guarda (scope visibleTo del modelo). Va DESPUÉS de TenantExists: un id de otro
 * cliente o fuera del alcance de quien guarda se trata igual, como inexistente.
 */
final class VisibleTo implements ValidationRule
{
    /**
     * @param  class-string<Pharmacy|User|Center>  $model
     */
    public function __construct(private readonly string $model, private readonly User $viewer) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            $fail('validation.exists')->translate();

            return;
        }

        $query = match ($this->model) {
            Pharmacy::class => Pharmacy::query()->visibleTo($this->viewer),
            User::class => User::query()->visibleTo($this->viewer),
            Center::class => Center::query()->visibleTo($this->viewer),
            default => throw new LogicException("VisibleTo no admite {$this->model}."),
        };

        if (! $query->whereKey((int) $value)->exists()) {
            $fail('validation.exists')->translate();
        }
    }
}
```

`api/app/Http/Requests/Centers/Steps/CenterStepRules.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers\Steps;

use App\Models\Center;
use App\Support\Centers\CenterFields;
use App\Support\Centers\CenterOptions;
use Illuminate\Validation\Rule;

/**
 * Reglas de un paso del asistente de centros (anexo del hito 4). Son las mismas en el alta (cuerpo completo) y al
 * editar el paso suelto. Un campo oculto por su condición lleva `exclude`: no se valida lo que envíe el cliente y
 * normalize() lo guarda como null (escalar) o [] (lista).
 */
abstract class CenterStepRules
{
    /** Regla de un campo oculto por su condición. */
    protected const HIDDEN = ['exclude'];

    /** Máximo de una columna unsignedSmallInteger. */
    protected const SMALL_INT_MAX = 65535;

    abstract public function step(): int;

    /**
     * @param  array<string, mixed>  $data  valores con los que se evalúan las condiciones: en el alta, el cuerpo; al
     *                                       editar un paso, lo guardado de los demás pasos y lo enviado de este
     * @param  Center|null  $editing  el centro si se edita el paso suelto; null en el alta
     * @return array<string, mixed>
     */
    abstract public function rules(array $data, ?Center $editing = null): array;

    /**
     * @return list<string>
     */
    public function fields(): array
    {
        return CenterFields::STEPS[$this->step()];
    }

    /**
     * Columnas del paso listas para guardar: lo validado con su tipo, y null o [] en lo que no llegó (campos ocultos).
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public function normalize(array $validated): array
    {
        $values = [];

        foreach ($this->fields() as $field) {
            $values[$field] = self::cast($field, $validated[$field] ?? null);
        }

        return $values;
    }

    protected static function cast(string $field, mixed $value): mixed
    {
        return match (true) {
            in_array($field, CenterFields::LISTS, true) => is_array($value) ? array_values($value) : [],
            $value === null => null,
            in_array($field, CenterFields::BOOLEANS, true) => self::truthy($value),
            in_array($field, CenterFields::INTEGERS, true) => (int) $value,
            default => $value,
        };
    }

    /**
     * Elección única (radio o select) de la lista de opciones del campo.
     *
     * @return array<string, mixed>
     */
    protected static function single(string $field, bool $required = true): array
    {
        return [$field => [$required ? 'required' : 'nullable', 'string', Rule::in(self::optionsOf($field))]];
    }

    /**
     * Elección múltiple: lista de slugs sin repetir.
     *
     * @param  list<string>|null  $allowed  valores admitidos; por defecto, los de la lista de opciones del campo
     * @return array<string, mixed>
     */
    protected static function multiple(string $field, bool $required = true, ?array $allowed = null): array
    {
        return [
            $field => $required ? ['required', 'list', 'min:1'] : ['nullable', 'list'],
            $field.'.*' => ['string', 'distinct', Rule::in($allowed ?? self::optionsOf($field))],
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    protected static function yesNo(string ...$fields): array
    {
        return array_fill_keys($fields, ['required', 'boolean']);
    }

    /**
     * @return list<string>
     */
    protected static function integer(int $min, int $max, bool $required = true): array
    {
        return [$required ? 'required' : 'nullable', 'integer', 'min:'.$min, 'max:'.$max];
    }

    /**
     * @return list<string>
     */
    protected static function text(int $max, bool $required = false): array
    {
        return [$required ? 'required' : 'nullable', 'string', 'max:'.$max];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected static function is(array $data, string $field, string ...$values): bool
    {
        return in_array($data[$field] ?? null, $values, true);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected static function contains(array $data, string $field, string $value): bool
    {
        $list = $data[$field] ?? null;

        return is_array($list) && in_array($value, $list, true);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected static function yes(array $data, string $field): bool
    {
        return self::truthy($data[$field] ?? null);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected static function atLeastOne(array $data, string $field): bool
    {
        $value = $data[$field] ?? null;

        return is_numeric($value) && (int) $value >= 1;
    }

    /**
     * Los valores que admite la regla `boolean` como verdadero.
     */
    protected static function truthy(mixed $value): bool
    {
        return in_array($value, [true, 1, '1'], true);
    }

    /**
     * @return list<string>
     */
    private static function optionsOf(string $field): array
    {
        return CenterOptions::values(CenterFields::OPTION_LISTS[$field]);
    }
}
```

`api/app/Http/Requests/Centers/Steps/CenterStep1Rules.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers\Steps;

use App\Models\Center;

/**
 * Paso 1 — Datos del Centro.
 */
final class CenterStep1Rules extends CenterStepRules
{
    public function step(): int
    {
        return 1;
    }

    public function rules(array $data, ?Center $editing = null): array
    {
        return [
            'nombre_centro' => ['required', 'string', 'min:2', 'max:255'],
            ...self::single('status'),
            'direccion' => self::text(255),
            'ciudad' => self::text(255),
            'provincia' => self::text(255),
            'zip' => ['required', 'string', 'min:3', 'max:10'],
            'pais' => self::text(255),
            ...self::multiple('tipos_centro'),
            ...self::single('gestion'),
            ...self::single('titularidad'),
            'plazas_autorizadas' => self::integer(0, self::SMALL_INT_MAX),
            'media_ocupacion' => self::integer(0, self::SMALL_INT_MAX),
            'plazas_ocupadas' => self::integer(0, self::SMALL_INT_MAX),
            ...self::yesNo('actividad_sanitaria', 'deposito_medicamentos', 'servicio_farmacia'),
        ];
    }
}
```

`api/app/Http/Requests/Centers/Steps/CenterStep2Rules.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers\Steps;

use App\Models\Center;

/**
 * Paso 2 — Tipología. Regla condicional 1.
 */
final class CenterStep2Rules extends CenterStepRules
{
    public function step(): int
    {
        return 2;
    }

    public function rules(array $data, ?Center $editing = null): array
    {
        return [
            ...self::multiple('tipologia'),
            'tipologia_especificar' => self::contains($data, 'tipologia', 'otros') ? self::text(255, true) : self::HIDDEN,
        ];
    }
}
```

`api/app/Http/Requests/Centers/Steps/CenterStep3Rules.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers\Steps;

use App\Models\Center;
use App\Support\Centers\CenterFloors;
use Closure;

/**
 * Paso 3 — Camas y Comedores. Reglas condicionales 2 y 3. Al editar el paso suelto, no deja reducir las plantas si la
 * farmacia del paso 6 está en una planta que desaparece.
 */
final class CenterStep3Rules extends CenterStepRules
{
    public function step(): int
    {
        return 3;
    }

    public function rules(array $data, ?Center $editing = null): array
    {
        $floors = CenterFloors::valid($data['numero_plantas'] ?? null);
        $numeroPlantas = self::integer(0, CenterFloors::MAX);

        if ($editing !== null) {
            $numeroPlantas[] = function (string $attribute, mixed $value, Closure $fail) use ($editing): void {
                if (array_diff($editing->ubicacion_farmacia ?? [], CenterFloors::valid($value)) !== []) {
                    $fail('Quita antes esa planta de la ubicación de la farmacia.');
                }
            };
        }

        return [
            'numero_plantas' => $numeroPlantas,
            'camas_por_planta' => ['required', 'array', function (string $attribute, mixed $value, Closure $fail) use ($floors): void {
                if (is_array($value) && ! CenterFloors::sameFloors(array_keys($value), $floors)) {
                    $fail('Indica las camas de cada planta del centro, de la planta baja a la última.');
                }
            }],
            'camas_por_planta.*' => self::integer(0, self::SMALL_INT_MAX),
            'numero_comedores' => self::integer(0, self::SMALL_INT_MAX),
            ...(self::atLeastOne($data, 'numero_comedores')
                ? self::multiple('ubicacion_comedores', true, $floors)
                : ['ubicacion_comedores' => self::HIDDEN]),
        ];
    }

    public function normalize(array $validated): array
    {
        $values = parent::normalize($validated);
        /** @var array<string, int|string> $beds */
        $beds = $validated['camas_por_planta'];
        $values['camas_por_planta'] = [];

        foreach (CenterFloors::valid($values['numero_plantas']) as $floor) {
            $values['camas_por_planta'][$floor] = (int) $beds[$floor];
        }

        return $values;
    }
}
```

`api/app/Http/Requests/Centers/Steps/CenterStep4Rules.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers\Steps;

use App\Models\Center;
use App\Support\Centers\CenterFields;

/**
 * Paso 4 — Equipo. Reglas condicionales 4 a 7 y regla de filas de profesionales.
 */
final class CenterStep4Rules extends CenterStepRules
{
    public function step(): int
    {
        return 4;
    }

    public function rules(array $data, ?Center $editing = null): array
    {
        $rules = [
            ...self::contact('director'),
            ...self::contact('supervisor'),
            ...self::multiple('miembros_equipo_profesional'),
        ];

        foreach (CenterFields::PROFESSIONS as $profession => [$count, $rows]) {
            if (! self::contains($data, 'miembros_equipo_profesional', $profession)) {
                $rules[$count] = self::HIDDEN;
                $rules[$rows] = self::HIDDEN;

                continue;
            }

            // La cantidad omitida cuenta como 0; la lista debe tener exactamente esa cantidad de filas.
            $size = is_numeric($data[$count] ?? null) ? max(0, (int) $data[$count]) : 0;
            $rules[$count] = self::integer(0, 100, false);
            $rules[$rows] = [$size > 0 ? 'required' : 'nullable', 'list', 'size:'.$size];
            $rules[$rows.'.*'] = ['array:nombre,telefono,email'];
            $rules[$rows.'.*.nombre'] = self::text(255, true);
            $rules[$rows.'.*.telefono'] = self::text(30);
            $rules[$rows.'.*.email'] = ['nullable', 'email:rfc', 'max:255'];
        }

        $otherMeetings = self::is($data, 'periodicidad_reuniones', 'otras');

        return [
            ...$rules,
            'otros_profesionales_descripcion' => self::contains($data, 'miembros_equipo_profesional', 'otros') ? self::text(5000) : self::HIDDEN,
            ...self::multiple('miembros_equipo'),
            'otros_miembros' => self::contains($data, 'miembros_equipo', 'otros') ? self::text(5000) : self::HIDDEN,
            ...self::single('periodicidad_reuniones'),
            'periodicidad_otras' => $otherMeetings ? self::text(255) : self::HIDDEN,
            ...($otherMeetings ? ['dias_semana' => self::HIDDEN] : self::multiple('dias_semana', false)),
        ];
    }

    public function normalize(array $validated): array
    {
        $values = parent::normalize($validated);

        foreach (['director', 'supervisor'] as $contact) {
            /** @var array<string, mixed> $person */
            $person = $validated[$contact];
            $values[$contact] = self::row($person);
        }

        foreach (CenterFields::PROFESSIONS as $profession => [$count, $rows]) {
            if (! in_array($profession, $values['miembros_equipo_profesional'], true)) {
                $values[$count] = null;
                $values[$rows] = [];

                continue;
            }

            /** @var list<array<string, mixed>> $list */
            $list = $validated[$rows] ?? [];
            $values[$count] = (int) ($validated[$count] ?? 0);
            $values[$rows] = array_map(self::row(...), $list);
        }

        return $values;
    }

    /**
     * Director o supervisor: los tres datos obligatorios.
     *
     * @return array<string, mixed>
     */
    private static function contact(string $field): array
    {
        return [
            $field => ['required', 'array:nombre,telefono,email'],
            $field.'.nombre' => self::text(255, true),
            $field.'.telefono' => self::text(30, true),
            $field.'.email' => ['required', 'email:rfc', 'max:255'],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{nombre: mixed, telefono: mixed, email: mixed}
     */
    private static function row(array $row): array
    {
        return ['nombre' => $row['nombre'] ?? null, 'telefono' => $row['telefono'] ?? null, 'email' => $row['email'] ?? null];
    }
}
```

`api/app/Http/Requests/Centers/Steps/CenterStep5Rules.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers\Steps;

use App\Models\Center;
use App\Support\Centers\CenterOptions;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Paso 5 — Atención Médica. Regla condicional 8 y horario (días de dias_semana, fin > inicio).
 */
final class CenterStep5Rules extends CenterStepRules
{
    public function step(): int
    {
        return 5;
    }

    public function rules(array $data, ?Center $editing = null): array
    {
        return [
            'horario' => ['required', 'array', 'min:1', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_array($value) && array_diff(array_map('strval', array_keys($value)), CenterOptions::values('dias_semana')) !== []) {
                    $fail('El horario solo admite días de la semana.');
                }
            }],
            'horario.*' => ['required', 'array:inicio,fin'],
            'horario.*.inicio' => ['required', 'date_format:H:i'],
            'horario.*.fin' => ['required', 'date_format:H:i', function (string $attribute, mixed $value, Closure $fail) use ($data): void {
                $start = Arr::get($data, Str::beforeLast($attribute, '.').'.inicio');
                $isTime = fn (mixed $time): bool => is_string($time) && preg_match('/^\d{2}:\d{2}$/', $time) === 1;

                if ($isTime($start) && $isTime($value) && $value <= $start) {
                    $fail('La hora de fin debe ser posterior a la de inicio.');
                }
            }],
            ...self::yesNo('sistema_informatico_recetas', 'recetas_centro_salud'),
            'nombre_centro_salud' => self::yes($data, 'recetas_centro_salud') ? self::text(255, true) : self::HIDDEN,
            ...self::single('nivel_coordinacion'),
        ];
    }

    public function normalize(array $validated): array
    {
        $values = parent::normalize($validated);
        /** @var array<string, array{inicio: string, fin: string}> $schedule */
        $schedule = $validated['horario'];
        $values['horario'] = [];

        foreach (CenterOptions::orderByList('dias_semana', $schedule) as $day => $slot) {
            $values['horario'][$day] = ['inicio' => $slot['inicio'], 'fin' => $slot['fin']];
        }

        return $values;
    }
}
```

`api/app/Http/Requests/Centers/Steps/CenterStep6Rules.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers\Steps;

use App\Models\Center;
use App\Support\Centers\CenterFloors;

/**
 * Paso 6 — Farmacia. Reglas condicionales 2 (plantas válidas del paso 3), 9 y 10. Las farmacias (pharmacy_ids) las
 * añade el FormRequest con CenterRules::pharmacyIds().
 */
final class CenterStep6Rules extends CenterStepRules
{
    public function step(): int
    {
        return 6;
    }

    public function rules(array $data, ?Center $editing = null): array
    {
        $floors = CenterFloors::valid($data['numero_plantas'] ?? null);
        $space = self::yes($data, 'tiene_espacio_farmacia');

        return [
            ...self::yesNo('tiene_espacio_farmacia'),
            ...($space ? self::multiple('ubicacion_farmacia', true, $floors) : ['ubicacion_farmacia' => self::HIDDEN]),
            'superficie_farmacia' => $space ? self::integer(0, self::SMALL_INT_MAX, false) : self::HIDDEN,
            'acceso_sanitario' => $space ? ['required', 'boolean'] : self::HIDDEN,
            'senalizado' => $space ? ['required', 'boolean'] : self::HIDDEN,
            ...self::yesNo(
                'nevera', 'estanterias', 'armario_estupefacientes', 'libro_estupefacientes', 'termometro_ambiente',
                'termometro_nevera', 'mesa_preparacion', 'ordenador', 'carros_medicacion',
            ),
            ...self::multiple('custodia'),
            ...self::multiple('sistema_distribucion'),
            ...self::yesNo('otro_almacen'),
            'donde_otro_almacen' => self::yes($data, 'otro_almacen') ? self::text(255) : self::HIDDEN,
        ];
    }
}
```

`api/app/Http/Requests/Centers/Steps/CenterStep7Rules.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers\Steps;

use App\Models\Center;

/**
 * Paso 7 — Procedimientos. Reglas condicionales 11 a 22.
 */
final class CenterStep7Rules extends CenterStepRules
{
    public function step(): int
    {
        return 7;
    }

    public function rules(array $data, ?Center $editing = null): array
    {
        $register = self::yes($data, 'registro_admin');
        $selfAdmin = self::yes($data, 'auto_admin');

        return [
            // 7.1 Obtención
            ...self::single('periodicidad_solicitud'),
            'cada_cuantos_dias' => self::is($data, 'periodicidad_solicitud', 'cada_cierta_cantidad_dias') ? self::integer(1, 365) : self::HIDDEN,
            ...self::yesNo('urgencia_medicacion'),
            'nombre_responsable_pedidos' => self::text(255, true),
            'cargo_responsable_pedidos' => self::text(255, true),
            ...self::single('facturacion_prestacion'),
            ...self::single('solicitud_oficina'),
            'especificar_solicitud' => self::is($data, 'solicitud_oficina', 'otros_medios') ? self::text(255) : self::HIDDEN,
            ...self::single('entrega_medicamentos'),
            'cuantos_dias_entrega' => self::is($data, 'entrega_medicamentos', 'varios_dias_semana') ? self::integer(1, 7, false) : self::HIDDEN,
            ...self::multiple('control_medicacion'),
            'especificar_control_medicacion' => self::contains($data, 'control_medicacion', 'otros_medios') ? self::text(255, true) : self::HIDDEN,
            ...self::single('almacenamiento'),
            'descripcion_almacenamiento' => self::is($data, 'almacenamiento', 'otro') ? self::text(5000) : self::HIDDEN,
            // 7.2 Distribución
            'distribucion_descripcion' => self::text(5000),
            ...self::yesNo('distribucion_sistema_correcto', 'medicamentos_identificados'),
            ...self::single('medicacion_prepara'),
            ...(self::is($data, 'medicacion_prepara', 'semanal', 'varias_veces_semana')
                ? self::multiple('dias_especificar')
                : ['dias_especificar' => self::HIDDEN]),
            ...self::single('quien_prepara'),
            ...self::single('revision_medicacion'),
            ...self::yesNo('sistemas_liquidas'),
            // 7.3 Administración
            ...self::multiple('admin_realiza'),
            ...self::yesNo('registro_admin'),
            ...($register ? self::single('especificar_registro_admin', false) : ['especificar_registro_admin' => self::HIDDEN]),
            'especificar_registro_admin_valor' => $register && self::is($data, 'especificar_registro_admin', 'otros') ? self::text(255) : self::HIDDEN,
            ...($register ? self::multiple('info_registro_admin', false) : ['info_registro_admin' => self::HIDDEN]),
            ...self::yesNo('auto_admin'),
            ...($selfAdmin ? self::single('especificar_auto_admin') : ['especificar_auto_admin' => self::HIDDEN]),
            'especificar_auto_admin_valor' => $selfAdmin && self::is($data, 'especificar_auto_admin', 'otro') ? self::text(255) : self::HIDDEN,
            // 7.4 Destrucción y 7.5 Archivo
            ...self::single('destruccion_medicacion'),
            ...self::single('procedimiento'),
            'tiempo_meses' => self::is($data, 'procedimiento', 'archivan_ordenes_meses') ? self::integer(1, 600, false) : self::HIDDEN,
            ...self::multiple('doc_archivo'),
            // 22. Opcional en el asistente interno; el flujo público (4C) lo sustituye por `accepted`.
            'consentimiento' => ['nullable', 'boolean'],
        ];
    }

    public function normalize(array $validated): array
    {
        $values = parent::normalize($validated);

        // Sin enviar, el consentimiento no cambia: false en el alta (valor por defecto del modelo) y lo guardado al editar.
        if (($validated['consentimiento'] ?? null) === null) {
            unset($values['consentimiento']);
        }

        return $values;
    }
}
```

`api/app/Http/Requests/Centers/CenterRules.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers;

use App\Http\Requests\Centers\Steps\CenterStep1Rules;
use App\Http\Requests\Centers\Steps\CenterStep2Rules;
use App\Http\Requests\Centers\Steps\CenterStep3Rules;
use App\Http\Requests\Centers\Steps\CenterStep4Rules;
use App\Http\Requests\Centers\Steps\CenterStep5Rules;
use App\Http\Requests\Centers\Steps\CenterStep6Rules;
use App\Http\Requests\Centers\Steps\CenterStep7Rules;
use App\Http\Requests\Centers\Steps\CenterStepRules;
use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\User;
use App\Rules\TenantExists;
use App\Rules\VisibleTo;
use Illuminate\Support\Arr;
use InvalidArgumentException;

/**
 * Composición de las reglas de los 7 pasos: el alta usa todas; la edición de un paso, solo las suyas.
 */
final class CenterRules
{
    /**
     * @return array<int, CenterStepRules>
     */
    public static function steps(): array
    {
        return [
            1 => new CenterStep1Rules,
            2 => new CenterStep2Rules,
            3 => new CenterStep3Rules,
            4 => new CenterStep4Rules,
            5 => new CenterStep5Rules,
            6 => new CenterStep6Rules,
            7 => new CenterStep7Rules,
        ];
    }

    public static function step(int $step): CenterStepRules
    {
        return self::steps()[$step] ?? throw new InvalidArgumentException("Paso de centro no válido: {$step}.");
    }

    /**
     * Reglas del alta: los 7 pasos sobre el cuerpo completo (sin pharmacy_ids).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function forCreate(array $data): array
    {
        $rules = [];

        foreach (self::steps() as $step) {
            $rules = [...$rules, ...$step->rules($data)];
        }

        return $rules;
    }

    /**
     * Reglas al editar un paso suelto (sin pharmacy_ids).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function forStep(int $step, Center $center, array $input): array
    {
        return self::step($step)->rules(self::effectiveData($step, $center, $input), $center);
    }

    /**
     * Valores con los que se evalúan las condiciones al editar un paso: lo guardado de los demás pasos y lo enviado de este.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function effectiveData(int $step, Center $center, array $input): array
    {
        $fields = self::step($step)->fields();

        return [...Arr::except($center->attributesToArray(), $fields), ...Arr::only($input, $fields)];
    }

    /**
     * Columnas de los 7 pasos listas para guardar.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public static function normalizeAll(array $validated): array
    {
        $values = [];

        foreach (self::steps() as $step) {
            $values = [...$values, ...$step->normalize($validated)];
        }

        return $values;
    }

    /**
     * Farmacias que atienden el centro: al menos una, del cliente y visibles para quien guarda.
     *
     * @return array<string, mixed>
     */
    public static function pharmacyIds(User $actor, bool $required = true): array
    {
        return [
            'pharmacy_ids' => [$required ? 'required' : 'sometimes', 'list', 'min:1'],
            'pharmacy_ids.*' => ['bail', 'integer', 'distinct', new TenantExists(Pharmacy::class), new VisibleTo(Pharmacy::class, $actor)],
        ];
    }
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Centers`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): reglas y normalización de los 7 pasos del centro

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 4: Alta, ficha y edición por pasos (`POST /centers`, `GET /centers/{id}`, `PUT /centers/{id}/steps/{n}`) con plazas del plan

**Archivos:**
- Crear: `api/app/Http/Requests/Centers/StoreCenterRequest.php`, `api/app/Http/Requests/Centers/UpdateCenterStepRequest.php`, `api/app/Services/Centers/CenterService.php`, `api/app/Http/Resources/CenterResource.php`, `api/app/Http/Controllers/Centers/CenterController.php`
- Modificar: `api/routes/api.php`, `api/app/Providers/AppServiceProvider.php`, `api/app/Services/Auth/SessionPayload.php`, `api/tests/Feature/Billing/PlanLimitsTest.php`
- Test: `api/tests/Feature/Centers/CentersTest.php`

**Interfaces:**
- Consume: `CenterRules` (tarea 3), `CenterPolicy` (tarea 2), `TenantLock::acquire()`, `PlanLimits::assertCanAdd()`, `PlanUsage::registerCounter()`, `FileStorage::temporaryUrl()`.
- Produce:
  - `StoreCenterRequest::centerAttributes(): array`, `pharmacyIds(): list<int>`.
  - `UpdateCenterStepRequest::step(): int`, `center(): Center`, `stepAttributes(): array`, `pharmacyIds(): ?list<int>` (solo en el paso 6).
  - `CenterService::create(array $attributes, array $pharmacyIds, ?User $actor): Center` (`$actor = null`: alta sin autor, la usa la invitación pública de 4C; `created_by` queda `null`) y `updateStep(Center $center, int $step, array $attributes, ?array $pharmacyIds, User $actor): Center`.
  - `CenterResource::detail(Center $center, User $viewer): CenterResource` (carga `avatar` y solo las farmacias y técnicos visibles para `$viewer`).
  - `CenterController::store`, `show`, `updateStep` y el helper privado `actor()`.
  - Contador del plan: `centers` = centros `active` no borrados.
  - Sesión (`/auth/login`, `/auth/me`): `billing.usage = {pharmacies, centers, users}` (el mismo `PlanUsage` que `GET /billing`), para que la web adelante el límite de centros con `centerLimitReached(account)` sin consultar nada más.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Centers/CentersTest.php`:

```php
<?php

declare(strict_types=1);

use App\Http\Requests\Centers\CenterRules;
use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Centers\CenterService;
use App\Support\Centers\CenterFields;
use App\Support\Permissions\BaseRole;
use Database\Factories\CenterFactory;
use Illuminate\Support\Arr;
use Laravel\Sanctum\Sanctum;

/**
 * Farmacias A y B, su Titular y un farmacéutico de A.
 *
 * @param  array<string, mixed>  $tenantAttributes
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, owner: User, pharmacist: User}
 */
function centersScenario(array $tenantAttributes = []): array
{
    $tenant = makeTenant($tenantAttributes);
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $pharmacist->pharmacies()->attach($a->id);

    return compact('tenant', 'a', 'b', 'owner', 'pharmacist');
}

/**
 * Cuerpo de PUT /centers/{id}/steps/{step}: los campos del paso de la ficha de ejemplo (y pharmacy_ids en el paso 6).
 *
 * @param  array<string, mixed>  $overrides
 * @param  list<int>  $pharmacyIds
 * @return array<string, mixed>
 */
function stepBody(int $step, array $overrides = [], array $pharmacyIds = []): array
{
    $fields = [...CenterFields::STEPS[$step], ...($step === 6 ? ['pharmacy_ids'] : [])];

    return Arr::only(centerPayload($pharmacyIds, $overrides), $fields);
}

/**
 * @return list<int>
 */
function centerPharmacyIds(Tenant $tenant, Center $center): array
{
    return inTenant($tenant, fn () => $center->pharmacies()->orderBy('pharmacies.id')->pluck('pharmacies.id')->map(fn ($id): int => (int) $id)->all());
}

it('el titular crea un centro con los 7 pasos y recibe la ficha completa', function () {
    $s = centersScenario();
    Sanctum::actingAs($s['owner']);

    $response = $this->postJson('/api/centers', centerPayload([$s['a']->id]))->assertCreated()
        ->assertJsonPath('data.pharmacies', [['id' => $s['a']->id, 'name' => 'Farmacia A']])
        ->assertJsonPath('data.technicians', [])
        ->assertJsonPath('data.avatar_url', null)
        ->assertJsonPath('data.latitude', null)
        ->assertJsonPath('data.longitude', null)
        ->assertJsonPath('data.consent_at', null)
        ->assertJsonPath('data.deleted_at', null)
        ->assertJsonPath('data.camas_por_planta', ['planta_baja' => 20, 'planta_1' => 25])
        ->assertJsonPath('data.can', ['update' => true, 'delete' => true, 'manage_documents' => true, 'download_report' => true]);

    expect(Arr::only($response->json('data'), CenterFields::COLUMNS))->toEqual(CenterFactory::payload());
    $center = inTenant($s['tenant'], fn () => Center::query()->findOrFail($response->json('data.id')));
    expect($center->tenant_id)->toBe($s['tenant']->id)
        ->and($center->created_by)->toBe($s['owner']->id);
});

it('el servicio crea un centro sin autor (invitación pública de 4C): pendiente, sin plaza y con created_by null', function () {
    $s = centersScenario(['max_centers' => 0]);
    $attributes = [...CenterRules::normalizeAll(CenterFactory::payload()), 'status' => Center::STATUS_PENDING];

    $center = inTenant($s['tenant'], fn () => app(CenterService::class)->create($attributes, [$s['a']->id], null));

    expect($center->created_by)->toBeNull()
        ->and($center->status)->toBe(Center::STATUS_PENDING)
        ->and(centerPharmacyIds($s['tenant'], $center))->toBe([$s['a']->id]);
});

it('solo enlaza farmacias visibles del cliente, y al menos una', function () {
    $s = centersScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson('/api/centers', centerPayload([$s['b']->id]))->assertStatus(422)->assertJsonValidationErrors('pharmacy_ids.0');
    $this->postJson('/api/centers', centerPayload([]))->assertStatus(422)->assertJsonValidationErrors('pharmacy_ids');
    $this->postJson('/api/centers', centerPayload([$s['a']->id, $s['a']->id]))->assertStatus(422)->assertJsonValidationErrors('pharmacy_ids.0');
    $this->postJson('/api/centers', centerPayload([$s['a']->id]))->assertCreated()
        ->assertJsonPath('data.can.delete', false);
});

it('sin centers.create no se crea', function () {
    $s = centersScenario();
    $technician = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN);
    $technician->pharmacies()->attach($s['a']->id);
    Sanctum::actingAs($technician);

    $this->postJson('/api/centers', centerPayload([$s['a']->id]))->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
});

it('crear un centro activo exige plaza; pendiente o inactivo no la consume', function () {
    $s = centersScenario(['max_centers' => 1]);
    makeCenter($s['tenant'], [$s['a']]);
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/centers', centerPayload([$s['a']->id]))->assertStatus(422)
        ->assertJsonPath('code', 'PLAN_LIMIT_REACHED')
        ->assertJsonPath('message', 'Has alcanzado el máximo de centros de tu plan. Amplía tu plan en Mi suscripción.');
    $this->postJson('/api/centers', centerPayload([$s['a']->id], ['status' => 'pending']))->assertCreated();
    $this->postJson('/api/centers', centerPayload([$s['a']->id], ['status' => 'inactive']))->assertCreated();
});

it('pasar un centro a activo exige plaza, y uno ya activo se edita aunque no queden plazas', function () {
    $s = centersScenario(['max_centers' => 1]);
    $active = makeCenter($s['tenant'], [$s['a']]);
    $pending = makeCenter($s['tenant'], [$s['a']], ['status' => 'pending']);
    Sanctum::actingAs($s['owner']);

    $this->putJson("/api/centers/{$pending->id}/steps/1", stepBody(1, ['status' => 'active']))->assertStatus(422)
        ->assertJsonPath('code', 'PLAN_LIMIT_REACHED');
    $this->putJson("/api/centers/{$pending->id}/steps/1", stepBody(1, ['status' => 'inactive']))->assertOk()
        ->assertJsonPath('data.status', 'inactive');
    $this->putJson("/api/centers/{$active->id}/steps/1", stepBody(1, ['nombre_centro' => 'Residencia Nueva']))->assertOk()
        ->assertJsonPath('data.nombre_centro', 'Residencia Nueva')
        ->assertJsonPath('data.status', 'active');
});

it('la ficha trae las farmacias y los técnicos visibles y lo que puede hacer quien la pide', function () {
    $s = centersScenario();
    $center = makeCenter($s['tenant'], [$s['a'], $s['b']]);
    $technician = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['name' => 'Tomás', 'last_name' => 'Técnico', 'email' => 'tomas@farmacia.es']);
    $hidden = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN);
    $technician->pharmacies()->attach($s['a']->id);
    $hidden->pharmacies()->attach($s['b']->id);
    $center->technicians()->attach([$technician->id, $hidden->id]);
    Sanctum::actingAs($s['pharmacist']);

    $this->getJson("/api/centers/{$center->id}")->assertOk()
        ->assertJsonPath('data.id', $center->id)
        ->assertJsonPath('data.pharmacies', [['id' => $s['a']->id, 'name' => 'Farmacia A']])
        ->assertJsonPath('data.technicians', [['id' => $technician->id, 'name' => 'Tomás Técnico', 'email' => 'tomas@farmacia.es']])
        ->assertJsonPath('data.can', ['update' => true, 'delete' => false, 'manage_documents' => true, 'download_report' => true])
        ->assertJsonPath('data.horario', ['lunes' => ['inicio' => '09:00', 'fin' => '14:00'], 'miercoles' => ['inicio' => '16:00', 'fin' => '19:00']]);
});

it('edita un paso sin tocar los demás y el paso 6 sustituye las farmacias', function () {
    $s = centersScenario();
    $center = makeCenter($s['tenant'], [$s['a']], ['nombre_centro' => 'Residencia Los Olivos']);
    Sanctum::actingAs($s['owner']);

    $this->putJson("/api/centers/{$center->id}/steps/2", ['tipologia' => ['otros'], 'tipologia_especificar' => 'Personas sin hogar', 'nombre_centro' => 'Ignorado'])
        ->assertOk()
        ->assertJsonPath('data.tipologia', ['otros'])
        ->assertJsonPath('data.tipologia_especificar', 'Personas sin hogar')
        ->assertJsonPath('data.nombre_centro', 'Residencia Los Olivos')
        ->assertJsonPath('data.plazas_autorizadas', 120);

    $this->putJson("/api/centers/{$center->id}/steps/6", stepBody(6, [], [$s['b']->id]))->assertOk()
        ->assertJsonPath('data.pharmacies', [['id' => $s['b']->id, 'name' => 'Farmacia B']]);
    $this->putJson("/api/centers/{$center->id}/steps/6", stepBody(6, ['pharmacy_ids' => []]))->assertStatus(422)
        ->assertJsonValidationErrors('pharmacy_ids');
});

it('al editar un paso guarda null o [] en los campos que oculta una condición', function () {
    $s = centersScenario();
    $center = makeCenter($s['tenant'], [$s['a']]);
    Sanctum::actingAs($s['owner']);

    $this->putJson("/api/centers/{$center->id}/steps/6", stepBody(6, ['tiene_espacio_farmacia' => false], [$s['a']->id]))->assertOk()
        ->assertJsonPath('data.ubicacion_farmacia', [])
        ->assertJsonPath('data.superficie_farmacia', null)
        ->assertJsonPath('data.acceso_sanitario', null)
        ->assertJsonPath('data.senalizado', null)
        ->assertJsonPath('data.nevera', true);
});

it('alta y edición de un paso aplican las mismas reglas', function (int $step, array $overrides, string $error) {
    $s = centersScenario();
    $center = makeCenter($s['tenant'], [$s['a']]);
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/centers', centerPayload([$s['a']->id], $overrides))->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonValidationErrors($error);
    $this->putJson("/api/centers/{$center->id}/steps/{$step}", stepBody($step, $overrides, [$s['a']->id]))->assertStatus(422)
        ->assertJsonValidationErrors($error);
})->with([
    'paso 1' => [1, ['zip' => '4'], 'zip'],
    'paso 2' => [2, ['tipologia' => ['otros']], 'tipologia_especificar'],
    'paso 3' => [3, ['numero_comedores' => 2, 'ubicacion_comedores' => []], 'ubicacion_comedores'],
    'paso 4' => [4, ['cantidad_medicos' => 2], 'medicos'],
    'paso 5' => [5, ['horario' => ['lunes' => ['inicio' => '14:00', 'fin' => '09:00']]], 'horario.lunes.fin'],
    'paso 6' => [6, ['ubicacion_farmacia' => ['planta_2']], 'ubicacion_farmacia.0'],
    'paso 7' => [7, ['auto_admin' => true], 'especificar_auto_admin'],
]);

it('no deja reducir las plantas si la farmacia está en una planta que desaparece', function () {
    $s = centersScenario();
    $center = makeCenter($s['tenant'], [$s['a']], ['ubicacion_farmacia' => ['planta_1']]);
    Sanctum::actingAs($s['owner']);
    $body = ['numero_plantas' => 0, 'camas_por_planta' => ['planta_baja' => 30], 'numero_comedores' => 1, 'ubicacion_comedores' => ['planta_baja']];

    $this->putJson("/api/centers/{$center->id}/steps/3", $body)->assertStatus(422)
        ->assertJsonPath('errors.numero_plantas.0', 'Quita antes esa planta de la ubicación de la farmacia.');

    inTenant($s['tenant'], fn () => $center->update(['ubicacion_farmacia' => ['planta_baja']]));
    $this->putJson("/api/centers/{$center->id}/steps/3", $body)->assertOk()
        ->assertJsonPath('data.numero_plantas', 0)
        ->assertJsonPath('data.camas_por_planta', ['planta_baja' => 30]);
});

it('quien no ve todas las farmacias conserva las que el centro tiene fuera de su alcance', function () {
    $s = centersScenario();
    $center = makeCenter($s['tenant'], [$s['a'], $s['b']]);
    Sanctum::actingAs($s['pharmacist']);

    $this->putJson("/api/centers/{$center->id}/steps/6", stepBody(6, [], [$s['a']->id]))->assertOk()
        ->assertJsonPath('data.pharmacies', [['id' => $s['a']->id, 'name' => 'Farmacia A']]);
    expect(centerPharmacyIds($s['tenant'], $center))->toBe([$s['a']->id, $s['b']->id]);

    $this->putJson("/api/centers/{$center->id}/steps/6", stepBody(6, [], [$s['b']->id]))->assertStatus(422)
        ->assertJsonValidationErrors('pharmacy_ids.0');
});

it('solo existen los pasos 1 a 7 y editar exige centers.update', function () {
    $s = centersScenario();
    $center = makeCenter($s['tenant'], [$s['a']]);
    $technician = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN);
    $technician->pharmacies()->attach($s['a']->id);
    $center->technicians()->attach($technician->id);

    Sanctum::actingAs($s['owner']);
    $this->putJson("/api/centers/{$center->id}/steps/8", stepBody(1))->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    $this->putJson("/api/centers/{$center->id}/steps/0", stepBody(1))->assertNotFound();

    Sanctum::actingAs($technician);
    $this->getJson("/api/centers/{$center->id}")->assertOk();
    $this->putJson("/api/centers/{$center->id}/steps/1", stepBody(1))->assertForbidden();
});

it('la sesión trae el uso del plan: los centros activos de todo el cliente, aunque quien pide no los vea', function () {
    $s = centersScenario();
    makeCenter($s['tenant'], [$s['a']]);
    makeCenter($s['tenant'], [$s['b']]);
    makeCenter($s['tenant'], [$s['a']], ['status' => 'pending']);
    Sanctum::actingAs($s['pharmacist']);

    $this->getJson('/api/auth/me')->assertOk()
        ->assertJsonPath('data.billing.limits.centers', $s['tenant']->limits()->centers)
        ->assertJsonPath('data.billing.usage', ['pharmacies' => 2, 'centers' => 2, 'users' => 2]);
});

it('aísla la ficha, la edición y el enlace de farmacias entre clientes', function () {
    $victim = centersScenario();
    $center = makeCenter($victim['tenant'], [$victim['a']]);
    $intruder = centersScenario();

    assertTenantIsolation($this, $intruder['owner'], $center->id, [
        'show' => '/api/centers/{id}',
        'update' => ['/api/centers/{id}/steps/2', ['tipologia' => ['otros'], 'tipologia_especificar' => 'X']],
    ]);
    $this->postJson('/api/centers', centerPayload([$victim['a']->id]))->assertStatus(422)->assertJsonValidationErrors('pharmacy_ids.0');
});
```

En `api/tests/Feature/Billing/PlanLimitsTest.php`, sustituir la primera prueba (`'cuenta farmacias y usuarios activos no eliminados del cliente, y 0 centros sin contador'`) por:

```php
it('cuenta farmacias, usuarios activos y centros activos no eliminados del cliente', function () {
    $tenant = makeTenant();
    makeTenantUser($tenant, role: BaseRole::OWNER);
    makeTenantUser($tenant)->delete();
    makeTenantUser($tenant, attributes: ['active' => false]);
    inTenant($tenant, fn () => Pharmacy::factory()->count(2)->create());
    makeCenter($tenant);
    makeCenter($tenant, attributes: ['status' => 'pending']);
    makeCenter($tenant, attributes: ['status' => 'inactive']);
    $deleted = makeCenter($tenant);
    inTenant($tenant, fn () => $deleted->delete());
    $other = makeTenant();
    makeTenantUser($other);
    inTenant($other, fn () => Pharmacy::factory()->create());
    makeCenter($other);

    expect(app(PlanUsage::class)->for($tenant)->toArray())->toBe(['pharmacies' => 2, 'centers' => 1, 'users' => 1]);
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Centers/CentersTest.php tests/Feature/Billing/PlanLimitsTest.php`
Resultado esperado: FAIL con 404 en `POST /api/centers` (la ruta no existe) y `centers` = 0 en `PlanLimitsTest`.

- [ ] **Paso 3: Implementar**

`api/app/Http/Requests/Centers/StoreCenterRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Alta de un centro: el cuerpo completo de los 7 pasos (anexo del hito 4) y sus farmacias.
 */
class StoreCenterRequest extends FormRequest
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
        $actor = $this->user();
        assert($actor instanceof User);

        return [...CenterRules::forCreate($this->all()), ...CenterRules::pharmacyIds($actor)];
    }

    /**
     * @return array<string, mixed>
     */
    public function centerAttributes(): array
    {
        return CenterRules::normalizeAll($this->validated());
    }

    /**
     * @return list<int>
     */
    public function pharmacyIds(): array
    {
        return array_values(array_map('intval', (array) $this->validated('pharmacy_ids')));
    }
}
```

`api/app/Http/Requests/Centers/UpdateCenterStepRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers;

use App\Models\Center;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Edición de un paso del centro: las mismas reglas que el alta, solo con los campos del paso. Las condiciones que miran
 * otros pasos usan lo guardado.
 */
class UpdateCenterStepRequest extends FormRequest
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
        $rules = CenterRules::forStep($this->step(), $this->center(), $this->all());

        if ($this->step() === 6) {
            $actor = $this->user();
            assert($actor instanceof User);
            $rules = [...$rules, ...CenterRules::pharmacyIds($actor)];
        }

        return $rules;
    }

    public function step(): int
    {
        return (int) $this->route('step');
    }

    public function center(): Center
    {
        $center = $this->route('center');
        assert($center instanceof Center);

        return $center;
    }

    /**
     * @return array<string, mixed>
     */
    public function stepAttributes(): array
    {
        return CenterRules::step($this->step())->normalize($this->validated());
    }

    /**
     * Farmacias del paso 6; null en los demás pasos.
     *
     * @return list<int>|null
     */
    public function pharmacyIds(): ?array
    {
        return $this->step() === 6 ? array_values(array_map('intval', (array) $this->validated('pharmacy_ids'))) : null;
    }
}
```

`api/app/Services/Centers/CenterService.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Centers;

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\User;
use App\Support\Billing\PlanLimits;
use App\Support\Tenancy\TenantLock;
use Illuminate\Support\Facades\DB;

final class CenterService
{
    public function __construct(
        private readonly TenantLock $lock,
        private readonly PlanLimits $limits,
    ) {}

    /**
     * Alta. Un centro activo ocupa una plaza del plan; pendiente o inactivo, no. Sin $actor (invitación pública, 4C)
     * el centro queda sin autor.
     *
     * @param  array<string, mixed>  $attributes  columnas normalizadas de los 7 pasos
     * @param  list<int>  $pharmacyIds
     */
    public function create(array $attributes, array $pharmacyIds, ?User $actor): Center
    {
        return DB::transaction(function () use ($attributes, $pharmacyIds, $actor): Center {
            $tenant = $this->lock->acquire();

            if (($attributes['status'] ?? null) === Center::STATUS_ACTIVE) {
                $this->limits->assertCanAdd($tenant, 'centers');
            }

            $center = new Center($attributes);
            $center->forceFill(['created_by' => $actor?->id])->save();
            $center->pharmacies()->sync($pharmacyIds);

            return $center->refresh();
        });
    }

    /**
     * Guarda los campos de un paso. Paso 1: pasar a activo desde otro estado exige plaza. Paso 6: sustituye las farmacias.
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

            $center->fill($attributes)->save();

            if ($pharmacyIds !== null) {
                $center->pharmacies()->sync($this->withHiddenPharmacies($center, $pharmacyIds, $actor));
            }

            return $center;
        });
    }

    /**
     * Quien no ve todas las farmacias solo cambia las suyas: las que el centro tiene fuera de su alcance se conservan.
     *
     * @param  list<int>  $requested
     * @return list<int>
     */
    private function withHiddenPharmacies(Center $center, array $requested, User $actor): array
    {
        if ($actor->hasAllPharmacies()) {
            return $requested;
        }

        $hidden = $center->pharmacies()
            ->whereNotIn('pharmacies.id', Pharmacy::query()->visibleTo($actor)->select('pharmacies.id'))
            ->pluck('pharmacies.id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return array_values(array_unique([...$requested, ...$hidden]));
    }
}
```

`api/app/Http/Resources/CenterResource.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\User;
use App\Services\Files\FileStorage;
use App\Support\Centers\CenterFields;
use App\Support\Centers\CenterFloors;
use App\Support\Centers\CenterOptions;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Ficha completa del centro (§3.3 del hito 4). Usar siempre CenterResource::detail(): las farmacias y los técnicos
 * dependen de quien consulta.
 *
 * @mixin Center
 */
class CenterResource extends JsonResource
{
    public static function detail(Center $center, User $viewer): self
    {
        $center->load([
            'avatar',
            'pharmacies' => fn (BelongsToMany $q) => $q->visibleTo($viewer)->orderBy('pharmacies.name'),
            'technicians' => fn (BelongsToMany $q) => $q->visibleTo($viewer)->orderBy('users.name'),
        ]);

        return new self($center);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        assert($viewer instanceof User);
        $center = $this->resource;
        assert($center instanceof Center);
        $avatar = $this->avatar;

        $fields = [];

        foreach (CenterFields::COLUMNS as $column) {
            $fields[$column] = self::present($column, $center->getAttribute($column));
        }

        return [
            'id' => $this->id,
            ...$fields,
            'consent_at' => $this->consent_at?->toIso8601String(),
            'latitude' => $this->latitude === null ? null : (float) $this->latitude,
            'longitude' => $this->longitude === null ? null : (float) $this->longitude,
            'avatar_url' => $avatar === null ? null : app(FileStorage::class)->temporaryUrl($avatar)['url'],
            'pharmacies' => $this->pharmacies->map(fn (Pharmacy $p): array => ['id' => $p->id, 'name' => $p->name])->values()->all(),
            'technicians' => $this->technicians->map(fn (User $u): array => [
                'id' => $u->id,
                'name' => trim($u->name.' '.$u->last_name),
                'email' => $u->email,
            ])->values()->all(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
            'can' => [
                'update' => $viewer->can('update', $center),
                'delete' => $viewer->can('delete', $center),
                'manage_documents' => $viewer->can('manageDocuments', $center),
                'download_report' => $viewer->can('downloadReport', $center),
            ],
        ];
    }

    /**
     * Listas siempre como array (nunca null); objetos como objeto JSON, con plantas y días en su orden.
     */
    private static function present(string $column, mixed $value): mixed
    {
        return match (true) {
            in_array($column, CenterFields::LISTS, true) => is_array($value) ? array_values($value) : [],
            $value === null => null,
            $column === 'camas_por_planta' => (object) CenterFloors::ordered((array) $value),
            $column === 'horario' => (object) CenterOptions::orderByList('dias_semana', (array) $value),
            in_array($column, CenterFields::OBJECTS, true) => (object) $value,
            default => $value,
        };
    }
}
```

`api/app/Http/Controllers/Centers/CenterController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Centers;

use App\Http\Controllers\Controller;
use App\Http\Requests\Centers\StoreCenterRequest;
use App\Http\Requests\Centers\UpdateCenterStepRequest;
use App\Http\Resources\CenterResource;
use App\Models\Center;
use App\Models\User;
use App\Services\Centers\CenterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CenterController extends Controller
{
    public function __construct(private readonly CenterService $centers) {}

    public function store(StoreCenterRequest $request): JsonResponse
    {
        $actor = $this->actor($request);
        $center = $this->centers->create($request->centerAttributes(), $request->pharmacyIds(), $actor);

        return CenterResource::detail($center, $actor)->response()->setStatusCode(201);
    }

    public function show(Request $request, Center $center): CenterResource
    {
        return CenterResource::detail($center, $this->actor($request));
    }

    public function updateStep(UpdateCenterStepRequest $request, Center $center): CenterResource
    {
        $actor = $this->actor($request);
        $center = $this->centers->updateStep($center, $request->step(), $request->stepAttributes(), $request->pharmacyIds(), $actor);

        return CenterResource::detail($center, $actor);
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
```

`api/routes/api.php`:
- Añadir a los `use`: `use App\Http\Controllers\Centers\CenterController;` y `use App\Models\Center;`.
- Dentro del grupo `['auth:sanctum', 'tenant']`, después de `Route::get('/permissions', …)`, añadir:

```php

    Route::post('/centers', [CenterController::class, 'store'])->can('create', Center::class);
    Route::get('/centers/{center}', [CenterController::class, 'show'])->can('view', 'center');
    Route::put('/centers/{center}/steps/{step}', [CenterController::class, 'updateStep'])->where('step', '[1-7]')->can('update', 'center');
```

`api/app/Providers/AppServiceProvider.php`:
- Añadir a los `use`: `use App\Models\Center;`.
- En `boot()`, después del contador de `users`, añadir:

```php
        // Plazas de «centros»: solo los centros activos no borrados (hito 4, §2).
        PlanUsage::registerCounter('centers', fn (): int => Center::query()->where('status', Center::STATUS_ACTIVE)->count());
```

`api/app/Services/Auth/SessionPayload.php` (uso del plan en la sesión, para que la web adelante el límite de centros):
- Añadir a los `use`: `use App\Support\Billing\PlanUsage;`.
- Sustituir el constructor por:

```php
    public function __construct(
        private readonly TenantContext $context,
        private readonly PlanUsage $usage,
    ) {}
```

- En el array `'billing'`, añadir después de `'limits' => $tenant->limits()->toArray(),`:

```php
                    // Uso actual del plan (todo el cliente, no lo que ve el usuario): la web adelanta los límites.
                    'usage' => $this->usage->for($tenant)->toArray(),
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Centers tests/Feature/Billing/PlanLimitsTest.php tests/Feature/Security`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): alta, ficha y edición por pasos de centros con plazas del plan

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 5: Listado, catálogo de opciones, borrado y papelera

**Archivos:**
- Crear: `api/app/Http/Resources/CenterListResource.php`, `api/app/Http/Controllers/Centers/CenterOptionsController.php`, `api/app/Http/Requests/Centers/RestoreCenterRequest.php`
- Modificar: `api/app/Http/Controllers/Centers/CenterController.php`, `api/app/Services/Centers/CenterService.php`, `api/routes/api.php`
- Test: `api/tests/Feature/Centers/CenterListTest.php`

**Interfaces:**
- Consume: `Center::visibleTo()`, `CenterOptions::forApi()`, `CenterRules::pharmacyIds()`, `ListQuery`, `ApiResponse::paginated()`.
- Produce:
  - `GET /centers` con búsqueda, orden, filtros y papelera; `GET /centers/options`; `DELETE /centers/{id}`; `POST /centers/{id}/restore`.
  - `CenterController::index(Request)`, `destroy(Center)`, `restore(RestoreCenterRequest, Center)` y el método privado `listing(Request, ?Pharmacy)` (lo reutiliza la tarea 6).
  - `CenterService::delete(Center): void` y `restore(Center $center, ?array $pharmacyIds): Center`.
  - `CenterListResource` con la forma `CenterListItem` del contrato.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Centers/CenterListTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Laravel\Sanctum\Sanctum;

/**
 * Farmacias A y B. «Los Olivos» (A, Valencia, activo), «Los Pinos» (A, Alicante, pendiente) y «El Mar» (B, Castellón, inactivo).
 *
 * @param  array<string, mixed>  $tenantAttributes
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, owner: User, pharmacist: User, olivos: Center, pinos: Center, mar: Center}
 */
function centerListScenario(array $tenantAttributes = []): array
{
    $tenant = makeTenant($tenantAttributes);
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $pharmacist->pharmacies()->attach($a->id);
    $olivos = makeCenter($tenant, [$a], ['nombre_centro' => 'Residencia Los Olivos', 'ciudad' => 'Valencia']);
    $pinos = makeCenter($tenant, [$a], ['nombre_centro' => 'Residencia Los Pinos', 'ciudad' => 'Alicante', 'status' => 'pending']);
    $mar = makeCenter($tenant, [$b], ['nombre_centro' => 'Residencia El Mar', 'ciudad' => 'Castellón', 'status' => 'inactive']);

    return compact('tenant', 'a', 'b', 'owner', 'pharmacist', 'olivos', 'pinos', 'mar');
}

/**
 * @return list<string>
 */
function listedCenterNames(mixed $response): array
{
    return array_column($response->json('data'), 'nombre_centro');
}

it('el titular lista los centros con la forma de listado', function () {
    $s = centerListScenario();
    Sanctum::actingAs($s['owner']);

    $response = $this->getJson('/api/centers?sort=nombre_centro')->assertOk()->assertJsonPath('meta.total', 3);

    expect(listedCenterNames($response))->toBe(['Residencia El Mar', 'Residencia Los Olivos', 'Residencia Los Pinos'])
        ->and($response->json('data.1'))->toBe([
            'id' => $s['olivos']->id,
            'nombre_centro' => 'Residencia Los Olivos',
            'ciudad' => 'Valencia',
            'provincia' => 'Valencia',
            'status' => 'active',
            'plazas_autorizadas' => 120,
            'plazas_ocupadas' => 110,
            'avatar_url' => null,
            'pharmacies' => [['id' => $s['a']->id, 'name' => 'Farmacia A']],
            'deleted_at' => null,
        ]);
});

it('busca por nombre o ciudad, filtra por estado y farmacia y ordena', function () {
    $s = centerListScenario();
    Sanctum::actingAs($s['owner']);

    expect(listedCenterNames($this->getJson('/api/centers?search=castell')))->toBe(['Residencia El Mar'])
        ->and(listedCenterNames($this->getJson('/api/centers?search=pinos')))->toBe(['Residencia Los Pinos'])
        ->and(listedCenterNames($this->getJson('/api/centers?filter[status]=pending')))->toBe(['Residencia Los Pinos'])
        ->and(listedCenterNames($this->getJson("/api/centers?filter[pharmacy]={$s['b']->id}")))->toBe(['Residencia El Mar'])
        ->and(listedCenterNames($this->getJson('/api/centers?sort=-ciudad')))->toBe(['Residencia Los Olivos', 'Residencia El Mar', 'Residencia Los Pinos'])
        ->and(listedCenterNames($this->getJson('/api/centers?sort=status')))->toBe(['Residencia Los Olivos', 'Residencia El Mar', 'Residencia Los Pinos']);
});

it('el farmacéutico solo lista los centros de sus farmacias y no filtra por farmacias ajenas', function () {
    $s = centerListScenario();
    Sanctum::actingAs($s['pharmacist']);

    expect(listedCenterNames($this->getJson('/api/centers?sort=nombre_centro')))->toBe(['Residencia Los Olivos', 'Residencia Los Pinos'])
        ->and(listedCenterNames($this->getJson("/api/centers?filter[pharmacy]={$s['b']->id}")))->toBe([]);
    $this->getJson("/api/centers/{$s['mar']->id}")->assertNotFound();
});

it('el catálogo de opciones devuelve las 29 listas con valor y etiqueta', function () {
    $s = centerListScenario();
    Sanctum::actingAs($s['pharmacist']);

    $response = $this->getJson('/api/centers/options')->assertOk()
        ->assertJsonPath('data.estados_centro.0', ['value' => 'active', 'label' => 'Activo'])
        ->assertJsonPath('data.plantas.0', ['value' => 'planta_baja', 'label' => 'Planta Baja'])
        ->assertJsonPath('data.dias_semana.6', ['value' => 'domingo', 'label' => 'Domingo']);
    expect(array_keys($response->json('data')))->toHaveCount(29);

    Sanctum::actingAs(makeTenantUser($s['tenant'], role: BaseRole::DRIVER));
    $this->getJson('/api/centers/options')->assertForbidden();
    $this->getJson('/api/centers')->assertForbidden();
});

it('borrar manda el centro a la papelera, que solo ve quien tiene centers.delete', function () {
    $s = centerListScenario();
    Sanctum::actingAs($s['pharmacist']);
    $this->deleteJson("/api/centers/{$s['olivos']->id}")->assertForbidden();
    $this->getJson('/api/centers?filter[trashed]=only')->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN')
        ->assertJsonPath('message', 'No tienes permiso para ver los centros eliminados.');

    Sanctum::actingAs($s['owner']);
    $this->deleteJson("/api/centers/{$s['olivos']->id}")->assertNoContent();

    expect(listedCenterNames($this->getJson('/api/centers')))->not->toContain('Residencia Los Olivos');
    $trashed = $this->getJson('/api/centers?filter[trashed]=only')->assertOk()->assertJsonPath('meta.total', 1);
    expect($trashed->json('data.0.nombre_centro'))->toBe('Residencia Los Olivos')
        ->and($trashed->json('data.0.deleted_at'))->not->toBeNull();
    $this->getJson("/api/centers/{$s['olivos']->id}")->assertNotFound();
    expect(inTenant($s['tenant'], fn () => $s['olivos']->pharmacies()->count()))->toBe(1);
});

it('restaura un centro con sus farmacias y sin centers.delete responde 403', function () {
    $s = centerListScenario();
    inTenant($s['tenant'], fn () => $s['olivos']->delete());

    Sanctum::actingAs($s['pharmacist']);
    $this->postJson("/api/centers/{$s['olivos']->id}/restore")->assertForbidden();

    Sanctum::actingAs($s['owner']);
    $this->postJson("/api/centers/{$s['olivos']->id}/restore", ['pharmacy_ids' => [$s['b']->id]])->assertOk()
        ->assertJsonPath('data.deleted_at', null)
        ->assertJsonPath('data.pharmacies', [['id' => $s['a']->id, 'name' => 'Farmacia A']]);
    $this->getJson("/api/centers/{$s['olivos']->id}")->assertOk();
});

it('un centro sin farmacias vivas pide pharmacy_ids para restaurarse', function () {
    $s = centerListScenario();
    inTenant($s['tenant'], function () use ($s): void {
        $s['mar']->delete();
        $s['b']->delete();
    });
    Sanctum::actingAs($s['owner']);

    $this->postJson("/api/centers/{$s['mar']->id}/restore")->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonPath('errors.pharmacy_ids.0', 'Este centro ya no tiene farmacias. Elige al menos una para restaurarlo.');
    $this->postJson("/api/centers/{$s['mar']->id}/restore", ['pharmacy_ids' => [999999]])->assertStatus(422)
        ->assertJsonValidationErrors('pharmacy_ids.0');
    $this->postJson("/api/centers/{$s['mar']->id}/restore", ['pharmacy_ids' => [$s['a']->id]])->assertOk()
        ->assertJsonPath('data.pharmacies', [['id' => $s['a']->id, 'name' => 'Farmacia A']]);
});

it('restaurar un centro activo exige plaza; uno pendiente no', function () {
    $s = centerListScenario(['max_centers' => 1]);
    inTenant($s['tenant'], function () use ($s): void {
        $s['olivos']->delete();
        $s['pinos']->delete();
    });
    makeCenter($s['tenant'], [$s['a']]);
    Sanctum::actingAs($s['owner']);

    $this->postJson("/api/centers/{$s['olivos']->id}/restore")->assertStatus(422)->assertJsonPath('code', 'PLAN_LIMIT_REACHED');
    expect(inTenant($s['tenant'], fn () => Center::onlyTrashed()->whereKey($s['olivos']->id)->exists()))->toBeTrue();
    $this->postJson("/api/centers/{$s['pinos']->id}/restore")->assertOk()->assertJsonPath('data.status', 'pending');
});

it('aísla el listado, el borrado y la restauración entre clientes', function () {
    $victim = centerListScenario();
    $intruder = centerListScenario();
    inTenant($victim['tenant'], fn () => $victim['pinos']->delete());

    assertTenantIsolation($this, $intruder['owner'], $victim['olivos']->id, [
        'list' => '/api/centers',
        'delete' => '/api/centers/{id}',
        'post' => ['/api/centers/{id}/restore'],
    ]);
    assertTenantIsolation($this, $intruder['owner'], $victim['pinos']->id, [
        'list' => '/api/centers?filter[trashed]=only',
        'post' => ['/api/centers/{id}/restore'],
    ]);
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Centers/CenterListTest.php`
Resultado esperado: FAIL con 405 en `GET /api/centers` (solo existe `POST`) y 404 en `/api/centers/options`.

- [ ] **Paso 3: Implementar**

`api/app/Http/Resources/CenterListResource.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Center;
use App\Models\Pharmacy;
use App\Services\Files\FileStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Fila del listado de centros. Necesita `avatar` y `pharmacies` (solo las visibles) cargadas.
 *
 * @mixin Center
 */
class CenterListResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $avatar = $this->avatar;

        return [
            'id' => $this->id,
            'nombre_centro' => $this->nombre_centro,
            'ciudad' => $this->ciudad,
            'provincia' => $this->provincia,
            'status' => $this->status,
            'plazas_autorizadas' => $this->plazas_autorizadas,
            'plazas_ocupadas' => $this->plazas_ocupadas,
            'avatar_url' => $avatar === null ? null : app(FileStorage::class)->temporaryUrl($avatar)['url'],
            'pharmacies' => $this->pharmacies->map(fn (Pharmacy $p): array => ['id' => $p->id, 'name' => $p->name])->values()->all(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
        ];
    }
}
```

`api/app/Http/Controllers/Centers/CenterOptionsController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Centers;

use App\Http\Controllers\Controller;
use App\Support\Centers\CenterOptions;
use Illuminate\Http\JsonResponse;

class CenterOptionsController extends Controller
{
    /**
     * Catálogo {lista: [{value, label}]} de config/gesfar/center_options.php.
     */
    public function __invoke(): JsonResponse
    {
        return response()->json(['data' => CenterOptions::forApi()]);
    }
}
```

`api/app/Http/Requests/Centers/RestoreCenterRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Restaurar un centro de la papelera. pharmacy_ids solo se usa si al centro no le queda ninguna farmacia viva.
 */
class RestoreCenterRequest extends FormRequest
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
        $actor = $this->user();
        assert($actor instanceof User);

        return CenterRules::pharmacyIds($actor, required: false);
    }

    /**
     * @return list<int>|null
     */
    public function pharmacyIds(): ?array
    {
        $ids = $this->validated('pharmacy_ids');

        return is_array($ids) ? array_values(array_map('intval', $ids)) : null;
    }
}
```

`api/app/Services/Centers/CenterService.php`:
- Añadir a los `use`: `use Illuminate\Validation\ValidationException;`.
- Añadir estos métodos después de `updateStep()`:

```php
    /**
     * Borrado lógico: conserva farmacias, técnicos y documentos para poder restaurarlo.
     */
    public function delete(Center $center): void
    {
        $center->delete();
    }

    /**
     * Restaura de la papelera. Si sus farmacias se borraron mientras tanto, exige otras (pharmacy_ids); si siguen vivas,
     * pharmacy_ids se ignora. Un centro activo vuelve a ocupar plaza.
     *
     * @param  list<int>|null  $pharmacyIds
     */
    public function restore(Center $center, ?array $pharmacyIds): Center
    {
        return DB::transaction(function () use ($center, $pharmacyIds): Center {
            $tenant = $this->lock->acquire();
            $center->refresh();

            if (! $center->trashed()) {
                return $center;
            }

            if (! $center->pharmacies()->exists()) {
                if ($pharmacyIds === null) {
                    throw ValidationException::withMessages([
                        'pharmacy_ids' => ['Este centro ya no tiene farmacias. Elige al menos una para restaurarlo.'],
                    ]);
                }

                $center->pharmacies()->sync($pharmacyIds);
            }

            if ($center->status === Center::STATUS_ACTIVE) {
                $this->limits->assertCanAdd($tenant, 'centers');
            }

            $center->restore();

            return $center;
        });
    }
```

`api/app/Http/Controllers/Centers/CenterController.php`:
- Añadir a los `use`: `use App\Exceptions\ApiException;`, `use App\Http\Requests\Centers\RestoreCenterRequest;`, `use App\Http\Resources\CenterListResource;`, `use App\Models\Pharmacy;`, `use App\Support\Api\ApiResponse;`, `use App\Support\Api\ListQuery;`, `use Illuminate\Database\Eloquent\Builder;`, `use Illuminate\Database\Eloquent\Relations\BelongsToMany;` y `use Illuminate\Http\Response;`.
- Añadir estos métodos antes de `store()`:

```php
    public function index(Request $request): JsonResponse
    {
        return $this->listing($request, null);
    }
```

- Añadir estos métodos después de `updateStep()`:

```php
    public function destroy(Center $center): Response
    {
        $this->centers->delete($center);

        return response()->noContent();
    }

    public function restore(RestoreCenterRequest $request, Center $center): CenterResource
    {
        return CenterResource::detail($this->centers->restore($center, $request->pharmacyIds()), $this->actor($request));
    }

    /**
     * Listado de centros visibles (§3.3 del hito 4), opcionalmente de una farmacia.
     */
    private function listing(Request $request, ?Pharmacy $pharmacy): JsonResponse
    {
        $actor = $this->actor($request);
        $search = ListQuery::stringParam($request, 'search');
        $status = ListQuery::filter($request, 'status');
        $pharmacyFilter = ListQuery::filter($request, 'pharmacy');
        $trashed = ListQuery::filter($request, 'trashed') === 'only';

        if ($trashed && ! $actor->checkPermissionTo('centers.delete')) {
            throw ApiException::forbidden('No tienes permiso para ver los centros eliminados.');
        }

        $query = Center::query()->visibleTo($actor)
            ->with(['avatar', 'pharmacies' => fn (BelongsToMany $q) => $q->visibleTo($actor)->orderBy('pharmacies.name')])
            ->when($trashed, fn (Builder $q) => $q->onlyTrashed())
            ->when($search !== null, function (Builder $q) use ($search): void {
                $term = ListQuery::like((string) $search);
                $q->where(fn (Builder $w) => $w->where('nombre_centro', 'like', $term)->orWhere('ciudad', 'like', $term));
            })
            ->when($status !== null, fn (Builder $q) => $q->where('status', $status))
            // La farmacia del filtro también tiene que ser visible: si no, el filtro revelaría qué centros atiende.
            ->when($pharmacyFilter !== null, fn (Builder $q) => $q->whereHas('pharmacies', fn (Builder $p) => $p
                ->visibleTo($actor)
                ->whereKey((int) $pharmacyFilter)));

        if ($pharmacy !== null) {
            $query->whereHas('pharmacies', fn (Builder $p) => $p->whereKey($pharmacy->id));
        }

        ListQuery::applySort($query, $request, ['nombre_centro', 'ciudad', 'status', 'created_at'], '-created_at');

        return ApiResponse::paginated($query->paginate(ListQuery::perPage($request)), CenterListResource::class);
    }
```

`api/routes/api.php`:
- Añadir a los `use`: `use App\Http\Controllers\Centers\CenterOptionsController;`.
- Justo **antes** de `Route::post('/centers', …)` (las dos primeras deben ir antes de `/centers/{center}`), añadir:

```php
    Route::get('/centers', [CenterController::class, 'index'])->can('viewAny', Center::class);
    Route::get('/centers/options', CenterOptionsController::class)->can('viewAny', Center::class);
```

- Después de `Route::put('/centers/{center}/steps/{step}', …)`, añadir:

```php
    Route::delete('/centers/{center}', [CenterController::class, 'destroy'])->can('delete', 'center');
    Route::post('/centers/{center}/restore', [CenterController::class, 'restore'])->withTrashed()->can('restore', 'center');
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Centers tests/Feature/Security`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): listado, opciones, borrado y papelera de centros

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 6: Farmacias de los centros (borrar una farmacia exclusiva y `GET /pharmacies/{id}/centers`)

**Archivos:**
- Modificar: `api/app/Services/Pharmacies/PharmacyService.php`, `api/app/Http/Controllers/Centers/CenterController.php`, `api/routes/api.php`
- Test: `api/tests/Feature/Centers/CenterPharmaciesTest.php`

**Interfaces:**
- Consume: `Pharmacy::centers()` (tarea 1), `CenterController::listing()` (tarea 5), `PharmacyPolicy::view`.
- Produce:
  - `PharmacyService::delete()`: dentro del bloqueo existente, 409 `RESOURCE_IN_USE` si la farmacia es la única farmacia viva de algún centro no borrado; si no, la quita de `center_pharmacy` (también de los centros en la papelera) y la borra.
  - `CenterController::forPharmacy(Request, Pharmacy): JsonResponse` y la ruta `GET /pharmacies/{pharmacy}/centers` (`view` de la farmacia + `viewAny` de centros).

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Centers/CenterPharmaciesTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * Farmacias A, B y C. «Solo A» (A), «A y B» (A y B) y «Solo B» (B). Farmacéutico de B.
 *
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, c: Pharmacy, owner: User, pharmacistB: User, onlyA: Center, ab: Center, onlyB: Center}
 */
function centerPharmaciesScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $c = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia C']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacistB = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $pharmacistB->pharmacies()->attach($b->id);
    $onlyA = makeCenter($tenant, [$a], ['nombre_centro' => 'Solo A']);
    $ab = makeCenter($tenant, [$a, $b], ['nombre_centro' => 'A y B']);
    $onlyB = makeCenter($tenant, [$b], ['nombre_centro' => 'Solo B']);

    return compact('tenant', 'a', 'b', 'c', 'owner', 'pharmacistB', 'onlyA', 'ab', 'onlyB');
}

it('no deja borrar la única farmacia de un centro', function () {
    $s = centerPharmaciesScenario();
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/pharmacies/{$s['a']->id}")->assertStatus(409)
        ->assertJsonPath('code', 'RESOURCE_IN_USE')
        ->assertJsonPath('message', 'Esta farmacia atiende en exclusiva a 1 centro. Asígnale otra farmacia o bórralo antes.');

    makeCenter($s['tenant'], [$s['a']]);
    $this->deleteJson("/api/pharmacies/{$s['a']->id}")->assertStatus(409)
        ->assertJsonPath('message', 'Esta farmacia atiende en exclusiva a 2 centros. Asígnales otra farmacia o bórralos antes.');

    expect(inTenant($s['tenant'], fn () => Pharmacy::query()->whereKey($s['a']->id)->exists()))->toBeTrue();
});

it('borra una farmacia que no es exclusiva y la quita de todos sus centros, también de la papelera', function () {
    $s = centerPharmaciesScenario();
    inTenant($s['tenant'], fn () => $s['onlyA']->delete());
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/pharmacies/{$s['a']->id}")->assertNoContent();

    expect(DB::table('center_pharmacy')->where('pharmacy_id', $s['a']->id)->count())->toBe(0)
        ->and(DB::table('center_pharmacy')->where('center_id', $s['ab']->id)->pluck('pharmacy_id')->map(fn ($id): int => (int) $id)->all())->toBe([$s['b']->id]);
});

it('solo cuentan las farmacias vivas: si la otra farmacia del centro está borrada, esta es exclusiva', function () {
    $s = centerPharmaciesScenario();
    // Borrado directo del modelo: la fila de center_pharmacy de B se queda, como un dato antiguo.
    inTenant($s['tenant'], fn () => $s['b']->delete());
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/pharmacies/{$s['a']->id}")->assertStatus(409)
        ->assertJsonPath('message', 'Esta farmacia atiende en exclusiva a 2 centros. Asígnales otra farmacia o bórralos antes.');
});

it('lista los centros visibles que atiende una farmacia', function () {
    $s = centerPharmaciesScenario();
    Sanctum::actingAs($s['owner']);

    $response = $this->getJson("/api/pharmacies/{$s['a']->id}/centers?sort=nombre_centro")->assertOk()->assertJsonPath('meta.total', 2);
    expect(array_column($response->json('data'), 'nombre_centro'))->toBe(['A y B', 'Solo A'])
        ->and($response->json('data.0.pharmacies'))->toBe([['id' => $s['a']->id, 'name' => 'Farmacia A'], ['id' => $s['b']->id, 'name' => 'Farmacia B']]);
    $this->getJson("/api/pharmacies/{$s['a']->id}/centers?search=solo")->assertOk()->assertJsonPath('meta.total', 1);
    $this->getJson("/api/pharmacies/{$s['c']->id}/centers")->assertOk()->assertJsonPath('meta.total', 0);

    Sanctum::actingAs($s['pharmacistB']);
    $this->getJson("/api/pharmacies/{$s['b']->id}/centers")->assertOk()->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.pharmacies', fn (array $pharmacies) => ! in_array('Farmacia A', array_column($pharmacies, 'name'), true));
    $this->getJson("/api/pharmacies/{$s['a']->id}/centers")->assertNotFound();
});

it('exige ver la farmacia y centers.view', function () {
    $s = centerPharmaciesScenario();
    $technician = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN);
    $technician->pharmacies()->attach($s['b']->id);
    $pharmaciesOnly = makeTenantUser($s['tenant'], ['pharmacies.view']);
    $pharmaciesOnly->pharmacies()->attach($s['b']->id);

    Sanctum::actingAs($technician);
    $this->getJson("/api/pharmacies/{$s['b']->id}/centers")->assertForbidden();
    Sanctum::actingAs($pharmaciesOnly);
    $this->getJson("/api/pharmacies/{$s['b']->id}/centers")->assertForbidden();
});

it('aísla los centros de una farmacia entre clientes', function () {
    $victim = centerPharmaciesScenario();
    $intruder = centerPharmaciesScenario();

    assertTenantIsolation($this, $intruder['owner'], $victim['a']->id, [
        'show' => '/api/pharmacies/{id}/centers',
        'delete' => '/api/pharmacies/{id}',
    ]);
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Centers/CenterPharmaciesTest.php`
Resultado esperado: FAIL: `DELETE /api/pharmacies/{a}` responde 204 en vez de 409 y `GET /api/pharmacies/{id}/centers` responde 404.

- [ ] **Paso 3: Implementar**

`api/app/Services/Pharmacies/PharmacyService.php`:
- Añadir a los `use`: `use App\Models\Center;` y `use Illuminate\Database\Eloquent\Builder;`.
- Sustituir `delete()` por:

```php
    public function delete(Pharmacy $pharmacy): void
    {
        DB::transaction(function () use ($pharmacy): void {
            $this->lock->acquire();

            if (Pharmacy::query()->count() <= 1) {
                throw new ApiException(ErrorCode::LastPharmacy, 'No se puede eliminar la única farmacia de la cuenta.', 422);
            }

            $this->assertNotExclusiveForCenters($pharmacy);

            $pharmacy->users()->detach();
            // También de los centros en la papelera: al restaurarlos, si no les queda farmacia, se pide otra.
            $pharmacy->centers()->detach();
            $pharmacy->delete();
        });
    }

    /**
     * Todo centro no borrado debe conservar al menos una farmacia viva (hito 4, §2).
     */
    private function assertNotExclusiveForCenters(Pharmacy $pharmacy): void
    {
        $exclusive = Center::query()
            ->whereHas('pharmacies', fn (Builder $q) => $q->whereKey($pharmacy->id))
            ->whereDoesntHave('pharmacies', fn (Builder $q) => $q->whereKeyNot($pharmacy->id))
            ->count();

        if ($exclusive === 0) {
            return;
        }

        $message = $exclusive === 1
            ? 'Esta farmacia atiende en exclusiva a 1 centro. Asígnale otra farmacia o bórralo antes.'
            : "Esta farmacia atiende en exclusiva a {$exclusive} centros. Asígnales otra farmacia o bórralos antes.";

        throw new ApiException(ErrorCode::ResourceInUse, $message, 409);
    }
```

`api/app/Http/Controllers/Centers/CenterController.php`: añadir después de `index()`:

```php
    /**
     * Centros visibles que atiende una farmacia (pestaña «Centros» de la ficha de farmacia).
     */
    public function forPharmacy(Request $request, Pharmacy $pharmacy): JsonResponse
    {
        return $this->listing($request, $pharmacy);
    }
```

`api/routes/api.php`: después de `Route::post('/pharmacies/{pharmacy}/files', …)`, añadir:

```php
    Route::get('/pharmacies/{pharmacy}/centers', [CenterController::class, 'forPharmacy'])
        ->can('view', 'pharmacy')
        ->can('viewAny', Center::class);
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Centers tests/Feature/Pharmacies tests/Feature/Security`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): farmacias exclusivas de centros y centros de una farmacia

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 7: Técnicos de los centros (`PUT /centers/{id}/technicians` y `center_ids` en usuarios)

**Archivos:**
- Crear: `api/app/Services/Centers/TechnicianAssignments.php`, `api/app/Http/Requests/Centers/UpdateCenterTechniciansRequest.php`, `api/app/Http/Controllers/Centers/CenterTechnicianController.php`
- Modificar: `api/app/Support/Permissions/RoleCeiling.php`, `api/app/Support/Permissions/PermissionCatalog.php`, `api/app/Policies/UserPolicy.php`, `api/app/Services/Users/UserService.php`, `api/app/Http/Requests/Users/SaveUserRequest.php`, `api/app/Http/Resources/UserResource.php`, `api/app/Http/Resources/RoleResource.php`, `api/app/Http/Controllers/UserController.php`, `api/routes/api.php`
- Test: `api/tests/Feature/Centers/CenterTechniciansTest.php`, `api/tests/Feature/Users/RoleCeilingTest.php`

**Interfaces:**
- Consume: `Center::isVisibleTo($user, ignoreAssignment: true)` (tarea 2), `VisibleTo` (tarea 3), `CenterResource::detail()` (tarea 4), `User::visibleTo()`, `TenantExists`.
- Produce:
  - `PermissionCatalog::isRestriction(string $permission): bool` (`*_assigned_only`).
  - `RoleCeiling::allows()` deja de contar las restricciones del rol destino; `RoleCeiling::manageDenial(User $actor, User $target): ?string` (motivo del 403 o null). `UserPolicy` lo usa (única comprobación del techo).
  - `TechnicianAssignments::syncForCenter(Center $center, array $userIds, User $actor): void` y `syncForUser(User $technician, array $centerIds, User $actor): void`.
  - `SaveUserRequest::centerIds(): ?list<int>`; `UserService::create(…, ?array $centerIds = null)` y `update(…, ?array $centerIds = null)`; `UserService::delete()` vacía `center_user`.
  - `UserResource` gana `centers: [{id, nombre_centro}]` cuando la relación está cargada (en `/users`).
  - `RoleResource` gana `centers_assigned_only: bool` (el rol tiene `centers.view_assigned_only` y no es el Titular), también sin `roles.manage`: la web decide con él si muestra «Centros asignados» en el formulario de usuario.
  - `GET /users?filter[centers_assigned_only]=true`: solo los usuarios (visibles) cuyo rol tiene `centers.view_assigned_only`, salvo el Titular (candidatos a técnico en la web).

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Centers/CenterTechniciansTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use App\Support\Permissions\RoleCeiling;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * Farmacias A y B. Olga (Titular, en A), Pablo (farmacéutico de A), Tomás (técnico de A) y Berta (técnica de B).
 * Centros: «Centro A» (A), «Centro B» (B) y «Centro AB» (A y B).
 *
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, owner: User, pharmacist: User, techA: User, techB: User, centerA: Center, centerB: Center, centerAB: Center}
 */
function techniciansScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Titular']);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['name' => 'Pablo', 'last_name' => 'Farmacéutico']);
    $techA = makeTenantUser($tenant, role: BaseRole::TECHNICIAN, attributes: ['name' => 'Tomás', 'last_name' => 'Técnico', 'email' => 'tomas@farmacia.es']);
    $techB = makeTenantUser($tenant, role: BaseRole::TECHNICIAN, attributes: ['name' => 'Berta', 'last_name' => 'Técnica', 'email' => 'berta@farmacia.es']);
    $owner->pharmacies()->attach($a->id);
    $pharmacist->pharmacies()->attach($a->id);
    $techA->pharmacies()->attach($a->id);
    $techB->pharmacies()->attach($b->id);
    $centerA = makeCenter($tenant, [$a], ['nombre_centro' => 'Centro A']);
    $centerB = makeCenter($tenant, [$b], ['nombre_centro' => 'Centro B']);
    $centerAB = makeCenter($tenant, [$a, $b], ['nombre_centro' => 'Centro AB']);

    return compact('tenant', 'a', 'b', 'owner', 'pharmacist', 'techA', 'techB', 'centerA', 'centerB', 'centerAB');
}

/**
 * @return list<int>
 */
function technicianIdsOf(Tenant $tenant, Center $center): array
{
    return inTenant($tenant, fn () => $center->technicians()->orderBy('users.id')->pluck('users.id')->map(fn ($id): int => (int) $id)->all());
}

/**
 * @return list<int>
 */
function assignedCenterIdsOf(Tenant $tenant, User $user): array
{
    return inTenant($tenant, fn () => $user->centers()->orderBy('centers.id')->pluck('centers.id')->map(fn ($id): int => (int) $id)->all());
}

/**
 * Cuerpo de PUT /users/{id} para el técnico Tomás.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function technicianUserPayload(Pharmacy $pharmacy, array $overrides = []): array
{
    return array_replace([
        'name' => 'Tomás',
        'last_name' => 'Técnico',
        'email' => 'tomas@farmacia.es',
        'role' => BaseRole::TECHNICIAN,
        'pharmacy_ids' => [$pharmacy->id],
    ], $overrides);
}

it('el titular asigna técnicos y sustituye la lista', function () {
    $s = techniciansScenario();
    Sanctum::actingAs($s['owner']);
    $url = "/api/centers/{$s['centerA']->id}/technicians";

    $this->putJson($url, ['user_ids' => [$s['techA']->id]])->assertOk()
        ->assertJsonPath('data.technicians', [['id' => $s['techA']->id, 'name' => 'Tomás Técnico', 'email' => 'tomas@farmacia.es']]);
    $this->putJson($url, ['user_ids' => []])->assertOk()->assertJsonPath('data.technicians', []);
    $this->putJson($url, [])->assertStatus(422)->assertJsonValidationErrors('user_ids');
});

it('rechaza un técnico al que ninguna de sus farmacias le da acceso al centro', function () {
    $s = techniciansScenario();
    Sanctum::actingAs($s['owner']);

    $this->putJson("/api/centers/{$s['centerA']->id}/technicians", ['user_ids' => [$s['techA']->id, $s['techB']->id]])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['user_ids.1' => 'Ninguna farmacia de Berta Técnica atiende este centro.']);
    expect(technicianIdsOf($s['tenant'], $s['centerA']))->toBe([]);

    $this->putJson("/api/centers/{$s['centerAB']->id}/technicians", ['user_ids' => [$s['techA']->id, $s['techB']->id]])->assertOk();
});

it('quien asigna solo elige usuarios que ve', function () {
    $s = techniciansScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->putJson("/api/centers/{$s['centerA']->id}/technicians", ['user_ids' => [$s['techB']->id]])->assertStatus(422)
        ->assertJsonValidationErrors('user_ids.0');
});

it('techo de privilegios: el farmacéutico asigna técnicos, pero no a un Titular ni a quien tiene más permisos que él', function () {
    $s = techniciansScenario();
    $manager = makeTenantUser($s['tenant'], attributes: ['name' => 'Elena']);
    inTenant($s['tenant'], function () use ($s, $manager): void {
        $role = Role::query()->create(['name' => 'Encargado', 'guard_name' => 'web', 'team_id' => $s['tenant']->id]);
        $role->syncPermissions(['users.view', 'users.delete']);
        $manager->assignRole($role);
    });
    $manager->pharmacies()->attach($s['a']->id);
    Sanctum::actingAs($s['pharmacist']);
    $url = "/api/centers/{$s['centerA']->id}/technicians";

    $this->putJson($url, ['user_ids' => [$s['techA']->id]])->assertOk();
    $this->putJson($url, ['user_ids' => [$s['owner']->id]])->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN')
        ->assertJsonPath('message', 'Solo un Titular puede gestionar a otro Titular.');
    $this->putJson($url, ['user_ids' => [$manager->fresh()->id]])->assertForbidden()
        ->assertJsonPath('message', 'No puedes gestionar a un usuario con permisos que tú no tienes.');
});

it('conserva los técnicos que quien asigna no ve', function () {
    $s = techniciansScenario();
    $s['centerAB']->technicians()->attach($s['techB']->id);
    Sanctum::actingAs($s['pharmacist']);

    $this->putJson("/api/centers/{$s['centerAB']->id}/technicians", ['user_ids' => [$s['techA']->id]])->assertOk()
        ->assertJsonPath('data.technicians', [['id' => $s['techA']->id, 'name' => 'Tomás Técnico', 'email' => 'tomas@farmacia.es']]);
    expect(technicianIdsOf($s['tenant'], $s['centerAB']))->toBe([$s['techA']->id, $s['techB']->id]);
});

it('sin centers.update no se asignan técnicos', function () {
    $s = techniciansScenario();
    $s['centerA']->technicians()->attach($s['techA']->id);
    Sanctum::actingAs($s['techA']);

    $this->putJson("/api/centers/{$s['centerA']->id}/technicians", ['user_ids' => []])->assertForbidden();
});

it('desde usuarios, center_ids sustituye los centros asignados y se devuelve en la ficha', function () {
    $s = techniciansScenario();
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/users', [
        'name' => 'Lucía', 'last_name' => 'Gómez', 'email' => 'lucia@farmacia.es', 'role' => BaseRole::TECHNICIAN,
        'pharmacy_ids' => [$s['a']->id], 'center_ids' => [$s['centerA']->id],
    ])->assertCreated()->assertJsonPath('data.centers', [['id' => $s['centerA']->id, 'nombre_centro' => 'Centro A']]);

    $url = "/api/users/{$s['techA']->id}";
    $this->putJson($url, technicianUserPayload($s['a'], ['center_ids' => [$s['centerB']->id]]))->assertStatus(422)
        ->assertJsonValidationErrors(['center_ids.0' => 'Ninguna farmacia de Tomás Técnico atiende este centro.']);
    $this->putJson($url, technicianUserPayload($s['a'], ['center_ids' => [$s['centerAB']->id, $s['centerA']->id]]))->assertOk()
        ->assertJsonPath('data.centers', [
            ['id' => $s['centerA']->id, 'nombre_centro' => 'Centro A'],
            ['id' => $s['centerAB']->id, 'nombre_centro' => 'Centro AB'],
        ]);
    $this->putJson($url, technicianUserPayload($s['a']))->assertOk()->assertJsonCount(2, 'data.centers');
    // Las farmacias nuevas cuentan ya para los centros del mismo envío.
    $this->putJson($url, technicianUserPayload($s['b'], ['center_ids' => [$s['centerB']->id]]))->assertOk()
        ->assertJsonPath('data.centers', [['id' => $s['centerB']->id, 'nombre_centro' => 'Centro B']]);
    $this->putJson($url, technicianUserPayload($s['b'], ['center_ids' => []]))->assertOk()->assertJsonPath('data.centers', []);
});

it('center_ids solo admite centros visibles para quien asigna y conserva los que no ve', function () {
    $s = techniciansScenario();
    inTenant($s['tenant'], fn () => $s['pharmacist']->givePermissionTo('users.update'));
    // Asignación antigua a un centro que Pablo no ve.
    $s['centerB']->technicians()->attach($s['techA']->id);
    Sanctum::actingAs($s['pharmacist']->fresh());
    $url = "/api/users/{$s['techA']->id}";

    $this->putJson($url, technicianUserPayload($s['a'], ['center_ids' => [$s['centerB']->id]]))->assertStatus(422)
        ->assertJsonValidationErrors('center_ids.0');
    $this->putJson($url, technicianUserPayload($s['a'], ['center_ids' => [$s['centerA']->id]]))->assertOk()
        ->assertJsonPath('data.centers', [['id' => $s['centerA']->id, 'nombre_centro' => 'Centro A']]);
    expect(assignedCenterIdsOf($s['tenant'], $s['techA']))->toBe([$s['centerA']->id, $s['centerB']->id]);
});

it('borrar un usuario vacía sus centros asignados', function () {
    $s = techniciansScenario();
    $s['centerA']->technicians()->attach($s['techA']->id);
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/users/{$s['techA']->id}")->assertNoContent();

    expect(DB::table('center_user')->where('user_id', $s['techA']->id)->count())->toBe(0);
});

it('un farmacéutico con users.update asigna el rol Técnico y gestiona a un técnico: las restricciones no cuentan para el techo', function () {
    $s = techniciansScenario();
    inTenant($s['tenant'], fn () => $s['pharmacist']->givePermissionTo('users.update'));
    $pharmacist = $s['pharmacist']->fresh();
    $technicianRole = inTenant($s['tenant'], fn () => Role::query()->inCurrentTenant()->where('name', BaseRole::TECHNICIAN)->firstOrFail());

    expect(inTenant($s['tenant'], fn () => RoleCeiling::canAssign($pharmacist, $technicianRole)))->toBeTrue()
        ->and(inTenant($s['tenant'], fn () => RoleCeiling::manageDenial($pharmacist, $s['techA']->fresh())))->toBeNull();

    Sanctum::actingAs($pharmacist);
    $this->putJson("/api/users/{$s['techA']->id}", technicianUserPayload($s['a'], ['name' => 'Tomasito']))->assertOk()
        ->assertJsonPath('data.name', 'Tomasito');
});

it('GET /roles marca los roles limitados a centros asignados, también sin roles.manage', function () {
    $s = techniciansScenario();
    inTenant($s['tenant'], fn () => $s['pharmacist']->givePermissionTo('users.update'));
    Sanctum::actingAs($s['pharmacist']->fresh());

    $response = $this->getJson('/api/roles')->assertOk()->assertJsonMissingPath('data.0.permissions');
    $roles = collect($response->json('data'))->pluck('centers_assigned_only', 'name');

    expect($roles[BaseRole::TECHNICIAN])->toBeTrue()
        ->and($roles[BaseRole::PHARMACIST])->toBeFalse()
        ->and($roles[BaseRole::DRIVER])->toBeFalse()
        // El Titular tiene todos los permisos (también la restricción), pero ve todos los centros.
        ->and($roles[BaseRole::OWNER])->toBeFalse();
});

it('GET /users?filter[centers_assigned_only]=true lista solo los candidatos a técnico visibles', function () {
    $s = techniciansScenario();
    Sanctum::actingAs($s['owner']);

    $ids = $this->getJson('/api/users?filter[centers_assigned_only]=true&per_page=100')->assertOk()->json('data.*.id');
    expect($ids)->toEqualCanonicalizing([$s['techA']->id, $s['techB']->id]);

    Sanctum::actingAs($s['pharmacist']);
    $this->getJson('/api/users?filter[centers_assigned_only]=true')->assertOk()
        ->assertJsonPath('data.*.id', [$s['techA']->id]);
});

it('aísla los técnicos y los centros asignados entre clientes', function () {
    $victim = techniciansScenario();
    $intruder = techniciansScenario();

    assertTenantIsolation($this, $intruder['owner'], $victim['centerA']->id, [
        'update' => ['/api/centers/{id}/technicians', ['user_ids' => []]],
        'link' => [['PUT', "/api/centers/{$intruder['centerA']->id}/technicians", ['user_ids' => [$victim['techA']->id]], 'user_ids.0']],
    ]);
    $this->putJson("/api/users/{$intruder['techA']->id}", technicianUserPayload($intruder['a'], ['center_ids' => [$victim['centerA']->id]]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('center_ids.0');
});
```

En `api/tests/Feature/Users/RoleCeilingTest.php`, añadir `use App\Support\Permissions\RoleCeiling;` a los `use` y esta prueba al final:

```php
it('las restricciones (*_assigned_only) no cuentan para el techo de privilegios', function () {
    $s = ceilingScenario();
    $restricted = inTenant($s['tenant'], function () use ($s): Role {
        $role = Role::query()->create(['name' => 'Ayudante restringido', 'guard_name' => 'web', 'team_id' => $s['tenant']->id]);
        $role->syncPermissions(['dashboard.view', 'users.view', 'centers.view_assigned_only', 'shipments.view_assigned_only']);

        return $role;
    });

    expect(inTenant($s['tenant'], fn () => RoleCeiling::canAssign($s['manager'], $restricted)))->toBeTrue();
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Centers/CenterTechniciansTest.php tests/Feature/Users/RoleCeilingTest.php`
Resultado esperado: FAIL: 404 en `PUT /api/centers/{id}/technicians`, sin la clave `centers` en `/users`, sin `centers_assigned_only` en `/roles`, el filtro `centers_assigned_only` ignorado en `/users` y `canAssign` falso para el rol con restricciones.

- [ ] **Paso 3: Implementar**

`api/app/Support/Permissions/PermissionCatalog.php`:
- Añadir este método después de `all()`:

```php
    /**
     * Los permisos `*_assigned_only` son restricciones («Solo asignados»): tenerlos resta alcance.
     */
    public static function isRestriction(string $permission): bool
    {
        return str_ends_with($permission, '_assigned_only');
    }
```

- En `forApi()`, sustituir `'restriction' => str_ends_with($name, '_assigned_only')` por `'restriction' => self::isRestriction($name)`.

`api/app/Support/Permissions/RoleCeiling.php` (archivo completo):

```php
<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Models\Role;
use App\Models\User;

/**
 * Techo de privilegios: quien no es Titular solo asigna un rol, o gestiona a un usuario con ese rol, si tiene
 * todos sus permisos. Así, users.create/users.update no sirven para conceder (ni secuestrar) más de lo que uno tiene.
 * Las restricciones (`*_assigned_only`) no cuentan: tenerlas resta alcance, no lo suma.
 */
final class RoleCeiling
{
    public static function allows(User $actor, ?Role $role): bool
    {
        if ($role === null || $actor->isOwner()) {
            return true;
        }

        // Permisos efectivos (directos y por rol) del cliente actual: Spatie filtra los roles por team_id.
        $held = $actor->getAllPermissions()->pluck('name');

        return $role->permissions->pluck('name')
            ->reject(fn (string $name): bool => PermissionCatalog::isRestriction($name))
            ->diff($held)
            ->isEmpty();
    }

    /**
     * ¿Puede el actor asignar este rol? El rol Titular solo lo asigna un Titular; el resto, con el techo.
     * La usan las reglas de asignación (alta/edición) y el campo `assignable` de GET /roles.
     */
    public static function canAssign(User $actor, Role $role): bool
    {
        if ($role->name === BaseRole::OWNER) {
            return $actor->isOwner();
        }

        return self::allows($actor, $role);
    }

    /**
     * Motivo por el que el actor NO puede gestionar a ese usuario (editarlo, asignarlo como técnico…), o null si puede.
     * Solo un Titular gestiona a otro Titular. La usan UserPolicy y la asignación de técnicos a centros.
     */
    public static function manageDenial(User $actor, User $target): ?string
    {
        if ($target->isOwner() && ! $actor->isOwner()) {
            return 'Solo un Titular puede gestionar a otro Titular.';
        }

        if (! self::allows($actor, self::roleOf($target))) {
            return 'No puedes gestionar a un usuario con permisos que tú no tienes.';
        }

        return null;
    }

    /**
     * Rol actual del usuario en el cliente actual (cada usuario tiene uno).
     */
    public static function roleOf(User $user): ?Role
    {
        $role = $user->roles->first();

        return $role instanceof Role ? $role : null;
    }
}
```

`api/app/Policies/UserPolicy.php`: sustituir `managesWithinCeiling()` por:

```php
    /**
     * Gestionar (datos, email, estado, borrado, invitación, documentos) tiene techo; ver no (RoleCeiling::manageDenial).
     */
    private function managesWithinCeiling(User $actor, User $target): Response
    {
        $denial = RoleCeiling::manageDenial($actor, $target);

        return $denial === null ? Response::allow() : Response::deny($denial, ErrorCode::Forbidden->value);
    }
```

`api/app/Services/Centers/TechnicianAssignments.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Centers;

use App\Exceptions\ApiException;
use App\Models\Center;
use App\Models\User;
use App\Support\Permissions\RoleCeiling;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Técnicos de un centro (center_user), desde el centro o desde el usuario (§3.4 del hito 4).
 */
final class TechnicianAssignments
{
    /**
     * Sustituye los técnicos del centro. Por cada uno: quien asigna puede gestionarlo (techo de privilegios, 403) y alguna
     * farmacia del técnico atiende el centro (422). Los técnicos que quien asigna no ve se conservan.
     *
     * @param  list<int>  $userIds  ya validados: del cliente y visibles para quien asigna
     */
    public function syncForCenter(Center $center, array $userIds, User $actor): void
    {
        DB::transaction(function () use ($center, $userIds, $actor): void {
            $technicians = User::query()->inCurrentTenant()->whereKey($userIds)->get()->keyBy('id');

            foreach ($userIds as $index => $id) {
                $technician = $technicians->get($id);
                assert($technician instanceof User);
                $denial = RoleCeiling::manageDenial($actor, $technician);

                if ($denial !== null) {
                    throw ApiException::forbidden($denial);
                }

                $this->assertServes($center, $technician, "user_ids.{$index}");
            }

            $hidden = $center->technicians()
                ->whereNotIn('users.id', User::query()->visibleTo($actor)->select('users.id'))
                ->pluck('users.id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            $center->technicians()->sync(array_values(array_unique([...$userIds, ...$hidden])));
        });
    }

    /**
     * Sustituye los centros asignados a un usuario (center_ids de POST/PUT /users). Se llama dentro de la transacción de
     * UserService, después de guardar su rol y sus farmacias. Los centros que quien asigna no ve se conservan.
     *
     * @param  list<int>  $centerIds  ya validados: del cliente y visibles para quien asigna
     */
    public function syncForUser(User $technician, array $centerIds, User $actor): void
    {
        // El rol y las farmacias del técnico pueden haber cambiado en esta misma transacción.
        $technician->unsetRelation('roles')->unsetRelation('permissions');
        $centers = Center::query()->whereKey($centerIds)->get()->keyBy('id');

        foreach ($centerIds as $index => $id) {
            $center = $centers->get($id);
            assert($center instanceof Center);
            $this->assertServes($center, $technician, "center_ids.{$index}");
        }

        $hidden = $technician->centers()
            ->whereNotIn('centers.id', Center::query()->visibleTo($actor)->select('centers.id'))
            ->pluck('centers.id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $technician->centers()->sync(array_values(array_unique([...$centerIds, ...$hidden])));
    }

    /**
     * El técnico tiene que poder ver el centro por sus farmacias (sin contar la asignación que se está escribiendo).
     */
    private function assertServes(Center $center, User $technician, string $key): void
    {
        if ($center->isVisibleTo($technician, ignoreAssignment: true)) {
            return;
        }

        $name = trim($technician->name.' '.$technician->last_name);

        throw ValidationException::withMessages([$key => ["Ninguna farmacia de {$name} atiende este centro."]]);
    }
}
```

`api/app/Http/Requests/Centers/UpdateCenterTechniciansRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers;

use App\Models\User;
use App\Rules\TenantExists;
use App\Rules\VisibleTo;
use Illuminate\Foundation\Http\FormRequest;

class UpdateCenterTechniciansRequest extends FormRequest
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
        $actor = $this->user();
        assert($actor instanceof User);

        return [
            'user_ids' => ['present', 'list'],
            'user_ids.*' => ['bail', 'integer', 'distinct', new TenantExists(User::class), new VisibleTo(User::class, $actor)],
        ];
    }

    /**
     * @return list<int>
     */
    public function userIds(): array
    {
        return array_values(array_map('intval', (array) $this->validated('user_ids')));
    }
}
```

`api/app/Http/Controllers/Centers/CenterTechnicianController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Centers;

use App\Http\Controllers\Controller;
use App\Http\Requests\Centers\UpdateCenterTechniciansRequest;
use App\Http\Resources\CenterResource;
use App\Models\Center;
use App\Models\User;
use App\Services\Centers\TechnicianAssignments;

class CenterTechnicianController extends Controller
{
    public function __construct(private readonly TechnicianAssignments $assignments) {}

    public function update(UpdateCenterTechniciansRequest $request, Center $center): CenterResource
    {
        $actor = $request->user();
        assert($actor instanceof User);

        $this->assignments->syncForCenter($center, $request->userIds(), $actor);

        return CenterResource::detail($center, $actor);
    }
}
```

`api/app/Http/Requests/Users/SaveUserRequest.php`:
- Añadir a los `use`: `use App\Models\Center;`, `use App\Models\User;` y `use App\Rules\VisibleTo;`.
- En `rules()`, al principio:

```php
        $actor = $this->user();
        assert($actor instanceof User);
```

- Y al final del array de reglas, después de `'pharmacy_ids.*'`:

```php
            // Centros asignados como técnico: si se envía, sustituye la lista (los que quien edita no ve se conservan).
            'center_ids' => ['sometimes', 'list'],
            'center_ids.*' => ['bail', 'integer', 'distinct', new TenantExists(Center::class), new VisibleTo(Center::class, $actor)],
```

- Añadir este método al final de la clase:

```php
    /**
     * Centros asignados (center_user). null si no se envían: no cambian.
     *
     * @return list<int>|null
     */
    public function centerIds(): ?array
    {
        $validated = $this->validated();

        return array_key_exists('center_ids', $validated)
            ? array_values(array_map('intval', (array) $validated['center_ids']))
            : null;
    }
```

`api/app/Services/Users/UserService.php`:
- Añadir a los `use`: `use App\Services\Centers\TechnicianAssignments;`.
- En el constructor, añadir después de `private readonly PasswordLinks $passwordLinks,`:

```php
        private readonly TechnicianAssignments $technicians,
```

- Sustituir la firma y el docblock de `create()` por:

```php
    /**
     * Alta: email libre → plaza en el plan → reglas de asignación → crear → centros → invitación después del commit.
     *
     * @param  array<string, mixed>  $data  datos validados por SaveUserRequest (email ya normalizado)
     * @param  list<int>  $pharmacyIds
     * @param  list<int>|null  $centerIds  null: sin centros asignados
     */
    public function create(array $data, array $pharmacyIds, User $actor, ?array $centerIds = null): User
```

  y, dentro de su transacción, después de `$user->pharmacies()->sync($pharmacies);`:

```php

            if ($centerIds !== null) {
                $this->technicians->syncForUser($user, $centerIds, $actor);
            }
```

- Sustituir la firma y el docblock de `update()` por:

```php
    /**
     * @param  array<string, mixed>  $data  datos validados por SaveUserRequest
     * @param  list<int>  $pharmacyIds
     * @param  list<int>|null  $centerIds  null: los centros asignados no cambian
     */
    public function update(User $target, array $data, array $pharmacyIds, User $actor, ?array $centerIds = null): User
```

  y, dentro de su transacción, después de `$target->pharmacies()->sync($pharmacies);`:

```php

            if ($centerIds !== null) {
                $this->technicians->syncForUser($target, $centerIds, $actor);
            }
```

- En `delete()`, después de `$target->pharmacies()->detach();`:

```php
            $target->centers()->detach();
```

`api/app/Http/Resources/UserResource.php`:
- Añadir a los `use`: `use App\Models\Center;`.
- Después de la clave `'pharmacies'`, añadir:

```php
            // Solo en /users (UserController carga la relación con los centros que ve quien consulta); /me no la trae.
            'centers' => $this->whenLoaded('centers', fn (): array => $this->centers
                ->map(fn (Center $c): array => ['id' => $c->id, 'nombre_centro' => $c->nombre_centro])
                ->values()
                ->all()),
```

`api/app/Http/Resources/RoleResource.php`:
- Añadir a los `use`: `use App\Support\Permissions\BaseRole;`.
- Después de la clave `'assignable'`, añadir:

```php
            // Rol limitado a sus centros asignados (técnicos). El Titular tiene todos los permisos, también esta
            // restricción, pero ve todos los centros. Sin roles.manage también: la web decide con él si pide centros.
            'centers_assigned_only' => $this->name !== BaseRole::OWNER
                && $this->permissions->contains('name', 'centers.view_assigned_only'),
```

`api/app/Http/Controllers/UserController.php`:
- Añadir a los `use` (si no está): `use App\Support\Permissions\BaseRole;`.
- En `index()`, sustituir `->with($this->relations($visiblePharmacies))` por `->with($this->relations($visiblePharmacies, $actor))`.
- En `index()`, añadir tras `$active = ListQuery::filter($request, 'active');`:

```php
        $assignedOnly = ListQuery::filter($request, 'centers_assigned_only');
```

  y, en la cadena de la consulta, después del `->when(in_array($active, …))`:

```php
            // Candidatos a técnico: rol con centers.view_assigned_only, salvo el Titular (tiene todos los permisos).
            ->when(in_array($assignedOnly, ['true', '1'], true), fn (Builder $q) => $q->whereHas('roles', fn (Builder $r) => $r
                ->where('roles.name', '!=', BaseRole::OWNER)
                ->whereHas('permissions', fn (Builder $p) => $p->where('permissions.name', 'centers.view_assigned_only'))))
```
- Sustituir `store()`, `update()`, `resource()` y `relations()` por:

```php
    public function store(SaveUserRequest $request): JsonResponse
    {
        $actor = $this->actor($request);
        $user = $this->users->create($request->validated(), $request->pharmacyIds(), $actor, $request->centerIds());

        return $this->resource($user, $actor)->response()->setStatusCode(201);
    }
```

```php
    public function update(SaveUserRequest $request, User $user): UserResource
    {
        $actor = $this->actor($request);

        return $this->resource(
            $this->users->update($user, $request->validated(), $request->pharmacyIds(), $actor, $request->centerIds()),
            $actor,
        );
    }
```

```php
    private function resource(User $user, User $actor): UserResource
    {
        return new UserResource($user->load($this->relations($this->visiblePharmacyIds($actor), $actor)));
    }

    /**
     * @param  list<int>  $visiblePharmacies
     * @return array<int|string, mixed>
     */
    private function relations(array $visiblePharmacies, User $actor): array
    {
        return [
            'roles',
            'avatar',
            // Solo las farmacias que ve quien consulta.
            'pharmacies' => fn (BelongsToMany $q) => $q->whereIn('pharmacies.id', $visiblePharmacies)->orderBy('pharmacies.name'),
            // Centros asignados como técnico: solo los que ve quien consulta, y ninguno sin centers.view.
            'centers' => function (BelongsToMany $q) use ($actor): void {
                if (! $actor->checkPermissionTo('centers.view')) {
                    $q->whereRaw('1 = 0');

                    return;
                }

                $q->visibleTo($actor)->orderBy('centers.nombre_centro');
            },
        ];
    }
```

`api/routes/api.php`:
- Añadir a los `use`: `use App\Http\Controllers\Centers\CenterTechnicianController;`.
- Después de `Route::post('/centers/{center}/restore', …)`, añadir:

```php
    Route::put('/centers/{center}/technicians', [CenterTechnicianController::class, 'update'])->can('update', 'center');
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Centers tests/Feature/Users tests/Feature/Roles tests/Feature/Security`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): técnicos de los centros y centros asignados desde usuarios

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 8: Documentos y foto del centro

**Archivos:**
- Crear: `api/app/Http/Controllers/Files/CenterFileController.php`, `api/app/Http/Controllers/Centers/CenterAvatarController.php`
- Modificar: `api/app/Services/Files/FileStorage.php`, `api/app/Http/Controllers/Files/Concerns/HandlesOwnerDocuments.php`, `api/app/Policies/FilePolicy.php`, `api/routes/api.php`
- Test: `api/tests/Feature/Centers/CenterFilesTest.php`

**Interfaces:**
- Consume: `HasFiles` y `Center::avatar()` (tarea 1), `CenterPolicy::view/update/manageDocuments` (tarea 2), `CenterResource::detail()` (tarea 4), `StoreFileRequest`, `AvatarRequest`.
- Produce:
  - `FileStorage::store(Pharmacy|User|Center $owner, UploadedFile $upload, string $category, ?User $uploader): File`, `replaceAvatar(User|Center $owner, UploadedFile $upload, ?User $uploader = null): File` (sin `$uploader`, el usuario dueño o null) y `deleteAvatar(User|Center $owner): void`. Ruta en disco: `tenants/{tenant_id}/centers/{id}/{uuid}.{ext}`.
  - `HandlesOwnerDocuments::listDocuments(Pharmacy|User|Center)` y `storeDocument(…, Pharmacy|User|Center, …)`.
  - `FilePolicy`: documento o foto de un centro → `view` del centro para descargar; borrar un documento → `manageDocuments`; la foto del centro no se borra por `/files/{id}` (403).
  - Rutas `GET|POST /centers/{center}/files` y `POST|DELETE /centers/{center}/avatar`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Centers/CenterFilesTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Center;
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
 * Titular (Olga Ruiz), farmacéutico de A, un usuario de A que solo tiene centers.view, «Centro A» (A) y «Centro B» (B)
 * con un documento ya subido.
 *
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, owner: User, pharmacist: User, viewer: User, centerA: Center, centerB: Center, fileB: File}
 */
function centerFilesScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Ruiz']);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $viewer = makeTenantUser($tenant, ['centers.view']);
    $pharmacist->pharmacies()->attach($a->id);
    $viewer->pharmacies()->attach($a->id);
    $centerA = makeCenter($tenant, [$a]);
    $centerB = makeCenter($tenant, [$b]);
    $fileB = inTenant($tenant, fn () => app(FileStorage::class)->store($centerB, pdfUpload('Contrato B.pdf'), File::CATEGORY_DOCUMENT, $owner));

    return compact('tenant', 'a', 'b', 'owner', 'pharmacist', 'viewer', 'centerA', 'centerB', 'fileB');
}

/**
 * @return list<File>
 */
function centerAvatars(Tenant $tenant, Center $center): array
{
    return inTenant($tenant, fn () => $center->files()->where('category', File::CATEGORY_AVATAR)->get()->all());
}

it('sube un documento al centro y aparece en su lista', function () {
    $s = centerFilesScenario();
    Sanctum::actingAs($s['owner']);

    $response = $this->post("/api/centers/{$s['centerA']->id}/files", ['file' => pdfUpload('Convenio.pdf')], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.category', 'document')
        ->assertJsonPath('data.original_name', 'Convenio.pdf')
        ->assertJsonPath('data.uploaded_by', ['id' => $s['owner']->id, 'name' => 'Olga Ruiz']);

    $path = inTenant($s['tenant'], fn () => File::query()->findOrFail($response->json('data.id'))->path);
    expect($path)->toStartWith("tenants/{$s['tenant']->id}/centers/{$s['centerA']->id}/");
    Storage::disk('files')->assertExists($path);
    $this->getJson("/api/centers/{$s['centerA']->id}/files")->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $response->json('data.id'));
});

it('quien ve el centro lista y descarga; subir y borrar exigen centers.manage_documents', function () {
    $s = centerFilesScenario();
    $fileA = inTenant($s['tenant'], fn () => app(FileStorage::class)->store($s['centerA'], pdfUpload(), File::CATEGORY_DOCUMENT, $s['owner']));

    Sanctum::actingAs($s['viewer']);
    $this->getJson("/api/centers/{$s['centerA']->id}/files")->assertOk()->assertJsonCount(1, 'data');
    $this->getJson("/api/files/{$fileA->id}/url")->assertOk()->assertJsonStructure(['data' => ['url', 'expires_at']]);
    $this->post("/api/centers/{$s['centerA']->id}/files", ['file' => pdfUpload()], ['Accept' => 'application/json'])->assertForbidden();
    $this->deleteJson("/api/files/{$fileA->id}")->assertForbidden();

    Sanctum::actingAs($s['pharmacist']);
    $this->post("/api/centers/{$s['centerA']->id}/files", ['file' => pdfUpload()], ['Accept' => 'application/json'])->assertCreated();
    $this->deleteJson("/api/files/{$fileA->id}")->assertNoContent();
    Storage::disk('files')->assertMissing($fileA->path);
});

it('los documentos de un centro no visible o borrado responden 404', function () {
    $s = centerFilesScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->getJson("/api/centers/{$s['centerB']->id}/files")->assertNotFound();
    $this->getJson("/api/files/{$s['fileB']->id}/url")->assertNotFound();
    $this->deleteJson("/api/files/{$s['fileB']->id}")->assertNotFound();

    Sanctum::actingAs($s['owner']);
    $this->getJson("/api/files/{$s['fileB']->id}/url")->assertOk();
    inTenant($s['tenant'], fn () => $s['centerB']->delete());
    $this->getJson("/api/files/{$s['fileB']->id}/url")->assertNotFound();
});

it('rechaza un tipo no permitido aunque la extensión lo parezca', function () {
    $s = centerFilesScenario();
    Sanctum::actingAs($s['owner']);

    $this->post("/api/centers/{$s['centerA']->id}/files", ['file' => uploadWithContent('acta.pdf', 'no soy un PDF')], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors('file');
});

it('sube, sustituye y quita la foto del centro', function () {
    $s = centerFilesScenario();
    Sanctum::actingAs($s['owner']);
    $url = "/api/centers/{$s['centerA']->id}/avatar";

    $first = $this->post($url, ['avatar' => UploadedFile::fake()->image('fachada.png', 300, 200)], ['Accept' => 'application/json'])
        ->assertOk()
        ->json('data.avatar_url');
    $old = centerAvatars($s['tenant'], $s['centerA'])[0];
    expect($first)->toContain($old->path)
        ->and($old->path)->toStartWith("tenants/{$s['tenant']->id}/centers/{$s['centerA']->id}/")
        ->and($old->uploaded_by)->toBe($s['owner']->id);

    $this->post($url, ['avatar' => UploadedFile::fake()->image('nueva.jpg')], ['Accept' => 'application/json'])->assertOk();
    $avatars = centerAvatars($s['tenant'], $s['centerA']);
    expect($avatars)->toHaveCount(1)->and($avatars[0]->id)->not->toBe($old->id);
    Storage::disk('files')->assertMissing($old->path);

    $listed = collect($this->getJson('/api/centers')->json('data'))->firstWhere('id', $s['centerA']->id);
    expect($listed['avatar_url'])->toContain($avatars[0]->path);

    // La foto no se borra desde /files: solo desde su endpoint.
    $this->deleteJson("/api/files/{$avatars[0]->id}")->assertForbidden();
    $this->deleteJson($url)->assertNoContent();
    expect(centerAvatars($s['tenant'], $s['centerA']))->toBe([]);
    Storage::disk('files')->assertMissing($avatars[0]->path);
    $this->getJson("/api/centers/{$s['centerA']->id}")->assertOk()->assertJsonPath('data.avatar_url', null);
});

it('la foto solo acepta imágenes de hasta 2 MB y exige centers.update', function () {
    $s = centerFilesScenario();
    $url = "/api/centers/{$s['centerA']->id}/avatar";

    Sanctum::actingAs($s['owner']);
    $this->post($url, ['avatar' => pdfUpload()], ['Accept' => 'application/json'])->assertStatus(422)
        ->assertJsonPath('errors.avatar.0', 'El avatar debe ser una imagen JPG, PNG o WEBP.');
    $this->post($url, ['avatar' => UploadedFile::fake()->image('enorme.png')->size(3000)], ['Accept' => 'application/json'])->assertStatus(422)
        ->assertJsonPath('errors.avatar.0', 'La imagen no puede superar los 2 MB.');

    Sanctum::actingAs($s['viewer']);
    $this->post($url, ['avatar' => UploadedFile::fake()->image('x.png')], ['Accept' => 'application/json'])->assertForbidden();
    $this->deleteJson($url)->assertForbidden();
});

it('quien ve el centro descarga su foto', function () {
    $s = centerFilesScenario();
    $avatar = inTenant($s['tenant'], fn () => app(FileStorage::class)->replaceAvatar($s['centerA'], UploadedFile::fake()->image('f.png'), $s['owner']));
    Sanctum::actingAs($s['viewer']);

    $this->getJson("/api/files/{$avatar->id}/url")->assertOk();
});

it('aísla documentos y foto del centro entre clientes', function () {
    $victim = centerFilesScenario();
    $intruder = centerFilesScenario();

    assertTenantIsolation($this, $intruder['owner'], $victim['centerB']->id, [
        'show' => '/api/centers/{id}/files',
        'post' => ['/api/centers/{id}/files', '/api/centers/{id}/avatar'],
        'delete' => '/api/centers/{id}/avatar',
    ]);
    $this->getJson("/api/files/{$victim['fileB']->id}/url")->assertNotFound();
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Centers/CenterFilesTest.php`
Resultado esperado: FAIL con `TypeError` en `FileStorage::store()` (no admite `Center`) y 404 en las rutas de documentos y foto.

- [ ] **Paso 3: Implementar**

`api/app/Services/Files/FileStorage.php`:
- Añadir a los `use`: `use App\Models\Center;`.
- Sustituir la firma de `store()` por `public function store(Pharmacy|User|Center $owner, UploadedFile $upload, string $category, ?User $uploader): File`.
- Sustituir `replaceAvatar()` y `deleteAvatar()` por:

```php
    /**
     * Un único avatar por usuario o centro: guarda el nuevo y después borra los anteriores (filas y ficheros).
     * Sin $uploader, lo sube el propio usuario (perfil); la foto de un centro la sube quien edita el centro.
     */
    public function replaceAvatar(User|Center $owner, UploadedFile $upload, ?User $uploader = null): File
    {
        $previous = $owner->files()->where('category', File::CATEGORY_AVATAR)->get();
        $avatar = $this->store($owner, $upload, File::CATEGORY_AVATAR, $uploader ?? ($owner instanceof User ? $owner : null));

        foreach ($previous as $file) {
            $this->delete($file);
        }

        return $avatar;
    }

    public function deleteAvatar(User|Center $owner): void
    {
        foreach ($owner->files()->where('category', File::CATEGORY_AVATAR)->get() as $file) {
            $this->delete($file);
        }
    }
```

`api/app/Http/Controllers/Files/Concerns/HandlesOwnerDocuments.php`:
- Añadir a los `use`: `use App\Models\Center;`.
- Sustituir `Pharmacy|User $owner` por `Pharmacy|User|Center $owner` en `listDocuments()` y `storeDocument()`.

`api/app/Policies/FilePolicy.php` (archivo completo):

```php
<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Center;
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
            $owner instanceof Pharmacy => $this->ownerAbility($user, 'view', $owner),
            // Documentos y foto del centro: los ve quien ve el centro.
            $owner instanceof Center => $this->ownerAbility($user, 'view', $owner),
            $owner instanceof User && $file->category === File::CATEGORY_AVATAR && $owner->is($user) => Response::allow(),
            $owner instanceof User && $file->category === File::CATEGORY_AVATAR => $this->ownerAbility($user, 'view', $owner),
            $owner instanceof User => $this->ownerAbility($user, 'viewFiles', $owner),
            default => Response::denyAsNotFound(),
        };
    }

    public function delete(User $user, File $file): Response
    {
        $owner = $file->fileable;

        return match (true) {
            $owner instanceof Pharmacy => $this->ownerAbility($user, 'update', $owner),
            $owner instanceof Center && $file->category === File::CATEGORY_AVATAR => $this->centerAvatarDeletion($user, $owner),
            $owner instanceof Center => $this->ownerAbility($user, 'manageDocuments', $owner),
            // El avatar solo se cambia o se borra desde el perfil (/me/avatar).
            $owner instanceof User && $file->category === File::CATEGORY_AVATAR => Response::deny(),
            $owner instanceof User => $this->ownerAbility($user, 'update', $owner),
            default => Response::denyAsNotFound(),
        };
    }

    /**
     * La foto del centro solo se cambia o se borra desde /centers/{id}/avatar: 403 si se ve el centro, 404 si no.
     */
    private function centerAvatarDeletion(User $user, Center $center): Response
    {
        $view = $this->ownerAbility($user, 'view', $center);

        return $view->allowed() ? Response::deny() : $view;
    }

    private function ownerAbility(User $user, string $ability, Pharmacy|User|Center $owner): Response
    {
        return Gate::forUser($user)->inspect($ability, $owner);
    }
}
```

`api/app/Http/Controllers/Files/CenterFileController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Files;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Files\Concerns\HandlesOwnerDocuments;
use App\Http\Requests\Files\StoreFileRequest;
use App\Models\Center;
use App\Services\Files\FileStorage;
use Illuminate\Http\JsonResponse;

class CenterFileController extends Controller
{
    use HandlesOwnerDocuments;

    public function index(Center $center): JsonResponse
    {
        return $this->listDocuments($center);
    }

    public function store(StoreFileRequest $request, Center $center, FileStorage $storage): JsonResponse
    {
        return $this->storeDocument($request, $center, $storage);
    }
}
```

`api/app/Http/Controllers/Centers/CenterAvatarController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Centers;

use App\Http\Controllers\Controller;
use App\Http\Requests\Profile\AvatarRequest;
use App\Http\Resources\CenterResource;
use App\Models\Center;
use App\Models\User;
use App\Services\Files\FileStorage;
use Illuminate\Http\Response;

/**
 * Foto del centro: un File de categoría avatar (JPG, PNG o WEBP de hasta 2 MB, validado por contenido).
 */
class CenterAvatarController extends Controller
{
    public function __construct(private readonly FileStorage $storage) {}

    public function store(AvatarRequest $request, Center $center): CenterResource
    {
        $actor = $request->user();
        assert($actor instanceof User);

        $this->storage->replaceAvatar($center, $request->upload(), $actor);

        return CenterResource::detail($center, $actor);
    }

    public function destroy(Center $center): Response
    {
        $this->storage->deleteAvatar($center);

        return response()->noContent();
    }
}
```

`api/routes/api.php`:
- Añadir a los `use`: `use App\Http\Controllers\Centers\CenterAvatarController;` y `use App\Http\Controllers\Files\CenterFileController;`.
- Después de `Route::put('/centers/{center}/technicians', …)`, añadir:

```php
    Route::get('/centers/{center}/files', [CenterFileController::class, 'index'])->can('view', 'center');
    Route::post('/centers/{center}/files', [CenterFileController::class, 'store'])->can('manageDocuments', 'center');
    Route::post('/centers/{center}/avatar', [CenterAvatarController::class, 'store'])->can('update', 'center');
    Route::delete('/centers/{center}/avatar', [CenterAvatarController::class, 'destroy'])->can('update', 'center');
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Centers tests/Feature/Files tests/Feature/Profile tests/Feature/Security`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): documentos y foto del centro

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 9: Ubicación del centro y geocodificado (`PUT /centers/{id}/location`, `GET /geocode`)

**Archivos:**
- Crear: `api/app/Contracts/Geocoder.php`, `api/app/Services/Geocoding/GeocoderUnavailable.php`, `api/app/Services/Geocoding/NominatimGeocoder.php`, `api/app/Services/Geocoding/GeocodeSearch.php`, `api/app/Http/Requests/GeocodeRequest.php`, `api/app/Http/Controllers/GeocodeController.php`, `api/app/Http/Requests/Centers/UpdateCenterLocationRequest.php`, `api/app/Http/Controllers/Centers/CenterLocationController.php`, `api/config/gesfar/geocoder.php`, `api/tests/Support/FakeGeocoder.php`
- Modificar: `api/app/Support/Api/ErrorCode.php`, `api/app/Providers/AppServiceProvider.php`, `api/app/Services/Centers/CenterService.php`, `api/tests/TestCase.php`, `api/tests/Pest.php`, `api/routes/api.php`, `api/.env.example`
- Test: `api/tests/Feature/Centers/CenterLocationTest.php`, `api/tests/Feature/Geocoding/GeocodeTest.php`, `api/tests/Feature/Geocoding/NominatimGeocoderTest.php`

**Interfaces:**
- Consume: `CenterResource::detail()`, `CenterPolicy::update`, `ApiException`.
- Produce:
  - `App\Contracts\Geocoder::search(string $query): list<array{label: string, latitude: float, longitude: float}>`; lanza `App\Services\Geocoding\GeocoderUnavailable` si el proveedor falla o corta.
  - `NominatimGeocoder` (User-Agent `Gesfar/1.0 (+{APP_URL})`, `countrycodes=es`, `accept-language=es`, `limit=5`, timeout 5 s, limitador global `geocoder:nominatim` de 1 petición por segundo). `config('gesfar.geocoder.url')` apunta a otra instancia.
  - `GeocodeSearch::search(string $query)` (caché de 30 días por consulta normalizada; 503 `GEOCODER_UNAVAILABLE`) y `GeocodeSearch::normalize(string): string`.
  - `ErrorCode::GeocoderUnavailable` (`GEOCODER_UNAVAILABLE`).
  - `CenterService::updateLocation(Center $center, ?float $latitude, ?float $longitude): Center`.
  - `Tests\Support\FakeGeocoder` (propiedades públicas `results`, `fail` y `queries`), enlazado en `TestCase`, y el helper `geocoder(): FakeGeocoder` en `tests/Pest.php`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Centers/CenterLocationTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Laravel\Sanctum\Sanctum;

/**
 * @return array{tenant: Tenant, owner: User, viewer: User, center: Center}
 */
function centerLocationScenario(): array
{
    $tenant = makeTenant();
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $viewer = makeTenantUser($tenant, ['centers.view']);
    $viewer->pharmacies()->attach($pharmacy->id);
    $center = makeCenter($tenant, [$pharmacy]);

    return compact('tenant', 'owner', 'viewer', 'center');
}

it('guarda y quita la ubicación del centro', function () {
    $s = centerLocationScenario();
    Sanctum::actingAs($s['owner']);
    $url = "/api/centers/{$s['center']->id}/location";

    $this->putJson($url, ['latitude' => 39.4699, 'longitude' => -0.3763])->assertOk()
        ->assertJsonPath('data.latitude', 39.4699)
        ->assertJsonPath('data.longitude', -0.3763);
    $this->putJson($url, ['latitude' => null, 'longitude' => null])->assertOk()
        ->assertJsonPath('data.latitude', null)
        ->assertJsonPath('data.longitude', null);
});

it('valida los rangos y que lleguen las dos coordenadas', function (array $body, array $errors) {
    $s = centerLocationScenario();
    Sanctum::actingAs($s['owner']);

    $this->putJson("/api/centers/{$s['center']->id}/location", $body)->assertStatus(422)->assertJsonValidationErrors($errors);
})->with([
    'latitud fuera de rango' => [['latitude' => 91, 'longitude' => 0], ['latitude']],
    'longitud fuera de rango' => [['latitude' => 0, 'longitude' => -181], ['longitude']],
    'falta la longitud' => [['latitude' => 10, 'longitude' => null], ['longitude']],
    'falta la latitud' => [['latitude' => null, 'longitude' => 10], ['latitude']],
    'sin cuerpo' => [[], ['latitude', 'longitude']],
    'no es un número' => [['latitude' => 'norte', 'longitude' => 1], ['latitude']],
]);

it('sin centers.update responde 403 y entre clientes 404', function () {
    $s = centerLocationScenario();
    Sanctum::actingAs($s['viewer']);
    $this->putJson("/api/centers/{$s['center']->id}/location", ['latitude' => 1, 'longitude' => 1])->assertForbidden();

    assertTenantIsolation($this, centerLocationScenario()['owner'], $s['center']->id, [
        'update' => ['/api/centers/{id}/location', ['latitude' => 1, 'longitude' => 1]],
    ]);
});
```

`api/tests/Feature/Geocoding/GeocodeTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Sanctum\Sanctum;

/**
 * @param  list<string>  $permissions
 */
function geocodeUser(array $permissions = ['centers.update']): User
{
    return makeTenantUser(makeTenant(), $permissions);
}

it('devuelve las direcciones del proveedor para la consulta normalizada', function () {
    Sanctum::actingAs(geocodeUser());

    $this->getJson('/api/geocode?q='.urlencode('  Calle  MAYOR 1, Valencia '))->assertOk()
        ->assertJsonPath('data', [['label' => 'Calle Mayor, 1, Valencia, España', 'latitude' => 39.4699, 'longitude' => -0.3763]]);

    expect(geocoder()->queries)->toBe(['calle mayor 1, valencia']);
});

it('guarda en caché cada consulta normalizada', function () {
    Sanctum::actingAs(geocodeUser());

    $this->getJson('/api/geocode?q=Calle%20Mayor%201')->assertOk();
    $this->getJson('/api/geocode?q=calle%20%20mayor%201')->assertOk();

    expect(geocoder()->queries)->toHaveCount(1);
});

it('si el proveedor falla responde 503 y no guarda el fallo en caché', function () {
    Sanctum::actingAs(geocodeUser());
    geocoder()->fail = true;

    $this->getJson('/api/geocode?q=Calle%20Mayor%201')->assertStatus(503)
        ->assertJsonPath('code', 'GEOCODER_UNAVAILABLE')
        ->assertJsonPath('message', 'No se ha podido buscar la dirección. Coloca el punto en el mapa.');

    geocoder()->fail = false;
    $this->getJson('/api/geocode?q=Calle%20Mayor%201')->assertOk()->assertJsonCount(1, 'data');
    expect(geocoder()->queries)->toHaveCount(2);
});

it('valida la consulta y exige centers.update', function () {
    Sanctum::actingAs(geocodeUser());
    $this->getJson('/api/geocode?q=ab')->assertStatus(422)->assertJsonValidationErrors('q');
    $this->getJson('/api/geocode')->assertStatus(422)->assertJsonValidationErrors('q');

    Sanctum::actingAs(geocodeUser(['centers.view']));
    $this->getJson('/api/geocode?q=Calle%20Mayor')->assertForbidden();
});

it('limita a 30 búsquedas por minuto y usuario', function () {
    Sanctum::actingAs(geocodeUser());

    foreach (range(1, 30) as $i) {
        $this->getJson("/api/geocode?q=calle%20{$i}")->assertOk();
    }

    $this->getJson('/api/geocode?q=calle%2031')->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});
```

`api/tests/Feature/Geocoding/NominatimGeocoderTest.php`:

```php
<?php

declare(strict_types=1);

use App\Services\Geocoding\GeocoderUnavailable;
use App\Services\Geocoding\NominatimGeocoder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(fn () => config(['gesfar.geocoder.url' => 'https://nominatim.test', 'app.url' => 'https://api.gesfar.test']));

it('consulta Nominatim con su política de uso y devuelve etiqueta y coordenadas', function () {
    Http::fake(['nominatim.test/*' => Http::response([
        ['display_name' => 'Calle Mayor, 1, Valencia, España', 'lat' => '39.4699', 'lon' => '-0.3763'],
        ['display_name' => 'Sin coordenadas'],
    ])]);

    expect(app(NominatimGeocoder::class)->search('calle mayor 1'))
        ->toBe([['label' => 'Calle Mayor, 1, Valencia, España', 'latitude' => 39.4699, 'longitude' => -0.3763]]);

    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://nominatim.test/search?')
        && $request->hasHeader('User-Agent', 'Gesfar/1.0 (+https://api.gesfar.test)')
        && $request['q'] === 'calle mayor 1'
        && $request['format'] === 'jsonv2'
        && $request['countrycodes'] === 'es'
        && $request['accept-language'] === 'es'
        && (int) $request['limit'] === 5);
});

it('lanza GeocoderUnavailable si Nominatim responde con error', function () {
    Http::fake(['nominatim.test/*' => Http::response('Servicio no disponible', 503)]);

    expect(fn () => app(NominatimGeocoder::class)->search('calle mayor 1'))->toThrow(GeocoderUnavailable::class);
});

it('respeta 1 petición por segundo hacia Nominatim', function () {
    Http::fake(['nominatim.test/*' => Http::response([])]);
    $geocoder = app(NominatimGeocoder::class);

    expect($geocoder->search('uno'))->toBe([])
        ->and(fn () => $geocoder->search('dos'))->toThrow(GeocoderUnavailable::class);
    Http::assertSentCount(1);

    $this->travel(2)->seconds();
    expect($geocoder->search('tres'))->toBe([]);
    Http::assertSentCount(2);
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Centers/CenterLocationTest.php tests/Feature/Geocoding`
Resultado esperado: FAIL con `Call to undefined function geocoder()` y `Class "App\Services\Geocoding\NominatimGeocoder" not found`.

- [ ] **Paso 3: Implementar**

`api/config/gesfar/geocoder.php`:

```php
<?php

declare(strict_types=1);

return [
    // Instancia de Nominatim. La pública exige User-Agent propio y como máximo 1 petición por segundo.
    'url' => rtrim((string) env('GEOCODER_URL', 'https://nominatim.openstreetmap.org'), '/'),
    'timeout' => 5,
    'cache_days' => 30,
];
```

`api/.env.example`: añadir después de `FRONT_URL=…`:

```dotenv
# Geocodificado de direcciones de centros (Nominatim). El User-Agent usa APP_URL: en producción debe ser la URL real.
GEOCODER_URL=https://nominatim.openstreetmap.org
```

`api/app/Support/Api/ErrorCode.php`: añadir después de `case PlanBelowUsage = 'PLAN_BELOW_USAGE';`:

```php
    case GeocoderUnavailable = 'GEOCODER_UNAVAILABLE';
```

`api/app/Contracts/Geocoder.php`:

```php
<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Services\Geocoding\GeocoderUnavailable;

/**
 * Proveedor de geocodificado (dirección → coordenadas). Real: NominatimGeocoder; pruebas: Tests\Support\FakeGeocoder.
 */
interface Geocoder
{
    /**
     * Hasta 5 resultados en España.
     *
     * @return list<array{label: string, latitude: float, longitude: float}>
     *
     * @throws GeocoderUnavailable si el proveedor falla o se supera su límite de uso
     */
    public function search(string $query): array;
}
```

`api/app/Services/Geocoding/GeocoderUnavailable.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Geocoding;

use RuntimeException;

final class GeocoderUnavailable extends RuntimeException {}
```

`api/app/Services/Geocoding/NominatimGeocoder.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Geocoding;

use App\Contracts\Geocoder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Nominatim (OpenStreetMap). Su política de uso pide un User-Agent que identifique la aplicación y como máximo
 * 1 petición por segundo: el limitador usa una clave fija, común a toda la aplicación.
 */
final class NominatimGeocoder implements Geocoder
{
    public const LIMITER_KEY = 'geocoder:nominatim';

    public function search(string $query): array
    {
        if (RateLimiter::attempt(self::LIMITER_KEY, 1, fn (): bool => true, 1) === false) {
            throw new GeocoderUnavailable('Se ha superado el límite de 1 petición por segundo a Nominatim.');
        }

        try {
            $response = Http::baseUrl((string) config('gesfar.geocoder.url'))
                ->withUserAgent('Gesfar/1.0 (+'.config('app.url').')')
                ->acceptJson()
                ->timeout((int) config('gesfar.geocoder.timeout'))
                ->get('/search', [
                    'q' => $query,
                    'format' => 'jsonv2',
                    'countrycodes' => 'es',
                    'accept-language' => 'es',
                    'limit' => 5,
                ]);
        } catch (ConnectionException $e) {
            throw new GeocoderUnavailable($e->getMessage(), 0, $e);
        }

        $results = $response->json();

        if ($response->failed() || ! is_array($results)) {
            throw new GeocoderUnavailable('Nominatim ha respondido '.$response->status().'.');
        }

        $places = [];

        foreach ($results as $result) {
            if (! is_array($result) || ! isset($result['display_name'], $result['lat'], $result['lon'])) {
                continue;
            }

            $places[] = [
                'label' => (string) $result['display_name'],
                'latitude' => (float) $result['lat'],
                'longitude' => (float) $result['lon'],
            ];

            if (count($places) === 5) {
                break;
            }
        }

        return $places;
    }
}
```

`api/app/Services/Geocoding/GeocodeSearch.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Geocoding;

use App\Contracts\Geocoder;
use App\Exceptions\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Support\Facades\Cache;

/**
 * Búsqueda de direcciones para el mapa del centro: caché por consulta normalizada y 503 si el proveedor no responde.
 */
final class GeocodeSearch
{
    public function __construct(private readonly Geocoder $geocoder) {}

    /**
     * @return list<array{label: string, latitude: float, longitude: float}>
     */
    public function search(string $query): array
    {
        $normalized = self::normalize($query);

        try {
            // Un fallo lanza excepción y no se guarda en caché.
            /** @var list<array{label: string, latitude: float, longitude: float}> $results */
            $results = Cache::remember(
                'geocode:'.sha1($normalized),
                now()->addDays((int) config('gesfar.geocoder.cache_days')),
                fn (): array => $this->geocoder->search($normalized),
            );
        } catch (GeocoderUnavailable) {
            throw new ApiException(
                ErrorCode::GeocoderUnavailable,
                'No se ha podido buscar la dirección. Coloca el punto en el mapa.',
                503,
            );
        }

        return $results;
    }

    /**
     * Minúsculas, sin espacios al principio ni al final y con los espacios repetidos reducidos a uno.
     */
    public static function normalize(string $query): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $query)));
    }
}
```

`api/app/Http/Requests/GeocodeRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class GeocodeRequest extends FormRequest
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
        return ['q' => ['required', 'string', 'min:3', 'max:200']];
    }

    public function term(): string
    {
        return (string) $this->validated('q');
    }
}
```

`api/app/Http/Controllers/GeocodeController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\GeocodeRequest;
use App\Services\Geocoding\GeocodeSearch;
use Illuminate\Http\JsonResponse;

class GeocodeController extends Controller
{
    public function __invoke(GeocodeRequest $request, GeocodeSearch $search): JsonResponse
    {
        return response()->json(['data' => $search->search($request->term())]);
    }
}
```

`api/app/Http/Requests/Centers/UpdateCenterLocationRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Ubicación del centro en el mapa: las dos coordenadas, o las dos a null para quitarla.
 */
class UpdateCenterLocationRequest extends FormRequest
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
        return [
            'latitude' => ['present', 'nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['present', 'nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
        ];
    }

    public function coordinate(string $key): ?float
    {
        $value = $this->validated($key);

        return is_numeric($value) ? (float) $value : null;
    }
}
```

`api/app/Services/Centers/CenterService.php`: añadir al final de la clase:

```php
    /**
     * Ubicación en el mapa; las dos coordenadas a null la quitan.
     */
    public function updateLocation(Center $center, ?float $latitude, ?float $longitude): Center
    {
        $center->forceFill(['latitude' => $latitude, 'longitude' => $longitude])->save();

        return $center;
    }
```

`api/app/Http/Controllers/Centers/CenterLocationController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Centers;

use App\Http\Controllers\Controller;
use App\Http\Requests\Centers\UpdateCenterLocationRequest;
use App\Http\Resources\CenterResource;
use App\Models\Center;
use App\Models\User;
use App\Services\Centers\CenterService;

class CenterLocationController extends Controller
{
    public function __construct(private readonly CenterService $centers) {}

    public function update(UpdateCenterLocationRequest $request, Center $center): CenterResource
    {
        $actor = $request->user();
        assert($actor instanceof User);

        $this->centers->updateLocation($center, $request->coordinate('latitude'), $request->coordinate('longitude'));

        return CenterResource::detail($center, $actor);
    }
}
```

`api/app/Providers/AppServiceProvider.php`:
- Añadir a los `use`: `use App\Contracts\Geocoder;` y `use App\Services\Geocoding\NominatimGeocoder;`.
- En `register()`, después de `$this->app->bind(BillingGateway::class, StripeBillingGateway::class);`:

```php
        $this->app->bind(Geocoder::class, NominatimGeocoder::class);
```

`api/tests/Support/FakeGeocoder.php`:

```php
<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\Geocoder;
use App\Services\Geocoding\GeocoderUnavailable;

/**
 * Geocoder de las pruebas (enlazado en TestCase): nunca sale a Internet.
 */
final class FakeGeocoder implements Geocoder
{
    /** @var list<array{label: string, latitude: float, longitude: float}> */
    public array $results = [['label' => 'Calle Mayor, 1, Valencia, España', 'latitude' => 39.4699, 'longitude' => -0.3763]];

    /** Si es true, simula que el proveedor falla. */
    public bool $fail = false;

    /** @var list<string> consultas recibidas (ya normalizadas) */
    public array $queries = [];

    public function search(string $query): array
    {
        $this->queries[] = $query;

        if ($this->fail) {
            throw new GeocoderUnavailable('Fallo simulado del proveedor.');
        }

        return $this->results;
    }
}
```

`api/tests/TestCase.php`:
- Añadir a los `use`: `use App\Contracts\Geocoder;` y `use Tests\Support\FakeGeocoder;`.
- Después de `$this->app->instance(BillingGateway::class, new FakeBillingGateway);`:

```php
        // Ninguna prueba llama a Nominatim.
        $this->app->instance(Geocoder::class, new FakeGeocoder);
```

`api/tests/Pest.php`:
- Añadir a los `use`: `use App\Contracts\Geocoder;` y `use Tests\Support\FakeGeocoder;`.
- Después de `billing()`:

```php
function geocoder(): FakeGeocoder
{
    /** @var FakeGeocoder */
    return app(Geocoder::class);
}
```

`api/routes/api.php`:
- Añadir a los `use`: `use App\Http\Controllers\Centers\CenterLocationController;` y `use App\Http\Controllers\GeocodeController;`.
- Después de `Route::delete('/centers/{center}/avatar', …)`, añadir:

```php
    Route::put('/centers/{center}/location', [CenterLocationController::class, 'update'])->can('update', 'center');
    Route::get('/geocode', GeocodeController::class)->middleware('throttle:30,1')->can('centers.update');
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Centers tests/Feature/Geocoding tests/Feature/Security`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): ubicación de centros y geocodificado con Nominatim

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 10: Informe PDF del centro (`GET /centers/{id}/report`)

**Archivos:**
- Crear: `api/app/Services/Centers/CenterReport.php`, `api/resources/views/reports/center.blade.php`, `api/app/Http/Controllers/Centers/CenterReportController.php`
- Modificar: `api/composer.json` y `api/composer.lock` (dependencia nueva), `api/routes/api.php`, `api/config/cors.php`
- Test: `api/tests/Feature/Centers/CenterReportTest.php`

**Interfaces:**
- Consume: `CenterFields`, `CenterOptions`, `CenterFloors`, `CenterPolicy::downloadReport`.
- Produce:
  - Dependencia `barryvdh/laravel-dompdf` (fachada `Barryvdh\DomPDF\Facade\Pdf`).
  - `CenterReport::data(Center $center, User $viewer): array{center, sections, pharmacies, technicians, generated_at}`; `CenterReport::filename(Center $center): string` (`informe-centro-{slug}-{Y-m-d}.pdf`); `CenterReport::format(string $field, mixed $value): ?string` (null = el campo no se pinta). Constantes `STEP_TITLES` y `LABELS` (una etiqueta por columna de `CenterFields::COLUMNS`).
  - Vista `reports.center` (A4 vertical). Cada fila se pinta en una línea: `<tr><th>{etiqueta}</th><td>{valor}</td></tr>`.
  - Secciones «Farmacias que atienden al centro» (solo con `pharmacies.view`, y solo las visibles) y «Técnicos asignados» (solo con `users.view`, y solo los visibles).
  - CORS expone `Content-Disposition` (`exposed_headers` de `config/cors.php`): la web (4B) pide el PDF como blob y lee de ahí el nombre del archivo.

- [ ] **Paso 1: Instalar dompdf**

```bash
composer require barryvdh/laravel-dompdf:^3.1
```

Resultado esperado: se añade a `require` en `composer.json`; el proveedor y la fachada se registran por autodescubrimiento.

- [ ] **Paso 2: Escribir las pruebas que fallan**

`api/tests/Feature/Centers/CenterReportTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Centers\CenterReport;
use App\Support\Centers\CenterFields;
use App\Support\Permissions\BaseRole;
use Laravel\Sanctum\Sanctum;

/**
 * «Residencia Los Olivos» (atendida por A) con el técnico Tomás asignado. Un usuario de A con solo centers.view y un
 * farmacéutico de B.
 *
 * @return array{tenant: Tenant, owner: User, technician: User, viewer: User, pharmacistB: User, center: Center}
 */
function centerReportScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $technician = makeTenantUser($tenant, role: BaseRole::TECHNICIAN, attributes: ['name' => 'Tomás', 'last_name' => 'Técnico']);
    $viewer = makeTenantUser($tenant, ['centers.view']);
    $pharmacistB = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $technician->pharmacies()->attach($a->id);
    $viewer->pharmacies()->attach($a->id);
    $pharmacistB->pharmacies()->attach($b->id);
    $center = makeCenter($tenant, [$a], ['nombre_centro' => 'Residencia Los Olivos']);
    $center->technicians()->attach($technician->id);

    return compact('tenant', 'owner', 'technician', 'viewer', 'pharmacistB', 'center');
}

function centerReportHtml(Tenant $tenant, Center $center, User $viewer): string
{
    return inTenant($tenant, fn () => view('reports.center', app(CenterReport::class)->data($center, $viewer))->render());
}

it('descarga el informe en PDF con su nombre de archivo', function () {
    $s = centerReportScenario();
    Sanctum::actingAs($s['owner']);

    $response = $this->get("/api/centers/{$s['center']->id}/report")->assertOk()->assertHeader('Content-Type', 'application/pdf');

    expect($response->headers->get('Content-Disposition'))->toContain('informe-centro-residencia-los-olivos-'.now()->format('Y-m-d').'.pdf')
        ->and(str_starts_with((string) $response->getContent(), '%PDF'))->toBeTrue();
});

it('expone Content-Disposition por CORS para que la web lea el nombre del archivo', function () {
    config(['cors.allowed_origins' => ['https://app.gesfar.es']]);
    $s = centerReportScenario();
    Sanctum::actingAs($s['owner']);

    $this->withHeaders(['Origin' => 'https://app.gesfar.es'])->get("/api/centers/{$s['center']->id}/report")->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', 'https://app.gesfar.es')
        ->assertHeader('Access-Control-Expose-Headers', 'Content-Disposition');
});

it('exige centers.download_report y ver el centro', function () {
    $s = centerReportScenario();

    Sanctum::actingAs($s['viewer']);
    $this->getJson("/api/centers/{$s['center']->id}/report")->assertForbidden();
    Sanctum::actingAs($s['pharmacistB']);
    $this->getJson("/api/centers/{$s['center']->id}/report")->assertNotFound();

    assertTenantIsolation($this, centerReportScenario()['owner'], $s['center']->id, ['show' => '/api/centers/{id}/report']);
});

it('pinta los 7 pasos con sus etiquetas, las opciones por su nombre y los sí/no reales', function () {
    $s = centerReportScenario();

    expect(centerReportHtml($s['tenant'], $s['center'], $s['owner']))
        ->toContain('<h2>1. Datos del Centro</h2>')
        ->toContain('<h2>7. Procedimientos relacionados con los medicamentos y el material sanitario</h2>')
        ->toContain('<tr><th>Estado</th><td>Activo</td></tr>')
        ->toContain('<tr><th>Depósito de Medicamentos</th><td>Sí</td></tr>')
        ->toContain('<tr><th>Servicio de Farmacia</th><td>No</td></tr>')
        ->toContain('<tr><th>¿Está señalizado?</th><td>No</td></tr>')
        ->toContain('<tr><th>Tipo de Centro</th><td>Residencia</td></tr>')
        ->toContain('<tr><th>Tipología del centro</th><td>Personas mayores autónomas, Personas mayores con diversidad funcional</td></tr>')
        ->toContain('<tr><th>Nº camas por planta</th><td>Planta Baja: 20 · Planta 1: 25</td></tr>')
        ->toContain('<tr><th>Ubicación (planta)</th><td>Planta Baja</td></tr>')
        ->toContain('<tr><th>Horario del Médico</th><td>Lunes: 09:00–14:00, Miércoles: 16:00–19:00</td></tr>')
        ->toContain('<tr><th>Director</th><td>Ana López · 961000000 · direccion@losolivos.es</td></tr>')
        ->toContain('<tr><th>Enfermeros</th><td>Marta Gil; Jorge Ruiz · 600000002</td></tr>')
        ->toContain('<tr><th>Especificar el tiempo en meses</th><td>24</td></tr>')
        ->not->toContain('<th>¿Cada cuántos días?</th>')
        ->not->toContain('<th>Especificar otros medios</th>');
});

it('pinta las farmacias y los técnicos solo a quien puede ver farmacias y usuarios', function () {
    $s = centerReportScenario();

    expect(centerReportHtml($s['tenant'], $s['center'], $s['owner']))
        ->toContain('<h2>Farmacias que atienden al centro</h2>')
        ->toContain('Farmacia A')
        ->toContain('<h2>Técnicos asignados</h2>')
        ->toContain('Tomás Técnico')
        ->and(centerReportHtml($s['tenant'], $s['center'], $s['technician']))
        ->not->toContain('Farmacias que atienden al centro')
        ->not->toContain('Técnicos asignados');
});

it('tiene una etiqueta para cada columna de la ficha', function () {
    expect(array_keys(CenterReport::LABELS))->toEqualCanonicalizing(CenterFields::COLUMNS)
        ->and(array_keys(CenterReport::STEP_TITLES))->toBe(array_keys(CenterFields::STEPS));
});
```

- [ ] **Paso 3: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Centers/CenterReportTest.php`
Resultado esperado: FAIL con `Class "App\Services\Centers\CenterReport" not found` y 404 en la ruta del informe.

- [ ] **Paso 4: Implementar**

`api/app/Services/Centers/CenterReport.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Centers;

use App\Models\Center;
use App\Models\User;
use App\Support\Centers\CenterFields;
use App\Support\Centers\CenterFloors;
use App\Support\Centers\CenterOptions;
use Illuminate\Support\Str;

/**
 * Datos del informe PDF del centro: los 7 pasos con etiquetas (anexo del hito 4) y, según permisos, farmacias y técnicos.
 * Solo se pintan los campos con valor: un campo oculto por su condición (null o []) no aparece.
 */
final class CenterReport
{
    public const STEP_TITLES = [
        1 => '1. Datos del Centro',
        2 => '2. Tipología',
        3 => '3. Camas y Comedores',
        4 => '4. Recursos Humanos y Equipo Interdisciplinar',
        5 => '5. Atención Médica y Prestación Farmacéutica',
        6 => '6. Recursos disponibles para el servicio de atención farmacéutica',
        7 => '7. Procedimientos relacionados con los medicamentos y el material sanitario',
    ];

    /** Etiqueta de cada columna (la de la web en el anexo, sin asterisco ni dos puntos finales). */
    public const LABELS = [
        // Paso 1
        'nombre_centro' => 'Nombre de Centro',
        'status' => 'Estado',
        'direccion' => 'Dirección',
        'ciudad' => 'Ciudad',
        'provincia' => 'Provincia',
        'zip' => 'Código Postal',
        'pais' => 'País',
        'tipos_centro' => 'Tipo de Centro',
        'gestion' => 'Gestión',
        'titularidad' => 'Titularidad',
        'plazas_autorizadas' => 'Nº Plazas autorizadas',
        'media_ocupacion' => 'Media de ocupación',
        'plazas_ocupadas' => 'Plazas ocupadas actualmente',
        'actividad_sanitaria' => 'Actividad Sanitaria',
        'deposito_medicamentos' => 'Depósito de Medicamentos',
        'servicio_farmacia' => 'Servicio de Farmacia',
        // Paso 2
        'tipologia' => 'Tipología del centro',
        'tipologia_especificar' => 'Especificar tipología',
        // Paso 3
        'numero_plantas' => 'Nº de plantas sobre planta baja',
        'camas_por_planta' => 'Nº camas por planta',
        'numero_comedores' => 'Nº de comedores',
        'ubicacion_comedores' => 'Ubicación de los comedores',
        // Paso 4
        'director' => 'Director',
        'supervisor' => 'Supervisor/Coordinador',
        'miembros_equipo_profesional' => 'Profesionales del centro',
        'cantidad_medicos' => 'Cantidad de médicos',
        'medicos' => 'Médicos',
        'cantidad_enfermeros' => 'Cantidad de enfermeros',
        'enfermeros' => 'Enfermeros',
        'cantidad_fisioterapeutas' => 'Cantidad de fisioterapeutas',
        'fisioterapeutas' => 'Fisioterapeutas',
        'cantidad_terapeutas' => 'Cantidad de terapeutas ocupacionales',
        'terapeutas' => 'Terapeutas ocupacionales',
        'cantidad_trabajadores_sociales' => 'Cantidad de trabajadores sociales',
        'trabajadores_sociales' => 'Trabajadores sociales',
        'cantidad_dietistas' => 'Cantidad de dietistas',
        'dietistas' => 'Dietistas',
        'cantidad_otros' => 'Cantidad de otros profesionales',
        'otros' => 'Otros profesionales',
        'otros_profesionales_descripcion' => 'Especificar otros profesionales',
        'miembros_equipo' => 'Miembros de equipo interdisciplinar',
        'otros_miembros' => 'Especificar otros miembros',
        'periodicidad_reuniones' => 'Periodicidad de las reuniones',
        'periodicidad_otras' => 'Especificar periodicidad',
        'dias_semana' => 'Día de la semana',
        // Paso 5
        'horario' => 'Horario del Médico',
        'sistema_informatico_recetas' => '¿El centro dispone de un sistema informático para emisión de recetas?',
        'recetas_centro_salud' => '¿Las recetas se generan por parte de los médicos del centro de salud?',
        'nombre_centro_salud' => 'Nombre del centro de salud',
        'nivel_coordinacion' => 'El nivel de coordinación de la prestación farmacéutica (obtención de recetas) con el centro de salud es',
        // Paso 6
        'tiene_espacio_farmacia' => 'El centro dispone de un espacio específico para farmacia',
        'ubicacion_farmacia' => 'Ubicación (planta)',
        'superficie_farmacia' => 'Superficie aproximada m²',
        'acceso_sanitario' => '¿El acceso está limitado al personal sanitario?',
        'senalizado' => '¿Está señalizado?',
        'nevera' => 'Nevera',
        'estanterias' => 'Estanterías suficientes para la medicación',
        'armario_estupefacientes' => 'Armario con seguridad para estupefacientes',
        'libro_estupefacientes' => 'Libro de contabilidad de estupefacientes',
        'termometro_ambiente' => 'Termómetro de temperatura ambiente',
        'termometro_nevera' => 'Termómetro de máximos y mínimos nevera',
        'mesa_preparacion' => 'Mesa para preparación de medicación',
        'ordenador' => 'Ordenador',
        'carros_medicacion' => 'Carros de medicación',
        'custodia' => '¿Dónde se custodian?',
        'sistema_distribucion' => 'Sistema de distribución de medicamentos',
        'otro_almacen' => '¿Existe otro espacio destinado para el almacén de medicación y productos sanitarios?',
        'donde_otro_almacen' => '¿Dónde?',
        // Paso 7
        'periodicidad_solicitud' => 'La solicitud de medicamentos a la oficina de farmacia se realiza con periodicidad',
        'cada_cuantos_dias' => '¿Cada cuántos días?',
        'urgencia_medicacion' => '¿La oficina de farmacia atiende la medicación de urgencia?',
        'nombre_responsable_pedidos' => 'Nombre completo de la persona responsable de la recepción de pedidos',
        'cargo_responsable_pedidos' => 'Cargo',
        'facturacion_prestacion' => 'Los medicamentos y material no incluidos en la prestación',
        'solicitud_oficina' => 'La solicitud a la oficina de farmacia',
        'especificar_solicitud' => 'Especificar otros medios',
        'entrega_medicamentos' => 'La entrega de medicamentos en el centro se realiza',
        'cuantos_dias_entrega' => '¿Cuántos días?',
        'control_medicacion' => 'Control de la medicación',
        'especificar_control_medicacion' => 'Especificar otros medios de control',
        'almacenamiento' => 'El almacenamiento se realiza en base a',
        'descripcion_almacenamiento' => 'Describir el almacenamiento',
        'distribucion_descripcion' => 'Procedimiento de distribución actual de la medicación del centro',
        'distribucion_sistema_correcto' => 'El sistema de distribución utilizado permite una correcta identificación de los medicamentos',
        'medicamentos_identificados' => 'Los medicamentos están identificados con el nombre de cada residente',
        'medicacion_prepara' => 'La medicación se prepara',
        'dias_especificar' => 'Días de preparación',
        'quien_prepara' => 'La medicación la prepara',
        'revision_medicacion' => 'Revisión de la medicación',
        'sistemas_liquidas' => '¿Existen sistemas de distribución en dosis unitarias para formas orales líquidas?',
        'admin_realiza' => 'La administración de medicamentos la realiza',
        'registro_admin' => '¿Existe un registro de la administración del tratamiento farmacológico?',
        'especificar_registro_admin' => 'Especificar tipo de registro',
        'especificar_registro_admin_valor' => 'Especificar otros tipos de registro',
        'info_registro_admin' => 'La información contenida en el registro de la administración es',
        'auto_admin' => '¿Existen pacientes responsables de la autoadministración de medicamentos?',
        'especificar_auto_admin' => 'Especificar autoadministración',
        'especificar_auto_admin_valor' => 'Especificar otra autoadministración',
        'destruccion_medicacion' => 'La medicación caducada',
        'procedimiento' => 'Procedimiento de archivo',
        'tiempo_meses' => 'Especificar el tiempo en meses',
        'doc_archivo' => 'Especificar cómo se archiva la documentación generada',
        'consentimiento' => 'Acepta la política de privacidad',
    ];

    /**
     * @return array{center: Center, sections: list<array{title: string, rows: list<array{label: string, value: string}>}>, pharmacies: list<string>|null, technicians: list<string>|null, generated_at: string}
     */
    public function data(Center $center, User $viewer): array
    {
        $sections = [];

        foreach (CenterFields::STEPS as $step => $fields) {
            $rows = [];

            foreach ($fields as $field) {
                $value = $this->format($field, $center->getAttribute($field));

                if ($value !== null) {
                    $rows[] = ['label' => self::LABELS[$field], 'value' => $value];
                }
            }

            $sections[] = ['title' => self::STEP_TITLES[$step], 'rows' => $rows];
        }

        $pharmacies = $viewer->checkPermissionTo('pharmacies.view')
            ? $center->pharmacies()->visibleTo($viewer)->orderBy('pharmacies.name')->pluck('pharmacies.name')
                ->map(fn ($name): string => (string) $name)->values()->all()
            : null;

        $technicians = $viewer->checkPermissionTo('users.view')
            ? $center->technicians()->visibleTo($viewer)->orderBy('users.name')->get()
                ->map(fn (User $user): string => trim($user->name.' '.$user->last_name))->values()->all()
            : null;

        return [
            'center' => $center,
            'sections' => $sections,
            'pharmacies' => $pharmacies,
            'technicians' => $technicians,
            'generated_at' => now()->format('d/m/Y H:i'),
        ];
    }

    public function filename(Center $center): string
    {
        $slug = Str::slug($center->nombre_centro);

        return 'informe-centro-'.($slug === '' ? 'centro' : $slug).'-'.now()->format('Y-m-d').'.pdf';
    }

    /**
     * Texto de un campo para el informe, o null si no tiene valor (no se pinta).
     */
    public function format(string $field, mixed $value): ?string
    {
        if ($value === null || $value === [] || $value === '') {
            return null;
        }

        if (in_array($field, CenterFields::BOOLEANS, true)) {
            return $value ? 'Sí' : 'No';
        }

        if (isset(CenterFields::OPTION_LISTS[$field])) {
            $list = CenterFields::OPTION_LISTS[$field];

            return implode(', ', array_map(fn ($option): string => CenterOptions::label($list, (string) $option), (array) $value));
        }

        if ($field === 'camas_por_planta' && is_array($value)) {
            $beds = [];

            foreach (CenterFloors::ordered($value) as $floor => $count) {
                $beds[] = CenterOptions::label('plantas', $floor).': '.$count;
            }

            return implode(' · ', $beds);
        }

        if ($field === 'horario' && is_array($value)) {
            $slots = [];

            foreach (CenterOptions::orderByList('dias_semana', $value) as $day => $slot) {
                $slots[] = CenterOptions::label('dias_semana', $day).': '.$slot['inicio'].'–'.$slot['fin'];
            }

            return implode(', ', $slots);
        }

        if (in_array($field, ['director', 'supervisor'], true) && is_array($value)) {
            return self::person($value);
        }

        if (in_array($field, array_column(CenterFields::PROFESSIONS, 1), true) && is_array($value)) {
            return implode('; ', array_map(self::person(...), $value));
        }

        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * @param  array<string, mixed>  $person
     */
    private static function person(array $person): string
    {
        $parts = array_filter(
            [$person['nombre'] ?? null, $person['telefono'] ?? null, $person['email'] ?? null],
            fn (mixed $part): bool => is_string($part) && $part !== '',
        );

        return implode(' · ', $parts);
    }
}
```

`api/resources/views/reports/center.blade.php`:

```blade
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Informe del centro {{ $center->nombre_centro }}</title>
<style>
    @page { margin: 18mm 15mm; }
    body { font-family: "DejaVu Sans", sans-serif; font-size: 10px; color: #1f2937; }
    h1 { font-size: 18px; margin: 0 0 4px; }
    h2 { font-size: 13px; margin: 16px 0 6px; padding-bottom: 3px; border-bottom: 1px solid #9ca3af; }
    table { width: 100%; border-collapse: collapse; }
    th { width: 45%; text-align: left; font-weight: normal; color: #4b5563; padding: 3px 8px 3px 0; vertical-align: top; }
    td { padding: 3px 0; vertical-align: top; }
    .meta { color: #6b7280; margin: 0 0 8px; }
</style>
</head>
<body>
<h1>{{ $center->nombre_centro }}</h1>
<p class="meta">Informe generado el {{ $generated_at }}</p>
@foreach ($sections as $section)
<h2>{{ $section['title'] }}</h2>
@if ($section['rows'] !== [])
<table>
@foreach ($section['rows'] as $row)
<tr><th>{{ $row['label'] }}</th><td>{{ $row['value'] }}</td></tr>
@endforeach
</table>
@else
<p>Sin datos.</p>
@endif
@endforeach
@if ($pharmacies !== null)
<h2>Farmacias que atienden al centro</h2>
<p>{{ $pharmacies === [] ? 'Ninguna.' : implode(', ', $pharmacies) }}</p>
@endif
@if ($technicians !== null)
<h2>Técnicos asignados</h2>
<p>{{ $technicians === [] ? 'Ninguno.' : implode(', ', $technicians) }}</p>
@endif
</body>
</html>
```

`api/app/Http/Controllers/Centers/CenterReportController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Centers;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\User;
use App\Services\Centers\CenterReport;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class CenterReportController extends Controller
{
    public function __invoke(Request $request, Center $center, CenterReport $report): Response
    {
        $viewer = $request->user();
        assert($viewer instanceof User);

        return Pdf::loadView('reports.center', $report->data($center, $viewer))
            ->setPaper('a4', 'portrait')
            ->download($report->filename($center));
    }
}
```

`api/routes/api.php`:
- Añadir a los `use`: `use App\Http\Controllers\Centers\CenterReportController;`.
- Después de `Route::put('/centers/{center}/location', …)`, añadir:

```php
    Route::get('/centers/{center}/report', CenterReportController::class)->can('downloadReport', 'center');
```

`api/config/cors.php`: sustituir `'exposed_headers' => [],` por:

```php
    // La web descarga el informe PDF como blob y lee el nombre del archivo de esta cabecera.
    'exposed_headers' => ['Content-Disposition'],
```

- [ ] **Paso 5: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Centers tests/Feature/Security`
Resultado esperado: PASS.

- [ ] **Paso 6: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): informe PDF del centro

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 11: Purga de los centros de un cliente (`CentersPurger`)

**Archivos:**
- Crear: `api/app/Services/Purge/CentersPurger.php`
- Modificar: `api/app/Providers/AppServiceProvider.php`, `api/tests/Feature/Billing/PurgeTenantsTest.php`
- Test: `api/tests/Feature/Billing/PurgeTenantsTest.php`

**Interfaces:**
- Consume: `TenantDataPurger`, el tag `gesfar.purgers`, `makeCenter()`.
- Produce: `CentersPurger::purge(Tenant)`, que borra `center_user`, `center_pharmacy` y `centers` (también los de la papelera) del cliente. Va en el mismo `tag([...])` que el resto, **antes** de `CoreTenantPurger` (los centros tienen FK hacia `users`, `pharmacies` y `tenants`). Las filas de `files` de los centros las borra `FilesPurger` (por `tenant_id`) y sus ficheros, `TenantFilesPurger` (borra `tenants/{id}` entero después del commit), así que no hay que registrar nada más. El plan 4C añade aquí `center_invitations`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Billing/PurgeTenantsTest.php`:
- En `fullTenant()`, después de `inTenant($tenant, fn () => app(FileStorage::class)->store($pharmacy, pdfUpload(), File::CATEGORY_DOCUMENT, $owner));`, añadir:

```php
    $center = makeCenter($tenant, [$pharmacy]);
    $center->technicians()->attach($owner->id);
    inTenant($tenant, fn () => app(FileStorage::class)->store($center, pdfUpload(), File::CATEGORY_DOCUMENT, $owner));
    $trashed = makeCenter($tenant, [$pharmacy]);
    inTenant($tenant, fn () => $trashed->delete());
```

- En la prueba `'borra todos los datos del cliente vencido y deja intactos los demás'`, sustituir `->and($survivor('files'))->toBe(1)` por:

```php
        ->and($survivor('files'))->toBe(2)
        ->and($survivor('centers'))->toBe(2)
        ->and(DB::table('center_pharmacy')->count())->toBe(2)
        ->and(DB::table('center_user')->count())->toBe(1)
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Billing/PurgeTenantsTest.php`
Resultado esperado: FAIL con una violación de clave foránea al borrar `users`/`pharmacies`/`tenants` (quedan filas en `centers`).

- [ ] **Paso 3: Implementar**

`api/app/Services/Purge/CentersPurger.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Purge;

use App\Contracts\TenantDataPurger;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Centros del cliente (también los de la papelera) y sus pivotes. Va antes de CoreTenantPurger: los centros apuntan a
 * users (created_by), pharmacies (center_pharmacy) y tenants. Sus documentos y foto los purgan FilesPurger (filas) y
 * TenantFilesPurger (ficheros, después del commit).
 */
final class CentersPurger implements TenantDataPurger
{
    public function purge(Tenant $tenant): void
    {
        $centerIds = DB::table('centers')->where('tenant_id', $tenant->id)->pluck('id');

        DB::table('center_user')->whereIn('center_id', $centerIds)->delete();
        DB::table('center_pharmacy')->whereIn('center_id', $centerIds)->delete();
        DB::table('centers')->whereIn('id', $centerIds)->delete();
    }
}
```

`api/app/Providers/AppServiceProvider.php`:
- Añadir a los `use`: `use App\Services\Purge\CentersPurger;`.
- Sustituir `$this->app->tag([FilesPurger::class, CoreTenantPurger::class], 'gesfar.purgers');` por:

```php
        $this->app->tag([FilesPurger::class, CentersPurger::class, CoreTenantPurger::class], 'gesfar.purgers');
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Billing/PurgeTenantsTest.php`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): purga de los centros de un cliente

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 12: Documentación (CLAUDE.md y pendientes) y comprobación final

**Archivos:**
- Modificar: `CLAUDE.md`, `docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md`

**Interfaces:**
- Consume: las tareas 1 a 11.
- Produce: las reglas de centros documentadas para los hitos siguientes (y para los planes 4B y 4C).

- [ ] **Paso 1: CLAUDE.md**

En «Reglas de arquitectura (no negociables)», sustituir la línea de los helpers de prueba por:

```markdown
- Helpers de prueba (`tests/Pest.php`): `makeTenant()`, `makeTenantUser($tenant, $permissions, $role)`, `inTenant($tenant, fn)`, `uploadWithContent($nombre, $contenido)`, `pdfUpload()`, `makeCenter($tenant, $farmacias, $atributos)` (ficha completa de `CenterFactory`), `centerPayload($pharmacyIds, $overrides)` y `geocoder()` (el `FakeGeocoder`). El aislamiento se prueba con `assertTenantIsolation($this, $intruso, $idVictima, [...])` (`tests/Support/TenantIsolation.php`). `TestCase` falsea el disco `files` y enlaza `FakeGeocoder` en todas las pruebas.
```

Sustituir la línea **Techo de privilegios** por:

```markdown
- **Techo de privilegios:** quien no tiene el rol Titular solo asigna un rol (alta o edición) y solo gestiona a un usuario (editar, cambiar email, activar, desactivar, borrar, reenviar invitación, documentos, asignarlo como técnico de un centro) si tiene todos los permisos de ese rol: el nuevo y el actual del usuario. Si no, 403 `FORBIDDEN`. Las restricciones `*_assigned_only` no cuentan (tenerlas resta alcance): un Farmacéutico con `users.update` asigna el rol Técnico y gestiona a un técnico aunque no tenga `centers.view_assigned_only`. Solo un Titular gestiona a otro Titular. La comprobación vive solo en `App\Support\Permissions\RoleCeiling` (`canAssign`, `manageDenial`; la usan `UserAssignmentRules`, `UserPolicy` y `TechnicianAssignments`). Una Policy que quiera mostrar su motivo niega con `Response::deny('mensaje', ErrorCode::Forbidden->value)`.
```

Y añadir al final de esa sección:

```markdown
- **Centros:** la ficha sigue el anexo `docs/superpowers/specs/2026-10-09-gesfar-hito4-centros-campos.md`. Las columnas por paso y sus tipos viven solo en `App\Support\Centers\CenterFields`; las opciones (`slug => etiqueta`), en `config/gesfar/center_options.php` (`CenterOptions`). Cada paso tiene su `CenterStepNRules` (validación y `normalize()`), y las comparten el alta (`CenterRules::forCreate`) y la edición de un paso (`CenterRules::forStep`, con lo guardado de los demás pasos). Un campo oculto por su condición lleva `exclude` y se guarda `null` o `[]`. Cambiar un campo: anexo → `CenterFields`/`center_options.php` → regla del paso → informe (`CenterReport::LABELS`) → web.
- `Center::visibleTo($user)` / `isVisibleTo($user)`: sin `pharmacies.access_all`, los centros que atiende alguna farmacia visible y viva; con `centers.view_assigned_only` (salvo el Titular), solo los de `center_user`. Todo centro no borrado tiene al menos una farmacia viva: `PharmacyService::delete` responde 409 si es la única de alguno. Las plazas de «centros» cuentan solo los `active`: crear, activar o restaurar uno activo exige plaza con `TenantLock`.
- Al sustituir una lista de otra persona (farmacias del paso 6, técnicos de un centro, `center_ids` de un usuario), quien no ve todo conserva lo que no ve.
- **Geocodificado:** siempre por `App\Contracts\Geocoder` (real `NominatimGeocoder`; pruebas `Tests\Support\FakeGeocoder`, enlazado en `TestCase`). La caché y el 503 `GEOCODER_UNAVAILABLE` viven en `GeocodeSearch`. En producción, `APP_URL` debe ser la URL real (va en el User-Agent que exige Nominatim).
- **PDF:** `barryvdh/laravel-dompdf` con vistas Blade en `resources/views/reports`. Las pruebas comprueban la cabecera del PDF y el contenido sobre el HTML de la vista, no sobre el PDF. CORS expone `Content-Disposition` (`config/cors.php`) para que la web lea el nombre del archivo.
- La sesión (`/auth/login`, `/auth/me`) trae `billing.usage` (`PlanUsage`, todo el cliente) junto a `billing.limits`: la web adelanta los límites con ellos. `GET /roles` marca `centers_assigned_only` y `GET /users` admite `filter[centers_assigned_only]=true` (candidatos a técnico; el Titular nunca cuenta como restringido).
```

- [ ] **Paso 2: Pendientes**

En `docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md`, sustituir la subsección `### API` de «## Hito 4 (centros y albaranes)» por:

```markdown
### API
Resuelto en el plan 4A (`docs/superpowers/plans/2026-10-09-hito4a-centros-api.md`): `center_user` se escribe con `TenantExists` + `VisibleTo` y comprobando que el centro es visible para el técnico (`TechnicianAssignments`).
```

- [ ] **Paso 3: Comprobación final**

```bash
cd api
composer test && composer lint && composer analyse
php artisan route:list --path=api/centers
php artisan route:list --path=api/geocode
```

Resultado esperado: todo en verde; `route:list` muestra `GET|HEAD api/centers`, `GET|HEAD api/centers/options` antes de `GET|HEAD api/centers/{center}`, y las rutas de pasos, papelera, técnicos, documentos, foto, ubicación e informe; `api/geocode` con `throttle:30,1`.

- [ ] **Paso 4: Commit**

```bash
cd .. && git add CLAUDE.md docs/superpowers/backlog && git commit -m "docs: reglas de centros, geocodificado e informes del hito 4

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

## Autorrevisión

**1. Cobertura de la especificación:**

| Requisito | Tarea |
|---|---|
| §3.1 Modelo `Center` (`BelongsToTenant`, `SoftDeletes`, `HasFiles`), columnas del anexo, `status`, `latitude`/`longitude`, `consent_at`, `center_invitation_id` (sin FK hasta 4C), `created_by`, índices | 1 |
| §3.1 Pivotes `center_pharmacy` y `center_user`; relaciones `Center::pharmacies/technicians`, `Pharmacy::centers`, `User::centers` | 1 |
| §3.1 Opciones en `config/gesfar/center_options.php` con `Rule::in(array_keys(...))`; etiquetas en el informe | 1, 3, 10 |
| §3.1 Foto como `File` de categoría `avatar`; `FileStorage::store/replaceAvatar/deleteAvatar` aceptan `Center` | 8 |
| §3.1 Contador del plan: solo centros `active` no borrados | 4 |
| §3.2 `scopeVisibleTo`, `isVisibleTo`, `CenterPolicy` (404/403, `viewAny` con `centers.view`) | 2 |
| §3.3 `GET /centers` (búsqueda, orden, `filter[status|pharmacy|trashed]`, 403 de la papelera sin `centers.delete`, forma de la fila) | 5 |
| §3.3 `GET /centers/options` | 5 |
| §3.3 `POST /centers` (7 pasos + `pharmacy_ids` visibles, `StoreCenterRequest` compone los 7 `CenterStepNRules`, plaza con lock, 201) | 3, 4 |
| §3.3 `GET /centers/{id}` (ficha completa, `technicians`, `can`) | 4 |
| §3.3 `PUT /centers/{id}/steps/{step}` (1–7, otro → 404; plaza al activar; paso 6 sustituye farmacias) | 4 |
| §3.3 `DELETE /centers/{id}` y `POST /centers/{id}/restore` (plaza, `pharmacy_ids` si no quedan farmacias vivas) | 5 |
| §3.3 `PUT /centers/{id}/location` | 9 |
| §3.3 `POST|DELETE /centers/{id}/avatar` | 8 |
| §3.3 `PUT /centers/{id}/technicians` y §3.4 técnicos (TenantExists, visibles, `RoleCeiling`, centro visible para el técnico, `center_ids` en usuarios, borrado de usuario) | 7 |
| §3.3 `GET|POST /centers/{id}/files` y `FilePolicy` (`ownerAbility`) | 8 |
| §3.3 `GET /centers/{id}/report` (dompdf, A4 vertical, nombre de archivo, secciones según permisos) | 10 |
| §3.3 `GET /pharmacies/{id}/centers` | 6 |
| §3.6 Geocodificado (`Geocoder`, `NominatimGeocoder`, `FakeGeocoder`, caché 30 días, limitador global y `throttle:30,1`, 503, `gesfar.geocoder.url`) | 9 |
| §3.7 `CentersPurger` antes de `CoreTenantPurger`, `PurgeTenantsTest` | 11 |
| §3.7 `PharmacyService::delete` con la regla de exclusividad dentro del lock | 6 |
| §3.8 `GEOCODER_UNAVAILABLE` | 9 |
| §5 Pruebas de API de 4A: aislamiento (centros, archivos, técnicos, `/pharmacies/{id}/centers`), visibilidad, validación por paso (cada regla condicional del anexo, opciones fuera de catálogo, horario, reglas compartidas), plan, papelera, farmacias, técnicos, geocoder, PDF, purgador y auditoría de rutas (`RouteAuditTest` en cada tarea) | 2–11 |
| §3.5 Invitación pública | Fuera de este plan (4C). Se dejan `consentimiento`, `consent_at` y `center_invitation_id` y las piezas reutilizables del contrato. |

**Decisiones donde la especificación no concreta:**
- **El Titular y `centers.view_assigned_only`.** Su rol tiene todos los permisos, también esta restricción; el scope no se la aplica para que vea todo (§5 de la especificación).
- **Techo de privilegios y restricciones.** `RoleCeiling` deja de contar los permisos `*_assigned_only` del rol destino. Sin este cambio, un Farmacéutico (que no tiene `centers.view_assigned_only`) nunca podría asignar a un Técnico.
- **Conservar lo que no se ve.** El paso 6, `PUT /technicians` y `center_ids` de usuarios conservan las farmacias, técnicos y centros fuera del alcance de quien guarda, como las farmacias de un usuario en el hito 3.
- **Ficha: farmacias y técnicos.** Solo los visibles para quien consulta (como `pharmacies` en `User`).
- **`center_ids` en usuarios.** Es opcional: si no se envía, los centros asignados no cambian (la web del hito 3 no lo envía). `User` gana `centers` solo en `/users`.
- **Foto del centro.** Se usa el `File` de categoría `avatar` de la especificación, no la columna `avatar_path` que cita el anexo. El campo del multipart es `avatar` (reutiliza `AvatarRequest` y sus mensajes) y `DELETE /centers/{id}/avatar` responde 204, según la regla general de CLAUDE.md.
- **Consentimiento.** Sin enviarlo, no cambia: `false` en el alta y lo guardado al editar el paso 7 (para no borrar el consentimiento de un centro creado por invitación).
- **Mensajes.** Los del anexo y la especificación se escriben con punto final, como el resto de la API. El 409 de farmacia exclusiva usa singular para 1 centro («a 1 centro. Asígnale… o bórralo antes.»).
- **Rangos de enteros.** Los enteros «≥ 0» del anexo se limitan además a 65535 (columna `unsignedSmallInteger`).
- **Cruce de pasos al crear.** En el alta, una planta fuera de rango en `ubicacion_farmacia` da error en `ubicacion_farmacia.N`; el error en `numero_plantas` («Quita antes esa planta…») solo aparece al editar el paso 3 suelto.
- **Restaurar un centro no borrado** responde 200 con la ficha, sin cambios.

**2. Marcadores pendientes:** no hay «TBD», «TODO» ni pasos sin código. Los pasos que modifican un archivo existente indican el punto exacto e incluyen el código completo que se añade o sustituye.

**3. Coherencia de tipos y nombres:**
- **Tarea 1:** `CenterFields::{STEP_1…STEP_7, STEPS, COLUMNS, BOOLEANS, INTEGERS, LISTS, OBJECTS, OPTION_LISTS, PROFESSIONS}`, `CenterOptions::{list, values, label, forApi, orderByList}`, `CenterFloors::{MAX, valid, sameFloors, ordered}`, `Center::STATUS_*`, `CenterFactory::payload()`, `makeCenter()` y `centerPayload()`. Se usan con esos nombres en las tareas 2 a 11.
- **Tarea 2:** `scopeVisibleTo(Builder, User, bool $ignoreAssignment = false)` e `isVisibleTo(User, bool $ignoreAssignment = false)`; la tarea 7 llama `isVisibleTo($tecnico, ignoreAssignment: true)`. Abilities de la Policy: `viewAny`, `view`, `create`, `update`, `delete`, `restore`, `manageDocuments`, `downloadReport`; las rutas y `CenterResource::can` usan esos nombres.
- **Tarea 3:** `CenterRules::{steps, step, forCreate, forStep, effectiveData, normalizeAll, pharmacyIds}` y `VisibleTo`. Las usan las tareas 4, 5 y 7 (`SaveUserRequest`, `UpdateCenterTechniciansRequest`).
- **Tarea 4:** `CenterService::{create, updateStep}`, `CenterResource::detail(Center, User)` y `CenterController::actor()`; las tareas 5, 7, 8 y 9 usan `detail()`; la 5 y la 9 amplían `CenterService` (`delete`, `restore`, `updateLocation`).
- **Tarea 5:** `CenterController::listing(Request, ?Pharmacy)`; la tarea 6 añade `forPharmacy()` encima.
- **Tarea 7:** `RoleCeiling::manageDenial()`, `PermissionCatalog::isRestriction()`, `TechnicianAssignments::{syncForCenter, syncForUser}`, `SaveUserRequest::centerIds()` y los parámetros `?array $centerIds = null` de `UserService::create/update`.
- **Tarea 8:** `FileStorage::replaceAvatar(User|Center, UploadedFile, ?User = null)`; `ProfileController` sigue llamándolo con dos argumentos.
- **Tarea 9:** `ErrorCode::GeocoderUnavailable`, `GeocoderUnavailable`, `GeocodeSearch::{search, normalize}`, `geocoder()`.
- **Orden de rutas:** `GET /centers` y `GET /centers/options` (tarea 5) van antes de `GET /centers/{center}` (tarea 4).
- **Helpers de prueba con nombres únicos:** `centerVisibilityScenario`, `visibleCenterNames`, `centerRuleErrors`, `normalizedCenter`, `centersScenario`, `stepBody`, `centerPharmacyIds`, `centerListScenario`, `listedCenterNames`, `centerPharmaciesScenario`, `techniciansScenario`, `technicianIdsOf`, `assignedCenterIdsOf`, `technicianUserPayload`, `centerFilesScenario`, `centerAvatars`, `centerLocationScenario`, `geocodeUser`, `centerReportScenario` y `centerReportHtml`; en `tests/Pest.php`, `makeCenter`, `centerPayload` y `geocoder`. Ninguno choca con los existentes (`pharmacyScenario`, `usersScenario`, `ceilingScenario`, `fullTenant`, `tablesWith`, `avatarUser`…).

**4. Puntos de atención:** cada uno tiene su prueba en la tarea indicada (2, 3/4, 4, 4/7, 5/6, 7, 9 y 8).

## Conciliación entre planes (2026-10-09)

- **R1 Uso del plan en la sesión:** la tarea 4 añade `billing.usage = {pharmacies, centers, users}` (con `PlanUsage`) en `SessionPayload` para `/auth/login` y `/auth/me`, con su prueba en `CentersTest` / la web (4B) adelanta el límite de centros activos con `centerLimitReached(account)` sin consultar `GET /centers` (el recuento visible no era el del cliente).
- **R2 Candidatos a técnico:** la tarea 7 añade `RoleResource.centers_assigned_only` (tiene `centers.view_assigned_only` y no es el Titular; también sin `roles.manage`) y `GET /users?filter[centers_assigned_only]=true`, con pruebas, y los recoge el contrato / 4B los necesita para el campo «Centros asignados» y el diálogo de técnicos.
- **R3 Contrato contra 4B y 4C:** se añaden al contrato las filas de `GET /users`, `GET /roles` y la sesión; la tarea 10 expone `Content-Disposition` por CORS (`config/cors.php`, con prueba); `CenterService::create()` acepta `?User $actor` (alta sin autor, con prueba) / 4B lee el nombre del informe de la cabecera y 4C crea el centro público sin usuario.
- **R4 Piezas para 4C:** el contrato fija `forCreate` (sin `pharmacy_ids`, `$data` = cuerpo completo), `normalizeAll` (status `null` sin validar → 4C lo pone `pending`; `consentimiento` `accepted` → `true`), la posición de `GeocoderUnavailable` en `ErrorCode` y el nombre del índice de `center_invitation_id` / 4C usa exactamente esas piezas.
- **R7 Techo de privilegios:** se acepta ignorar `*_assigned_only` en `RoleCeiling`; la tarea 7 prueba que un Farmacéutico con `users.update` asigna el rol Técnico y gestiona a un técnico, y el CLAUDE.md de la tarea 12 lo dice con ese ejemplo / sin ello ningún Farmacéutico podría asignar técnicos.
- **R8 Archivos que toca 4C:** `CentersPurger`, `ErrorCode`, `routes/api.php`, `AppServiceProvider` y `RouteAuditTest` quedan con anclas estables (última ruta de centros: `/centers/{center}/report`; `PUBLIC_API_ROUTES` sin cambios); la migración de 4A (`2026_10_09_000000`) va antes que la de 4C (`2026_10_09_300000`) / 4C se aplica encima sin conflictos.
