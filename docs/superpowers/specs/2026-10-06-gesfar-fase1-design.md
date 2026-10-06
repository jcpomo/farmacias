# Gesfar — Diseño de la Fase 1 (núcleo web)

- **Fecha:** 2026-10-06
- **Estado:** pendiente de revisión
- **Enmiendas:** `2026-10-07-gesfar-hito2-suscripciones-design.md` (alta autónoma, prueba de 15 días, Stripe y nueva numeración de hitos) prevalece sobre §1, §3.3, §6 y §10 de este documento.
- **Producto:** Gesfar (Gestión Farmacéutica)

## 1. Contexto y objetivo

Gesfar es un SaaS multi-cliente para **farmacias independientes**: farmacias que no pertenecen a un grupo y que quieren parte de la funcionalidad de Activadosis sin entrar en ese proyecto. En Gesfar la farmacia es la protagonista. Gestiona sus propios centros, usuarios (farmacéuticos, técnicos y conductores), albaranes e incidencias.

**Lo que ha decidido el responsable del producto:**
- Producto **totalmente independiente** de Activadosis: otro código, otra base de datos y otro despliegue. Se reutiliza el dominio y la lógica de negocio, no el código tal cual.
- **Alta de clientes manual.** La web pública tiene un formulario de solicitud de demo, y el Super-administrador da de alta los clientes. El cobro va por fuera del sistema.
- **No hay** grupos, subgrupos, zonas, jefes de grupo ni de zona, ni invitaciones.
- **Un usuario pertenece a un solo cliente.** El email es único en todo el sistema.
- Un cliente puede tener **varias farmacias**, por ejemplo un titular con dos.
- La ficha de **centro es completa**, igual que en Activadosis, con el asistente de 7 pasos.
- **Roles** base editables más roles propios de cada cliente.
- Interfaz con **MUI 7 y diseño propio**, sin plantilla comercial, porque la licencia normal de Materialize no cubre un SaaS de pago.
- Idioma español, con todos los textos preparados para traducir.
- Despliegue: la API en **Dokploy** (Docker) y la web en **Vercel**.

**Fases del producto:**
1. **Fase 1 (este documento):** el núcleo web.
2. **Fase 2:** app móvil (Expo) para conductores y técnicos: salida y entrega con firma, fotos, temperaturas, ruta GPS y push.
3. **Fase 3:** extras, como documentos internos con firma e informes.

**Fuera del alcance de la fase 1:** pagos online y Stripe, autoregistro, multi-idioma activo, app móvil, ruta GPS, "entrar como cliente" para soporte, subdominios por cliente y la web pública de marketing (solo se le da un endpoint público).

## 2. Arquitectura general

### 2.1 Repositorio

Un solo repositorio (este directorio, `farmacias/`) con todas las partes:

```
api/      Laravel 12 (PHP 8.4, MySQL 8)  → Dokploy
web/      Next.js 16 (React 19, TS)      → Vercel
mobile/   Expo (fase 2)
docs/     especificaciones, planes y decisiones
.github/  workflows de CI
```

Ramas: `main` es producción y `develop` es staging. Se trabaja en ramas `feature/*` con PR. Los commits siguen el formato convencional en español, como en Activadosis.

### 2.2 Backend (`api/`)

- **Laravel 12, PHP 8.4, MySQL 8.** API pura, sin vistas Blade salvo las plantillas de PDF y de email.
- **Login: Laravel Sanctum** con tokens de API (personal access tokens). El token se puede revocar por dispositivo y por usuario, y no hay que gestionar su renovación.
- **Permisos:** `spatie/laravel-permission` en modo **teams**, con `team_id = tenant_id`.
- **Organización del código, obligatoria en todos los módulos:**
  ```
  Route → Controller (fino) → FormRequest (validación)
                            → Policy (autorización)
                            → Service (lógica de negocio, transacciones)
                            → Model (Eloquent)
                            → Resource (forma de la respuesta)
  ```
  No hay capa de repositorios. Las consultas reutilizables van en scopes del modelo o en clases Query cuando crezcan.
- **Paquetes previstos:**
  - `spatie/laravel-permission`
  - `spatie/laravel-activitylog` (auditoría)
  - `barryvdh/laravel-dompdf` (PDF)
  - `league/flysystem-aws-s3-v3`
- **Calidad:** Pest (pruebas), Pint (formato) y Larastan nivel 6 o superior (análisis estático).
- **Cola de tareas:** driver `database` en la fase 1. Contenedor `queue:work` aparte y otro con `schedule:work`.

### 2.3 Web (`web/`)

- **Next.js 16** con App Router, React 19 y **TypeScript estricto**. Está prohibido `ignoreBuildErrors`.
- **MUI 7** con un tema propio (`web/src/theme/`).
- **TanStack Query** para todos los datos de la API. **No se usa Redux.** El estado local de la interfaz va con `useState` o un contexto puntual.
- **Formularios:** React Hook Form y Zod.
- **Login:** NextAuth v4 con Credentials contra `/auth/login`. El token de Sanctum se guarda en la sesión JWT de NextAuth.
- **Cliente HTTP:** una sola instancia de Axios (`web/src/lib/api.ts`) que añade el Bearer, normaliza los errores al formato de la §6 y cierra la sesión si recibe un 401.
- **Avisos y diálogos:** una sola librería de avisos (notistack) y un componente propio de diálogo de confirmación.
- **Tablas:** MUI X Data Grid (versión community) con paginación en el servidor.
- **Editor enriquecido:** Tiptap 3, para las incidencias.
- **Textos:** todos los textos visibles salen de diccionarios (`web/src/i18n/es.ts`). En la fase 1 solo existe `es`.
- **Rutas:** `/(auth)/login`, `/(auth)/set-password`, `/(app)/...` para clientes y `/(platform)/...` para el Super-administrador.
  - Las rutas protegidas comprueban la sesión **en el servidor** (layout).
  - La interfaz oculta lo que el usuario no puede hacer, pero **quien autoriza de verdad es siempre la API**.
- **Calidad:** ESLint, Prettier, `tsc --noEmit` y Vitest.

### 2.4 Integración continua (GitHub Actions)

Cada push y cada PR que toque la carpeta correspondiente ejecuta:
- `api`: `composer install`, Pint (`--test`), Larastan y Pest (servicio MySQL 8).
- `web`: `pnpm install --frozen-lockfile`, lint, typecheck, Vitest y build.

## 3. Multi-cliente

### 3.1 Modelo

- **Base de datos compartida.** Todas las tablas de cliente llevan `tenant_id` (FK a `tenants`, con índice).
- Se descarta una base de datos por cliente, que es lo que hace inmo: para cientos de clientes pequeños complica las migraciones, las copias de seguridad y el panel de plataforma sin aportar valor.
- **Entidades de plataforma**, sin `tenant_id`:
  - `tenants`
  - `demo_requests`
  - los usuarios de plataforma (`users.tenant_id = null` y `users.is_superadmin = true`). Es una marca en el usuario y no un rol de Spatie, porque en el modo teams no se puede asignar limpiamente un rol sin cliente.
- **Excepciones al filtro global:**
  - `User` **no** usa `BelongsToTenant`, porque el login busca por email antes de conocer el cliente. Las consultas de usuarios dentro de un cliente usan siempre el scope `inCurrentTenant()`, y su route binding filtra por cliente.
  - Las tablas pivote (`pharmacy_user`, `center_user`, `center_pharmacy`) no llevan `tenant_id`, porque sus dos lados ya están filtrados.
- **Entidades de cliente**, con `tenant_id`: pharmacies, users (salvo los de plataforma), roles (a través de Spatie teams), centers, shipments y todas sus tablas hijas, incidents e incident_comments, files, notifications y activity_log.
  - Las tablas hijas, como `shipment_items`, también llevan `tenant_id`. Así el filtro funciona sin JOIN y no se puede romper por un error de relación.

### 3.2 Cómo se garantiza el aislamiento

1. **Trait `BelongsToTenant`** en todos los modelos de cliente:
   - Aplica el scope global `where {table}.tenant_id = TenantContext::id()`.
   - En el evento `creating` asigna `tenant_id` desde el contexto e **ignora cualquier valor que venga de la petición**. `tenant_id` no está nunca en `$fillable`.
   - Si no hay cliente en el contexto, lanza una excepción en lugar de devolver datos sin filtrar (fail-closed).
2. **`TenantContext`** (singleton): se rellena en el middleware `ResolveTenant` a partir de `auth()->user()->tenant_id`. **Nunca** se toma de la URL, de una cabecera ni del body. Para los jobs de la cola, el cliente viaja dentro del job y se restaura con un middleware de job.
3. **Middleware `EnsureTenantActive`:** si el cliente no está `active`, devuelve 403 con `TENANT_SUSPENDED`. Al suspender un cliente se revocan todos los tokens de sus usuarios.
4. **Validación de referencias:** la regla `TenantExists(Model::class)` sustituye a `exists:` en todos los FormRequest. Si el ID pertenece a otro cliente, se trata como si no existiera.
5. **Route model binding:** los modelos llevan el scope global, así que un ID de otro cliente da **404**, no 403. No se revela si el recurso existe.
6. **Archivos:** se guardan en `tenants/{tenant_id}/{entidad}/{id}/{uuid}.{ext}` en un bucket privado y se sirven solo con URL firmada (5 minutos), después de pasar por la Policy.
7. **Spatie teams:** `setPermissionsTeamId(tenant_id)` en `ResolveTenant`, para que los roles y permisos se lean siempre dentro del cliente.
8. **Batería de pruebas de aislamiento, obligatoria en cada módulo.** Con dos clientes A y B, un usuario de A que intenta listar, ver, actualizar, borrar o enlazar recursos de B debe recibir 404 o 422, y los listados de A nunca contienen datos de B. Se hace con un helper de Pest reutilizable.

### 3.3 Plataforma (Super-administrador)

- Rutas bajo `/api/platform/*`, protegidas con el middleware `platform`: el usuario no tiene `tenant_id` y tiene `is_superadmin = true`. En la plataforma, ese middleware hace de autorización; no hay Policies.
- El Super-administrador **no ve datos operativos** de los clientes (centros, albaranes, incidencias, usuarios). Solo ve los metadatos del cliente y sus contadores agregados.
- **Alta de un cliente** (`POST /platform/tenants`), en una sola transacción:
  1. crea el cliente;
  2. crea su primera farmacia;
  3. genera sus roles base;
  4. crea el usuario Titular;
  5. envía el email "establece tu contraseña".
- **Estados del cliente:** `active`, `suspended` y `cancelled`. Cancelar es un borrado lógico; el borrado físico queda fuera de la fase 1.
- **Solicitudes de demo:**
  - `POST /api/public/demo-requests` es público y está limitado a 5 peticiones por minuto por IP. Lleva un campo trampa (honeypot) y CORS limitado al dominio de la web pública.
  - Campos: nombre de contacto, farmacia, email, teléfono, provincia, número de farmacias, mensaje y aceptación de la política de privacidad.
  - Ciclo de estados: `new → contacted → converted | discarded`, con notas internas.
  - Al llegar una solicitud se avisa por email a la dirección configurada en `DEMO_NOTIFY_EMAIL`.
  - "Convertir" abre el alta de cliente con los datos ya rellenos y enlaza la solicitud con el cliente creado.

## 4. Personas, roles y permisos

### 4.1 Usuarios

- Todas las personas son `users`: Titular, farmacéuticos, técnicos y conductores. **No** hay tablas `technicals` ni `drivers`.
- **Campos:** `tenant_id`, nombre, apellidos, email (único global), DNI, teléfono, dirección, avatar, `active` (bool), `last_login_at`, borrado lógico.
- **Alta:** se envía un enlace de un solo uso para establecer la contraseña. Usa el broker de contraseñas de Laravel `new_users`, con su propia tabla `password_set_tokens`, y caduca a las 72 horas. La recuperación de contraseña usa el broker `users` (`password_reset_tokens`, 60 minutos). Al estar en tablas separadas, un token no sirve para el otro flujo.
- Los emails se guardan en minúsculas y sin espacios.
- **Login:** `POST /api/auth/login` y su respuesta:
  - Si el usuario está inactivo, responde `USER_DISABLED`.
  - Si su cliente está suspendido, responde `TENANT_SUSPENDED`.
  - Si va bien, devuelve el token, el usuario, el cliente, los roles, los permisos efectivos y las farmacias asignadas.
  - Tiene un límite de 5 intentos por minuto por combinación de email e IP.
- **Otras rutas de autenticación:** `/auth/me`, `/auth/logout` (revoca el token actual), `/auth/forgot-password` y `/auth/reset-password`.

### 4.2 Pertenencias

- `pharmacy_user`: el usuario está asignado a una o varias farmacias de su cliente.
- `center_user`: centros asignados al usuario (técnicos).

### 4.3 Roles

- Al crear un cliente se generan los roles base **Titular, Farmacéutico, Técnico y Conductor**. La configuración por defecto está en `config/gesfar/default_roles.php`.
- **Titular:**
  - Tiene la marca `is_protected`, todos los permisos y no se puede editar ni borrar.
  - El sistema impide desactivar o quitar el rol al último Titular activo.
- El resto de roles base se pueden editar. El cliente puede crear, editar y borrar roles propios; no se puede borrar un rol que tenga usuarios asignados.
- **El catálogo de permisos lo define el código** (`config/gesfar/permissions.php`), agrupado por módulo para la interfaz. Se sincroniza con un comando idempotente: `php artisan gesfar:sync-permissions`.

### 4.4 Catálogo de permisos (fase 1)

| Módulo | Permisos |
|---|---|
| Farmacias | `pharmacies.view`, `pharmacies.create`, `pharmacies.update`, `pharmacies.delete`, `pharmacies.access_all` |
| Usuarios | `users.view`, `users.create`, `users.update`, `users.delete` |
| Roles | `roles.manage` |
| Restricciones | `shipments.view_assigned_only`, `centers.view_assigned_only` (ver §4.5) |
| Centros | `centers.view`, `centers.create`, `centers.update`, `centers.delete`, `centers.manage_documents`, `centers.download_report` |
| Albaranes | `shipments.view`, `shipments.create`, `shipments.update`, `shipments.delete`, `shipments.restore`, `shipments.force_delete`, `shipments.publish`, `shipments.depart`, `shipments.deliver`, `shipments.cancel`, `shipments.fail`, `shipments.return`, `shipments.add_photo`, `shipments.add_temperature`, `shipments.download_pdf` |
| Incidencias | `incidents.view`, `incidents.create`, `incidents.update`, `incidents.delete`, `incidents.resolve`, `incidents.comment` |
| Auditoría | `audit.view` |
| Panel | `dashboard.view` |

### 4.5 Visibilidad

Se aplica en el servidor, mediante Policies y scopes de consulta `visibleTo($user)`. Se acumula sobre el filtro por cliente:

- **Con `pharmacies.access_all`:** ve todo lo de su cliente.
- **Sin él:** solo ve las farmacias asignadas y lo que cuelga de ellas: centros atendidos por esas farmacias, albaranes de esas farmacias e incidencias de esos centros.
- **Restricciones adicionales por rol.** Se expresan con permisos para no depender del nombre del rol:
  - `shipments.view_assigned_only`: el **conductor** solo ve los albaranes en los que es `driver_id`.
  - `centers.view_assigned_only`: el **técnico** solo ve sus centros de `center_user` y las incidencias de esos centros.
  - Estos dos permisos de restricción aparecen en la pantalla de roles como "solo asignados".

## 5. Módulos funcionales

### 5.1 Farmacias

- **Campos:** se adaptan los de Activadosis (`pharmacies`):
  - Datos generales: nombre, NIF, número de farmacia, dirección (dirección, ciudad, provincia, CP, país), teléfono, web, IBAN.
  - Titular: nombre, apellidos, colegio profesional, número de colegiado, teléfono, email.
  - Responsables de pedidos 1 y 2, y responsables de robot 1 y 2, cada uno con nombre, teléfono y email.
  - Robot: `has_robot`, `has_robot_space`, `robot_space_area`.
  - `num_technicians`, `num_pharmacists`, `has_spd_experience`, `num_spd_patients`, `current_system`, `pharmacy_systems` (JSON), `has_center_management_experience`.
  - Documentos.
- **Se eliminan** las relaciones fijas de Activadosis `group_id`, `technical_id`, `pharmacist_id` y `user_id`; pasan a `pharmacy_user`.
- **Pestañas:** resumen, centros, usuarios, albaranes y documentos.
- **Borrado:** lógico. No se puede borrar una farmacia con albaranes activos ni la última farmacia del cliente.

### 5.2 Usuarios

- CRUD con rol (uno por usuario en la fase 1), farmacias asignadas, centros asignados (si es técnico), activar o desactivar, documentos privados y reenvío del email de contraseña.
- **Restricciones:**
  - No se puede asignar una farmacia ni un centro de otro cliente (`TenantExists`).
  - Un usuario sin `roles.manage` no puede darse permisos ni roles a sí mismo.
  - No se puede asignar el rol Titular si no se es Titular.

### 5.3 Roles

- Pantalla de listado y edición con una matriz de permisos agrupada por módulo.
- Muestra el número de usuarios por rol.

### 5.4 Centros

- **La ficha completa de Activadosis** (`activadosis_laravel/database/migrations/2023_12_02_011624_create_centers_table.php` y las migraciones posteriores sobre `centers`), **sin** `group_id`, `subgroup_id` ni `zone_id`.
- **Asistente de 7 pasos** con los mismos bloques y campos que Activadosis. Se toman como referencia `activadosis_next/src/views/center/create/steps/Paso1..7*.tsx` y sus esquemas en `create/schemas/paso1..7`:
  1. Datos del centro
  2. Tipología
  3. Organización
  4. Equipo
  5. Atención médica
  6. Farmacia
  7. Procedimientos
- **Cambio en el paso 6 (Farmacia):** los campos de texto libre que describen la oficina de farmacia (`nombre_oficina_farmacia`, `direccion_farmacia`, `ciudad_farmacia`, `zip_farmacia`, `titular_farmacia`) se sustituyen por **seleccionar una o varias farmacias del cliente** (`center_pharmacy`). Se conservan los campos de funcionamiento: periodicidad de solicitud, urgencias, facturación, almacenamiento, distribución, preparación, administración, destrucción, etc.
- **Modelo de columnas:**
  - Se conservan los nombres de columna de Activadosis, que están en español, para facilitar la equivalencia campo a campo.
  - Los campos multivalor pasan a JSON con su cast.
  - La validación vive en un FormRequest por paso. La creación es en un solo paso con el body completo; la edición se puede hacer por pasos.
- **Edición:** el mismo asistente, en modo edición.
- **Pestañas:** resumen, técnicos, farmacias, documentos, incidencias, albaranes e informe PDF (equivalente a `center-report` de Activadosis).
- **Borrado:** lógico. No se puede borrar si tiene albaranes activos.

### 5.5 Albaranes

Se adapta el dominio `Shipment` de Activadosis.

- **Tablas:**
  - `shipments`
  - `shipment_items`
  - `shipment_temperature_logs`
  - `shipment_signatures`
  - `shipment_photos`
  - `shipment_status_history`
  - `shipment_locations`: se crea en la fase 1 para no tener que migrar después, pero solo la usará el móvil en la fase 2.
- **Campos principales:**
  - `uuid`, `code`, `type` (`residencia`, `clinica`, `domicilio`), `status`, `pharmacy_id`, `center_id` (puede ser null si `type = domicilio`), `driver_id` (FK a users), `destination` (JSON).
  - Fechas: `scheduled_at`, `departed_at`, `arrived_at`, `completed_at`.
  - Bultos y otros productos: `num_packages`, `num_containers`, `container_serials`, `has_food_box`, `has_diapers`, `other_products`, `documentation_included`.
  - Neveras: `has_room_cooler`, `room_cooler_serial`, `has_cold_chain_cooler`, `cold_chain_cooler_serial`.
  - `notes`, `created_by`, `updated_by`, borrado lógico.
- **Código:**
  - Formato `ALB-{año}-{0000}`, con secuencia **por cliente y año**.
  - Se genera con una tabla `tenant_sequences` (tenant_id, key, value) y un bloqueo `SELECT … FOR UPDATE`. Así no se repiten números aunque se creen dos albaranes a la vez.
  - Índice único (`tenant_id`, `code`).
- **Máquina de estados** (en un único sitio, `ShipmentStateMachine`):
  - `draft → pending | cancelled`
  - `pending → in_transit | cancelled`
  - `in_transit → delivered | failed | returned`
  - `delivered`, `failed`, `cancelled` y `returned` son estados finales.
  - Una transición no válida devuelve 422 `INVALID_TRANSITION`.
  - Cada transición deja una entrada en `shipment_status_history` (estado anterior, estado nuevo, usuario, fecha y motivo).
- **Reglas al salir (`depart`) y al entregar (`deliver`):**
  - La temperatura de la nevera de ambiente es obligatoria si la hay. La de cadena de frío es obligatoria solo si el albarán lleva esa nevera.
  - Para entregar, también son obligatorios el nombre de quien recibe y la firma (PNG en base64, guardada en S3). El DNI de quien recibe y una foto de prueba de entrega son opcionales.
  - `fail` y `return` exigen un motivo.
- **Edición:**
  - Las líneas y los datos solo se pueden editar si el albarán no está en un estado final.
  - Los registros de temperatura y las fotos se pueden añadir mientras no esté en un estado final.
- **Papelera:** borrado lógico (`shipments.delete`), listado `?trashed=only`, restaurar (`shipments.restore`) y borrado definitivo (`shipments.force_delete`, que elimina también los archivos de S3 y deja una entrada en la auditoría).
- **PDF del albarán** (`shipments.download_pdf`).
- **En la web** se puede recorrer todo el flujo a mano: el conductor u oficina marca la salida y la entrega con la firma en un canvas. La app móvil llega en la fase 2.
- **Filtros del listado:** estado, tipo, farmacia, centro, conductor, rango de fechas y búsqueda por código.

### 5.6 Incidencias

- **Campos:** `center_id`, `created_by`, `incident_date`, `title`, `description` (HTML de Tiptap, **saneado en el servidor** con HTMLPurifier o equivalente), `status` (`open`, `in_progress`, `resolved`), `resolution_notes`, `resolved_at`, `resolved_by`.
- **Menciones:** tabla `incident_mentions`, en lugar del JSON de Activadosis. Solo se puede mencionar a usuarios que puedan ver el centro.
- **Adjuntos:** en la tabla de archivos (§5.7). Las imágenes del editor se suben con un endpoint propio y se sirven firmadas.
- **Comentarios** (`incident_comments`): línea de tiempo con HTML saneado. Su autor los puede editar y borrar durante 15 minutos, o en cualquier momento quien tenga `incidents.update`.
- **Resolver:** con `incidents.resolve`, o si eres el creador. Exige notas de resolución.
- **Notificaciones:** al crear una incidencia, al mencionar a alguien, al comentar y al resolver.

### 5.7 Archivos

- Tabla polimórfica `files`:
  - `tenant_id`, `fileable_type`, `fileable_id`, `category` (por ejemplo `document`, `avatar`, `photo`, `signature`, `attachment`), `disk`, `path`, `original_name`, `mime`, `size`, `uploaded_by`.
  - Sustituye a las columnas JSON `files` y `private_files` de Activadosis.
- **Validación:** tipos permitidos (PDF, imágenes, documentos de ofimática) y tamaño máximo configurable (10 MB por defecto).
- **Descarga:** `GET /files/{id}/url` comprueba la Policy de la entidad dueña del archivo y devuelve una URL firmada.

### 5.8 Notificaciones

- Notificaciones de Laravel por los canales `database` y `mail`. En la fase 2 se añadirá push.
- **Eventos de la fase 1:**
  - Asignación de un albarán al conductor.
  - Cambios de estado de un albarán (a quien lo creó).
  - Incidencia creada (a los usuarios con acceso al centro y `incidents.view`), mención, comentario y resolución.
  - Email de establecer contraseña y de recuperarla.
- **Endpoints:** listado paginado, contador de no leídas, marcar como leída, marcar todas y borrar.
- **Web:** campana con el contador, que se actualiza cada 30 segundos mediante TanStack Query.

### 5.9 Panel de inicio

`GET /dashboard`, filtrado según lo que ve el usuario:
- Albaranes por estado (hoy y en la semana).
- Albaranes en ruta.
- Incidencias abiertas y en curso.
- Número de centros, farmacias y usuarios activos.
- Selector de farmacia si el usuario tiene más de una.

### 5.10 Auditoría

- `spatie/laravel-activitylog` con `tenant_id` en `activity_log`.
- **Qué se registra:** creación, cambio y borrado de farmacias, usuarios, roles, centros, albaranes e incidencias; transiciones de albaranes; cambios de permisos; logins.
- No se registran contraseñas, tokens ni firmas.
- **Pantalla "Auditoría"** (`audit.view`, por defecto solo Titular): filtros por usuario, entidad y fechas.

### 5.11 Perfil

- Ver y editar los datos propios y el avatar.
- Cambiar la contraseña (pide la actual). Al cambiarla se revocan el resto de tokens.

## 6. Contrato de la API

- **Prefijo:** `/api`. Recursos REST con nombres en inglés y en plural (`/pharmacies`, `/centers/{id}`). Las acciones de dominio van como subrutas `POST`, por ejemplo `/shipments/{id}/deliver`.
  - Se elimina el estilo de Activadosis (`/all`, `/{id}/edit`, `/{id}/delete`).
- **Respuesta correcta:** `{ "data": … }`. Los listados paginados añaden `{ "meta": { "current_page", "per_page", "total", "last_page" } }`.
- **Error:** `{ "message": "texto legible en español", "code": "CODIGO_ESTABLE", "errors": { "campo": ["…"] } }`.
  - El campo `errors` solo aparece en los 422 de validación.
  - Códigos: `UNAUTHENTICATED`, `FORBIDDEN`, `NOT_FOUND`, `VALIDATION_FAILED`, `INVALID_TRANSITION`, `TENANT_SUSPENDED`, `USER_DISABLED`, `INVALID_CREDENTIALS`, `LAST_OWNER`, `RESOURCE_IN_USE`, `TOO_MANY_REQUESTS`.
  - Se implementa en el manejador de excepciones (`bootstrap/app.php`).
- **Listados:** `?page=`, `?per_page=` (máximo 100), `?sort=campo` o `?sort=-campo`, `?search=` y `?filter[campo]=`.
- **Fechas** en ISO 8601 UTC. La web las muestra en `Europe/Madrid`.
- Los IDs son enteros autoincrementales. El albarán expone además `uuid` y `code`.

## 7. Seguridad (requisitos que se comprueban)

- Toda la autorización ocurre en el servidor (Policies). Ningún endpoint de cliente queda sin Policy; lo comprueba una prueba que recorre las rutas.
- Todos los endpoints de modificación y de lectura de datos de cliente pasan por la batería de aislamiento (§3.2.8).
- El HTML enriquecido se sanea en el servidor.
- Límites de peticiones: login, recuperar contraseña, demo y subida de archivos.
- CORS limitado a los dominios de la web (`CORS_ALLOWED_ORIGINS`).
- En producción, `APP_DEBUG=false` y cabeceras de seguridad en la web (CSP básica, HSTS).
- **No hay credenciales en los seeders.** El Super-administrador inicial se crea con `php artisan gesfar:create-superadmin`, que pide los datos de forma interactiva o los lee de variables de entorno.
- Cumplimiento de RGPD: datos en la UE (Dokploy en un servidor de la UE y S3 en una región de la UE; Vercel solo sirve la interfaz) y auditoría de accesos y cambios. Un registro de consentimientos o la exportación de datos de un usuario quedan para fases posteriores.

## 8. Pruebas

- **API (Pest):**
  - Pruebas de cada endpoint: un caso correcto, validación (422), sin permiso (403), sin login (401) y aislamiento (404 entre clientes).
  - Pruebas unitarias de `ShipmentStateMachine`, de la secuencia de códigos y de `BelongsToTenant` (incluido el fallo cerrado sin contexto).
  - Factories para todos los modelos. Un helper `actingAsTenantUser($perms)` crea un cliente con un usuario y los permisos indicados.
- **Web (Vitest):** utilidades, hooks con lógica (permisos, formateo, mapeo de errores) y esquemas Zod de los pasos del asistente.
- **Extremo a extremo (Playwright, hito 6):** login; crear un centro con el asistente; crear un albarán, publicarlo, marcar la salida y entregarlo con firma; crear una incidencia y resolverla.

## 9. Despliegue

- **API en Dokploy:**
  - Imagen de producción multi-stage (FrankenPHP u Nginx con PHP-FPM, sin `artisan serve`) y servicios `queue` y `scheduler` a partir de la misma imagen.
  - Las migraciones se ejecutan como paso de despliegue, no en el CMD del contenedor.
  - MySQL 8 gestionado en Dokploy, con copias de seguridad diarias a S3.
- **Web en Vercel:** el directorio raíz es `web/`. Variables: `NEXT_PUBLIC_API_URL`, `NEXTAUTH_URL` y `NEXTAUTH_SECRET`.
- **Entornos:** `develop` → staging y `main` → producción.
- **Archivos:** almacenamiento compatible con S3 en la UE. El proveedor concreto se decide en el hito 6; el código solo depende de la interfaz S3.
- Variables documentadas en `api/.env.example` y `web/.env.example`.

## 10. Orden de construcción (hitos)

Cada hito tiene su propio plan de implementación y termina con algo funcionando y probado.

1. **Cimientos:**
   - Monorepo, CI, esqueleto de `api/` y `web/`.
   - Login con Sanctum, `BelongsToTenant`, `TenantContext` y los middlewares.
   - Formato de errores, Spatie teams y el catálogo de permisos.
   - Plataforma: clientes, alta de cliente con Titular, solicitudes de demo y comando de creación del Super-administrador.
   - Estructura de la web: tema, layout, menú filtrado por permisos, login, establecer y recuperar contraseña.
2. Farmacias, usuarios, roles y permisos, perfil, y archivos (tabla `files` y URLs firmadas).
3. Centros: asistente de 7 pasos, ficha, pestañas e informe PDF.
4. Albaranes: CRUD, máquina de estados, temperaturas, firma, fotos, historial, papelera y PDF.
5. Incidencias, notificaciones, panel de inicio y auditoría.
6. Pruebas de extremo a extremo, revisión de seguridad, imagen Docker de producción, despliegue a staging y producción, y copias de seguridad.

## 11. Decisiones registradas

| Decisión | Alternativa descartada | Motivo |
|---|---|---|
| Base de datos compartida con `tenant_id` | Una base de datos por cliente (inmo/Stancl) | Muchos clientes pequeños; menos coste operativo |
| El cliente sale del usuario autenticado | Ruta `/{tenant}` o subdominio | No se puede manipular; el email es único |
| Sanctum | JWT | Tokens revocables y sin renovación |
| TanStack Query | Redux | Menos código; los datos son estado del servidor |
| MUI 7 con diseño propio | Materialize | Licencia SaaS e identidad propia |
| Técnico y conductor como usuarios con rol | Tablas `technicals` y `drivers` | Un solo modelo de persona y de permisos |
| Sin capa de repositorios | Repositorios como en Activadosis | Duplicaba Eloquent y estaba a medias |
| Monorepo | Repositorios separados | Cambios atómicos entre API y web, y una sola CI |
