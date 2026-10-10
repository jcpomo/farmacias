# Gesfar — Hito 5: albaranes

> Amplía la especificación de fase 1 (`2026-10-06-gesfar-fase1-design.md`, §5.5) y las de los hitos 3 y 4. Donde este documento concreta o cambia algo, manda este documento. El inventario del dominio de Activadosis (tablas, flujos y errores que no se portan) se resume en §7.

## 1. Objetivo

El cliente registra y sigue los albaranes de reparto de sus farmacias a sus centros:
- alta y edición con líneas de medicación libres, carga y neveras;
- flujo completo de estados desde la web (publicar, salida, entrega con firma, fallida, devolución, cancelar), con historial;
- temperaturas con aviso visual fuera de rango y fotos;
- conductores asignados que solo ven lo suyo;
- PDF del albarán, papelera con restauración;
- pestaña «Albaranes» en las fichas de farmacia y centro.

Todo respeta el aislamiento entre clientes y la visibilidad por farmacias.

**Fuera de este hito:**
- **Domicilio:** el tipo `domicilio` (y la columna `destination`) existe en la base de datos, pero la API lo rechaza al crear y la web no lo ofrece. Necesita su propio diseño de tratamiento de datos de pacientes.
- **Hito 6:** notificaciones dentro de la aplicación y los demás avisos (salida, entrega, devolución, temperatura fuera de rango), panel con contadores y auditoría (incluido el borrado definitivo).
- **Fase 2:** app móvil, GPS y ruta (`shipment_locations` se crea vacía).

## 2. Decisiones de este hito

| Tema | Decisión |
|---|---|
| Destinos | Solo centros de Gesfar. `residencia` y `clinica` llevan siempre `center_id` (una clínica se da de alta como centro). `domicilio` queda reservado (§1). |
| Centro del albarán | Debe estar atendido por la farmacia del albarán (`center_pharmacy`) y ser visible para quien edita. |
| Visibilidad del conductor (`shipments.view_assigned_only`) | Ve los albaranes en los que es `driver_id` **y** cuya farmacia ve (cualquiera con `pharmacies.access_all`), **excepto los borradores**. La restricción se suma a la visibilidad por farmacias. El Titular nunca está restringido. |
| Conductor asignable | Usuario activo del cliente, cuyo rol tiene `shipments.deliver` y que ve la farmacia del albarán. Además debe ser visible para quien asigna (`User::visibleTo`); sin `users.view`, quien asigna solo puede asignarse a sí mismo. |
| Conductor obligatorio | Opcional en borrador; obligatorio para publicar. Se puede cambiar en borrador y en pendiente. |
| Avisos | Solo un email en cola al conductor cuando se publica un albarán asignado a él o se le reasigna uno pendiente. |
| Temperaturas | Rangos configurables en `config/gesfar/shipments.php`: ambiente 15–25 °C, cadena de frío 2–8 °C. `is_out_of_range` se calcula en el servidor al guardar y no cambia si luego cambia el rango. Fuera de rango se marca en rojo en la ficha y el PDF. |
| Plan | Los albaranes no cuentan para el plan. |
| Borrado | A la papelera solo van borradores y albaranes en estado final; los pendientes y en ruta se cancelan o se cierran antes. |
| Centros, farmacias y conductores en uso | No se borra un centro ni una farmacia con albaranes activos (borrador, pendiente o en ruta), ni se borra o desactiva un usuario que es conductor de albaranes pendientes o en ruta: 409 `RESOURCE_IN_USE`. Al borrar un usuario, sus borradores quedan sin conductor. |
| Firma y fotos | En la tabla `files` del albarán (`HasFiles`, categorías `signature` y `photo`). La descarga va por URL firmada y `FilePolicy` delega en `ShipmentPolicy`. La tabla `shipment_photos` de fase 1 no se crea. Las fotos no se borran (son prueba); solo desaparecen con el borrado definitivo. |
| Permisos | Los de `shipments.*` ya existentes. `shipments.update` cubre editar; `shipments.delete`, la papelera; `shipments.restore` y `shipments.force_delete`, lo suyo. |

## 3. API

Rutas de cliente en el grupo `tenant` con su Policy (`ShipmentPolicy`). Respuestas `{data}`, listados `{data, meta}` y errores `{message, code, errors?}`.

### 3.1 Modelo

Todas las tablas llevan `tenant_id` y el trait `BelongsToTenant` (también las hijas).

- **`shipments`** (borrado lógico): `uuid`, `code`, `type` (`residencia`, `clinica`, `domicilio`), `status` (`draft`, `pending`, `in_transit`, `delivered`, `failed`, `cancelled`, `returned`), `pharmacy_id` (FK restrict), `center_id` (FK restrict, nullable solo para `domicilio`), `driver_id` (FK users, nullable), `destination` (JSON, nullable, sin uso), `scheduled_at`, `departed_at`, `arrived_at`, `completed_at`, `num_packages`, `num_containers`, `container_serials`, `has_food_box`, `has_diapers`, `other_products`, `documentation_included`, `has_room_cooler`, `room_cooler_serial`, `has_cold_chain_cooler`, `cold_chain_cooler_serial`, `notes`, `created_by`, `updated_by`. Índice único (`tenant_id`, `code`) e índices por `status`, `pharmacy_id`, `center_id`, `driver_id` y `scheduled_at`.
- **`shipment_items`**: `shipment_id` (cascade), `position`, `name`, `national_code`, `quantity` (≥ 1), `batch`, `expiry_date`, `requires_cold_chain`, `is_returned`, `return_reason`, `notes`.
- **`shipment_temperature_logs`**: `shipment_id`, `cooler_type` (`room`, `cold_chain`), `temp_celsius` (decimal 5,2), `recorded_at`, `is_out_of_range`, `source` (`manual`; `sensor` reservado), `recorded_by`, `notes`.
- **`shipment_signatures`**: `shipment_id`, `type` (`delivery`), `signer_name`, `signer_id_document`, `signed_at`, `file_id` (la imagen en `files`).
- **`shipment_status_history`**: `shipment_id`, `from_status` (null en la creación), `to_status`, `changed_by`, `reason`, `changed_at`.
- **`shipment_locations`**: `shipment_id`, `lat`, `lng`, `accuracy`, `speed`, `recorded_at`. Sin uso en la fase 1.
- **`tenant_sequences`**: `tenant_id`, `key`, `value`, único (`tenant_id`, `key`). `TenantSequence::next($key)` incrementa con `lockForUpdate` dentro de la transacción. El código es `ALB-{año}-{0000}` con la clave `shipments.{año}` (el año en `display_timezone`); a partir de 9999 crece a 5 cifras.

### 3.2 Estados (`ShipmentStateMachine`)

Único sitio que conoce las transiciones; cada acción la llama, y la acción bloquea la fila (`lockForUpdate`) y revalida el estado dentro de la transacción.

| Acción | Endpoint | De → a | Permiso | Datos | Efectos |
|---|---|---|---|---|---|
| Publicar | `POST /shipments/{id}/publish` | `draft → pending` | `shipments.publish` | — | Exige conductor asignable (422 en `driver_id`). Email al conductor. |
| Salida | `POST /shipments/{id}/depart` | `pending → in_transit` | `shipments.depart` | `occurred_at?`, `room_temp` si `has_room_cooler`, `cold_chain_temp` si `has_cold_chain_cooler` | `departed_at`; registros de temperatura. |
| Entrega | `POST /shipments/{id}/deliver` | `in_transit → delivered` | `shipments.deliver` | `occurred_at?`, `signer_name`, `signer_id_document?`, `signature` (PNG base64), temperaturas como en la salida, `photo?` (multipart) | `arrived_at` y `completed_at`; firma; temperaturas; foto. |
| Fallida | `POST /shipments/{id}/fail` | `in_transit → failed` | `shipments.fail` | `reason` (≤ 500) | `completed_at`. |
| Devolución | `POST /shipments/{id}/return` | `in_transit → returned` | `shipments.return` | `reason` (≤ 500), `returned_item_ids?` (líneas de este albarán) | Marca las líneas con `is_returned` y el motivo; `completed_at`. |
| Cancelar | `POST /shipments/{id}/cancel` | `draft`/`pending → cancelled` | `shipments.cancel` | `reason?` (≤ 500) | `completed_at`. |

- Una transición no permitida desde el estado actual: 422 `INVALID_TRANSITION`.
- `delivered`, `failed`, `cancelled` y `returned` son finales.
- Cada transición (y la creación, `null → draft`) deja una fila en el historial con usuario, motivo y fecha.
- `occurred_at` (opcional, por defecto ahora) permite registrar después lo que pasó antes: no puede ser futuro (margen de 5 minutos) ni anterior al hito previo (`departed_at` para la entrega).
- **Firma:** cadena `data:image/png;base64,...`; se comprueba que decodifica, que empieza por la firma PNG y que pesa ≤ 1 MB. Se guarda como `files` (`signature`).
- **Foto de entrega y fotos sueltas:** imagen (`mimetypes:image/jpeg,image/png,image/webp`), ≤ 10 MB. Máximo 20 fotos por albarán (422).

### 3.3 Albaranes (`/shipments`)

- `GET /shipments`: paginado. Filtros `filter[status]`, `filter[type]`, `filter[pharmacy_id]`, `filter[center_id]`, `filter[driver_id]`, `filter[date_from]`, `filter[date_to]` (sobre `scheduled_at`, días en `display_timezone`), `filter[trashed]=only` (con `shipments.delete`, si no 403). Búsqueda por código. Orden: `code`, `scheduled_at`, `status`, `created_at` (por defecto `-created_at`). Cada fila trae farmacia, centro, conductor y número de líneas.
- `GET /shipments/driver-candidates?pharmacy_id=`: candidatos a conductor según §2 (`shipments.create` o `shipments.update`).
- `POST /shipments` (`shipments.create`): crea en borrador. Con `publish: true` publica en la misma transacción (dos filas de historial; el email sale tras confirmar).
- `GET /shipments/{id}`: ficha con líneas, temperaturas, firma, fotos, historial, rangos de temperatura (`temperature_ranges`) y las acciones que puede hacer quien consulta (`abilities`: `update`, `publish`, `depart`, …, según estado y permisos).
- `PUT /shipments/{id}` (`shipments.update`): solo en `draft` y `pending` (si no, 422 `INVALID_TRANSITION`). `items` sustituye la lista entera (con `id` actualiza, sin `id` crea, lo que falta se borra; los `id` deben ser de este albarán). Cambiar de conductor en `pending` exige que sea asignable y le envía el email. En `pending` no se puede dejar sin conductor. `publish: true` también vale en un borrador.
- `DELETE /shipments/{id}` (`shipments.delete`): papelera, solo en `draft` o estado final (si no, 409 `RESOURCE_IN_USE`).
- `POST /shipments/{id}/restore` (`shipments.restore`) y `DELETE /shipments/{id}/force` (`shipments.force_delete`, borra también firma y fotos del disco tras confirmar).
- `POST /shipments/{id}/temperature-logs` (`shipments.add_temperature`): `cooler_type`, `temp_celsius` (−30 a 60), `recorded_at?`, `notes?`. Solo en estados no finales y para una nevera que lleve el albarán (422).
- `POST /shipments/{id}/photos` (`shipments.add_photo`): solo en estados no finales.
- `GET /shipments/{id}/pdf` (`shipments.download_pdf`): `Albaran_{code}.pdf`.

**Validación del cuerpo (alta y edición):** `type` en `residencia|clinica`; `pharmacy_id` (`TenantExists` + `VisibleTo`); `center_id` (`TenantExists`, visible y atendido por la farmacia); `driver_id?` (asignable, §2); `scheduled_at?`; contadores enteros 0–999; series y textos con su longitud; `room_cooler_serial` y `cold_chain_cooler_serial` solo si la nevera está marcada (si no, se guardan `null`); `items` de 0 a 200 líneas, `name` obligatorio (≤ 255), `quantity` 1–99999, `national_code` ≤ 20, `batch` ≤ 100, `expiry_date?` fecha. Los 422 de líneas van como `items.N.campo`.

### 3.4 Visibilidad y Policy

- `Shipment::visibleTo($user)` / `isVisibleTo($user)`: sin `pharmacies.access_all`, albaranes de las farmacias visibles; con `shipments.view_assigned_only` (salvo el Titular), además `driver_id = user` y `status <> draft`. Incluye los de la papelera solo en `filter[trashed]=only`.
- `ShipmentPolicy`: 404 si no es visible, 403 si falta el permiso. Las acciones no comprueban quién es el conductor: cualquiera con el permiso que vea el albarán puede hacerlas (la oficina registra en nombre del conductor).

### 3.5 Email al conductor

`ShipmentAssignedMail` (notificación en cola, `ShouldBeEncrypted`, `afterCommit`, middleware `SetTenantContext`, Markdown con `withSecuredEncoding`). Asunto «Nuevo albarán asignado: {code}». Lleva código, farmacia, centro, fecha programada y botón «Ver albarán» a `{FRONT_URL}/albaranes/{id}`. Sale al publicar con conductor y al cambiar de conductor un albarán pendiente. Si el conductor no cambia, no se reenvía.

### 3.6 PDF

`ShipmentReport` con dompdf y la vista `resources/views/reports/shipment.blade.php`, A4. Secciones: cabecera (cliente, código, estado y tipo con su etiqueta en español, generado en `display_timezone`), origen y conductor, destino (centro y dirección), tiempos, carga, líneas (con devueltas marcadas), neveras y temperaturas (fuera de rango en rojo con el rango), firma de entrega (imagen, nombre, DNI, fecha), motivo de cancelación, fallo o devolución, y observaciones. Sin fotos ni historial completo.

### 3.7 Purga y cambios en lo existente

- `ShipmentsPurger` (antes de `CentersPurger`, porque las FK a centros y farmacias son restrict): borra las tablas hijas, `shipments` (con borrados), `tenant_sequences` y registra los ficheros para `TenantFilesPurger`. Pasa `PurgeTenantsTest`.
- `CenterService::delete` y `PharmacyService::delete`: 409 `RESOURCE_IN_USE` con albaranes activos: «Este centro tiene N albaranes sin cerrar.» / «Esta farmacia tiene N albaranes sin cerrar.»
- `UserService` (borrar y desactivar): 409 `RESOURCE_IN_USE` si es conductor de albaranes pendientes o en ruta: «Es el conductor de N albaranes pendientes o en ruta. Reasígnalos antes.» Al borrar, sus borradores quedan con `driver_id = null`.
- `RouteAuditTest` cubre las rutas nuevas.

### 3.8 Códigos de error

Sin códigos nuevos. Se reutilizan `INVALID_TRANSITION`, `RESOURCE_IN_USE`, `VALIDATION_FAILED`, `FORBIDDEN` y `NOT_FOUND`.

## 4. Web (`src/features/shipments/`)

- **Menú:** «Albaranes» (`shipments.view`) tras «Centros».
- **Listado `/albaranes`:** `useServerList` + `DataTable`. Columnas: Código (`LinkCell`), Estado (chip con color), Tipo, Centro, Farmacia, Conductor, Programado, Líneas. Búsqueda por código; filtros Estado, Tipo, Farmacia, Centro, Conductor y rango de fechas (Desde/Hasta). Con `shipments.delete`, interruptor «Ver eliminados» con «Restaurar» (`shipments.restore`) y «Eliminar definitivamente» (`shipments.force_delete`, confirmación escribiendo el código). Botón «Nuevo albarán» (`shipments.create`).
- **Pestañas «Albaranes»** en las fichas de farmacia y centro: el mismo listado con el filtro fijo, sin ese filtro visible.
- **Formulario** `/albaranes/nuevo` y `/albaranes/[id]/editar` (una página por secciones): Destino (tipo Residencia/Clínica, farmacia preseleccionada si solo hay una, centro filtrado por la farmacia), Programación (fecha y hora con `input type="datetime-local"`, conductor desde `driver-candidates`), Carga (contadores, series, interruptores y neveras con su número de serie si están marcadas), Líneas (editor de filas con añadir y quitar; empieza con una fila vacía en el alta; las filas vacías se descartan) y Notas. Botones «Guardar borrador» y «Guardar y publicar» (este exige conductor en el cliente). En pendiente, «Guardar cambios». Aviso de cambios sin guardar. Los 422 se pintan con `applyFieldErrors`, también en las líneas (`items.N.campo`).
- **Ficha `/albaranes/[id]`:**
  - Cabecera: código, chip de estado, tipo, farmacia → centro, conductor, programado; botones según `abilities`: Publicar, Registrar salida, Entregar, Marcar fallida, Devolución, Cancelar, Editar, PDF y Eliminar.
  - Línea de tiempo de hitos (Creado → Publicado → En ruta → Entregado, o el final que corresponda).
  - Pestañas (`TabPanel`): **Resumen** (destino, conductor, tiempos, carga, neveras y notas), **Líneas** (tabla; las devueltas con su motivo), **Temperaturas** (tabla con las fuera de rango en rojo y el rango; «Añadir lectura»), **Fotos** (galería con URL firmada; «Subir foto»), **Entrega** (firma, quién recibe, DNI y fecha; solo si hay firma) e **Historial**.
- **Diálogos:** Salida (temperaturas de las neveras que lleva, fecha y hora opcional), Entrega (nombre, DNI, temperaturas, firma, foto opcional, fecha y hora opcional), Fallida (motivo), Devolución (motivo y líneas devueltas), Cancelar (motivo opcional). Los 422 se pintan en el diálogo; tras la acción se refresca la ficha y el listado.
- **Firma:** `SignaturePad` sobre la librería `signature_pad`, de ancho adaptable y usable con el dedo; botón «Borrar»; `aria-invalid` cuando falta; se envía como PNG en base64.
- **PDF:** `blob` con `useApi()` y `saveBlob()`.
- **Integraciones:** el 409 al borrar un centro, una farmacia o un usuario (o desactivarlo) muestra el mensaje de la API.
- **Textos:** todos en `es.ts`, con las etiquetas de estado y tipo.

## 5. Pruebas

- **API:**
  - aislamiento (`assertTenantIsolation`) en albaranes, acciones, temperaturas, fotos, PDF, archivos y `driver-candidates`;
  - visibilidad: farmacéutico de A no ve albaranes de la farmacia B; conductor ve solo los suyos de sus farmacias y no los borradores; Titular ve todo;
  - validación: centro no atendido por la farmacia, farmacia o centro no visibles, conductor no asignable (inactivo, sin `shipments.deliver`, sin la farmacia, no visible), `domicilio` rechazado, líneas con errores por índice, `items` con `id` de otro albarán;
  - estados: cada transición válida y cada una no válida (422), datos obligatorios de cada acción, temperaturas según neveras, `occurred_at` futuro o anterior a la salida, firma no PNG o demasiado grande, historial;
  - código: secuencia por cliente y año, sin huecos ni repetidos con dos altas seguidas, reinicio de año;
  - edición solo en borrador y pendiente; sustitución de líneas; reasignación con email; sin email si no cambia el conductor;
  - papelera: borrar pendiente (409), listar sin permiso (403), restaurar, borrado definitivo con archivos;
  - borrar centro, farmacia o usuario en uso (409) y no en uso; desactivar conductor en uso (409);
  - temperaturas: fuera de rango calculado en el servidor, nevera no llevada (422), estado final (422);
  - PDF (cabecera y contenido de la vista), email (contenido y destinatario), purgador y auditoría de rutas.
- **Web:** esquemas (alta, líneas, diálogos), formulario (centros por farmacia, candidatos, publicar sin conductor), listado y filtros, ficha según `abilities` y permisos, diálogos con sus 422, `SignaturePad` (vacío, borrar), pestañas de farmacia y centro. Al final, prueba en el navegador del flujo completo: alta, publicar, salida con temperatura fuera de rango, entrega con firma, PDF, conductor restringido y papelera.

## 6. Planes

- **5A, API:** secuencias y modelo; visibilidad y Policy; alta, edición y listado; máquina de estados y acciones; temperaturas, firma y fotos; email; PDF; papelera, purga y reglas de borrado en centros, farmacias y usuarios.
- **5B, web:** tipos, esquemas y API; listado y pestañas; formulario; ficha; diálogos y firma; integraciones.

Los dos planes van en la rama `feature/hito5-albaranes` y se fusionan juntos.

## 7. Qué se toma de Activadosis y qué no

Se toma el dominio: tablas, estados, datos de cada acción, rangos de temperatura, contenido del PDF y del email al conductor, y la forma del formulario y la ficha. No se portan:
- código del albarán no atómico (aquí `tenant_sequences` con bloqueo);
- listado sin paginar con filtros en el cliente;
- `exists:` sin scope de cliente, conductor sin validar y centro sin comprobar contra la farmacia;
- 403 para registros no visibles (aquí 404);
- temperaturas y fotos admitidas en cualquier estado;
- firma en base64 dentro de la base de datos sin validar (aquí PNG validado en `files`);
- notificaciones síncronas dentro de la transacción (aquí en cola tras confirmar);
- `completed_at` vacío en fallida, devolución y cancelación;
- líneas editables solo desde la ficha (aquí en el formulario);
- rangos de temperatura repetidos en cuatro sitios (aquí en configuración, expuestos en la ficha);
- nombres de rol fijos en el código.
