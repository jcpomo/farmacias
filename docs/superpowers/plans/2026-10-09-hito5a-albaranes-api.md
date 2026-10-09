# Hito 5A: Plan de implementación de albaranes en la API

> **Para agentes que ejecuten este plan:** usad obligatoriamente la sub-skill superpowers:subagent-driven-development (recomendada) o superpowers:executing-plans para ir tarea por tarea. Los pasos usan casillas (`- [ ]`) para el seguimiento.

**Objetivo:** que la API de Gesfar permita al cliente registrar y seguir los albaranes de reparto de sus farmacias a sus centros:
- alta y edición con líneas de medicación, carga y neveras;
- flujo completo de estados (publicar, salida, entrega con firma, fallida, devolución, cancelar) con historial;
- temperaturas con fuera de rango calculado en el servidor, fotos y firma en `files`;
- conductores asignados que solo ven lo suyo, con email al asignarlos;
- PDF del albarán, papelera con restauración y borrado definitivo, purga y reglas de borrado en centros, farmacias y usuarios.

Todo respeta el aislamiento entre clientes y la visibilidad por farmacias. La web (5B) se planifica aparte contra el contrato JSON común.

**Arquitectura:**
- Patrón del proyecto: Controller fino → FormRequest → Policy → Service → Model → Resource. Toda ruta de cliente lleva `->can(...)` sobre `ShipmentPolicy` (404 si no se ve, 403 si falta el permiso).
- `App\Support\Shipments\ShipmentStateMachine` es el único sitio que conoce las transiciones. `ShipmentWorkflow` ejecuta cada acción: `DB::transaction`, re-lectura de la fila con `lockForUpdate`, revalidación del estado y fila en `shipment_status_history`. `ShipmentAbilities` calcula las `abilities` de la ficha con la misma máquina.
- Las operaciones que asignan conductor o reviven un albarán (alta, edición, publicar, restaurar) bloquean antes el cliente con `TenantLock`. Borrar centros, farmacias y usuarios (o desactivarlos) también lo bloquea: así, las comprobaciones de «albaranes sin cerrar» (409 `RESOURCE_IN_USE`) no compiten con un alta o una publicación simultánea.
- El código `ALB-{año}-{0000}` sale de `TenantSequence::next("shipments.{año}")` dentro de la transacción del alta: sin huecos ni repetidos.
- Firma (PNG en base64 validado) y fotos se guardan en `files` (categorías `signature` y `photo`) con `FileStorage`; `FilePolicy` delega en `ShipmentPolicy` y nunca deja borrarlas por `/files`.

**Stack técnico:** Laravel 12, PHP 8.4, Sanctum, Spatie Permission (teams), barryvdh/laravel-dompdf, Pest, Pint y Larastan nivel 6.

**Especificación:** `docs/superpowers/specs/2026-10-09-gesfar-hito5-albaranes-design.md` (§1, §2, §3, la parte de API de §5, §6 «5A» y §7). Contrato JSON común con 5B: `hito5-api-contract.md` (copiado en la sección «Contrato de la API para el plan 5B» de este plan).

## Desviaciones del contrato

Ninguna en las formas JSON, rutas, cuerpos ni códigos. Añadidos compatibles que la web puede mostrar con el `message` de la API:
- `POST /shipments/{id}/restore` de un **borrador** cuya farmacia o centro está en la papelera: 422 `VALIDATION_FAILED` sin `errors`, «La farmacia o el centro de este borrador se han eliminado. Restáuralos antes de recuperarlo.».
- `DELETE /shipments/{id}/force` de un albarán que no está en la papelera: 409 `RESOURCE_IN_USE`, «Envía el albarán a la papelera antes de eliminarlo definitivamente.».
- `GET /shipments/{id}` y `GET /shipments/{id}/pdf` también responden con un albarán de la papelera (la ficha trae `deleted_at` y todas las `abilities` a `false` salvo `download_pdf`, como dice el contrato). Las acciones sobre un albarán de la papelera responden 404.
- `driver.email` no va en la ficha sin `users.view` (el contrato admite «la clave no va»).

## Restricciones globales

- Se mantienen todas las reglas de CLAUDE.md:
  - `declare(strict_types=1)` en todos los archivos PHP nuevos;
  - `tenant_id` nunca en `$fillable`; todas las tablas nuevas llevan `tenant_id` y su modelo `BelongsToTenant` (también las hijas y `tenant_sequences`);
  - nada de `insert()`/`upsert()` masivos en modelos de cliente;
  - errores con `ApiException`; respuestas `{data}`, listados `ApiResponse::paginated()`;
  - listados con `ListQuery` (`stringParam`, `filter`, `like`, `applySort`), filtros comprobados con `!== null`;
  - ids de cliente en FormRequest con `new TenantExists(Modelo::class)` (y `VisibleTo` cuando debe ser visible);
  - pruebas de aislamiento con `assertTenantIsolation` en cada endpoint nuevo;
  - commits convencionales en español con el trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Todas las rutas nuevas van dentro de `Route::middleware(['auth:sanctum', 'tenant'])` y llevan `->can(...)`. No hay rutas públicas nuevas.
- **Sin permisos nuevos ni códigos de error nuevos** (spec §2 y §3.8): `shipments.*` ya existen; se reutilizan `INVALID_TRANSITION`, `RESOURCE_IN_USE`, `VALIDATION_FAILED`, `FORBIDDEN` y `NOT_FOUND`.
- Valores literales de la especificación:
  - tipos `residencia`, `clinica`, `domicilio` (este último se rechaza al crear y editar);
  - estados `draft`, `pending`, `in_transit`, `delivered`, `failed`, `cancelled`, `returned`; finales `delivered`, `failed`, `cancelled`, `returned`;
  - código `ALB-{año}-{0000}`, clave `shipments.{año}`, año en `display_timezone`; a partir de 9999 crece a 5 cifras;
  - rangos: ambiente 15–25 °C, cadena de frío 2–8 °C, en `config/gesfar/shipments.php`;
  - `temp_celsius` −30 a 60, decimal(5,2); `reason` ≤ 500;
  - `occurred_at` no puede ser futuro (margen de 5 minutos) ni anterior a `departed_at` en la entrega;
  - firma `data:image/png;base64,...`, que decodifica, empieza por la firma PNG y pesa ≤ 1 MB;
  - fotos `mimetypes:image/jpeg,image/png,image/webp`, ≤ 10 MB, máximo 20 por albarán;
  - cuerpo: contadores enteros 0–999, `items` de 0 a 200 líneas, `name` obligatorio (≤ 255), `quantity` 1–99999, `national_code` ≤ 20, `batch` ≤ 100, `expiry_date?` fecha;
  - asunto del email «Nuevo albarán asignado: {code}», botón «Ver albarán» a `{FRONT_URL}/albaranes/{id}`;
  - PDF `Albaran_{code}.pdf`, A4, vista `resources/views/reports/shipment.blade.php`;
  - mensajes 409: «Este centro tiene N albaranes sin cerrar.», «Esta farmacia tiene N albaranes sin cerrar.», «Es el conductor de N albaranes pendientes o en ruta. Reasígnalos antes.» (con N = 1, en singular: ver «Decisiones»).
- Fechas: la API guarda y devuelve UTC (`toIso8601String()`); las fechas recibidas con desfase (`+02:00`) se convierten a UTC **antes** de guardarlas (Eloquent no lo hace: guardaría la hora local). El PDF y el email muestran `display_timezone`.
- Un `DELETE` correcto responde **204 sin cuerpo**; un alta, 201 con `{data}`; cada acción, 200 con la ficha.
- Pest no admite dos funciones globales con el mismo nombre: cada archivo de prueba nuevo usa helpers con nombres propios. Solo se comparten los de `tests/Pest.php` y `tests/Support/*`.
- Las pruebas nuevas van en `api/tests/Feature/Shipments/`. Todos los comandos se ejecutan desde `api/`, salvo que se indique otra cosa.

## Review Focus

1. **Fechas con desfase horario.** `scheduled_at`, `occurred_at` y `recorded_at` llegan como `2026-10-20T10:00:00+02:00`; deben guardarse como 08:00 UTC (no 10:00) y la ficha devolver `…T08:00:00+00:00`. `filter[date_from]/[date_to]` cuentan el día en Madrid: un albarán a las 23:30 UTC del 9 es del día 10. Lo prueban las tareas 5 (alta), 6 (filtro en el borde de medianoche) y 7 (`occurred_at`).
2. **Cambio de año y números no reutilizados.** Un alta a las 23:30 UTC del 31/12 (00:30 del 1/1 en Madrid) abre la serie del año nuevo (`ALB-2027-0001`); un alta que falla no consume número; tras borrar definitivamente un albarán, el siguiente no reutiliza su número. Lo prueban las tareas 1, 5 y 11.
3. **Conductor que deja de ser asignable entre el borrador y la publicación** (desactivado, rol sin `shipments.deliver` o sin la farmacia): publicar responde 422 en `driver_id`. Cambiar la farmacia de un pendiente a una que su conductor no ve, también. Lo prueban las tareas 4 y 5.
4. **Restaurar un borrador cuya farmacia o centro se borró mientras estaba en la papelera** (los borradores de la papelera no bloquean ese borrado): 422, en lugar de revivir un borrador que apunta a un centro borrado. Uno cerrado sí se restaura. Lo prueba la tarea 11.
5. **Editar un pendiente sin cambiar de conductor** (reenviando el mismo `driver_id`, también quien no tiene `users.view` y no «ve» al conductor) guarda sin revalidarlo y no reenvía el email; cambiarlo envía un email solo al nuevo. Lo prueban las tareas 5 y 9.

## Mapa de archivos

| Archivo | Responsabilidad | Tarea |
|---|---|---|
| `database/migrations/2026_10_09_400000_create_tenant_sequences_table.php`, `app/Models/TenantSequence.php` | Secuencias por cliente y clave con bloqueo | 1 |
| `database/migrations/2026_10_09_400100_create_shipments_tables.php` | `shipments`, `shipment_items`, `shipment_temperature_logs`, `shipment_signatures`, `shipment_status_history`, `shipment_locations` | 1 |
| `app/Models/Shipment*.php`, `database/factories/ShipmentFactory.php`, `app/Models/File.php` | Modelos, relaciones, constantes de tipo y estado; categorías `signature` y `photo` | 1, 2 |
| `config/gesfar/shipments.php`, `app/Support/Shipments/TemperatureRanges.php`, `app/Support/Shipments/ShipmentCodes.php` | Rangos y límites; código `ALB-{año}-{0000}` | 1 |
| `app/Support/Shipments/ShipmentStateMachine.php`, `ShipmentAbilities.php` | Transiciones y `abilities` | 2 |
| `app/Policies/ShipmentPolicy.php`, `app/Http/Resources/ShipmentResource.php`, `app/Http/Controllers/Shipments/ShipmentController.php` | 404/403, ficha, `GET /shipments/{id}` | 2 |
| `app/Services/Shipments/DriverEligibility.php`, `app/Http/Requests/Shipments/DriverCandidatesRequest.php`, `app/Http/Controllers/Shipments/DriverCandidatesController.php` | Conductor asignable y candidatos | 3 |
| `app/Services/Shipments/ShipmentWorkflow.php`, `app/Http/Controllers/Shipments/ShipmentActionController.php`, `app/Http/Requests/Shipments/{Fail,Return,Cancel}ShipmentRequest.php` | Publicar, fallida, devolución y cancelar | 4 |
| `app/Http/Requests/Shipments/SaveShipmentRequest.php`, `app/Services/Shipments/ShipmentService.php` | Alta y edición con líneas | 5 |
| `app/Http/Resources/ShipmentListResource.php` | Fila del listado | 6 |
| `app/Rules/PngDataUri.php`, `app/Support/Shipments/OccurredAt.php`, `app/Services/Shipments/ShipmentEvidence.php`, `app/Services/Shipments/Delivery.php`, `app/Http/Requests/Shipments/{Depart,Deliver}ShipmentRequest.php`, `ShipmentPhotoRules.php`, `app/Services/Files/FileStorage.php`, `app/Policies/FilePolicy.php` | Salida y entrega, firma, temperaturas y foto de entrega | 7 |
| `app/Http/Requests/Shipments/{StoreTemperatureLog,StoreShipmentPhoto}Request.php`, `app/Http/Controllers/Shipments/ShipmentEvidenceController.php` | Lecturas y fotos sueltas | 8 |
| `app/Notifications/Shipments/ShipmentAssignedMail.php`, `app/Services/Shipments/DriverNotifier.php` | Email al conductor | 9 |
| `app/Services/Shipments/ShipmentReport.php`, `resources/views/reports/shipment.blade.php`, `app/Http/Controllers/Shipments/ShipmentPdfController.php` | PDF | 10 |
| `app/Services/Purge/ShipmentsPurger.php`, `app/Providers/AppServiceProvider.php` | Papelera, borrado definitivo y purga | 11 |
| `app/Services/Centers/CenterService.php`, `app/Services/Pharmacies/PharmacyService.php`, `app/Services/Users/UserService.php` | 409 `RESOURCE_IN_USE` y borradores sin conductor | 12 |
| `routes/api.php`, `tests/Pest.php`, `tests/Feature/Billing/PurgeTenantsTest.php`, `tests/Feature/Notifications/MarkdownInjectionTest.php`, `CLAUDE.md` | Rutas, helpers, purga, inyección de markdown, documentación | 1–13 |

### Rutas finales (orden dentro del grupo `tenant`, tras `/center-invitations/{centerInvitation}/resend`)

```php
    Route::get('/shipments', [ShipmentController::class, 'index'])->can('viewAny', Shipment::class);                              // 6
    Route::get('/shipments/driver-candidates', DriverCandidatesController::class)->can('assignDriver', Shipment::class);           // 3
    Route::post('/shipments', [ShipmentController::class, 'store'])->can('create', Shipment::class);                              // 5
    Route::get('/shipments/{shipment}', [ShipmentController::class, 'show'])->withTrashed()->can('view', 'shipment');              // 2
    Route::put('/shipments/{shipment}', [ShipmentController::class, 'update'])->can('update', 'shipment');                        // 5
    Route::delete('/shipments/{shipment}', [ShipmentController::class, 'destroy'])->can('delete', 'shipment');                    // 11
    Route::post('/shipments/{shipment}/restore', [ShipmentController::class, 'restore'])->withTrashed()->can('restore', 'shipment');        // 11
    Route::delete('/shipments/{shipment}/force', [ShipmentController::class, 'forceDestroy'])->withTrashed()->can('forceDelete', 'shipment'); // 11
    Route::post('/shipments/{shipment}/publish', [ShipmentActionController::class, 'publish'])->can('publish', 'shipment');       // 4
    Route::post('/shipments/{shipment}/depart', [ShipmentActionController::class, 'depart'])->can('depart', 'shipment');          // 7
    Route::post('/shipments/{shipment}/deliver', [ShipmentActionController::class, 'deliver'])->can('deliver', 'shipment');       // 7
    Route::post('/shipments/{shipment}/fail', [ShipmentActionController::class, 'fail'])->can('fail', 'shipment');                // 4
    Route::post('/shipments/{shipment}/return', [ShipmentActionController::class, 'registerReturn'])->can('registerReturn', 'shipment'); // 4
    Route::post('/shipments/{shipment}/cancel', [ShipmentActionController::class, 'cancel'])->can('cancel', 'shipment');          // 4
    Route::post('/shipments/{shipment}/temperature-logs', [ShipmentEvidenceController::class, 'temperature'])->can('addTemperature', 'shipment'); // 8
    Route::post('/shipments/{shipment}/photos', [ShipmentEvidenceController::class, 'photo'])->can('addPhoto', 'shipment');       // 8
    Route::get('/shipments/{shipment}/pdf', ShipmentPdfController::class)->withTrashed()->can('downloadPdf', 'shipment');          // 10
```

`/shipments/driver-candidates` va **antes** de `/shipments/{shipment}`. Cada tarea añade sus líneas en este orden (el número indica la tarea).

## Contrato de la API para el plan 5B

Es el contrato común `hito5-api-contract.md`, sin cambios. Fechas ISO 8601 (`toIso8601String()`, en UTC). `expiry_date`: `YYYY-MM-DD`. Temperaturas: número.

- **Fila del listado** (`GET /shipments` → `{data: ShipmentListItem[], meta}`): `id, uuid, code, type, status, scheduled_at, pharmacy{id,name}, center{id,name}, driver{id,name}|null, items_count, created_at, deleted_at`. `center.name` = `nombre_centro`; `driver.name` = `trim(name.' '.last_name)`.
- **Ficha** (`GET /shipments/{id}`, y respuesta de `POST`, `PUT` y de cada acción → `{data: Shipment}`): `id, uuid, code, type, status, pharmacy{id,name}, center{id,name,address,city}, driver{id,name,email?}|null, scheduled_at, departed_at, arrived_at, completed_at, num_packages, num_containers, container_serials, has_food_box, has_diapers, other_products, documentation_included, has_room_cooler, room_cooler_serial, has_cold_chain_cooler, cold_chain_cooler_serial, notes, items[], temperature_logs[], temperature_ranges{room{min,max},cold_chain{min,max}}, signature|null, photos[], status_history[], abilities, created_by{id,name}|null, created_at, updated_at, deleted_at`.
  - `items[]`: `id, position, name, national_code, quantity, batch, expiry_date, requires_cold_chain, is_returned, return_reason, notes` (por `position`).
  - `temperature_logs[]`: `id, cooler_type, temp_celsius, recorded_at, is_out_of_range, source, recorded_by{id,name}|null, notes` (por `recorded_at` asc).
  - `signature`: `{signer_name, signer_id_document, signed_at, file_id}`; la imagen con `GET /files/{file_id}/url`.
  - `photos[]`: `{id, file_id, original_name, created_at, uploaded_by{id,name}|null}` (`id` = `file_id`; por `created_at` asc).
  - `status_history[]`: `{id, from_status, to_status, reason, changed_at, changed_by{id,name}|null}` (por `changed_at` asc).
  - `driver.email` solo con `users.view`.
  - `abilities`: `update` (`draft|pending`), `delete` (`draft` o final), `publish` (`draft`), `depart` (`pending`), `deliver|fail|return` (`in_transit`), `cancel` (`draft|pending`), `add_temperature|add_photo` (no final), `download_pdf` (siempre con permiso). Cada una exige además su permiso y que el albarán no esté en la papelera (salvo `download_pdf`).
- **Cuerpos:** `POST /shipments` y `PUT /shipments/{id}` con `type, pharmacy_id, center_id, driver_id|null, scheduled_at|null, num_packages, num_containers, container_serials, has_food_box, has_diapers, other_products, documentation_included, has_room_cooler, room_cooler_serial, has_cold_chain_cooler, cold_chain_cooler_serial, notes, items[{id?, name, national_code, quantity, batch, expiry_date, requires_cold_chain, notes}], publish`. `publish` `{}`; `depart` `{occurred_at?, room_temp?, cold_chain_temp?}`; `deliver` (multipart) `occurred_at?, signer_name, signer_id_document?, signature, room_temp?, cold_chain_temp?, photo?`; `fail` `{reason}`; `return` `{reason, returned_item_ids?}`; `cancel` `{reason?}`; `temperature-logs` `{cooler_type, temp_celsius, recorded_at?, notes?}`; `photos` (multipart) `photo`; `DELETE /shipments/{id}` 204; `restore` → `{data: Shipment}`; `DELETE /shipments/{id}/force` 204; `GET /shipments/{id}/pdf` → `Albaran_{code}.pdf`; `GET /shipments/driver-candidates?pharmacy_id=` → `{data: [{id, name}]}` (orden por nombre; sin `pharmacy_id` válido y visible, 422 en `pharmacy_id`).
- **Errores:** 422 `VALIDATION_FAILED` por campo (`items.0.name`, `room_temp`, `signature`, `driver_id`…); 422 `INVALID_TRANSITION` con `message` en español; 409 `RESOURCE_IN_USE` (borrar albarán pendiente o en ruta; borrar centro, farmacia o usuario, o desactivar usuario, en uso).
- **Filtros del listado:** `filter[status|type|pharmacy_id|center_id|driver_id|date_from|date_to|trashed]`, `search` (código), `sort` en `code|scheduled_at|status|created_at` (`-` para desc; por defecto `-created_at`), `page`, `per_page`. `filter[trashed]=only` sin `shipments.delete`: 403 «No tienes permiso para ver los albaranes eliminados.».

Mensajes propios (texto exacto):

| Campo / caso | Mensaje |
|---|---|
| `center_id` (no atendido por la farmacia) | «La farmacia elegida no atiende este centro.» |
| `driver_id` (no asignable) | «Este conductor no se puede asignar: debe estar activo, poder confirmar entregas y tener acceso a la farmacia del albarán.» |
| `driver_id` (publicar sin conductor) | «Asigna un conductor antes de publicar el albarán.» |
| `driver_id` (pendiente sin conductor) | «Un albarán pendiente debe tener conductor.» |
| `items.N.id`, `returned_item_ids.N` | «Esta línea no pertenece al albarán.» |
| `room_temp` / `cold_chain_temp` (falta) | «Indica la temperatura de la nevera de ambiente.» / «Indica la temperatura de la nevera de cadena de frío.» |
| `room_temp` / `cold_chain_temp` / `cooler_type` (nevera no llevada) | «El albarán no lleva nevera de ambiente.» / «El albarán no lleva nevera de cadena de frío.» |
| `occurred_at`, `recorded_at` (futuro) | «La fecha y hora no pueden ser futuras.» |
| `occurred_at` (entrega antes de la salida) | «La entrega no puede ser anterior a la salida.» |
| `signature` | «La firma debe ser una imagen PNG.» / «La firma no puede superar 1 MB.» |
| `photo` | «La foto debe ser una imagen JPG, PNG o WEBP.» / «La foto no puede superar los 10 MB.» / «Este albarán ya tiene el máximo de 20 fotos.» |
| 422 `INVALID_TRANSITION` (acción) | «No se puede {publicar \| registrar la salida de \| entregar \| marcar como fallido \| registrar la devolución de \| cancelar} un albarán en estado «{Borrador \| Pendiente \| En ruta \| Entregado \| Fallido \| Cancelado \| Devuelto}».» |
| 422 `INVALID_TRANSITION` (editar) | «Solo se pueden editar albaranes en borrador o pendientes.» |
| 422 `INVALID_TRANSITION` (temperatura / foto en estado final) | «No se pueden registrar temperaturas en un albarán cerrado.» / «No se pueden añadir fotos a un albarán cerrado.» |
| 409 borrar pendiente o en ruta | «Solo se pueden eliminar borradores y albaranes cerrados. Cancélalo o ciérralo antes.» |
| 403 `FORBIDDEN` `DELETE /files/{id}` de firma o foto | «La firma y las fotos de un albarán no se pueden borrar.» |

---

### Tarea 1: Secuencias por cliente, esquema de albaranes, modelos, factoría y configuración

**Archivos:**
- Crear: `api/database/migrations/2026_10_09_400000_create_tenant_sequences_table.php`
- Crear: `api/database/migrations/2026_10_09_400100_create_shipments_tables.php`
- Crear: `api/app/Models/TenantSequence.php`, `Shipment.php`, `ShipmentItem.php`, `ShipmentTemperatureLog.php`, `ShipmentSignature.php`, `ShipmentStatusHistory.php`, `ShipmentLocation.php`
- Modificar: `api/app/Models/File.php`
- Crear: `api/database/factories/ShipmentFactory.php`
- Crear: `api/config/gesfar/shipments.php`
- Crear: `api/app/Support/Shipments/TemperatureRanges.php`, `ShipmentCodes.php`
- Modificar: `api/tests/Pest.php`
- Test: `api/tests/Feature/Shipments/ShipmentModelTest.php`

**Interfaces:**
- Consume: `BelongsToTenant`, `HasFiles`, `TenantContext`, `makeTenant()`, `makeCenter()`, `inTenant()`.
- Produce:
  - `TenantSequence::next(string $key): int` (dentro de `DB::transaction`; bloquea la fila).
  - `ShipmentCodes::next(): string` → `ALB-{año}-{0000}`.
  - `Shipment` con las constantes `TYPE_RESIDENCIA|TYPE_CLINICA|TYPE_DOMICILIO`, `FORM_TYPES`, `TYPE_LABELS`, `STATUS_DRAFT|PENDING|IN_TRANSIT|DELIVERED|FAILED|CANCELLED|RETURNED`, `STATUS_LABELS`, `OPEN_STATUSES` (draft, pending, in_transit), `DRIVING_STATUSES` (pending, in_transit), `FINAL_STATUSES`, `FORM_FIELDS`; relaciones `pharmacy()`, `center()`, `driver()`, `creator()` (las cuatro `withTrashed`), `items()`, `temperatureLogs()`, `signature()`, `statusHistory()`, `locations()`, `photos()` y `files()` (de `HasFiles`).
  - `ShipmentStatusHistory::record(Shipment $shipment, ?string $from, string $to, ?User $actor, ?string $reason): self`.
  - `ShipmentSignature::TYPE_DELIVERY`, `ShipmentTemperatureLog::SOURCE_MANUAL`.
  - `File::CATEGORY_SIGNATURE = 'signature'`, `File::CATEGORY_PHOTO = 'photo'`.
  - `TemperatureRanges::{ROOM, COLD_CHAIN, COOLERS, LABELS, all(), for(), isOutOfRange(), describe()}`.
  - Config `gesfar.shipments.{temperature_ranges, max_photos, photo_max_kb, signature_max_bytes, clock_tolerance_minutes}`.
  - Helpers de prueba en `tests/Pest.php`: `SIGNATURE_PNG_BASE64`, `makeShipment(Tenant, Pharmacy, Center, array $attributes = []): Shipment`, `shipmentPayload(int $pharmacyId, int $centerId, array $overrides = []): array`, `signatureDataUri(): string`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Shipments/ShipmentModelTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShipmentLocation;
use App\Models\ShipmentSignature;
use App\Models\ShipmentStatusHistory;
use App\Models\ShipmentTemperatureLog;
use App\Models\Tenant;
use App\Models\TenantSequence;
use App\Support\Shipments\ShipmentCodes;
use App\Support\Shipments\TemperatureRanges;
use App\Support\Tenancy\MissingTenantContextException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

function nextSequenceValue(Tenant $tenant, string $key): int
{
    return inTenant($tenant, fn (): int => DB::transaction(fn (): int => TenantSequence::next($key)));
}

function nextShipmentCode(Tenant $tenant): string
{
    return inTenant($tenant, fn (): string => DB::transaction(fn (): string => ShipmentCodes::next()));
}

it('TenantSequence::next numera por cliente y por clave, sin saltos', function () {
    $a = makeTenant();
    $b = makeTenant();

    expect(nextSequenceValue($a, 'x'))->toBe(1)
        ->and(nextSequenceValue($a, 'x'))->toBe(2)
        ->and(nextSequenceValue($a, 'y'))->toBe(1)
        ->and(nextSequenceValue($b, 'x'))->toBe(1)
        ->and(nextSequenceValue($a, 'x'))->toBe(3)
        ->and(inTenant($a, fn () => TenantSequence::query()->where('key', 'x')->sole()->tenant_id))->toBe($a->id);
});

it('si la transacción que pide el número se deshace, el número no se consume', function () {
    $tenant = makeTenant();

    try {
        inTenant($tenant, fn () => DB::transaction(function (): void {
            TenantSequence::next('x');

            throw new RuntimeException('falla el alta');
        }));
    } catch (RuntimeException) {
    }

    expect(nextSequenceValue($tenant, 'x'))->toBe(1);
});

it('el código es ALB-{año}-{0000} con el año de Madrid y crece a 5 cifras pasado 9999', function () {
    $tenant = makeTenant();

    $this->travelTo(Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    expect(nextShipmentCode($tenant))->toBe('ALB-2026-0001')
        ->and(nextShipmentCode($tenant))->toBe('ALB-2026-0002');

    // 23:30 UTC del 31 de diciembre ya es 1 de enero en Madrid: empieza la serie de 2027.
    $this->travelTo(Carbon::parse('2026-12-31 23:30:00', 'UTC'));
    expect(nextShipmentCode($tenant))->toBe('ALB-2027-0001');

    inTenant($tenant, fn () => TenantSequence::query()->where('key', 'shipments.2027')->update(['value' => 9999]));
    expect(nextShipmentCode($tenant))->toBe('ALB-2027-10000');
});

it('todas las tablas de albaranes llevan tenant_id autorrellenado y fallan cerradas sin cliente', function () {
    $tenant = makeTenant();
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $center = makeCenter($tenant, [$pharmacy]);
    $shipment = makeShipment($tenant, $pharmacy, $center);

    inTenant($tenant, function () use ($shipment, $tenant): void {
        $item = $shipment->items()->create(['name' => 'Omeprazol 20mg', 'quantity' => 2, 'position' => 0]);
        $log = $shipment->temperatureLogs()->create(['cooler_type' => 'room', 'temp_celsius' => 20, 'recorded_at' => now(), 'is_out_of_range' => false]);
        $history = ShipmentStatusHistory::record($shipment, null, Shipment::STATUS_DRAFT, null, null);
        $location = $shipment->locations()->create(['lat' => 39.47, 'lng' => -0.37, 'recorded_at' => now()]);

        foreach ([$shipment, $item, $log, $history, $location] as $model) {
            expect($model->tenant_id)->toBe($tenant->id);
        }

        expect($shipment->fresh()?->status)->toBe(Shipment::STATUS_DRAFT)
            ->and($log->fresh()?->source)->toBe(ShipmentTemperatureLog::SOURCE_MANUAL)
            ->and($item->fresh()?->is_returned)->toBeFalse()
            ->and($history->changed_at)->not->toBeNull();
    });

    expect(fn () => Shipment::query()->count())->toThrow(MissingTenantContextException::class)
        ->and(fn () => ShipmentItem::query()->count())->toThrow(MissingTenantContextException::class)
        ->and(fn () => TenantSequence::query()->count())->toThrow(MissingTenantContextException::class);
});

it('tenant_id, el estado y el código nunca se asignan en bloque', function () {
    foreach ([Shipment::class, ShipmentItem::class, ShipmentTemperatureLog::class, ShipmentSignature::class, ShipmentStatusHistory::class, ShipmentLocation::class, TenantSequence::class] as $class) {
        expect((new $class)->getFillable())->not->toContain('tenant_id');
    }

    expect((new Shipment)->getFillable())->not->toContain('status')->not->toContain('code')->not->toContain('uuid')
        ->and((new ShipmentItem)->getFillable())->not->toContain('is_returned');
});

it('los rangos de temperatura salen de la configuración y sus extremos están dentro', function () {
    expect(TemperatureRanges::all())->toBe(['room' => ['min' => 15, 'max' => 25], 'cold_chain' => ['min' => 2, 'max' => 8]])
        ->and(TemperatureRanges::isOutOfRange('room', 25.0))->toBeFalse()
        ->and(TemperatureRanges::isOutOfRange('room', 25.01))->toBeTrue()
        ->and(TemperatureRanges::isOutOfRange('room', 14.99))->toBeTrue()
        ->and(TemperatureRanges::isOutOfRange('cold_chain', 2.0))->toBeFalse()
        ->and(TemperatureRanges::isOutOfRange('cold_chain', 8.5))->toBeTrue()
        ->and(TemperatureRanges::describe('room'))->toBe('15–25 °C')
        ->and(TemperatureRanges::describe('cold_chain'))->toBe('2–8 °C');

    config(['gesfar.shipments.temperature_ranges.room' => ['min' => 10, 'max' => 30.5]]);

    expect(TemperatureRanges::isOutOfRange('room', 27.5))->toBeFalse()
        ->and(TemperatureRanges::describe('room'))->toBe('10–30,5 °C');
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Shipments/ShipmentModelTest.php`
Resultado esperado: FAIL con `Class "App\Models\TenantSequence" not found` y `Call to undefined function makeShipment()`.

- [ ] **Paso 3: Migraciones**

`api/database/migrations/2026_10_09_400000_create_tenant_sequences_table.php`:

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contadores por cliente y clave (hito 5, §3.1). TenantSequence::next() los incrementa con la fila bloqueada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_sequences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('key', 100);
            $table->unsignedBigInteger('value')->default(0);
            $table->timestamps();
            $table->unique(['tenant_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_sequences');
    }
};
```

`api/database/migrations/2026_10_09_400100_create_shipments_tables.php`:

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Albaranes (hito 5, §3.1). Todas las tablas llevan tenant_id, también las hijas. La firma y las fotos van en `files`
 * (categorías signature y photo): la tabla shipment_photos de fase 1 no se crea. shipment_locations queda vacía hasta
 * la fase 2 (GPS).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->uuid('uuid')->unique();
            $table->string('code', 20);
            $table->string('type', 20);
            $table->string('status', 20)->default('draft');
            // restrict: un centro o una farmacia con albaranes no se borra físicamente (la purga borra antes los albaranes).
            $table->foreignId('pharmacy_id')->constrained()->restrictOnDelete();
            $table->foreignId('center_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('driver_id')->nullable()->constrained('users')->nullOnDelete();
            // Reservada para el tipo domicilio (fuera de este hito).
            $table->json('destination')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('departed_at')->nullable();
            $table->timestamp('arrived_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedSmallInteger('num_packages')->default(0);
            $table->unsignedSmallInteger('num_containers')->default(0);
            $table->string('container_serials')->nullable();
            $table->boolean('has_food_box')->default(false);
            $table->boolean('has_diapers')->default(false);
            $table->string('other_products', 500)->nullable();
            $table->boolean('documentation_included')->default(false);
            $table->boolean('has_room_cooler')->default(false);
            $table->string('room_cooler_serial', 100)->nullable();
            $table->boolean('has_cold_chain_cooler')->default(false);
            $table->string('cold_chain_cooler_serial', 100)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            // pharmacy_id, center_id y driver_id ya tienen índice por su clave ajena.
            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'scheduled_at']);
        });

        Schema::create('shipment_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('shipment_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            $table->string('name');
            $table->string('national_code', 20)->nullable();
            $table->unsignedInteger('quantity');
            $table->string('batch', 100)->nullable();
            $table->date('expiry_date')->nullable();
            $table->boolean('requires_cold_chain')->default(false);
            $table->boolean('is_returned')->default(false);
            $table->string('return_reason', 500)->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();
            $table->index(['shipment_id', 'position']);
        });

        Schema::create('shipment_temperature_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('shipment_id')->constrained()->cascadeOnDelete();
            $table->string('cooler_type', 20);
            $table->decimal('temp_celsius', 5, 2);
            $table->timestamp('recorded_at');
            $table->boolean('is_out_of_range')->default(false);
            $table->string('source', 20)->default('manual');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('notes', 500)->nullable();
            $table->timestamps();
            $table->index(['shipment_id', 'recorded_at']);
        });

        Schema::create('shipment_signatures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('shipment_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->string('signer_name');
            $table->string('signer_id_document', 50)->nullable();
            $table->timestamp('signed_at');
            // restrict: la fila de la firma se borra antes que su File (ShipmentService::forceDelete y ShipmentsPurger).
            $table->foreignId('file_id')->constrained('files')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['shipment_id', 'type']);
        });

        Schema::create('shipment_status_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('shipment_id')->constrained()->cascadeOnDelete();
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 500)->nullable();
            $table->timestamp('changed_at');
            $table->index(['shipment_id', 'changed_at']);
        });

        Schema::create('shipment_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('shipment_id')->constrained()->cascadeOnDelete();
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->decimal('accuracy', 8, 2)->nullable();
            $table->decimal('speed', 8, 2)->nullable();
            $table->timestamp('recorded_at');
            $table->index(['shipment_id', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipment_locations');
        Schema::dropIfExists('shipment_status_history');
        Schema::dropIfExists('shipment_signatures');
        Schema::dropIfExists('shipment_temperature_logs');
        Schema::dropIfExists('shipment_items');
        Schema::dropIfExists('shipments');
    }
};
```

- [ ] **Paso 4: Configuración, rangos y código**

`api/config/gesfar/shipments.php`:

```php
<?php

declare(strict_types=1);

return [
    // Rangos válidos en °C (extremos incluidos). is_out_of_range se calcula al guardar cada lectura y no cambia si luego
    // cambian estos valores (hito 5, §2).
    'temperature_ranges' => [
        'room' => ['min' => 15, 'max' => 25],
        'cold_chain' => ['min' => 2, 'max' => 8],
    ],
    'max_photos' => 20,
    'photo_max_kb' => 10240,
    'signature_max_bytes' => 1048576,
    // occurred_at y recorded_at admiten este margen hacia el futuro (relojes desajustados).
    'clock_tolerance_minutes' => 5,
];
```

`api/app/Support/Shipments/TemperatureRanges.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Shipments;

/**
 * Rangos de temperatura de las neveras (config/gesfar/shipments.php). Único sitio que los lee: la ficha los expone en
 * `temperature_ranges` y el PDF los pinta.
 */
final class TemperatureRanges
{
    public const ROOM = 'room';

    public const COLD_CHAIN = 'cold_chain';

    public const COOLERS = [self::ROOM, self::COLD_CHAIN];

    public const LABELS = [self::ROOM => 'Nevera de ambiente', self::COLD_CHAIN => 'Nevera de cadena de frío'];

    /**
     * Tal cual están en la configuración (enteros si lo son, para el JSON de la ficha).
     *
     * @return array<string, array{min: int|float, max: int|float}>
     */
    public static function all(): array
    {
        /** @var array<string, array{min: int|float, max: int|float}> $ranges */
        $ranges = config('gesfar.shipments.temperature_ranges');

        return $ranges;
    }

    /**
     * @return array{min: float, max: float}
     */
    public static function for(string $cooler): array
    {
        $range = self::all()[$cooler];

        return ['min' => (float) $range['min'], 'max' => (float) $range['max']];
    }

    public static function isOutOfRange(string $cooler, float $celsius): bool
    {
        $range = self::for($cooler);

        return $celsius < $range['min'] || $celsius > $range['max'];
    }

    /**
     * «15–25 °C», con coma decimal y sin ceros sobrantes.
     */
    public static function describe(string $cooler): string
    {
        $range = self::for($cooler);

        return self::number($range['min']).'–'.self::number($range['max']).' °C';
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', ''), '0'), ',');
    }
}
```

`api/app/Support/Shipments/ShipmentCodes.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Shipments;

use App\Models\TenantSequence;

final class ShipmentCodes
{
    /**
     * ALB-{año}-{0000} con la clave `shipments.{año}`; el año, en la zona horaria del usuario (display_timezone).
     * Pasado 9999 crece a 5 cifras. Se llama dentro de la transacción del alta: si el alta falla, el número no se consume.
     */
    public static function next(): string
    {
        $year = now()->timezone((string) config('gesfar.app.display_timezone'))->year;

        return sprintf('ALB-%d-%04d', $year, TenantSequence::next("shipments.{$year}"));
    }
}
```

- [ ] **Paso 5: Modelos y factoría**

`api/app/Models/TenantSequence.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Contador por cliente y clave (hito 5, §3.1). Hoy solo `shipments.{año}` (códigos de albarán).
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $key
 * @property int $value
 */
class TenantSequence extends Model
{
    use BelongsToTenant;

    protected $fillable = ['key'];

    protected $attributes = ['value' => 0];

    protected function casts(): array
    {
        return ['value' => 'integer'];
    }

    /**
     * Siguiente valor de la secuencia del cliente actual. Bloquea la fila (SELECT … FOR UPDATE) hasta el final de la
     * transacción que lo pide: dos altas simultáneas esperan su turno y, si la transacción se deshace, el número no se
     * consume (sin huecos ni repetidos).
     */
    public static function next(string $key): int
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('TenantSequence::next() debe llamarse dentro de DB::transaction().');
        }

        $sequence = self::query()->where('key', $key)->lockForUpdate()->first() ?? self::createLocked($key);
        $sequence->value++;
        $sequence->save();

        return $sequence->value;
    }

    /**
     * Primera vez de la clave: la fila insertada queda bloqueada por esta transacción. Si otra la crea a la vez, el índice
     * único rechaza esta inserción y se espera a la otra (en MariaDB/InnoDB un duplicado no deshace la transacción en curso).
     */
    private static function createLocked(string $key): self
    {
        try {
            return self::query()->create(['key' => $key]);
        } catch (UniqueConstraintViolationException) {
            return self::query()->where('key', $key)->lockForUpdate()->firstOrFail();
        }
    }
}
```

`api/app/Models/Shipment.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasFiles;
use App\Support\Tenancy\BelongsToTenant;
use Database\Factories\ShipmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Albarán de reparto de una farmacia a un centro (hito 5).
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $uuid
 * @property string $code
 * @property string $type
 * @property string $status
 * @property int $pharmacy_id
 * @property int|null $center_id
 * @property int|null $driver_id
 * @property array<string, mixed>|null $destination
 * @property Carbon|null $scheduled_at
 * @property Carbon|null $departed_at
 * @property Carbon|null $arrived_at
 * @property Carbon|null $completed_at
 * @property int $num_packages
 * @property int $num_containers
 * @property string|null $container_serials
 * @property bool $has_food_box
 * @property bool $has_diapers
 * @property string|null $other_products
 * @property bool $documentation_included
 * @property bool $has_room_cooler
 * @property string|null $room_cooler_serial
 * @property bool $has_cold_chain_cooler
 * @property string|null $cold_chain_cooler_serial
 * @property string|null $notes
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property int|null $items_count
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
class Shipment extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ShipmentFactory> */
    use HasFactory;

    use HasFiles;
    use SoftDeletes;

    public const TYPE_RESIDENCIA = 'residencia';

    public const TYPE_CLINICA = 'clinica';

    public const TYPE_DOMICILIO = 'domicilio';

    /** Tipos que admite la API en este hito: domicilio queda reservado (spec §1). */
    public const FORM_TYPES = [self::TYPE_RESIDENCIA, self::TYPE_CLINICA];

    public const TYPE_LABELS = [
        self::TYPE_RESIDENCIA => 'Residencia',
        self::TYPE_CLINICA => 'Clínica',
        self::TYPE_DOMICILIO => 'Domicilio',
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING = 'pending';

    public const STATUS_IN_TRANSIT = 'in_transit';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_RETURNED = 'returned';

    public const STATUS_LABELS = [
        self::STATUS_DRAFT => 'Borrador',
        self::STATUS_PENDING => 'Pendiente',
        self::STATUS_IN_TRANSIT => 'En ruta',
        self::STATUS_DELIVERED => 'Entregado',
        self::STATUS_FAILED => 'Fallido',
        self::STATUS_CANCELLED => 'Cancelado',
        self::STATUS_RETURNED => 'Devuelto',
    ];

    /** Sin cerrar: bloquean borrar su centro o su farmacia (spec §2). */
    public const OPEN_STATUSES = [self::STATUS_DRAFT, self::STATUS_PENDING, self::STATUS_IN_TRANSIT];

    /** Bloquean borrar o desactivar a su conductor (spec §2). */
    public const DRIVING_STATUSES = [self::STATUS_PENDING, self::STATUS_IN_TRANSIT];

    public const FINAL_STATUSES = [self::STATUS_DELIVERED, self::STATUS_FAILED, self::STATUS_CANCELLED, self::STATUS_RETURNED];

    /** Columnas del formulario (alta y edición). uuid, code, status, fechas de los hitos y autores: forceFill. */
    public const FORM_FIELDS = [
        'type', 'pharmacy_id', 'center_id', 'driver_id', 'scheduled_at',
        'num_packages', 'num_containers', 'container_serials', 'has_food_box', 'has_diapers', 'other_products',
        'documentation_included', 'has_room_cooler', 'room_cooler_serial', 'has_cold_chain_cooler', 'cold_chain_cooler_serial',
        'notes',
    ];

    protected $fillable = self::FORM_FIELDS;

    protected $attributes = [
        'status' => self::STATUS_DRAFT,
        'num_packages' => 0,
        'num_containers' => 0,
        'has_food_box' => false,
        'has_diapers' => false,
        'documentation_included' => false,
        'has_room_cooler' => false,
        'has_cold_chain_cooler' => false,
    ];

    protected function casts(): array
    {
        return [
            'pharmacy_id' => 'integer',
            'center_id' => 'integer',
            'driver_id' => 'integer',
            'destination' => 'array',
            'scheduled_at' => 'datetime',
            'departed_at' => 'datetime',
            'arrived_at' => 'datetime',
            'completed_at' => 'datetime',
            'num_packages' => 'integer',
            'num_containers' => 'integer',
            'has_food_box' => 'boolean',
            'has_diapers' => 'boolean',
            'documentation_included' => 'boolean',
            'has_room_cooler' => 'boolean',
            'has_cold_chain_cooler' => 'boolean',
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }

    /**
     * También borrada: los albaranes cerrados conservan su farmacia.
     *
     * @return BelongsTo<Pharmacy, $this>
     */
    public function pharmacy(): BelongsTo
    {
        return $this->belongsTo(Pharmacy::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Center, $this>
     */
    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    /**
     * @return HasMany<ShipmentItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(ShipmentItem::class)->orderBy('position')->orderBy('id');
    }

    /**
     * @return HasMany<ShipmentTemperatureLog, $this>
     */
    public function temperatureLogs(): HasMany
    {
        return $this->hasMany(ShipmentTemperatureLog::class)->orderBy('recorded_at')->orderBy('id');
    }

    /**
     * Firma de la entrega (una por albarán; la imagen es un File de categoría signature).
     *
     * @return HasOne<ShipmentSignature, $this>
     */
    public function signature(): HasOne
    {
        return $this->hasOne(ShipmentSignature::class)->where('type', ShipmentSignature::TYPE_DELIVERY);
    }

    /**
     * @return HasMany<ShipmentStatusHistory, $this>
     */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(ShipmentStatusHistory::class)->orderBy('changed_at')->orderBy('id');
    }

    /**
     * Posiciones GPS (fase 2; vacía en este hito).
     *
     * @return HasMany<ShipmentLocation, $this>
     */
    public function locations(): HasMany
    {
        return $this->hasMany(ShipmentLocation::class);
    }

    /**
     * Fotos (Files de categoría photo), de la más antigua a la más reciente.
     *
     * @return MorphMany<File, $this>
     */
    public function photos(): MorphMany
    {
        return $this->morphMany(File::class, 'fileable')
            ->where('category', File::CATEGORY_PHOTO)
            ->orderBy('created_at')
            ->orderBy('id');
    }
}
```

`api/app/Models/ShipmentItem.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Línea de medicación del albarán. is_returned y return_reason los fija la devolución (forceFill).
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $shipment_id
 * @property int $position
 * @property string $name
 * @property string|null $national_code
 * @property int $quantity
 * @property string|null $batch
 * @property Carbon|null $expiry_date
 * @property bool $requires_cold_chain
 * @property bool $is_returned
 * @property string|null $return_reason
 * @property string|null $notes
 */
class ShipmentItem extends Model
{
    use BelongsToTenant;

    protected $fillable = ['position', 'name', 'national_code', 'quantity', 'batch', 'expiry_date', 'requires_cold_chain', 'notes'];

    protected $attributes = ['requires_cold_chain' => false, 'is_returned' => false];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'quantity' => 'integer',
            'expiry_date' => 'date',
            'requires_cold_chain' => 'boolean',
            'is_returned' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Shipment, $this>
     */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }
}
```

`api/app/Models/ShipmentTemperatureLog.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Lectura de temperatura de una nevera. is_out_of_range se calcula en el servidor al guardar (ShipmentEvidence).
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $shipment_id
 * @property string $cooler_type
 * @property numeric-string $temp_celsius
 * @property Carbon $recorded_at
 * @property bool $is_out_of_range
 * @property string $source
 * @property int|null $recorded_by
 * @property string|null $notes
 */
class ShipmentTemperatureLog extends Model
{
    use BelongsToTenant;

    public const SOURCE_MANUAL = 'manual';

    /** Reservado para sensores (fase 2). */
    public const SOURCE_SENSOR = 'sensor';

    protected $fillable = ['cooler_type', 'temp_celsius', 'recorded_at', 'is_out_of_range', 'source', 'recorded_by', 'notes'];

    protected $attributes = ['source' => self::SOURCE_MANUAL, 'is_out_of_range' => false];

    protected function casts(): array
    {
        return [
            'temp_celsius' => 'decimal:2',
            'recorded_at' => 'datetime',
            'is_out_of_range' => 'boolean',
            'recorded_by' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Shipment, $this>
     */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by')->withTrashed();
    }
}
```

`api/app/Models/ShipmentSignature.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Firma de entrega. La imagen PNG es un File de categoría signature del albarán.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $shipment_id
 * @property string $type
 * @property string $signer_name
 * @property string|null $signer_id_document
 * @property Carbon $signed_at
 * @property int $file_id
 */
class ShipmentSignature extends Model
{
    use BelongsToTenant;

    public const TYPE_DELIVERY = 'delivery';

    protected $fillable = ['type', 'signer_name', 'signer_id_document', 'signed_at', 'file_id'];

    protected function casts(): array
    {
        return ['signed_at' => 'datetime', 'file_id' => 'integer'];
    }

    /**
     * @return BelongsTo<Shipment, $this>
     */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /**
     * @return BelongsTo<File, $this>
     */
    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }
}
```

`api/app/Models/ShipmentStatusHistory.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Historial de estados: una fila por transición y otra en la creación (from_status null). changed_at es cuándo se
 * registró el cambio; la hora real de la salida o la entrega va en departed_at / arrived_at del albarán.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $shipment_id
 * @property string|null $from_status
 * @property string $to_status
 * @property int|null $changed_by
 * @property string|null $reason
 * @property Carbon $changed_at
 */
class ShipmentStatusHistory extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $table = 'shipment_status_history';

    protected $fillable = ['from_status', 'to_status', 'changed_by', 'reason', 'changed_at'];

    protected function casts(): array
    {
        return ['changed_at' => 'datetime', 'changed_by' => 'integer'];
    }

    public static function record(Shipment $shipment, ?string $from, string $to, ?User $actor, ?string $reason): self
    {
        return $shipment->statusHistory()->create([
            'from_status' => $from,
            'to_status' => $to,
            'changed_by' => $actor?->id,
            'reason' => $reason,
            'changed_at' => now(),
        ]);
    }

    /**
     * @return BelongsTo<Shipment, $this>
     */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by')->withTrashed();
    }
}
```

`api/app/Models/ShipmentLocation.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Posición GPS del reparto (fase 2: app móvil). La tabla se crea vacía en el hito 5.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $shipment_id
 * @property numeric-string $lat
 * @property numeric-string $lng
 * @property numeric-string|null $accuracy
 * @property numeric-string|null $speed
 * @property Carbon $recorded_at
 */
class ShipmentLocation extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = ['lat', 'lng', 'accuracy', 'speed', 'recorded_at'];

    protected function casts(): array
    {
        return [
            'lat' => 'decimal:7',
            'lng' => 'decimal:7',
            'accuracy' => 'decimal:2',
            'speed' => 'decimal:2',
            'recorded_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Shipment, $this>
     */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }
}
```

`api/app/Models/File.php`: añadir tras `CATEGORY_AVATAR`:

```php
    /** Firma de entrega de un albarán (PNG). */
    public const CATEGORY_SIGNATURE = 'signature';

    /** Foto de un albarán. */
    public const CATEGORY_PHOTO = 'photo';
```

y cambiar el comentario de `fileable()` por «Ficha dueña (Pharmacy, User, Center o Shipment). Es null si la ficha está borrada: sus archivos ya no se sirven.».

`api/database/factories/ShipmentFactory.php`:

```php
<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Shipment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Albarán de ejemplo. pharmacy_id y center_id los pone quien lo crea (makeShipment() en las pruebas). El código no
 * consume la secuencia del cliente.
 *
 * @extends Factory<Shipment>
 */
class ShipmentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'code' => 'ALB-TEST-'.fake()->unique()->numerify('######'),
            'type' => Shipment::TYPE_RESIDENCIA,
            'status' => Shipment::STATUS_DRAFT,
            'scheduled_at' => now()->addDay()->startOfHour(),
            'num_packages' => 2,
            'num_containers' => 1,
        ];
    }
}
```

- [ ] **Paso 6: Helpers de prueba**

`api/tests/Pest.php`: añadir a los `use` `use App\Models\Shipment;` y, al final del archivo:

```php
/** PNG de 1×1 válido (firma de ejemplo). */
const SIGNATURE_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

function signatureDataUri(): string
{
    return 'data:image/png;base64,'.SIGNATURE_PNG_BASE64;
}

/**
 * Albarán de la factoría (borrador sin conductor salvo que $attributes diga otra cosa).
 *
 * @param  array<string, mixed>  $attributes
 */
function makeShipment(Tenant $tenant, Pharmacy $pharmacy, Center $center, array $attributes = []): Shipment
{
    return inTenant($tenant, fn (): Shipment => Shipment::factory()->create([
        'pharmacy_id' => $pharmacy->id,
        'center_id' => $center->id,
        ...$attributes,
    ]));
}

/**
 * Cuerpo válido de POST/PUT /shipments (contrato del hito 5): nevera de ambiente marcada y una línea.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function shipmentPayload(int $pharmacyId, int $centerId, array $overrides = []): array
{
    return array_replace([
        'type' => 'residencia',
        'pharmacy_id' => $pharmacyId,
        'center_id' => $centerId,
        'driver_id' => null,
        'scheduled_at' => '2026-10-20T08:00:00+00:00',
        'num_packages' => 2,
        'num_containers' => 1,
        'container_serials' => 'C-1',
        'has_food_box' => false,
        'has_diapers' => true,
        'other_products' => null,
        'documentation_included' => true,
        'has_room_cooler' => true,
        'room_cooler_serial' => 'R-9',
        'has_cold_chain_cooler' => false,
        'cold_chain_cooler_serial' => null,
        'notes' => null,
        'items' => [[
            'name' => 'Omeprazol 20mg', 'national_code' => '123456', 'quantity' => 2, 'batch' => 'L1',
            'expiry_date' => '2027-01-31', 'requires_cold_chain' => false, 'notes' => null,
        ]],
    ], $overrides);
}
```

- [ ] **Paso 7: Migrar y ejecutar las pruebas**

Ejecutar: `php artisan migrate && ./vendor/bin/pest tests/Feature/Shipments/ShipmentModelTest.php`
Resultado esperado: PASS (6 pruebas).

- [ ] **Paso 8: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): esquema de albaranes, secuencias por cliente y código ALB

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 2: Visibilidad, `ShipmentPolicy`, máquina de estados, `abilities` y ficha (`GET /shipments/{id}`)

**Archivos:**
- Modificar: `api/app/Models/Shipment.php`
- Crear: `api/app/Support/Shipments/ShipmentStateMachine.php`, `ShipmentAbilities.php`
- Crear: `api/app/Policies/ShipmentPolicy.php`
- Crear: `api/app/Http/Resources/ShipmentResource.php`
- Crear: `api/app/Http/Controllers/Shipments/ShipmentController.php`
- Modificar: `api/routes/api.php`
- Test: `api/tests/Feature/Shipments/ShipmentStateMachineTest.php`, `ShipmentVisibilityTest.php`, `ShipmentDetailTest.php`

**Interfaces:**
- Consume: `Pharmacy::scopeVisibleTo()`, `User::hasAllPharmacies()`, `User::isOwner()`, modelos y helpers de la tarea 1.
- Produce:
  - `Shipment::scopeVisibleTo(Builder $query, User $user): void` e `isVisibleTo(User $user): bool` (incluye la papelera).
  - `ShipmentStateMachine::{TRANSITIONS, NOT_EDITABLE, can(string $action, string $status): bool, target(string $action, string $status): string, isFinal(string $status): bool, isEditable(string $status): bool, assertEditable(string $status): void}`. Acciones: `publish`, `depart`, `deliver`, `fail`, `return`, `cancel`. `target()` lanza `ApiException::invalidTransition()`.
  - `ShipmentAbilities::for(Shipment $shipment, User $viewer): array<string, bool>` con las 11 claves del contrato.
  - `ShipmentPolicy`: `viewAny`, `create`, `assignDriver` (bool) y `view`, `update`, `delete`, `restore`, `forceDelete`, `publish`, `depart`, `deliver`, `fail`, `registerReturn`, `cancel`, `addTemperature`, `addPhoto`, `downloadPdf` (`Response`: 404 si no se ve; 403 si falta el permiso).
  - `ShipmentResource::detail(Shipment $shipment): self` y `ShipmentResource::person(?User $user): ?array{id: int, name: string}`.
  - `ShipmentController::show()`; las tareas 5 (con `actor()`), 6 y 11 añaden métodos.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Shipments/ShipmentStateMachineTest.php`:

```php
<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Models\Shipment;
use App\Support\Api\ErrorCode;
use App\Support\Shipments\ShipmentStateMachine;

it('conoce las transiciones de la especificación y nada más', function () {
    $allowed = [];

    foreach (['publish', 'depart', 'deliver', 'fail', 'return', 'cancel'] as $action) {
        foreach (array_keys(Shipment::STATUS_LABELS) as $status) {
            if (ShipmentStateMachine::can($action, $status)) {
                $allowed[] = "{$action}:{$status}→".ShipmentStateMachine::target($action, $status);
            }
        }
    }

    expect($allowed)->toBe([
        'publish:draft→pending',
        'depart:pending→in_transit',
        'deliver:in_transit→delivered',
        'fail:in_transit→failed',
        'return:in_transit→returned',
        'cancel:draft→cancelled',
        'cancel:pending→cancelled',
    ]);
});

it('una transición no permitida es un 422 INVALID_TRANSITION con el estado en español', function () {
    try {
        ShipmentStateMachine::target('publish', Shipment::STATUS_IN_TRANSIT);
        $this->fail('Debía lanzar ApiException.');
    } catch (ApiException $e) {
        expect($e->errorCode)->toBe(ErrorCode::InvalidTransition)
            ->and($e->status)->toBe(422)
            ->and($e->getMessage())->toBe('No se puede publicar un albarán en estado «En ruta».');
    }
});

it('solo se editan borradores y pendientes; los cuatro cierres son finales', function () {
    expect(ShipmentStateMachine::isEditable('draft'))->toBeTrue()
        ->and(ShipmentStateMachine::isEditable('pending'))->toBeTrue()
        ->and(ShipmentStateMachine::isEditable('in_transit'))->toBeFalse()
        ->and(array_values(array_filter(array_keys(Shipment::STATUS_LABELS), ShipmentStateMachine::isFinal(...))))
        ->toBe(['delivered', 'failed', 'cancelled', 'returned']);

    expect(fn () => ShipmentStateMachine::assertEditable('delivered'))
        ->toThrow(ApiException::class, 'Solo se pueden editar albaranes en borrador o pendientes.');
});
```

`api/tests/Feature/Shipments/ShipmentVisibilityTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Gate;

/**
 * Farmacias A y B. Farmacéutico y dos conductores en A. Albaranes: 0001 borrador del conductor (A), 0002 pendiente del
 * conductor (A), 0003 en ruta del otro conductor (A) y 0004 entregado del conductor en B (que el conductor no ve).
 *
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, owner: User, pharmacist: User, driver: User, otherDriver: User, technician: User, draft: Shipment, mine: Shipment, others: Shipment, mineInB: Shipment}
 */
function shipmentVisibilityScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER);
    $otherDriver = makeTenantUser($tenant, role: BaseRole::DRIVER);
    $technician = makeTenantUser($tenant, role: BaseRole::TECHNICIAN);
    foreach ([$pharmacist, $driver, $otherDriver, $technician] as $user) {
        $user->pharmacies()->attach($a->id);
    }
    $centerA = makeCenter($tenant, [$a]);
    $centerB = makeCenter($tenant, [$b]);
    $draft = makeShipment($tenant, $a, $centerA, ['code' => 'ALB-2026-0001', 'driver_id' => $driver->id]);
    $mine = makeShipment($tenant, $a, $centerA, ['code' => 'ALB-2026-0002', 'driver_id' => $driver->id, 'status' => Shipment::STATUS_PENDING]);
    $others = makeShipment($tenant, $a, $centerA, ['code' => 'ALB-2026-0003', 'driver_id' => $otherDriver->id, 'status' => Shipment::STATUS_IN_TRANSIT]);
    $mineInB = makeShipment($tenant, $b, $centerB, ['code' => 'ALB-2026-0004', 'driver_id' => $driver->id, 'status' => Shipment::STATUS_DELIVERED]);

    return compact('tenant', 'a', 'b', 'owner', 'pharmacist', 'driver', 'otherDriver', 'technician', 'draft', 'mine', 'others', 'mineInB');
}

/**
 * @return list<string>
 */
function visibleShipmentCodes(Tenant $tenant, User $user): array
{
    return inTenant($tenant, fn () => Shipment::query()->visibleTo($user)->orderBy('code')->pluck('code')->map(fn ($code): string => (string) $code)->all());
}

it('el titular ve todos los albaranes aunque su rol incluya shipments.view_assigned_only', function () {
    $s = shipmentVisibilityScenario();

    expect(inTenant($s['tenant'], fn () => $s['owner']->checkPermissionTo('shipments.view_assigned_only')))->toBeTrue()
        ->and(visibleShipmentCodes($s['tenant'], $s['owner']))->toBe(['ALB-2026-0001', 'ALB-2026-0002', 'ALB-2026-0003', 'ALB-2026-0004']);
});

it('el farmacéutico ve los albaranes de sus farmacias, también los borradores', function () {
    $s = shipmentVisibilityScenario();

    expect(visibleShipmentCodes($s['tenant'], $s['pharmacist']))->toBe(['ALB-2026-0001', 'ALB-2026-0002', 'ALB-2026-0003']);
});

it('el conductor ve solo los suyos de sus farmacias y nunca los borradores', function () {
    $s = shipmentVisibilityScenario();

    expect(visibleShipmentCodes($s['tenant'], $s['driver']))->toBe(['ALB-2026-0002'])
        ->and(visibleShipmentCodes($s['tenant'], $s['otherDriver']))->toBe(['ALB-2026-0003']);
});

it('un conductor con acceso a todas las farmacias ve los suyos de cualquier farmacia, salvo los borradores', function () {
    $s = shipmentVisibilityScenario();
    inTenant($s['tenant'], fn () => $s['driver']->givePermissionTo('pharmacies.access_all'));

    expect(visibleShipmentCodes($s['tenant'], $s['driver']->fresh()))->toBe(['ALB-2026-0002', 'ALB-2026-0004']);
});

it('al quitarle la farmacia, el conductor deja de ver sus albaranes de esa farmacia', function () {
    $s = shipmentVisibilityScenario();
    $s['driver']->pharmacies()->detach($s['a']->id);

    expect(visibleShipmentCodes($s['tenant'], $s['driver']))->toBe([]);
});

it('isVisibleTo incluye la papelera; el scope, solo con onlyTrashed', function () {
    $s = shipmentVisibilityScenario();

    inTenant($s['tenant'], function () use ($s): void {
        $s['mine']->delete();

        expect($s['mine']->isVisibleTo($s['driver']))->toBeTrue()
            ->and($s['draft']->isVisibleTo($s['driver']))->toBeFalse()
            ->and(Shipment::query()->visibleTo($s['driver'])->count())->toBe(0)
            ->and(Shipment::onlyTrashed()->visibleTo($s['driver'])->count())->toBe(1);
    });
});

it('la Policy responde 404 si no ve el albarán y 403 si lo ve sin permiso', function () {
    $s = shipmentVisibilityScenario();
    $inspect = fn (User $user, string $ability, Shipment $shipment) => inTenant($s['tenant'], fn () => Gate::forUser($user)->inspect($ability, $shipment));

    expect($inspect($s['driver'], 'view', $s['draft'])->status())->toBe(404)
        ->and($inspect($s['driver'], 'view', $s['others'])->status())->toBe(404)
        ->and($inspect($s['driver'], 'view', $s['mine'])->allowed())->toBeTrue()
        ->and($inspect($s['driver'], 'depart', $s['mine'])->allowed())->toBeTrue()
        ->and($inspect($s['driver'], 'update', $s['mine'])->denied())->toBeTrue()
        ->and($inspect($s['driver'], 'update', $s['mine'])->status())->toBeNull()
        ->and($inspect($s['driver'], 'cancel', $s['mine'])->status())->toBeNull()
        ->and($inspect($s['pharmacist'], 'view', $s['mineInB'])->status())->toBe(404)
        ->and($inspect($s['pharmacist'], 'registerReturn', $s['others'])->allowed())->toBeTrue()
        ->and($inspect($s['pharmacist'], 'forceDelete', $s['draft'])->denied())->toBeTrue()
        ->and($inspect($s['pharmacist'], 'forceDelete', $s['draft'])->status())->toBeNull()
        ->and($inspect($s['owner'], 'forceDelete', $s['mineInB'])->allowed())->toBeTrue()
        ->and($inspect($s['technician'], 'view', $s['draft'])->status())->toBeNull();

    inTenant($s['tenant'], function () use ($s): void {
        expect(Gate::forUser($s['technician'])->allows('viewAny', Shipment::class))->toBeFalse()
            ->and(Gate::forUser($s['driver'])->allows('viewAny', Shipment::class))->toBeTrue()
            ->and(Gate::forUser($s['driver'])->allows('create', Shipment::class))->toBeFalse()
            ->and(Gate::forUser($s['driver'])->allows('assignDriver', Shipment::class))->toBeFalse()
            ->and(Gate::forUser($s['pharmacist'])->allows('assignDriver', Shipment::class))->toBeTrue();
    });
});
```

`api/tests/Feature/Shipments/ShipmentDetailTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Laravel\Sanctum\Sanctum;

/**
 * «Farmacia Norte» con el farmacéutico y la conductora Ana Ruiz. ALB-2026-0007 en ruta hacia «Residencia Los Olivos»,
 * con dos líneas (guardadas en desorden), una lectura de 27,5 °C y dos filas de historial.
 *
 * @return array{tenant: Tenant, a: Pharmacy, owner: User, pharmacist: User, driver: User, technician: User, center: Center, shipment: Shipment}
 */
function shipmentDetailScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Titular']);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz', 'email' => 'ana@farmacianorte.es']);
    $technician = makeTenantUser($tenant, role: BaseRole::TECHNICIAN);
    foreach ([$pharmacist, $driver, $technician] as $user) {
        $user->pharmacies()->attach($a->id);
    }
    $center = makeCenter($tenant, [$a], ['nombre_centro' => 'Residencia Los Olivos', 'direccion' => 'C/ Mayor 1', 'ciudad' => 'Sevilla']);
    $shipment = makeShipment($tenant, $a, $center, [
        'code' => 'ALB-2026-0007', 'status' => Shipment::STATUS_IN_TRANSIT, 'driver_id' => $driver->id,
        'has_room_cooler' => true, 'room_cooler_serial' => 'R-9', 'created_by' => $owner->id,
        'scheduled_at' => '2026-10-10 08:00:00', 'departed_at' => '2026-10-10 08:30:00',
    ]);

    inTenant($tenant, function () use ($shipment, $owner, $driver): void {
        $shipment->items()->create(['position' => 1, 'name' => 'Paracetamol 1g', 'quantity' => 1]);
        $shipment->items()->create(['position' => 0, 'name' => 'Omeprazol 20mg', 'national_code' => '123456', 'quantity' => 2, 'batch' => 'L1', 'expiry_date' => '2027-01-31']);
        $shipment->temperatureLogs()->create(['cooler_type' => 'room', 'temp_celsius' => 27.5, 'recorded_at' => '2026-10-10 08:30:00', 'is_out_of_range' => true, 'recorded_by' => $driver->id]);
        $shipment->statusHistory()->create(['from_status' => 'pending', 'to_status' => 'in_transit', 'changed_by' => $driver->id, 'changed_at' => '2026-10-10 08:30:00']);
        $shipment->statusHistory()->create(['from_status' => null, 'to_status' => 'draft', 'changed_by' => $owner->id, 'changed_at' => '2026-10-09 12:00:00']);
    });

    return compact('tenant', 'a', 'owner', 'pharmacist', 'driver', 'technician', 'center', 'shipment');
}

/**
 * @param  array<string, mixed>  $attributes
 */
function updateShipmentRow(Tenant $tenant, Shipment $shipment, array $attributes): void
{
    inTenant($tenant, fn () => $shipment->forceFill($attributes)->save());
}

it('la ficha trae destino, conductor, líneas, temperaturas, rangos, historial y abilities (contrato)', function () {
    $s = shipmentDetailScenario();
    Sanctum::actingAs($s['driver']);

    $this->getJson("/api/shipments/{$s['shipment']->id}")->assertOk()
        ->assertJsonPath('data.code', 'ALB-2026-0007')
        ->assertJsonPath('data.type', 'residencia')
        ->assertJsonPath('data.status', 'in_transit')
        ->assertJsonPath('data.pharmacy', ['id' => $s['a']->id, 'name' => 'Farmacia Norte'])
        ->assertJsonPath('data.center', ['id' => $s['center']->id, 'name' => 'Residencia Los Olivos', 'address' => 'C/ Mayor 1', 'city' => 'Sevilla'])
        ->assertJsonPath('data.driver', ['id' => $s['driver']->id, 'name' => 'Ana Ruiz'])
        ->assertJsonMissingPath('data.driver.email')
        ->assertJsonPath('data.scheduled_at', '2026-10-10T08:00:00+00:00')
        ->assertJsonPath('data.departed_at', '2026-10-10T08:30:00+00:00')
        ->assertJsonPath('data.arrived_at', null)
        ->assertJsonPath('data.room_cooler_serial', 'R-9')
        ->assertJsonPath('data.items.0.name', 'Omeprazol 20mg')
        ->assertJsonPath('data.items.0.expiry_date', '2027-01-31')
        ->assertJsonPath('data.items.0.is_returned', false)
        ->assertJsonPath('data.items.1.name', 'Paracetamol 1g')
        ->assertJsonPath('data.temperature_logs.0.cooler_type', 'room')
        ->assertJsonPath('data.temperature_logs.0.temp_celsius', 27.5)
        ->assertJsonPath('data.temperature_logs.0.is_out_of_range', true)
        ->assertJsonPath('data.temperature_logs.0.source', 'manual')
        ->assertJsonPath('data.temperature_logs.0.recorded_by', ['id' => $s['driver']->id, 'name' => 'Ana Ruiz'])
        ->assertJsonPath('data.temperature_ranges', ['room' => ['min' => 15, 'max' => 25], 'cold_chain' => ['min' => 2, 'max' => 8]])
        ->assertJsonPath('data.signature', null)
        ->assertJsonPath('data.photos', [])
        ->assertJsonPath('data.status_history.0.to_status', 'draft')
        ->assertJsonPath('data.status_history.0.from_status', null)
        ->assertJsonPath('data.status_history.0.changed_by', ['id' => $s['owner']->id, 'name' => 'Olga Titular'])
        ->assertJsonPath('data.status_history.1.to_status', 'in_transit')
        ->assertJsonPath('data.created_by', ['id' => $s['owner']->id, 'name' => 'Olga Titular'])
        ->assertJsonPath('data.deleted_at', null)
        ->assertJsonPath('data.abilities', [
            'update' => false, 'delete' => false, 'publish' => false, 'depart' => false, 'deliver' => true, 'fail' => true,
            'return' => true, 'cancel' => false, 'add_temperature' => true, 'add_photo' => true, 'download_pdf' => true,
        ]);
});

it('el email del conductor solo va a quien puede ver usuarios', function () {
    $s = shipmentDetailScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->getJson("/api/shipments/{$s['shipment']->id}")->assertOk()
        ->assertJsonPath('data.driver.email', 'ana@farmacianorte.es');
});

it('las abilities combinan permiso y estado', function () {
    $s = shipmentDetailScenario();
    Sanctum::actingAs($s['pharmacist']);
    $abilities = fn () => $this->getJson("/api/shipments/{$s['shipment']->id}")->assertOk()->json('data.abilities');

    updateShipmentRow($s['tenant'], $s['shipment'], ['status' => Shipment::STATUS_DRAFT]);
    expect($abilities())->toBe([
        'update' => true, 'delete' => true, 'publish' => true, 'depart' => false, 'deliver' => false, 'fail' => false,
        'return' => false, 'cancel' => true, 'add_temperature' => true, 'add_photo' => true, 'download_pdf' => true,
    ]);

    updateShipmentRow($s['tenant'], $s['shipment'], ['status' => Shipment::STATUS_PENDING]);
    expect($abilities())->toBe([
        'update' => true, 'delete' => false, 'publish' => false, 'depart' => true, 'deliver' => false, 'fail' => false,
        'return' => false, 'cancel' => true, 'add_temperature' => true, 'add_photo' => true, 'download_pdf' => true,
    ]);

    updateShipmentRow($s['tenant'], $s['shipment'], ['status' => Shipment::STATUS_DELIVERED]);
    expect($abilities())->toBe([
        'update' => false, 'delete' => true, 'publish' => false, 'depart' => false, 'deliver' => false, 'fail' => false,
        'return' => false, 'cancel' => false, 'add_temperature' => false, 'add_photo' => false, 'download_pdf' => true,
    ]);
});

it('un albarán de la papelera se puede ver, con todas las abilities a false salvo el PDF', function () {
    $s = shipmentDetailScenario();
    updateShipmentRow($s['tenant'], $s['shipment'], ['status' => Shipment::STATUS_DRAFT]);
    inTenant($s['tenant'], fn () => $s['shipment']->delete());
    Sanctum::actingAs($s['owner']);

    $response = $this->getJson("/api/shipments/{$s['shipment']->id}")->assertOk();

    expect($response->json('data.deleted_at'))->not->toBeNull()
        ->and(array_keys(array_filter((array) $response->json('data.abilities'))))->toBe(['download_pdf']);
});

it('404 si no se ve el albarán y 403 sin shipments.view; aislado entre clientes', function () {
    $s = shipmentDetailScenario();
    updateShipmentRow($s['tenant'], $s['shipment'], ['status' => Shipment::STATUS_DRAFT]);

    Sanctum::actingAs($s['driver']);
    $this->getJson("/api/shipments/{$s['shipment']->id}")->assertNotFound();
    Sanctum::actingAs($s['technician']);
    $this->getJson("/api/shipments/{$s['shipment']->id}")->assertForbidden();

    assertTenantIsolation($this, shipmentDetailScenario()['owner'], $s['shipment']->id, ['show' => '/api/shipments/{id}']);
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Shipments`
Resultado esperado: FAIL con `Class "App\Support\Shipments\ShipmentStateMachine" not found`, `Call to undefined method …visibleTo()` y 404 en `GET /api/shipments/{id}`.

- [ ] **Paso 3: Implementar la visibilidad**

`api/app/Models/Shipment.php`: añadir `use Illuminate\Database\Eloquent\Builder;` y estos métodos tras `photos()`:

```php
    /**
     * Visibilidad (hito 5, §3.4): sin pharmacies.access_all, los albaranes de las farmacias visibles; con
     * shipments.view_assigned_only (salvo el Titular, que tiene todos los permisos y lo ve todo), además, solo aquellos
     * de los que es conductor y que no son borradores.
     *
     * @param  Builder<Shipment>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->hasAllPharmacies()) {
            $query->whereIn($this->qualifyColumn('pharmacy_id'), Pharmacy::query()->visibleTo($user)->select('pharmacies.id'));
        }

        if (! $user->isOwner() && $user->checkPermissionTo('shipments.view_assigned_only')) {
            $query->where($this->qualifyColumn('driver_id'), $user->id)
                ->where($this->qualifyColumn('status'), '!=', self::STATUS_DRAFT);
        }
    }

    /**
     * El mismo scope sobre esta fila, también si está en la papelera (lo usan la Policy, restaurar y el PDF).
     */
    public function isVisibleTo(User $user): bool
    {
        return self::withTrashed()->visibleTo($user)->whereKey($this->id)->exists();
    }
```

- [ ] **Paso 4: Máquina de estados y abilities**

`api/app/Support/Shipments/ShipmentStateMachine.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Shipments;

use App\Exceptions\ApiException;
use App\Models\Shipment;

/**
 * Único sitio que conoce las transiciones de un albarán (hito 5, §3.2). La usan ShipmentWorkflow (que bloquea la fila y
 * revalida el estado dentro de la transacción) y ShipmentAbilities (botones de la ficha).
 */
final class ShipmentStateMachine
{
    /** Acción → estados de origen y estado de destino. */
    public const TRANSITIONS = [
        'publish' => ['from' => [Shipment::STATUS_DRAFT], 'to' => Shipment::STATUS_PENDING],
        'depart' => ['from' => [Shipment::STATUS_PENDING], 'to' => Shipment::STATUS_IN_TRANSIT],
        'deliver' => ['from' => [Shipment::STATUS_IN_TRANSIT], 'to' => Shipment::STATUS_DELIVERED],
        'fail' => ['from' => [Shipment::STATUS_IN_TRANSIT], 'to' => Shipment::STATUS_FAILED],
        'return' => ['from' => [Shipment::STATUS_IN_TRANSIT], 'to' => Shipment::STATUS_RETURNED],
        'cancel' => ['from' => [Shipment::STATUS_DRAFT, Shipment::STATUS_PENDING], 'to' => Shipment::STATUS_CANCELLED],
    ];

    public const NOT_EDITABLE = 'Solo se pueden editar albaranes en borrador o pendientes.';

    private const ACTION_LABELS = [
        'publish' => 'publicar',
        'depart' => 'registrar la salida de',
        'deliver' => 'entregar',
        'fail' => 'marcar como fallido',
        'return' => 'registrar la devolución de',
        'cancel' => 'cancelar',
    ];

    private const EDITABLE = [Shipment::STATUS_DRAFT, Shipment::STATUS_PENDING];

    public static function can(string $action, string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$action]['from'] ?? [], true);
    }

    /**
     * Estado de destino de la acción desde $status, o 422 INVALID_TRANSITION.
     */
    public static function target(string $action, string $status): string
    {
        if (! self::can($action, $status)) {
            $label = Shipment::STATUS_LABELS[$status] ?? $status;

            throw ApiException::invalidTransition('No se puede '.self::ACTION_LABELS[$action]." un albarán en estado «{$label}».");
        }

        return self::TRANSITIONS[$action]['to'];
    }

    public static function isFinal(string $status): bool
    {
        return in_array($status, Shipment::FINAL_STATUSES, true);
    }

    public static function isEditable(string $status): bool
    {
        return in_array($status, self::EDITABLE, true);
    }

    public static function assertEditable(string $status): void
    {
        if (! self::isEditable($status)) {
            throw ApiException::invalidTransition(self::NOT_EDITABLE);
        }
    }
}
```

`api/app/Support/Shipments/ShipmentAbilities.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Shipments;

use App\Models\Shipment;
use App\Models\User;

/**
 * `abilities` de la ficha (contrato del hito 5): permiso + estado + no borrado. En la papelera todo es false salvo el PDF.
 * No comprueba la visibilidad: quien recibe la ficha ya ve el albarán.
 */
final class ShipmentAbilities
{
    public const PERMISSIONS = [
        'update' => 'shipments.update',
        'delete' => 'shipments.delete',
        'publish' => 'shipments.publish',
        'depart' => 'shipments.depart',
        'deliver' => 'shipments.deliver',
        'fail' => 'shipments.fail',
        'return' => 'shipments.return',
        'cancel' => 'shipments.cancel',
        'add_temperature' => 'shipments.add_temperature',
        'add_photo' => 'shipments.add_photo',
        'download_pdf' => 'shipments.download_pdf',
    ];

    /**
     * @return array<string, bool>
     */
    public static function for(Shipment $shipment, User $viewer): array
    {
        $abilities = [];

        foreach (self::PERMISSIONS as $ability => $permission) {
            $abilities[$ability] = self::allowedByState($ability, $shipment) && $viewer->checkPermissionTo($permission);
        }

        return $abilities;
    }

    private static function allowedByState(string $ability, Shipment $shipment): bool
    {
        if ($ability === 'download_pdf') {
            return true;
        }

        if ($shipment->trashed()) {
            return false;
        }

        $status = $shipment->status;

        return match ($ability) {
            'update' => ShipmentStateMachine::isEditable($status),
            'delete' => $status === Shipment::STATUS_DRAFT || ShipmentStateMachine::isFinal($status),
            'add_temperature', 'add_photo' => ! ShipmentStateMachine::isFinal($status),
            default => ShipmentStateMachine::can($ability, $status),
        };
    }
}
```

- [ ] **Paso 5: Policy**

`api/app/Policies/ShipmentPolicy.php`:

```php
<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Shipment;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * 404 si el albarán no es visible (no se revela que existe), 403 si se ve pero falta el permiso (hito 5, §3.4).
 * Las acciones no comprueban quién es el conductor: la oficina puede registrarlas en su nombre. El estado lo valida
 * ShipmentWorkflow (422 INVALID_TRANSITION), no la Policy.
 */
final class ShipmentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->checkPermissionTo('shipments.view');
    }

    public function create(User $user): bool
    {
        return $user->checkPermissionTo('shipments.create');
    }

    /**
     * Candidatos a conductor: quien crea o edita albaranes.
     */
    public function assignDriver(User $user): bool
    {
        return $user->checkPermissionTo('shipments.create') || $user->checkPermissionTo('shipments.update');
    }

    public function view(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.view');
    }

    public function update(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.update');
    }

    public function delete(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.delete');
    }

    public function restore(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.restore');
    }

    public function forceDelete(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.force_delete');
    }

    public function publish(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.publish');
    }

    public function depart(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.depart');
    }

    public function deliver(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.deliver');
    }

    public function fail(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.fail');
    }

    /**
     * Devolución (`return` es palabra reservada en PHP; la ability se llama registerReturn).
     */
    public function registerReturn(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.return');
    }

    public function cancel(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.cancel');
    }

    public function addTemperature(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.add_temperature');
    }

    public function addPhoto(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.add_photo');
    }

    public function downloadPdf(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.download_pdf');
    }

    private function authorizeOn(User $user, Shipment $shipment, string $permission): Response
    {
        if (! $shipment->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        return $user->checkPermissionTo($permission) ? Response::allow() : Response::deny();
    }
}
```

- [ ] **Paso 6: Ficha, controlador y ruta**

`api/app/Http/Resources/ShipmentResource.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\File;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShipmentStatusHistory;
use App\Models\ShipmentTemperatureLog;
use App\Models\User;
use App\Support\Shipments\ShipmentAbilities;
use App\Support\Shipments\TemperatureRanges;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Ficha del albarán (contrato del hito 5). Usar siempre ShipmentResource::detail(), que carga las relaciones.
 * `abilities` y el email del conductor dependen de quien consulta.
 *
 * @mixin Shipment
 */
class ShipmentResource extends JsonResource
{
    public static function detail(Shipment $shipment): self
    {
        $shipment->load([
            'pharmacy', 'center', 'driver', 'creator', 'items', 'signature',
            'temperatureLogs.recorder', 'photos.uploader', 'statusHistory.changer',
        ]);

        return new self($shipment);
    }

    /**
     * @return array{id: int, name: string}|null
     */
    public static function person(?User $user): ?array
    {
        return $user === null ? null : ['id' => $user->id, 'name' => trim($user->name.' '.$user->last_name)];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        assert($viewer instanceof User);
        $shipment = $this->resource;
        assert($shipment instanceof Shipment);
        $pharmacy = $shipment->pharmacy;
        assert($pharmacy instanceof Pharmacy);
        $center = $shipment->center;
        $driver = $shipment->driver;
        $signature = $shipment->signature;

        return [
            'id' => $shipment->id,
            'uuid' => $shipment->uuid,
            'code' => $shipment->code,
            'type' => $shipment->type,
            'status' => $shipment->status,
            'pharmacy' => ['id' => $pharmacy->id, 'name' => $pharmacy->name],
            'center' => $center === null ? null : [
                'id' => $center->id,
                'name' => $center->nombre_centro,
                'address' => $center->getAttribute('direccion'),
                'city' => $center->ciudad,
            ],
            // Los emails son datos personales: solo con users.view (como los técnicos de un centro).
            'driver' => $driver === null ? null : [
                'id' => $driver->id,
                'name' => trim($driver->name.' '.$driver->last_name),
                ...($viewer->checkPermissionTo('users.view') ? ['email' => $driver->email] : []),
            ],
            'scheduled_at' => $shipment->scheduled_at?->toIso8601String(),
            'departed_at' => $shipment->departed_at?->toIso8601String(),
            'arrived_at' => $shipment->arrived_at?->toIso8601String(),
            'completed_at' => $shipment->completed_at?->toIso8601String(),
            'num_packages' => $shipment->num_packages,
            'num_containers' => $shipment->num_containers,
            'container_serials' => $shipment->container_serials,
            'has_food_box' => $shipment->has_food_box,
            'has_diapers' => $shipment->has_diapers,
            'other_products' => $shipment->other_products,
            'documentation_included' => $shipment->documentation_included,
            'has_room_cooler' => $shipment->has_room_cooler,
            'room_cooler_serial' => $shipment->room_cooler_serial,
            'has_cold_chain_cooler' => $shipment->has_cold_chain_cooler,
            'cold_chain_cooler_serial' => $shipment->cold_chain_cooler_serial,
            'notes' => $shipment->notes,
            'items' => $shipment->items->map(fn (ShipmentItem $item): array => [
                'id' => $item->id,
                'position' => $item->position,
                'name' => $item->name,
                'national_code' => $item->national_code,
                'quantity' => $item->quantity,
                'batch' => $item->batch,
                'expiry_date' => $item->expiry_date?->format('Y-m-d'),
                'requires_cold_chain' => $item->requires_cold_chain,
                'is_returned' => $item->is_returned,
                'return_reason' => $item->return_reason,
                'notes' => $item->notes,
            ])->values()->all(),
            'temperature_logs' => $shipment->temperatureLogs->map(fn (ShipmentTemperatureLog $log): array => [
                'id' => $log->id,
                'cooler_type' => $log->cooler_type,
                'temp_celsius' => (float) $log->temp_celsius,
                'recorded_at' => $log->recorded_at->toIso8601String(),
                'is_out_of_range' => $log->is_out_of_range,
                'source' => $log->source,
                'recorded_by' => self::person($log->recorder),
                'notes' => $log->notes,
            ])->values()->all(),
            'temperature_ranges' => TemperatureRanges::all(),
            'signature' => $signature === null ? null : [
                'signer_name' => $signature->signer_name,
                'signer_id_document' => $signature->signer_id_document,
                'signed_at' => $signature->signed_at->toIso8601String(),
                'file_id' => $signature->file_id,
            ],
            'photos' => $shipment->photos->map(fn (File $photo): array => [
                'id' => $photo->id,
                'file_id' => $photo->id,
                'original_name' => $photo->original_name,
                'created_at' => $photo->created_at?->toIso8601String(),
                'uploaded_by' => self::person($photo->uploader),
            ])->values()->all(),
            'status_history' => $shipment->statusHistory->map(fn (ShipmentStatusHistory $row): array => [
                'id' => $row->id,
                'from_status' => $row->from_status,
                'to_status' => $row->to_status,
                'reason' => $row->reason,
                'changed_at' => $row->changed_at->toIso8601String(),
                'changed_by' => self::person($row->changer),
            ])->values()->all(),
            'abilities' => ShipmentAbilities::for($shipment, $viewer),
            'created_by' => self::person($shipment->creator),
            'created_at' => $shipment->created_at?->toIso8601String(),
            'updated_at' => $shipment->updated_at?->toIso8601String(),
            'deleted_at' => $shipment->deleted_at?->toIso8601String(),
        ];
    }
}
```

`api/app/Http/Controllers/Shipments/ShipmentController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shipments;

use App\Http\Controllers\Controller;
use App\Http\Resources\ShipmentResource;
use App\Models\Shipment;

class ShipmentController extends Controller
{
    /**
     * También un albarán de la papelera (la ruta lleva withTrashed): la ficha trae deleted_at y sus abilities a false.
     */
    public function show(Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail($shipment);
    }
}
```

`api/routes/api.php`: añadir a los `use` `use App\Http\Controllers\Shipments\ShipmentController;` y `use App\Models\Shipment;`, y al final del grupo `tenant` (tras `/center-invitations/{centerInvitation}/resend`):

```php
    Route::get('/shipments/{shipment}', [ShipmentController::class, 'show'])->withTrashed()->can('view', 'shipment');
```

- [ ] **Paso 7: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Shipments tests/Feature/Security/RouteAuditTest.php`
Resultado esperado: PASS.

- [ ] **Paso 8: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): visibilidad de albaranes, ShipmentPolicy, máquina de estados y ficha

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 3: Conductores asignables (`DriverEligibility`) y `GET /shipments/driver-candidates`

**Archivos:**
- Crear: `api/app/Services/Shipments/DriverEligibility.php`
- Crear: `api/app/Http/Requests/Shipments/DriverCandidatesRequest.php`
- Crear: `api/app/Http/Controllers/Shipments/DriverCandidatesController.php`
- Modificar: `api/routes/api.php`
- Test: `api/tests/Feature/Shipments/DriverCandidatesTest.php`

**Interfaces:**
- Consume: `User::inCurrentTenant()`, `User::visibleTo()`, relaciones `roles`/`permissions` de Spatie (equipo = cliente), `ShipmentResource::person()`, `TenantExists`, `VisibleTo`.
- Produce:
  - `DriverEligibility::NOT_ASSIGNABLE`, `DriverEligibility::MISSING` (mensajes de `driver_id`).
  - `DriverEligibility::eligible(int $pharmacyId): Builder<User>`: activos del cliente, con `shipments.deliver` (por rol o directo) y que ven la farmacia (asignada o `pharmacies.access_all`).
  - `DriverEligibility::candidates(int $pharmacyId, User $actor): Builder<User>`: además visibles para `$actor` (`User::visibleTo`); sin `users.view`, solo `$actor`.
  - `DriverEligibility::canDeliver(int $driverId, int $pharmacyId): bool` y `canAssign(int $driverId, int $pharmacyId, User $actor): bool`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Shipments/DriverCandidatesTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Shipments\DriverEligibility;
use App\Support\Permissions\BaseRole;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Farmacias A y B. En A: farmacéutico (Pablo), conductora (Ana), conductor desactivado (Iván), técnico (Teo) y un
 * administrativo con solo shipments.create (Cleo, sin users.view). En B: conductor (Bruno). El Titular (Olga) no tiene
 * farmacias asignadas pero sí acceso a todas.
 *
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, owner: User, pharmacist: User, driver: User, inactive: User, technician: User, clerk: User, driverB: User}
 */
function driverCandidatesScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Titular']);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['name' => 'Pablo', 'last_name' => 'Farmacéutico']);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $inactive = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Iván', 'last_name' => 'Inactivo', 'active' => false]);
    $technician = makeTenantUser($tenant, role: BaseRole::TECHNICIAN, attributes: ['name' => 'Teo', 'last_name' => 'Técnico']);
    $clerk = makeTenantUser($tenant, ['shipments.view', 'shipments.create'], attributes: ['name' => 'Cleo', 'last_name' => 'Oficina']);
    $driverB = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Bruno', 'last_name' => 'Bajo']);
    foreach ([$pharmacist, $driver, $inactive, $technician, $clerk] as $user) {
        $user->pharmacies()->attach($a->id);
    }
    $driverB->pharmacies()->attach($b->id);

    return compact('tenant', 'a', 'b', 'owner', 'pharmacist', 'driver', 'inactive', 'technician', 'clerk', 'driverB');
}

/**
 * @return list<string>
 */
function candidateNames(TestCase $test, User $actor, int $pharmacyId): array
{
    Sanctum::actingAs($actor);

    return (array) $test->getJson("/api/shipments/driver-candidates?pharmacy_id={$pharmacyId}")->assertOk()->json('data.*.name');
}

it('lista los conductores asignables de la farmacia, ordenados por nombre', function () {
    $s = driverCandidatesScenario();

    expect(candidateNames($this, $s['owner'], $s['a']->id))->toBe(['Ana Ruiz', 'Olga Titular', 'Pablo Farmacéutico'])
        ->and(candidateNames($this, $s['owner'], $s['b']->id))->toBe(['Bruno Bajo', 'Olga Titular']);

    Sanctum::actingAs($s['owner']);
    $this->getJson("/api/shipments/driver-candidates?pharmacy_id={$s['a']->id}")->assertOk()
        ->assertJsonPath('data.0', ['id' => $s['driver']->id, 'name' => 'Ana Ruiz']);
});

it('quien asigna solo ve candidatos que puede ver (el Titular sin farmacias no es visible para el farmacéutico)', function () {
    $s = driverCandidatesScenario();

    expect(candidateNames($this, $s['pharmacist'], $s['a']->id))->toBe(['Ana Ruiz', 'Pablo Farmacéutico']);
});

it('sin users.view, quien asigna solo puede asignarse a sí mismo', function () {
    $s = driverCandidatesScenario();

    expect(candidateNames($this, $s['clerk'], $s['a']->id))->toBe([]);

    inTenant($s['tenant'], fn () => $s['clerk']->givePermissionTo('shipments.deliver'));

    expect(candidateNames($this, $s['clerk']->fresh(), $s['a']->id))->toBe(['Cleo Oficina']);
});

it('pharmacy_id es obligatorio y debe ser una farmacia visible; sin crear ni editar albaranes, 403', function () {
    $s = driverCandidatesScenario();

    Sanctum::actingAs($s['pharmacist']);
    $this->getJson('/api/shipments/driver-candidates')->assertStatus(422)->assertJsonValidationErrors('pharmacy_id');
    $this->getJson("/api/shipments/driver-candidates?pharmacy_id={$s['b']->id}")->assertStatus(422)->assertJsonValidationErrors('pharmacy_id');

    Sanctum::actingAs($s['driver']);
    $this->getJson("/api/shipments/driver-candidates?pharmacy_id={$s['a']->id}")->assertForbidden();
});

it('canDeliver no mira quién asigna; canAssign, sí', function () {
    $s = driverCandidatesScenario();

    inTenant($s['tenant'], function () use ($s): void {
        $drivers = app(DriverEligibility::class);

        expect($drivers->canDeliver($s['owner']->id, $s['a']->id))->toBeTrue()
            ->and($drivers->canAssign($s['owner']->id, $s['a']->id, $s['pharmacist']))->toBeFalse()
            ->and($drivers->canDeliver($s['inactive']->id, $s['a']->id))->toBeFalse()
            ->and($drivers->canDeliver($s['technician']->id, $s['a']->id))->toBeFalse()
            ->and($drivers->canDeliver($s['driverB']->id, $s['a']->id))->toBeFalse()
            ->and($drivers->canAssign($s['driver']->id, $s['a']->id, $s['pharmacist']))->toBeTrue();
    });
});

it('no revela farmacias ni conductores de otro cliente', function () {
    $s = driverCandidatesScenario();

    assertTenantIsolation($this, driverCandidatesScenario()['owner'], $s['a']->id, [
        'link' => [['GET', '/api/shipments/driver-candidates?pharmacy_id={id}', [], 'pharmacy_id']],
    ]);
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Shipments/DriverCandidatesTest.php`
Resultado esperado: FAIL con 404 en `/api/shipments/driver-candidates` (la ruta `{shipment}` lo captura) y `Class "App\Services\Shipments\DriverEligibility" not found`.

- [ ] **Paso 3: Implementar**

`api/app/Services/Shipments/DriverEligibility.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Shipments;

use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Conductor asignable (hito 5, §2): usuario activo del cliente con shipments.deliver que ve la farmacia del albarán.
 * Para asignarlo, además, debe ser visible para quien asigna; sin users.view, solo puede asignarse a sí mismo.
 * El permiso cuenta por rol o directo (como checkPermissionTo); las consultas van con el equipo del cliente actual.
 */
final class DriverEligibility
{
    public const NOT_ASSIGNABLE = 'Este conductor no se puede asignar: debe estar activo, poder confirmar entregas y tener acceso a la farmacia del albarán.';

    public const MISSING = 'Asigna un conductor antes de publicar el albarán.';

    /**
     * @return Builder<User>
     */
    public function eligible(int $pharmacyId): Builder
    {
        return User::query()->inCurrentTenant()
            ->where('users.active', true)
            ->where(self::havingPermission('shipments.deliver'))
            ->where(fn (Builder $q) => $q
                ->whereIn('users.id', DB::table('pharmacy_user')->where('pharmacy_id', $pharmacyId)->select('user_id'))
                ->orWhere(self::havingPermission('pharmacies.access_all')));
    }

    /**
     * @return Builder<User>
     */
    public function candidates(int $pharmacyId, User $actor): Builder
    {
        $query = $this->eligible($pharmacyId);

        return $actor->checkPermissionTo('users.view')
            ? $query->whereIn('users.id', User::query()->visibleTo($actor)->select('users.id'))
            : $query->whereKey($actor->id);
    }

    /**
     * El conductor puede hacer el reparto (publicar, cambiar la farmacia sin cambiar de conductor).
     */
    public function canDeliver(int $driverId, int $pharmacyId): bool
    {
        return $this->eligible($pharmacyId)->whereKey($driverId)->exists();
    }

    /**
     * Quien asigna puede elegir a este conductor (alta y cambio de conductor).
     */
    public function canAssign(int $driverId, int $pharmacyId, User $actor): bool
    {
        return $this->candidates($pharmacyId, $actor)->whereKey($driverId)->exists();
    }

    /**
     * Grupo «(su rol tiene el permiso OR lo tiene directo)». Las relaciones de Spatie filtran por el equipo actual.
     */
    private static function havingPermission(string $permission): Closure
    {
        return fn (Builder $query) => $query
            ->whereHas('roles', fn (Builder $roles) => $roles
                ->whereHas('permissions', fn (Builder $p) => $p->where('permissions.name', $permission)))
            ->orWhereHas('permissions', fn (Builder $p) => $p->where('permissions.name', $permission));
    }
}
```

`api/app/Http/Requests/Shipments/DriverCandidatesRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Shipments;

use App\Models\Pharmacy;
use App\Models\User;
use App\Rules\TenantExists;
use App\Rules\VisibleTo;
use Illuminate\Foundation\Http\FormRequest;

class DriverCandidatesRequest extends FormRequest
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
            'pharmacy_id' => ['bail', 'required', 'integer', new TenantExists(Pharmacy::class), new VisibleTo(Pharmacy::class, $actor)],
        ];
    }

    public function pharmacyId(): int
    {
        return (int) $this->validated('pharmacy_id');
    }
}
```

`api/app/Http/Controllers/Shipments/DriverCandidatesController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shipments;

use App\Http\Controllers\Controller;
use App\Http\Requests\Shipments\DriverCandidatesRequest;
use App\Http\Resources\ShipmentResource;
use App\Models\User;
use App\Services\Shipments\DriverEligibility;
use Illuminate\Http\JsonResponse;

/**
 * Candidatos a conductor de una farmacia (selector del formulario). Sin paginar: son pocos por farmacia.
 */
class DriverCandidatesController extends Controller
{
    public function __invoke(DriverCandidatesRequest $request, DriverEligibility $drivers): JsonResponse
    {
        $actor = $request->user();
        assert($actor instanceof User);

        $users = $drivers->candidates($request->pharmacyId(), $actor)
            ->orderBy('users.name')->orderBy('users.last_name')->orderBy('users.id')
            ->get();

        return response()->json(['data' => $users->map(fn (User $user): ?array => ShipmentResource::person($user))->values()->all()]);
    }
}
```

`api/routes/api.php`: añadir `use App\Http\Controllers\Shipments\DriverCandidatesController;` e insertar **antes** de la ruta `GET /shipments/{shipment}`:

```php
    Route::get('/shipments/driver-candidates', DriverCandidatesController::class)->can('assignDriver', Shipment::class);
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Shipments tests/Feature/Security/RouteAuditTest.php`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): conductores asignables y candidatos a conductor por farmacia

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 4: Acciones con historial: publicar, fallida, devolución y cancelar (`ShipmentWorkflow`)

**Archivos:**
- Crear: `api/app/Services/Shipments/ShipmentWorkflow.php`
- Crear: `api/app/Http/Requests/Shipments/FailShipmentRequest.php`, `ReturnShipmentRequest.php`, `CancelShipmentRequest.php`
- Crear: `api/app/Http/Controllers/Shipments/ShipmentActionController.php`
- Modificar: `api/routes/api.php`
- Test: `api/tests/Feature/Shipments/ShipmentTransitionsTest.php`

**Interfaces:**
- Consume: `ShipmentStateMachine::target()`, `ShipmentStatusHistory::record()`, `DriverEligibility::{canDeliver, NOT_ASSIGNABLE, MISSING}`, `TenantLock::acquire()`, `ShipmentResource::detail()`.
- Produce:
  - `ShipmentWorkflow::publish(Shipment $shipment, User $actor): Shipment` (bloquea el cliente; exige conductor que pueda repartir).
  - `ShipmentWorkflow::fail(Shipment, User, string $reason): Shipment`, `markReturned(Shipment, User, string $reason, list<int> $itemIds): Shipment`, `cancel(Shipment, User, ?string $reason): Shipment`.
  - `ShipmentWorkflow::transition(Shipment $shipment, string $action, User $actor, ?string $reason, ?callable $apply = null): Shipment` (privado): `DB::transaction` → fila con `lockForUpdate` → `ShipmentStateMachine::target()` → `$apply($locked)` → estado, `updated_by`, `completed_at` (si el destino es final y nadie lo fijó) → historial. Lo usan también `depart`/`deliver` (tarea 7).
  - Mensaje `ReturnShipmentRequest::ITEM_NOT_IN_SHIPMENT` = «Esta línea no pertenece al albarán.».
  - `ShipmentActionController::{publish, fail, registerReturn, cancel}`; la tarea 7 añade `depart` y `deliver`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Shipments/ShipmentTransitionsTest.php`:

```php
<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Shipments\DriverEligibility;
use App\Services\Shipments\ShipmentWorkflow;
use App\Support\Api\ErrorCode;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * @return array{tenant: Tenant, a: Pharmacy, owner: User, pharmacist: User, driver: User, center: Center}
 */
function workflowScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER);
    $pharmacist->pharmacies()->attach($a->id);
    $driver->pharmacies()->attach($a->id);
    $center = makeCenter($tenant, [$a]);

    return compact('tenant', 'a', 'owner', 'pharmacist', 'driver', 'center');
}

/**
 * @param  array{tenant: Tenant, a: Pharmacy, driver: User, center: Center}  $s
 * @param  array<string, mixed>  $attributes
 */
function workflowShipment(array $s, string $status, array $attributes = []): Shipment
{
    return makeShipment($s['tenant'], $s['a'], $s['center'], ['status' => $status, 'driver_id' => $s['driver']->id, ...$attributes]);
}

/**
 * @return list<array{0: string|null, 1: string, 2: string|null}>
 */
function shipmentHistoryRows(Tenant $tenant, Shipment $shipment): array
{
    return inTenant($tenant, fn () => $shipment->statusHistory()->get()
        ->map(fn ($row): array => [$row->from_status, $row->to_status, $row->reason])->all());
}

function shipmentStatus(Tenant $tenant, Shipment $shipment): string
{
    return inTenant($tenant, fn (): string => Shipment::withTrashed()->findOrFail($shipment->id)->status);
}

it('publica un borrador con conductor asignable: pasa a pendiente y deja historial', function () {
    $s = workflowScenario();
    $shipment = workflowShipment($s, Shipment::STATUS_DRAFT);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/shipments/{$shipment->id}/publish")->assertOk()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.status_history.0.from_status', 'draft')
        ->assertJsonPath('data.status_history.0.to_status', 'pending')
        ->assertJsonPath('data.status_history.0.changed_by.id', $s['pharmacist']->id)
        ->assertJsonPath('data.completed_at', null);
});

it('publicar exige conductor', function () {
    $s = workflowScenario();
    $shipment = workflowShipment($s, Shipment::STATUS_DRAFT, ['driver_id' => null]);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/shipments/{$shipment->id}/publish")->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonPath('errors.driver_id.0', DriverEligibility::MISSING);

    expect(shipmentStatus($s['tenant'], $shipment))->toBe('draft')
        ->and(shipmentHistoryRows($s['tenant'], $shipment))->toBe([]);
});

it('no publica si el conductor dejó de ser asignable', function (string $case) {
    $s = workflowScenario();
    $shipment = workflowShipment($s, Shipment::STATUS_DRAFT);
    inTenant($s['tenant'], fn () => match ($case) {
        'desactivado' => $s['driver']->forceFill(['active' => false])->save(),
        'sin shipments.deliver' => $s['driver']->syncRoles([BaseRole::TECHNICIAN]),
        'sin la farmacia' => $s['driver']->pharmacies()->detach(),
    });
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/shipments/{$shipment->id}/publish")->assertStatus(422)
        ->assertJsonPath('errors.driver_id.0', DriverEligibility::NOT_ASSIGNABLE);

    expect(shipmentStatus($s['tenant'], $shipment))->toBe('draft');
})->with(['desactivado', 'sin shipments.deliver', 'sin la farmacia']);

it('cancela borradores y pendientes, con motivo opcional, y cierra el albarán', function () {
    $this->freezeTime();
    $s = workflowScenario();
    $draft = workflowShipment($s, Shipment::STATUS_DRAFT);
    $pending = workflowShipment($s, Shipment::STATUS_PENDING);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/shipments/{$draft->id}/cancel")->assertOk()
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.completed_at', now()->toIso8601String());
    $this->postJson("/api/shipments/{$pending->id}/cancel", ['reason' => 'El centro ha cerrado'])->assertOk();

    expect(shipmentHistoryRows($s['tenant'], $pending))->toBe([['pending', 'cancelled', 'El centro ha cerrado']]);
});

it('marca fallido un albarán en ruta con motivo obligatorio de hasta 500 caracteres', function () {
    $s = workflowScenario();
    $shipment = workflowShipment($s, Shipment::STATUS_IN_TRANSIT);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/fail")->assertStatus(422)->assertJsonValidationErrors('reason');
    $this->postJson("/api/shipments/{$shipment->id}/fail", ['reason' => str_repeat('x', 501)])->assertStatus(422)->assertJsonValidationErrors('reason');
    $this->postJson("/api/shipments/{$shipment->id}/fail", ['reason' => 'Nadie en recepción'])->assertOk()
        ->assertJsonPath('data.status', 'failed');

    expect(shipmentHistoryRows($s['tenant'], $shipment))->toBe([['in_transit', 'failed', 'Nadie en recepción']])
        ->and(inTenant($s['tenant'], fn () => $shipment->fresh()?->completed_at))->not->toBeNull();
});

it('registra una devolución y marca solo las líneas devueltas de este albarán', function () {
    $s = workflowScenario();
    $shipment = workflowShipment($s, Shipment::STATUS_IN_TRANSIT);
    $other = workflowShipment($s, Shipment::STATUS_IN_TRANSIT);
    [$first, $second, $foreign] = inTenant($s['tenant'], fn () => [
        $shipment->items()->create(['position' => 0, 'name' => 'Omeprazol', 'quantity' => 1]),
        $shipment->items()->create(['position' => 1, 'name' => 'Paracetamol', 'quantity' => 1]),
        $other->items()->create(['position' => 0, 'name' => 'Ajeno', 'quantity' => 1]),
    ]);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/shipments/{$shipment->id}/return", ['reason' => 'Caja dañada', 'returned_item_ids' => [$foreign->id]])
        ->assertStatus(422)
        ->assertJsonPath('errors', ['returned_item_ids.0' => ['Esta línea no pertenece al albarán.']]);

    $this->postJson("/api/shipments/{$shipment->id}/return", ['reason' => 'Caja dañada', 'returned_item_ids' => [$first->id]])->assertOk()
        ->assertJsonPath('data.status', 'returned')
        ->assertJsonPath('data.items.0.is_returned', true)
        ->assertJsonPath('data.items.0.return_reason', 'Caja dañada')
        ->assertJsonPath('data.items.1.is_returned', false);

    expect(inTenant($s['tenant'], fn () => $second->fresh()?->is_returned))->toBeFalse();
});

it('cada transición no permitida responde 422 INVALID_TRANSITION sin tocar el albarán', function () {
    $s = workflowScenario();
    Sanctum::actingAs($s['owner']);
    $bodies = ['publish' => [], 'fail' => ['reason' => 'x'], 'return' => ['reason' => 'x'], 'cancel' => []];
    $allowed = ['publish' => ['draft'], 'fail' => ['in_transit'], 'return' => ['in_transit'], 'cancel' => ['draft', 'pending']];

    foreach (['draft', 'pending', 'in_transit', 'delivered', 'failed', 'cancelled', 'returned'] as $status) {
        $shipment = workflowShipment($s, $status);

        foreach ($bodies as $action => $body) {
            if (in_array($status, $allowed[$action], true)) {
                continue;
            }

            $this->postJson("/api/shipments/{$shipment->id}/{$action}", $body)
                ->assertStatus(422)
                ->assertJsonPath('code', 'INVALID_TRANSITION');
        }

        expect(shipmentStatus($s['tenant'], $shipment))->toBe($status)
            ->and(shipmentHistoryRows($s['tenant'], $shipment))->toBe([]);
    }

    $pending = workflowShipment($s, Shipment::STATUS_PENDING);
    $this->postJson("/api/shipments/{$pending->id}/publish")->assertStatus(422)
        ->assertJsonPath('message', 'No se puede publicar un albarán en estado «Pendiente».');
});

it('revalida el estado con la fila bloqueada: un modelo desactualizado no publica', function () {
    $s = workflowScenario();
    $stale = workflowShipment($s, Shipment::STATUS_DRAFT);
    inTenant($s['tenant'], fn () => Shipment::query()->whereKey($stale->id)->update(['status' => Shipment::STATUS_CANCELLED]));

    try {
        inTenant($s['tenant'], fn () => app(ShipmentWorkflow::class)->publish($stale, $s['owner']));
        $this->fail('Debía lanzar ApiException.');
    } catch (ApiException $e) {
        expect($e->errorCode)->toBe(ErrorCode::InvalidTransition);
    }

    expect(shipmentStatus($s['tenant'], $stale))->toBe('cancelled');
});

it('cada acción exige su permiso; el conductor registra fallos pero no publica ni cancela', function () {
    $s = workflowScenario();
    $pending = workflowShipment($s, Shipment::STATUS_PENDING);
    $inTransit = workflowShipment($s, Shipment::STATUS_IN_TRANSIT);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$pending->id}/cancel")->assertForbidden();
    $this->postJson("/api/shipments/{$inTransit->id}/fail", ['reason' => 'Nadie en recepción'])->assertOk();
});

it('aísla las acciones entre clientes', function () {
    $s = workflowScenario();
    $shipment = workflowShipment($s, Shipment::STATUS_IN_TRANSIT);

    assertTenantIsolation($this, workflowScenario()['owner'], $shipment->id, ['post' => [
        '/api/shipments/{id}/publish',
        '/api/shipments/{id}/fail',
        '/api/shipments/{id}/return',
        '/api/shipments/{id}/cancel',
    ]]);
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Shipments/ShipmentTransitionsTest.php`
Resultado esperado: FAIL con 404/405 en `/api/shipments/{id}/publish` y `Class "App\Services\Shipments\ShipmentWorkflow" not found`.

- [ ] **Paso 3: Implementar el servicio**

`api/app/Services/Shipments/ShipmentWorkflow.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Shipments;

use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShipmentStatusHistory;
use App\Models\User;
use App\Support\Shipments\ShipmentStateMachine;
use App\Support\Tenancy\TenantLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Acciones sobre el estado de un albarán (hito 5, §3.2). Cada una vuelve a leer la fila con lockForUpdate dentro de la
 * transacción y revalida el estado con ShipmentStateMachine: el modelo de la ruta pudo quedarse viejo.
 */
final class ShipmentWorkflow
{
    public function __construct(
        private readonly TenantLock $lock,
        private readonly DriverEligibility $drivers,
    ) {}

    /**
     * Borrador → pendiente. Exige un conductor que pueda hacer el reparto (activo, con shipments.deliver y con la
     * farmacia). Bloquea antes el cliente: desactivar o borrar al conductor (UserService) también lo bloquea.
     */
    public function publish(Shipment $shipment, User $actor): Shipment
    {
        return DB::transaction(function () use ($shipment, $actor): Shipment {
            $this->lock->acquire();

            return $this->transition($shipment, 'publish', $actor, null, function (Shipment $locked): void {
                if ($locked->driver_id === null) {
                    throw ValidationException::withMessages(['driver_id' => [DriverEligibility::MISSING]]);
                }

                if (! $this->drivers->canDeliver($locked->driver_id, $locked->pharmacy_id)) {
                    throw ValidationException::withMessages(['driver_id' => [DriverEligibility::NOT_ASSIGNABLE]]);
                }
            });
        });
    }

    public function fail(Shipment $shipment, User $actor, string $reason): Shipment
    {
        return $this->transition($shipment, 'fail', $actor, $reason);
    }

    /**
     * En ruta → devuelto. Marca como devueltas las líneas indicadas (ya validadas como de este albarán) con el motivo.
     *
     * @param  list<int>  $itemIds
     */
    public function markReturned(Shipment $shipment, User $actor, string $reason, array $itemIds): Shipment
    {
        return $this->transition($shipment, 'return', $actor, $reason, function (Shipment $locked) use ($reason, $itemIds): void {
            if ($itemIds === []) {
                return;
            }

            $locked->items()->whereKey($itemIds)->get()
                ->each(fn (ShipmentItem $item) => $item->forceFill(['is_returned' => true, 'return_reason' => $reason])->save());
        });
    }

    public function cancel(Shipment $shipment, User $actor, ?string $reason): Shipment
    {
        return $this->transition($shipment, 'cancel', $actor, $reason);
    }

    /**
     * Esqueleto común: fila bloqueada → transición válida desde el estado ACTUAL (si no, 422 INVALID_TRANSITION) →
     * efectos de la acción → estado, autor y cierre → historial. Un estado final sin completed_at lo cierra ahora.
     *
     * @param  (callable(Shipment): void)|null  $apply
     */
    private function transition(Shipment $shipment, string $action, User $actor, ?string $reason, ?callable $apply = null): Shipment
    {
        return DB::transaction(function () use ($shipment, $action, $actor, $reason, $apply): Shipment {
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

            return $locked;
        });
    }
}
```

- [ ] **Paso 4: Peticiones, controlador y rutas**

`api/app/Http/Requests/Shipments/FailShipmentRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Shipments;

use Illuminate\Foundation\Http\FormRequest;

class FailShipmentRequest extends FormRequest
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
        return ['reason' => ['required', 'string', 'max:500']];
    }

    public function reason(): string
    {
        return (string) $this->validated('reason');
    }
}
```

`api/app/Http/Requests/Shipments/CancelShipmentRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Shipments;

use Illuminate\Foundation\Http\FormRequest;

class CancelShipmentRequest extends FormRequest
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
        return ['reason' => ['nullable', 'string', 'max:500']];
    }

    public function reason(): ?string
    {
        $reason = $this->validated('reason');

        return is_string($reason) ? $reason : null;
    }
}
```

`api/app/Http/Requests/Shipments/ReturnShipmentRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Shipments;

use App\Models\Shipment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReturnShipmentRequest extends FormRequest
{
    public const ITEM_NOT_IN_SHIPMENT = 'Esta línea no pertenece al albarán.';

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
        $shipment = $this->route('shipment');
        assert($shipment instanceof Shipment);

        return [
            'reason' => ['required', 'string', 'max:500'],
            'returned_item_ids' => ['sometimes', 'array'],
            'returned_item_ids.*' => ['integer', 'distinct', Rule::in($shipment->items()->pluck('id')->all())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['returned_item_ids.*.in' => self::ITEM_NOT_IN_SHIPMENT];
    }

    public function reason(): string
    {
        return (string) $this->validated('reason');
    }

    /**
     * @return list<int>
     */
    public function itemIds(): array
    {
        return array_values(array_map('intval', (array) $this->validated('returned_item_ids', [])));
    }
}
```

`api/app/Http/Controllers/Shipments/ShipmentActionController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shipments;

use App\Http\Controllers\Controller;
use App\Http\Requests\Shipments\CancelShipmentRequest;
use App\Http\Requests\Shipments\FailShipmentRequest;
use App\Http\Requests\Shipments\ReturnShipmentRequest;
use App\Http\Resources\ShipmentResource;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Shipments\ShipmentWorkflow;
use Illuminate\Http\Request;

/**
 * Acciones de estado. Cada una responde 200 con la ficha actualizada.
 */
class ShipmentActionController extends Controller
{
    public function __construct(private readonly ShipmentWorkflow $workflow) {}

    public function publish(Request $request, Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail($this->workflow->publish($shipment, $this->actor($request)));
    }

    public function fail(FailShipmentRequest $request, Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail($this->workflow->fail($shipment, $this->actor($request), $request->reason()));
    }

    public function registerReturn(ReturnShipmentRequest $request, Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail(
            $this->workflow->markReturned($shipment, $this->actor($request), $request->reason(), $request->itemIds())
        );
    }

    public function cancel(CancelShipmentRequest $request, Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail($this->workflow->cancel($shipment, $this->actor($request), $request->reason()));
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
```

`api/routes/api.php`: añadir `use App\Http\Controllers\Shipments\ShipmentActionController;` y, tras la ruta `GET /shipments/{shipment}`:

```php
    Route::post('/shipments/{shipment}/publish', [ShipmentActionController::class, 'publish'])->can('publish', 'shipment');
    Route::post('/shipments/{shipment}/fail', [ShipmentActionController::class, 'fail'])->can('fail', 'shipment');
    Route::post('/shipments/{shipment}/return', [ShipmentActionController::class, 'registerReturn'])->can('registerReturn', 'shipment');
    Route::post('/shipments/{shipment}/cancel', [ShipmentActionController::class, 'cancel'])->can('cancel', 'shipment');
```

- [ ] **Paso 5: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Shipments tests/Feature/Security/RouteAuditTest.php`
Resultado esperado: PASS.

- [ ] **Paso 6: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): publicar, cancelar, fallida y devolución de albaranes con historial

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 5: Alta y edición de albaranes (`POST /shipments`, `PUT /shipments/{id}`)

**Archivos:**
- Crear: `api/app/Http/Requests/Shipments/SaveShipmentRequest.php`
- Crear: `api/app/Services/Shipments/ShipmentService.php`
- Modificar: `api/app/Http/Controllers/Shipments/ShipmentController.php`
- Modificar: `api/routes/api.php`
- Test: `api/tests/Feature/Shipments/ShipmentFormTest.php`

**Interfaces:**
- Consume: `ShipmentCodes::next()`, `ShipmentStatusHistory::record()`, `ShipmentStateMachine::assertEditable()`, `DriverEligibility::{canAssign, canDeliver, NOT_ASSIGNABLE}`, `ShipmentWorkflow::publish()`, `TenantLock`, `TenantExists`, `VisibleTo`, `ReturnShipmentRequest::ITEM_NOT_IN_SHIPMENT`.
- Produce:
  - `SaveShipmentRequest::{CENTER_NOT_SERVED, shipmentAttributes(): array<string, mixed>, itemRows(): list<array{id: int|null, name: string, national_code: string|null, quantity: int, batch: string|null, expiry_date: string|null, requires_cold_chain: bool, notes: string|null}>, wantsPublish(): bool}`. `shipmentAttributes()` devuelve las `Shipment::FORM_FIELDS` normalizadas: ids enteros, `scheduled_at` como `Carbon` en UTC, contadores y sí/no con su valor por defecto (0/false) si no llegan, y el número de serie de una nevera no marcada a `null`.
  - `ShipmentService::PENDING_NEEDS_DRIVER`, `ShipmentService::create(array $attributes, array $items, bool $publish, User $actor): Shipment` y `update(Shipment $shipment, array $attributes, array $items, bool $publish, User $actor): Shipment`. La tarea 9 les añade el email; la 11, `delete`, `restore` y `forceDelete`.
  - `ShipmentController::{store, update, actor}`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Shipments/ShipmentFormTest.php`:

```php
<?php

declare(strict_types=1);

use App\Http\Requests\Shipments\SaveShipmentRequest;
use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Shipments\DriverEligibility;
use App\Services\Shipments\ShipmentService;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * Farmacias A y B con su residencia cada una. Farmacéutico y conductora (Ana) en A; conductor en B.
 *
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, owner: User, pharmacist: User, driver: User, driverB: User, centerA: Center, centerB: Center}
 */
function shipmentFormScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $driverB = makeTenantUser($tenant, role: BaseRole::DRIVER);
    $pharmacist->pharmacies()->attach($a->id);
    $driver->pharmacies()->attach($a->id);
    $driverB->pharmacies()->attach($b->id);
    $centerA = makeCenter($tenant, [$a], ['nombre_centro' => 'Residencia A']);
    $centerB = makeCenter($tenant, [$b], ['nombre_centro' => 'Residencia B']);

    return compact('tenant', 'a', 'b', 'owner', 'pharmacist', 'driver', 'driverB', 'centerA', 'centerB');
}

/**
 * @param  array{a: Pharmacy, centerA: Center}  $s
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function formPayload(array $s, array $overrides = []): array
{
    return shipmentPayload($s['a']->id, $s['centerA']->id, $overrides);
}

it('crea un borrador con sus líneas, su código y su historial', function () {
    $this->travelTo(Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    $s = shipmentFormScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson('/api/shipments', formPayload($s, [
        'driver_id' => $s['driver']->id,
        'items' => [
            ['name' => 'Omeprazol 20mg', 'national_code' => '123456', 'quantity' => 2, 'batch' => 'L1', 'expiry_date' => '2027-01-31'],
            ['name' => 'Paracetamol 1g', 'quantity' => 1, 'requires_cold_chain' => true],
        ],
    ]))->assertCreated()
        ->assertJsonPath('data.code', 'ALB-2026-0001')
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.type', 'residencia')
        ->assertJsonPath('data.driver.id', $s['driver']->id)
        ->assertJsonPath('data.center.name', 'Residencia A')
        ->assertJsonPath('data.room_cooler_serial', 'R-9')
        ->assertJsonPath('data.items.0.position', 0)
        ->assertJsonPath('data.items.0.expiry_date', '2027-01-31')
        ->assertJsonPath('data.items.1.position', 1)
        ->assertJsonPath('data.items.1.requires_cold_chain', true)
        ->assertJsonPath('data.status_history.0.from_status', null)
        ->assertJsonPath('data.status_history.0.to_status', 'draft')
        ->assertJsonPath('data.created_by.id', $s['pharmacist']->id);

    $this->postJson('/api/shipments', formPayload($s))->assertCreated()->assertJsonPath('data.code', 'ALB-2026-0002');

    // La secuencia es por cliente: otro cliente empieza en 0001.
    $other = shipmentFormScenario();
    Sanctum::actingAs($other['owner']);
    $this->postJson('/api/shipments', formPayload($other))->assertCreated()->assertJsonPath('data.code', 'ALB-2026-0001');
});

it('guarda en UTC una fecha programada con desfase horario', function () {
    $s = shipmentFormScenario();
    Sanctum::actingAs($s['pharmacist']);

    $id = $this->postJson('/api/shipments', formPayload($s, ['scheduled_at' => '2026-10-20T10:00:00+02:00']))->assertCreated()
        ->assertJsonPath('data.scheduled_at', '2026-10-20T08:00:00+00:00')
        ->json('data.id');

    expect(DB::table('shipments')->where('id', $id)->value('scheduled_at'))->toBe('2026-10-20 08:00:00');
});

it('con publish: true publica en la misma transacción; si no puede, no crea nada ni consume número', function () {
    $this->travelTo(Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    $s = shipmentFormScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson('/api/shipments', formPayload($s, ['publish' => true]))->assertStatus(422)
        ->assertJsonPath('errors.driver_id.0', DriverEligibility::MISSING);
    expect(inTenant($s['tenant'], fn () => Shipment::withTrashed()->count()))->toBe(0);

    $this->postJson('/api/shipments', formPayload($s, ['driver_id' => $s['driver']->id, 'publish' => true]))->assertCreated()
        ->assertJsonPath('data.code', 'ALB-2026-0001')
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.status_history.0.to_status', 'draft')
        ->assertJsonPath('data.status_history.1.to_status', 'pending');
});

it('valida tipo, farmacia, centro, contadores y líneas por índice', function () {
    $s = shipmentFormScenario();
    Sanctum::actingAs($s['pharmacist']);
    $cases = [
        'type' => ['type' => 'domicilio'],
        'pharmacy_id' => ['pharmacy_id' => $s['b']->id],
        'center_id' => ['center_id' => $s['centerB']->id],
        'num_packages' => ['num_packages' => 1000],
        'items.0.name' => ['items' => [['name' => '', 'quantity' => 1]]],
        'items.1.quantity' => ['items' => [['name' => 'Omeprazol', 'quantity' => 1], ['name' => 'Paracetamol', 'quantity' => 0]]],
        'items.0.expiry_date' => ['items' => [['name' => 'Omeprazol', 'quantity' => 1, 'expiry_date' => '31/01/2027']]],
        'items.0.id' => ['items' => [['id' => 1, 'name' => 'Omeprazol', 'quantity' => 1]]],
        'items' => ['items' => array_fill(0, 201, ['name' => 'Omeprazol', 'quantity' => 1])],
    ];

    foreach ($cases as $field => $overrides) {
        $this->postJson('/api/shipments', formPayload($s, $overrides))->assertStatus(422)->assertJsonValidationErrors($field);
    }

    expect(inTenant($s['tenant'], fn () => Shipment::query()->count()))->toBe(0);
});

it('el centro debe estar atendido por la farmacia del albarán', function () {
    $s = shipmentFormScenario();
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/shipments', shipmentPayload($s['a']->id, $s['centerB']->id))->assertStatus(422)
        ->assertJsonPath('errors.center_id.0', SaveShipmentRequest::CENTER_NOT_SERVED);
});

it('el conductor debe ser asignable por quien crea el albarán', function () {
    $s = shipmentFormScenario();
    $inactive = makeTenantUser($s['tenant'], role: BaseRole::DRIVER, attributes: ['active' => false]);
    $technician = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN);
    $inactive->pharmacies()->attach($s['a']->id);
    $technician->pharmacies()->attach($s['a']->id);
    Sanctum::actingAs($s['pharmacist']);

    // Otra farmacia, desactivado, sin shipments.deliver y no visible para el farmacéutico (el Titular no tiene farmacias).
    foreach ([$s['driverB'], $inactive, $technician, $s['owner']] as $driver) {
        $this->postJson('/api/shipments', formPayload($s, ['driver_id' => $driver->id]))->assertStatus(422)
            ->assertJsonPath('errors.driver_id.0', DriverEligibility::NOT_ASSIGNABLE);
    }

    $this->postJson('/api/shipments', formPayload($s, ['driver_id' => $s['driver']->id]))->assertCreated();
});

it('sin users.view, quien crea solo puede asignarse a sí mismo', function () {
    $s = shipmentFormScenario();
    $clerk = makeTenantUser($s['tenant'], ['shipments.view', 'shipments.create', 'shipments.deliver']);
    $clerk->pharmacies()->attach($s['a']->id);
    Sanctum::actingAs($clerk);

    $this->postJson('/api/shipments', formPayload($s, ['driver_id' => $s['driver']->id]))->assertStatus(422)
        ->assertJsonValidationErrors('driver_id');
    $this->postJson('/api/shipments', formPayload($s, ['driver_id' => $clerk->id]))->assertCreated();
});

it('guarda null en el número de serie de una nevera no marcada y 0/false en lo que no llega', function () {
    $s = shipmentFormScenario();
    Sanctum::actingAs($s['pharmacist']);
    $payload = formPayload($s, ['has_room_cooler' => false, 'room_cooler_serial' => 'R-9', 'cold_chain_cooler_serial' => 'F-1']);
    unset($payload['num_packages'], $payload['has_diapers']);

    $this->postJson('/api/shipments', $payload)->assertCreated()
        ->assertJsonPath('data.room_cooler_serial', null)
        ->assertJsonPath('data.cold_chain_cooler_serial', null)
        ->assertJsonPath('data.num_packages', 0)
        ->assertJsonPath('data.has_diapers', false);
});

it('edita un borrador y sustituye la lista de líneas', function () {
    $s = shipmentFormScenario();
    Sanctum::actingAs($s['pharmacist']);
    $created = $this->postJson('/api/shipments', formPayload($s, ['items' => [
        ['name' => 'Omeprazol', 'quantity' => 1],
        ['name' => 'Paracetamol', 'quantity' => 1],
    ]]))->assertCreated();
    $id = $created->json('data.id');
    $keptId = $created->json('data.items.0.id');

    $this->putJson("/api/shipments/{$id}", formPayload($s, ['notes' => 'Llamar al llegar', 'items' => [
        ['name' => 'Ibuprofeno', 'quantity' => 3],
        ['id' => $keptId, 'name' => 'Omeprazol 40mg', 'quantity' => 5],
    ]]))->assertOk()
        ->assertJsonPath('data.notes', 'Llamar al llegar')
        ->assertJsonPath('data.items.0.name', 'Ibuprofeno')
        ->assertJsonPath('data.items.1.id', $keptId)
        ->assertJsonPath('data.items.1.name', 'Omeprazol 40mg')
        ->assertJsonPath('data.items.1.quantity', 5)
        ->assertJsonCount(2, 'data.items');
});

it('solo se editan borradores y pendientes', function () {
    $s = shipmentFormScenario();
    Sanctum::actingAs($s['pharmacist']);

    foreach ([Shipment::STATUS_IN_TRANSIT, Shipment::STATUS_DELIVERED, Shipment::STATUS_CANCELLED] as $status) {
        $shipment = makeShipment($s['tenant'], $s['a'], $s['centerA'], ['status' => $status, 'driver_id' => $s['driver']->id]);

        $this->putJson("/api/shipments/{$shipment->id}", formPayload($s, ['driver_id' => $s['driver']->id]))->assertStatus(422)
            ->assertJsonPath('code', 'INVALID_TRANSITION')
            ->assertJsonPath('message', 'Solo se pueden editar albaranes en borrador o pendientes.');
    }
});

it('una línea de otro albarán no se puede editar desde este', function () {
    $s = shipmentFormScenario();
    $shipment = makeShipment($s['tenant'], $s['a'], $s['centerA']);
    $other = makeShipment($s['tenant'], $s['a'], $s['centerA']);
    $foreign = inTenant($s['tenant'], fn () => $other->items()->create(['position' => 0, 'name' => 'Ajeno', 'quantity' => 1]));
    Sanctum::actingAs($s['pharmacist']);

    $this->putJson("/api/shipments/{$shipment->id}", formPayload($s, ['items' => [['id' => $foreign->id, 'name' => 'Robado', 'quantity' => 1]]]))
        ->assertStatus(422)
        ->assertJsonPath('errors', ['items.0.id' => ['Esta línea no pertenece al albarán.']]);

    expect(inTenant($s['tenant'], fn () => $foreign->fresh()?->name))->toBe('Ajeno');
});

it('un pendiente no se queda sin conductor, y cambiar su farmacia revalida al conductor', function () {
    $s = shipmentFormScenario();
    $pending = makeShipment($s['tenant'], $s['a'], $s['centerA'], ['status' => Shipment::STATUS_PENDING, 'driver_id' => $s['driver']->id]);
    Sanctum::actingAs($s['owner']);

    $this->putJson("/api/shipments/{$pending->id}", formPayload($s, ['driver_id' => null]))->assertStatus(422)
        ->assertJsonPath('errors.driver_id.0', ShipmentService::PENDING_NEEDS_DRIVER);

    // La conductora solo ve la farmacia A.
    $this->putJson("/api/shipments/{$pending->id}", shipmentPayload($s['b']->id, $s['centerB']->id, ['driver_id' => $s['driver']->id]))
        ->assertStatus(422)
        ->assertJsonPath('errors.driver_id.0', DriverEligibility::NOT_ASSIGNABLE);

    $this->putJson("/api/shipments/{$pending->id}", shipmentPayload($s['b']->id, $s['centerB']->id, ['driver_id' => $s['driverB']->id]))
        ->assertOk()
        ->assertJsonPath('data.pharmacy.id', $s['b']->id)
        ->assertJsonPath('data.status', 'pending');
});

it('reenviar el mismo conductor no lo revalida, aunque quien edita no lo vea o haya dejado de ser asignable', function () {
    $s = shipmentFormScenario();
    $editor = makeTenantUser($s['tenant'], ['shipments.view', 'shipments.update']);
    $editor->pharmacies()->attach($s['a']->id);
    $pending = makeShipment($s['tenant'], $s['a'], $s['centerA'], ['status' => Shipment::STATUS_PENDING, 'driver_id' => $s['driver']->id]);
    $draft = makeShipment($s['tenant'], $s['a'], $s['centerA'], ['driver_id' => $s['driver']->id]);
    Sanctum::actingAs($editor);

    $this->putJson("/api/shipments/{$pending->id}", formPayload($s, ['driver_id' => $s['driver']->id, 'notes' => 'Portón trasero']))->assertOk()
        ->assertJsonPath('data.notes', 'Portón trasero');

    inTenant($s['tenant'], fn () => $s['driver']->forceFill(['active' => false])->save());
    $this->putJson("/api/shipments/{$draft->id}", formPayload($s, ['driver_id' => $s['driver']->id]))->assertOk();
});

it('publish: true en la edición publica un borrador', function () {
    $s = shipmentFormScenario();
    $draft = makeShipment($s['tenant'], $s['a'], $s['centerA']);
    Sanctum::actingAs($s['pharmacist']);

    $this->putJson("/api/shipments/{$draft->id}", formPayload($s, ['driver_id' => $s['driver']->id, 'publish' => true]))->assertOk()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.driver.id', $s['driver']->id);
});

it('crear exige shipments.create y editar shipments.update', function () {
    $s = shipmentFormScenario();
    $pending = makeShipment($s['tenant'], $s['a'], $s['centerA'], ['status' => Shipment::STATUS_PENDING, 'driver_id' => $s['driver']->id]);
    Sanctum::actingAs($s['driver']);

    $this->postJson('/api/shipments', formPayload($s))->assertForbidden();
    $this->putJson("/api/shipments/{$pending->id}", formPayload($s, ['driver_id' => $s['driver']->id]))->assertForbidden();
});

it('aísla la edición y no enlaza farmacias, centros ni conductores de otro cliente', function () {
    $victim = shipmentFormScenario();
    $intruder = shipmentFormScenario();
    $shipment = makeShipment($victim['tenant'], $victim['a'], $victim['centerA']);
    $own = fn (array $overrides) => shipmentPayload($intruder['a']->id, $intruder['centerA']->id, $overrides);

    assertTenantIsolation($this, $intruder['owner'], $shipment->id, [
        'update' => ['/api/shipments/{id}', $own([])],
    ]);
    assertTenantIsolation($this, $intruder['owner'], $victim['a']->id, [
        'link' => [['POST', '/api/shipments', $own(['pharmacy_id' => $victim['a']->id]), 'pharmacy_id']],
    ]);
    assertTenantIsolation($this, $intruder['owner'], $victim['centerA']->id, [
        'link' => [['POST', '/api/shipments', $own(['center_id' => $victim['centerA']->id]), 'center_id']],
    ]);
    assertTenantIsolation($this, $intruder['owner'], $victim['driver']->id, [
        'link' => [['POST', '/api/shipments', $own(['driver_id' => $victim['driver']->id]), 'driver_id']],
    ]);
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Shipments/ShipmentFormTest.php`
Resultado esperado: FAIL con 405 en `POST /api/shipments` y `PUT /api/shipments/{id}` (no existen) y `Class "App\Http\Requests\Shipments\SaveShipmentRequest" not found`.

- [ ] **Paso 3: Petición**

`api/app/Http/Requests/Shipments/SaveShipmentRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Shipments;

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\User;
use App\Rules\TenantExists;
use App\Rules\VisibleTo;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Alta (POST /shipments) y edición (PUT /shipments/{id}) con el cuerpo completo: no hay edición parcial (hito 5, §3.3).
 * Si el conductor es asignable lo decide ShipmentService con el cliente bloqueado, no este validador.
 */
class SaveShipmentRequest extends FormRequest
{
    public const CENTER_NOT_SERVED = 'La farmacia elegida no atiende este centro.';

    private const BOOLEANS = ['has_food_box', 'has_diapers', 'documentation_included', 'has_room_cooler', 'has_cold_chain_cooler'];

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
        $shipment = $this->shipment();

        return [
            'type' => ['required', 'string', Rule::in(Shipment::FORM_TYPES)],
            'pharmacy_id' => ['bail', 'required', 'integer', new TenantExists(Pharmacy::class), new VisibleTo(Pharmacy::class, $actor)],
            'center_id' => ['bail', 'required', 'integer', new TenantExists(Center::class), new VisibleTo(Center::class, $actor)],
            'driver_id' => ['bail', 'nullable', 'integer', new TenantExists(User::class)],
            'scheduled_at' => ['nullable', 'date'],
            'num_packages' => ['sometimes', 'integer', 'between:0,999'],
            'num_containers' => ['sometimes', 'integer', 'between:0,999'],
            'container_serials' => ['nullable', 'string', 'max:255'],
            'has_food_box' => ['sometimes', 'boolean'],
            'has_diapers' => ['sometimes', 'boolean'],
            'other_products' => ['nullable', 'string', 'max:500'],
            'documentation_included' => ['sometimes', 'boolean'],
            'has_room_cooler' => ['sometimes', 'boolean'],
            'room_cooler_serial' => ['nullable', 'string', 'max:100'],
            'has_cold_chain_cooler' => ['sometimes', 'boolean'],
            'cold_chain_cooler_serial' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['present', 'array', 'max:200'],
            'items.*' => ['array'],
            // Al crear no hay líneas que actualizar; al editar, el id debe ser de una línea de ESTE albarán.
            'items.*.id' => $shipment === null
                ? ['prohibited']
                : ['nullable', 'integer', 'distinct', Rule::in($shipment->items()->pluck('id')->all())],
            'items.*.name' => ['required', 'string', 'max:255'],
            'items.*.national_code' => ['nullable', 'string', 'max:20'],
            'items.*.quantity' => ['required', 'integer', 'between:1,99999'],
            'items.*.batch' => ['nullable', 'string', 'max:100'],
            'items.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],
            'items.*.requires_cold_chain' => ['sometimes', 'boolean'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
            'publish' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.*.id.in' => ReturnShipmentRequest::ITEM_NOT_IN_SHIPMENT,
            'items.*.id.prohibited' => 'Una línea nueva no lleva id.',
        ];
    }

    /**
     * El centro debe estar atendido por la farmacia del albarán (center_pharmacy). Solo si los dos ids son válidos.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['pharmacy_id', 'center_id'])) {
                return;
            }

            $served = DB::table('center_pharmacy')
                ->where('center_id', (int) $this->input('center_id'))
                ->where('pharmacy_id', (int) $this->input('pharmacy_id'))
                ->exists();

            if (! $served) {
                $validator->errors()->add('center_id', self::CENTER_NOT_SERVED);
            }
        }];
    }

    /**
     * Columnas del albarán ya normalizadas.
     *
     * @return array<string, mixed>
     */
    public function shipmentAttributes(): array
    {
        $data = $this->validated();
        $booleans = [];

        foreach (self::BOOLEANS as $field) {
            $booleans[$field] = (bool) ($data[$field] ?? false);
        }

        return [
            'type' => (string) $data['type'],
            'pharmacy_id' => (int) $data['pharmacy_id'],
            'center_id' => (int) $data['center_id'],
            'driver_id' => isset($data['driver_id']) ? (int) $data['driver_id'] : null,
            // Eloquent guardaría la hora local de una fecha con desfase: se pasa a UTC antes.
            'scheduled_at' => isset($data['scheduled_at']) ? Carbon::parse((string) $data['scheduled_at'])->utc() : null,
            'num_packages' => (int) ($data['num_packages'] ?? 0),
            'num_containers' => (int) ($data['num_containers'] ?? 0),
            'container_serials' => $data['container_serials'] ?? null,
            'other_products' => $data['other_products'] ?? null,
            ...$booleans,
            // El número de serie de una nevera que no se lleva no se guarda.
            'room_cooler_serial' => $booleans['has_room_cooler'] ? ($data['room_cooler_serial'] ?? null) : null,
            'cold_chain_cooler_serial' => $booleans['has_cold_chain_cooler'] ? ($data['cold_chain_cooler_serial'] ?? null) : null,
            'notes' => $data['notes'] ?? null,
        ];
    }

    /**
     * Líneas en el orden recibido (la posición es el índice).
     *
     * @return list<array{id: int|null, name: string, national_code: string|null, quantity: int, batch: string|null, expiry_date: string|null, requires_cold_chain: bool, notes: string|null}>
     */
    public function itemRows(): array
    {
        $rows = [];

        foreach ((array) $this->validated('items') as $item) {
            assert(is_array($item));
            $rows[] = [
                'id' => isset($item['id']) ? (int) $item['id'] : null,
                'name' => (string) $item['name'],
                'national_code' => $item['national_code'] ?? null,
                'quantity' => (int) $item['quantity'],
                'batch' => $item['batch'] ?? null,
                'expiry_date' => $item['expiry_date'] ?? null,
                'requires_cold_chain' => (bool) ($item['requires_cold_chain'] ?? false),
                'notes' => $item['notes'] ?? null,
            ];
        }

        return $rows;
    }

    public function wantsPublish(): bool
    {
        return $this->boolean('publish');
    }

    private function shipment(): ?Shipment
    {
        $shipment = $this->route('shipment');

        return $shipment instanceof Shipment ? $shipment : null;
    }
}
```

- [ ] **Paso 4: Servicio**

`api/app/Services/Shipments/ShipmentService.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Shipments;

use App\Models\Shipment;
use App\Models\ShipmentStatusHistory;
use App\Models\User;
use App\Support\Shipments\ShipmentCodes;
use App\Support\Shipments\ShipmentStateMachine;
use App\Support\Tenancy\TenantLock;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Alta y edición de albaranes (hito 5, §3.3). Ambas bloquean el cliente (TenantLock): el conductor se valida contra el
 * estado actual, a la vez que desactivar o borrar usuarios, y borrar centros y farmacias, que también lo bloquean.
 */
final class ShipmentService
{
    public const PENDING_NEEDS_DRIVER = 'Un albarán pendiente debe tener conductor.';

    public function __construct(
        private readonly TenantLock $lock,
        private readonly DriverEligibility $drivers,
        private readonly ShipmentWorkflow $workflow,
    ) {}

    /**
     * Crea un borrador (historial null → draft) y, con $publish, lo publica en la misma transacción. El código se
     * genera dentro de la transacción: si algo falla, el número no se consume.
     *
     * @param  array<string, mixed>  $attributes  SaveShipmentRequest::shipmentAttributes()
     * @param  list<array<string, mixed>>  $items  SaveShipmentRequest::itemRows()
     */
    public function create(array $attributes, array $items, bool $publish, User $actor): Shipment
    {
        return DB::transaction(function () use ($attributes, $items, $publish, $actor): Shipment {
            $this->lock->acquire();
            $this->assertDriver($attributes, null, $actor);

            $shipment = new Shipment($attributes);
            $shipment->forceFill([
                'uuid' => (string) Str::uuid(),
                'code' => ShipmentCodes::next(),
                'status' => Shipment::STATUS_DRAFT,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ])->save();
            $this->syncItems($shipment, $items);
            ShipmentStatusHistory::record($shipment, null, Shipment::STATUS_DRAFT, $actor, null);

            return $publish ? $this->workflow->publish($shipment, $actor) : $shipment->refresh();
        });
    }

    /**
     * Edición con el cuerpo completo, solo en borrador o pendiente (si no, 422 INVALID_TRANSITION). En pendiente no se
     * puede quitar el conductor. Con $publish, publica un borrador en la misma transacción.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<array<string, mixed>>  $items
     */
    public function update(Shipment $shipment, array $attributes, array $items, bool $publish, User $actor): Shipment
    {
        return DB::transaction(function () use ($shipment, $attributes, $items, $publish, $actor): Shipment {
            $this->lock->acquire();
            $locked = Shipment::query()->whereKey($shipment->id)->lockForUpdate()->firstOrFail();
            ShipmentStateMachine::assertEditable($locked->status);

            if ($locked->status === Shipment::STATUS_PENDING && ($attributes['driver_id'] ?? null) === null) {
                throw ValidationException::withMessages(['driver_id' => [self::PENDING_NEEDS_DRIVER]]);
            }

            $this->assertDriver($attributes, $locked, $actor);
            $locked->fill($attributes)->forceFill(['updated_by' => $actor->id])->save();
            $this->syncItems($locked, $items);

            if ($publish && $locked->status === Shipment::STATUS_DRAFT) {
                return $this->workflow->publish($locked, $actor);
            }

            return $locked->refresh();
        });
    }

    /**
     * Un conductor NUEVO debe poder asignarlo quien edita (DriverEligibility::canAssign). Si el conductor no cambia, no
     * se revalida (quien edita puede no verlo), salvo que cambie la farmacia: entonces debe poder repartir para ella.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function assertDriver(array $attributes, ?Shipment $current, User $actor): void
    {
        $driverId = $attributes['driver_id'] ?? null;

        if (! is_int($driverId)) {
            return;
        }

        $pharmacyId = (int) $attributes['pharmacy_id'];

        $valid = match (true) {
            $current === null || $current->driver_id !== $driverId => $this->drivers->canAssign($driverId, $pharmacyId, $actor),
            $current->pharmacy_id !== $pharmacyId => $this->drivers->canDeliver($driverId, $pharmacyId),
            default => true,
        };

        if (! $valid) {
            throw ValidationException::withMessages(['driver_id' => [DriverEligibility::NOT_ASSIGNABLE]]);
        }
    }

    /**
     * Sustituye la lista entera: con id actualiza (ya validado como de este albarán), sin id crea y lo que falta se borra.
     * La posición es el índice en la lista recibida.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function syncItems(Shipment $shipment, array $items): void
    {
        $kept = [];

        foreach ($items as $position => $row) {
            $id = $row['id'] ?? null;
            $item = (is_int($id) ? $shipment->items()->whereKey($id)->first() : null) ?? $shipment->items()->make();
            $item->fill([...Arr::except($row, ['id']), 'position' => $position])->save();
            $kept[] = $item->id;
        }

        $shipment->items()->whereKeyNot($kept)->delete();
    }
}
```

- [ ] **Paso 5: Controlador y rutas**

`api/app/Http/Controllers/Shipments/ShipmentController.php`: sustituir el archivo por:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shipments;

use App\Http\Controllers\Controller;
use App\Http\Requests\Shipments\SaveShipmentRequest;
use App\Http\Resources\ShipmentResource;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Shipments\ShipmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShipmentController extends Controller
{
    public function __construct(private readonly ShipmentService $shipments) {}

    public function store(SaveShipmentRequest $request): JsonResponse
    {
        $shipment = $this->shipments->create(
            $request->shipmentAttributes(),
            $request->itemRows(),
            $request->wantsPublish(),
            $this->actor($request),
        );

        return ShipmentResource::detail($shipment)->response()->setStatusCode(201);
    }

    /**
     * También un albarán de la papelera (la ruta lleva withTrashed): la ficha trae deleted_at y sus abilities a false.
     */
    public function show(Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail($shipment);
    }

    public function update(SaveShipmentRequest $request, Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail($this->shipments->update(
            $shipment,
            $request->shipmentAttributes(),
            $request->itemRows(),
            $request->wantsPublish(),
            $this->actor($request),
        ));
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
```

`api/routes/api.php`: insertar `POST /shipments` **antes** de `GET /shipments/{shipment}` (tras `driver-candidates`) y `PUT` justo después de ella:

```php
    Route::post('/shipments', [ShipmentController::class, 'store'])->can('create', Shipment::class);
    Route::get('/shipments/{shipment}', [ShipmentController::class, 'show'])->withTrashed()->can('view', 'shipment');
    Route::put('/shipments/{shipment}', [ShipmentController::class, 'update'])->can('update', 'shipment');
```

- [ ] **Paso 6: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Shipments tests/Feature/Security/RouteAuditTest.php`
Resultado esperado: PASS.

- [ ] **Paso 7: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): alta y edición de albaranes con líneas, conductor asignable y publicación

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 6: Listado de albaranes (`GET /shipments`) con filtros, búsqueda, orden y papelera

**Archivos:**
- Crear: `api/app/Http/Resources/ShipmentListResource.php`
- Modificar: `api/app/Http/Controllers/Shipments/ShipmentController.php`
- Modificar: `api/routes/api.php`
- Test: `api/tests/Feature/Shipments/ShipmentListTest.php`

**Interfaces:**
- Consume: `Shipment::scopeVisibleTo()`, `ListQuery::{stringParam, filter, like, applySort, perPage}`, `ApiResponse::paginated()`, `ApiException::forbidden()`, `ShipmentResource::person()`.
- Produce: `ShipmentListResource` (fila del contrato; necesita `pharmacy`, `center`, `driver` cargados y `items_count`), `ShipmentController::index()`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Shipments/ShipmentListTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 0001 pendiente de Ana en A, programado el 9/10 a las 23:30 UTC (día 10 en Madrid), con dos líneas; 0002 borrador de
 * clínica en A, el 9/10 a las 10:00 UTC; 0003 entregado en B el 11/10; 0004 cancelado en A y en la papelera.
 *
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, owner: User, pharmacist: User, driver: User, centerA: Center, centerB: Center, first: Shipment, trashed: Shipment}
 */
function shipmentListScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $pharmacist->pharmacies()->attach($a->id);
    $driver->pharmacies()->attach($a->id);
    $centerA = makeCenter($tenant, [$a], ['nombre_centro' => 'Residencia A']);
    $centerB = makeCenter($tenant, [$b], ['nombre_centro' => 'Residencia B']);
    $first = makeShipment($tenant, $a, $centerA, [
        'code' => 'ALB-2026-0001', 'status' => Shipment::STATUS_PENDING, 'driver_id' => $driver->id, 'scheduled_at' => '2026-10-09 23:30:00',
    ]);
    makeShipment($tenant, $a, $centerA, ['code' => 'ALB-2026-0002', 'type' => Shipment::TYPE_CLINICA, 'scheduled_at' => '2026-10-09 10:00:00']);
    makeShipment($tenant, $b, $centerB, ['code' => 'ALB-2026-0003', 'status' => Shipment::STATUS_DELIVERED, 'scheduled_at' => '2026-10-11 09:00:00']);
    $trashed = makeShipment($tenant, $a, $centerA, ['code' => 'ALB-2026-0004', 'status' => Shipment::STATUS_CANCELLED]);

    inTenant($tenant, function () use ($first, $trashed): void {
        $first->items()->create(['position' => 0, 'name' => 'Omeprazol', 'quantity' => 1]);
        $first->items()->create(['position' => 1, 'name' => 'Paracetamol', 'quantity' => 1]);
        $trashed->delete();
    });

    return compact('tenant', 'a', 'b', 'owner', 'pharmacist', 'driver', 'centerA', 'centerB', 'first', 'trashed');
}

/**
 * @return list<string>
 */
function listedShipmentCodes(TestCase $test, User $actor, string $query): array
{
    Sanctum::actingAs($actor);

    return (array) $test->getJson('/api/shipments?'.$query)->assertOk()->json('data.*.code');
}

it('lista con la forma de fila del contrato, sin la papelera', function () {
    $s = shipmentListScenario();
    Sanctum::actingAs($s['owner']);

    $this->getJson('/api/shipments?sort=code')->assertOk()
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('data.0.id', $s['first']->id)
        ->assertJsonPath('data.0.code', 'ALB-2026-0001')
        ->assertJsonPath('data.0.type', 'residencia')
        ->assertJsonPath('data.0.status', 'pending')
        ->assertJsonPath('data.0.scheduled_at', '2026-10-09T23:30:00+00:00')
        ->assertJsonPath('data.0.pharmacy', ['id' => $s['a']->id, 'name' => 'Farmacia A'])
        ->assertJsonPath('data.0.center', ['id' => $s['centerA']->id, 'name' => 'Residencia A'])
        ->assertJsonPath('data.0.driver', ['id' => $s['driver']->id, 'name' => 'Ana Ruiz'])
        ->assertJsonPath('data.0.items_count', 2)
        ->assertJsonPath('data.0.deleted_at', null)
        ->assertJsonPath('data.1.driver', null)
        ->assertJsonPath('data.1.items_count', 0);
});

it('ordena por código, fecha programada y estado', function () {
    $s = shipmentListScenario();

    expect(listedShipmentCodes($this, $s['owner'], 'sort=-code'))->toBe(['ALB-2026-0003', 'ALB-2026-0002', 'ALB-2026-0001'])
        ->and(listedShipmentCodes($this, $s['owner'], 'sort=-scheduled_at'))->toBe(['ALB-2026-0003', 'ALB-2026-0001', 'ALB-2026-0002'])
        ->and(listedShipmentCodes($this, $s['owner'], 'sort=status'))->toBe(['ALB-2026-0003', 'ALB-2026-0002', 'ALB-2026-0001']);
});

it('filtra por estado, tipo, farmacia, centro, conductor y busca por código', function () {
    $s = shipmentListScenario();
    $codes = fn (string $query) => listedShipmentCodes($this, $s['owner'], $query.'&sort=code');

    expect($codes('filter[status]=pending'))->toBe(['ALB-2026-0001'])
        ->and($codes('filter[type]=clinica'))->toBe(['ALB-2026-0002'])
        ->and($codes("filter[pharmacy_id]={$s['b']->id}"))->toBe(['ALB-2026-0003'])
        ->and($codes("filter[center_id]={$s['centerA']->id}"))->toBe(['ALB-2026-0001', 'ALB-2026-0002'])
        ->and($codes("filter[driver_id]={$s['driver']->id}"))->toBe(['ALB-2026-0001'])
        ->and($codes('search=0002'))->toBe(['ALB-2026-0002'])
        ->and($codes('search=%25'))->toBe([]);
});

it('las fechas filtran por día de Madrid sobre scheduled_at e ignoran una fecha inválida', function () {
    $s = shipmentListScenario();
    $codes = fn (string $query) => listedShipmentCodes($this, $s['owner'], $query.'&sort=code');

    // 0001 es a las 23:30 UTC del 9: las 01:30 del 10 en Madrid.
    expect($codes('filter[date_from]=2026-10-10&filter[date_to]=2026-10-10'))->toBe(['ALB-2026-0001'])
        ->and($codes('filter[date_to]=2026-10-09'))->toBe(['ALB-2026-0002'])
        ->and($codes('filter[date_from]=2026-10-11'))->toBe(['ALB-2026-0003'])
        ->and($codes('filter[date_from]=2026-02-31'))->toBe(['ALB-2026-0001', 'ALB-2026-0002', 'ALB-2026-0003'])
        ->and($codes('filter[date_to]=ayer'))->toBe(['ALB-2026-0001', 'ALB-2026-0002', 'ALB-2026-0003']);
});

it('cada uno lista lo que ve: el farmacéutico sus farmacias y el conductor lo suyo sin borradores', function () {
    $s = shipmentListScenario();

    expect(listedShipmentCodes($this, $s['pharmacist'], 'sort=code'))->toBe(['ALB-2026-0001', 'ALB-2026-0002'])
        ->and(listedShipmentCodes($this, $s['driver'], 'sort=code'))->toBe(['ALB-2026-0001'])
        ->and(listedShipmentCodes($this, $s['pharmacist'], "filter[pharmacy_id]={$s['b']->id}"))->toBe([]);
});

it('la papelera exige shipments.delete', function () {
    $s = shipmentListScenario();

    expect(listedShipmentCodes($this, $s['pharmacist'], 'filter[trashed]=only'))->toBe(['ALB-2026-0004']);

    Sanctum::actingAs($s['driver']);
    $this->getJson('/api/shipments?filter[trashed]=only')->assertForbidden()
        ->assertJsonPath('message', 'No tienes permiso para ver los albaranes eliminados.');

    Sanctum::actingAs($s['owner']);
    $this->getJson('/api/shipments?filter[trashed]=only')->assertOk()
        ->assertJsonPath('data.0.code', 'ALB-2026-0004')
        ->assertJsonPath('data.0.deleted_at', fn ($value) => is_string($value));
});

it('sin shipments.view, 403; aislado entre clientes', function () {
    $s = shipmentListScenario();
    $technician = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN);
    Sanctum::actingAs($technician);
    $this->getJson('/api/shipments')->assertForbidden();

    assertTenantIsolation($this, shipmentListScenario()['owner'], $s['first']->id, ['list' => '/api/shipments']);
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Shipments/ShipmentListTest.php`
Resultado esperado: FAIL con 405 en `GET /api/shipments`.

- [ ] **Paso 3: Implementar**

`api/app/Http/Resources/ShipmentListResource.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Pharmacy;
use App\Models\Shipment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Fila del listado de albaranes. Necesita `pharmacy`, `center` y `driver` cargados y `items_count` (withCount).
 *
 * @mixin Shipment
 */
class ShipmentListResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $pharmacy = $this->pharmacy;
        assert($pharmacy instanceof Pharmacy);
        $center = $this->center;

        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'code' => $this->code,
            'type' => $this->type,
            'status' => $this->status,
            'scheduled_at' => $this->scheduled_at?->toIso8601String(),
            'pharmacy' => ['id' => $pharmacy->id, 'name' => $pharmacy->name],
            'center' => $center === null ? null : ['id' => $center->id, 'name' => $center->nombre_centro],
            'driver' => ShipmentResource::person($this->driver),
            'items_count' => (int) $this->items_count,
            'created_at' => $this->created_at?->toIso8601String(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
        ];
    }
}
```

`api/app/Http/Controllers/Shipments/ShipmentController.php`: añadir a los `use`:

```php
use App\Exceptions\ApiException;
use App\Http\Resources\ShipmentListResource;
use App\Support\Api\ApiResponse;
use App\Support\Api\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
```

y estos métodos antes de `store()`:

```php
    /**
     * Listado de albaranes visibles (hito 5, §3.3). Los filtros de fecha son días en display_timezone sobre scheduled_at.
     */
    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $search = ListQuery::stringParam($request, 'search');
        $trashed = ListQuery::filter($request, 'trashed') === 'only';

        if ($trashed && ! $actor->checkPermissionTo('shipments.delete')) {
            throw ApiException::forbidden('No tienes permiso para ver los albaranes eliminados.');
        }

        // Los filtros solo estrechan lo visible: filtrar por una farmacia o un centro ajenos no revela nada.
        $query = Shipment::query()->visibleTo($actor)
            ->with(['pharmacy', 'center', 'driver'])
            ->withCount('items')
            ->when($trashed, fn (Builder $q) => $q->onlyTrashed())
            ->when($search !== null, fn (Builder $q) => $q->where('code', 'like', ListQuery::like((string) $search)));

        foreach (['status', 'type'] as $field) {
            $value = ListQuery::filter($request, $field);

            if ($value !== null) {
                $query->where($field, $value);
            }
        }

        foreach (['pharmacy_id', 'center_id', 'driver_id'] as $field) {
            $value = ListQuery::filter($request, $field);

            if ($value !== null) {
                $query->where($field, (int) $value);
            }
        }

        $from = self::day(ListQuery::filter($request, 'date_from'));
        $to = self::day(ListQuery::filter($request, 'date_to'));

        if ($from !== null) {
            $query->where('scheduled_at', '>=', $from->copy()->utc());
        }

        if ($to !== null) {
            $query->where('scheduled_at', '<', $to->copy()->addDay()->utc());
        }

        ListQuery::applySort($query, $request, ['code', 'scheduled_at', 'status', 'created_at'], '-created_at');

        return ApiResponse::paginated($query->paginate(ListQuery::perPage($request)), ShipmentListResource::class);
    }
```

y este método privado al final de la clase:

```php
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
```

`api/routes/api.php`: insertar como **primera** ruta de albaranes (antes de `driver-candidates`):

```php
    Route::get('/shipments', [ShipmentController::class, 'index'])->can('viewAny', Shipment::class);
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Shipments tests/Feature/Security/RouteAuditTest.php`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): listado de albaranes con filtros, búsqueda, orden y papelera

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 7: Salida y entrega (temperaturas, `occurred_at`, firma PNG y foto de entrega)

**Archivos:**
- Crear: `api/app/Rules/PngDataUri.php`
- Crear: `api/app/Support/Shipments/OccurredAt.php`
- Crear: `api/app/Services/Shipments/ShipmentEvidence.php`, `Delivery.php`
- Modificar: `api/app/Services/Shipments/ShipmentWorkflow.php`
- Crear: `api/app/Http/Requests/Shipments/ShipmentPhotoRules.php`, `DepartShipmentRequest.php`, `DeliverShipmentRequest.php`
- Modificar: `api/app/Http/Controllers/Shipments/ShipmentActionController.php`
- Modificar: `api/app/Services/Files/FileStorage.php`, `api/app/Policies/FilePolicy.php`
- Modificar: `api/routes/api.php`
- Test: `api/tests/Feature/Shipments/ShipmentDeliveryTest.php`

**Interfaces:**
- Consume: `ShipmentWorkflow::transition()` (tarea 4), `TemperatureRanges`, `FileStorage::store()`, `File::CATEGORY_*`, `ShipmentSignature::TYPE_DELIVERY`.
- Produce:
  - `PngDataUri` (regla) y `PngDataUri::decode(string $value): ?string`.
  - `OccurredAt::resolve(?string $value, string $field, ?CarbonInterface $notBefore = null, string $beforeMessage = ''): Carbon` y `OccurredAt::FUTURE`.
  - `ShipmentEvidence::{NOT_CARRIED, MISSING, carries(Shipment, string): bool, logCoolerReadings(Shipment, ?float $room, ?float $coldChain, CarbonInterface $at, User): void, logTemperature(Shipment, string $cooler, float $celsius, CarbonInterface $at, User, ?string $notes): ShipmentTemperatureLog, storeSignature(Shipment, string $png, string $signerName, ?string $document, CarbonInterface $at, User): File, assertCanAddPhoto(Shipment): void, storePhoto(Shipment, UploadedFile, User): File}`. La tarea 8 añade `addTemperature` y `addPhoto`.
  - `Delivery` (valor de solo lectura) con `occurredAt`, `signerName`, `signerIdDocument`, `signaturePng`, `roomTemp`, `coldChainTemp`, `photo`.
  - `ShipmentWorkflow::depart(Shipment, User, ?string $occurredAt, ?float $roomTemp, ?float $coldChainTemp): Shipment` y `deliver(Shipment, User, Delivery): Shipment`.
  - `ShipmentPhotoRules::{rules(bool $required): array, messages(): array}`.
  - `FileStorage::store()` acepta `Shipment`; nuevo `FileStorage::storeContents(Pharmacy|User|Center|Shipment $owner, string $contents, string $originalName, string $mime, string $extension, string $category, ?User $uploader): File`.
  - `FilePolicy`: la firma y las fotos de un albarán se ven si se ve el albarán; `DELETE /files/{id}` de esos archivos, 403 (404 si no se ve).

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Shipments/ShipmentDeliveryTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\File;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Files\FileStorage;
use App\Support\Permissions\BaseRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * Farmacia A con farmacéutico y conductora; farmacéutico de B. Albaranes de A con nevera de ambiente R-9.
 *
 * @return array{tenant: Tenant, a: Pharmacy, owner: User, pharmacist: User, driver: User, pharmacistB: User, center: Center}
 */
function deliveryScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER);
    $pharmacistB = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $pharmacist->pharmacies()->attach($a->id);
    $driver->pharmacies()->attach($a->id);
    $pharmacistB->pharmacies()->attach($b->id);
    $center = makeCenter($tenant, [$a]);

    return compact('tenant', 'a', 'owner', 'pharmacist', 'driver', 'pharmacistB', 'center');
}

/**
 * @param  array{tenant: Tenant, a: Pharmacy, driver: User, center: Center}  $s
 * @param  array<string, mixed>  $attributes
 */
function deliveryShipment(array $s, string $status, array $attributes = []): Shipment
{
    return makeShipment($s['tenant'], $s['a'], $s['center'], [
        'status' => $status, 'driver_id' => $s['driver']->id, 'has_room_cooler' => true, 'room_cooler_serial' => 'R-9', ...$attributes,
    ]);
}

/**
 * Cuerpo multipart de la entrega.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function deliveryBody(array $overrides = []): array
{
    return array_replace([
        'signer_name' => 'María López',
        'signer_id_document' => '12345678Z',
        'signature' => signatureDataUri(),
        'room_temp' => '21.5',
    ], $overrides);
}

it('registra la salida con la temperatura de la nevera que lleva y calcula el fuera de rango', function () {
    $this->travelTo(Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    $s = deliveryScenario();
    $shipment = deliveryShipment($s, Shipment::STATUS_PENDING);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/depart", ['room_temp' => 27.5, 'is_out_of_range' => false])->assertOk()
        ->assertJsonPath('data.status', 'in_transit')
        ->assertJsonPath('data.departed_at', '2026-10-09T10:00:00+00:00')
        ->assertJsonPath('data.temperature_logs.0.cooler_type', 'room')
        ->assertJsonPath('data.temperature_logs.0.temp_celsius', 27.5)
        ->assertJsonPath('data.temperature_logs.0.is_out_of_range', true)
        ->assertJsonPath('data.temperature_logs.0.recorded_at', '2026-10-09T10:00:00+00:00')
        ->assertJsonPath('data.temperature_logs.0.recorded_by.id', $s['driver']->id)
        ->assertJsonPath('data.status_history.0.to_status', 'in_transit');
});

it('la salida exige la temperatura de cada nevera que lleva y rechaza la de una que no lleva', function () {
    $s = deliveryScenario();
    $shipment = deliveryShipment($s, Shipment::STATUS_PENDING);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/shipments/{$shipment->id}/depart")->assertStatus(422)
        ->assertJsonPath('errors.room_temp.0', 'Indica la temperatura de la nevera de ambiente.');
    $this->postJson("/api/shipments/{$shipment->id}/depart", ['room_temp' => 20, 'cold_chain_temp' => 5])->assertStatus(422)
        ->assertJsonPath('errors', ['cold_chain_temp' => ['El albarán no lleva nevera de cadena de frío.']]);
    $this->postJson("/api/shipments/{$shipment->id}/depart", ['room_temp' => 61])->assertStatus(422)->assertJsonValidationErrors('room_temp');

    $withoutCoolers = deliveryShipment($s, Shipment::STATUS_PENDING, ['has_room_cooler' => false, 'room_cooler_serial' => null]);
    $this->postJson("/api/shipments/{$withoutCoolers->id}/depart")->assertOk()->assertJsonPath('data.temperature_logs', []);

    expect(inTenant($s['tenant'], fn () => $shipment->fresh()?->status))->toBe('pending');
});

it('occurred_at admite 5 minutos de margen, no más, y se guarda en UTC aunque llegue con desfase', function () {
    $this->travelTo(Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    $s = deliveryScenario();
    Sanctum::actingAs($s['pharmacist']);
    $late = deliveryShipment($s, Shipment::STATUS_PENDING);
    $ok = deliveryShipment($s, Shipment::STATUS_PENDING);
    $offset = deliveryShipment($s, Shipment::STATUS_PENDING);

    $this->postJson("/api/shipments/{$late->id}/depart", ['room_temp' => 20, 'occurred_at' => '2026-10-09T10:06:00+00:00'])->assertStatus(422)
        ->assertJsonPath('errors.occurred_at.0', 'La fecha y hora no pueden ser futuras.');
    $this->postJson("/api/shipments/{$ok->id}/depart", ['room_temp' => 20, 'occurred_at' => '2026-10-09T10:04:00+00:00'])->assertOk()
        ->assertJsonPath('data.departed_at', '2026-10-09T10:04:00+00:00');
    $this->postJson("/api/shipments/{$offset->id}/depart", ['room_temp' => 20, 'occurred_at' => '2026-10-09T09:30:00+02:00'])->assertOk()
        ->assertJsonPath('data.departed_at', '2026-10-09T07:30:00+00:00')
        ->assertJsonPath('data.temperature_logs.0.recorded_at', '2026-10-09T07:30:00+00:00');
});

it('entrega con firma: cierra el albarán y guarda la firma, la foto y las temperaturas', function () {
    $this->travelTo(Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    $s = deliveryScenario();
    $shipment = deliveryShipment($s, Shipment::STATUS_IN_TRANSIT, ['departed_at' => '2026-10-09 09:00:00']);
    Sanctum::actingAs($s['driver']);

    $response = $this->post("/api/shipments/{$shipment->id}/deliver", deliveryBody([
        'photo' => UploadedFile::fake()->image('entrega.jpg', 50, 50),
    ]), ['Accept' => 'application/json'])->assertOk()
        ->assertJsonPath('data.status', 'delivered')
        ->assertJsonPath('data.arrived_at', '2026-10-09T10:00:00+00:00')
        ->assertJsonPath('data.completed_at', '2026-10-09T10:00:00+00:00')
        ->assertJsonPath('data.signature.signer_name', 'María López')
        ->assertJsonPath('data.signature.signer_id_document', '12345678Z')
        ->assertJsonPath('data.signature.signed_at', '2026-10-09T10:00:00+00:00')
        ->assertJsonPath('data.temperature_logs.0.temp_celsius', 21.5)
        ->assertJsonPath('data.temperature_logs.0.is_out_of_range', false)
        ->assertJsonPath('data.photos.0.original_name', 'entrega.jpg')
        ->assertJsonPath('data.photos.0.uploaded_by.id', $s['driver']->id)
        ->assertJsonPath('data.status_history.0.from_status', 'in_transit')
        ->assertJsonPath('data.status_history.0.to_status', 'delivered');

    $signature = inTenant($s['tenant'], fn () => File::query()->findOrFail($response->json('data.signature.file_id')));

    expect($signature->category)->toBe(File::CATEGORY_SIGNATURE)
        ->and($signature->mime)->toBe('image/png')
        ->and($signature->fileable_type)->toBe(Shipment::class)
        ->and($signature->fileable_id)->toBe($shipment->id)
        ->and(Storage::disk('files')->get($signature->path))->toBe(base64_decode(SIGNATURE_PNG_BASE64))
        ->and($signature->path)->toStartWith("tenants/{$s['tenant']->id}/shipments/{$shipment->id}/");
});

it('valida la firma: PNG en base64 de hasta 1 MB, con quien la recibe', function () {
    $s = deliveryScenario();
    $shipment = deliveryShipment($s, Shipment::STATUS_IN_TRANSIT, ['departed_at' => now()->subHour()]);
    Sanctum::actingAs($s['driver']);
    $deliver = fn (array $overrides) => $this->post("/api/shipments/{$shipment->id}/deliver", deliveryBody($overrides), ['Accept' => 'application/json']);
    $notPng = 'La firma debe ser una imagen PNG.';

    $deliver(['signature' => null])->assertStatus(422)->assertJsonValidationErrors('signature');
    $deliver(['signer_name' => null])->assertStatus(422)->assertJsonValidationErrors('signer_name');
    $deliver(['signature' => 'hola'])->assertStatus(422)->assertJsonPath('errors.signature.0', $notPng);
    $deliver(['signature' => 'data:image/png;base64,no-es-base64!'])->assertStatus(422)->assertJsonPath('errors.signature.0', $notPng);
    $deliver(['signature' => 'data:image/png;base64,'.base64_encode('GIF89a-no-es-png')])->assertStatus(422)->assertJsonPath('errors.signature.0', $notPng);
    $deliver(['signature' => 'data:image/jpeg;base64,'.SIGNATURE_PNG_BASE64])->assertStatus(422)->assertJsonPath('errors.signature.0', $notPng);
    $deliver(['signature' => 'data:image/png;base64,'.base64_encode("\x89PNG\r\n\x1a\n".str_repeat('a', 1048576))])
        ->assertStatus(422)->assertJsonPath('errors.signature.0', 'La firma no puede superar 1 MB.');

    expect(inTenant($s['tenant'], fn () => $shipment->fresh()?->status))->toBe('in_transit')
        ->and(Storage::disk('files')->allFiles())->toBe([]);
});

it('la entrega no puede ser anterior a la salida', function () {
    $this->travelTo(Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    $s = deliveryScenario();
    $shipment = deliveryShipment($s, Shipment::STATUS_IN_TRANSIT, ['departed_at' => '2026-10-09 09:00:00']);
    Sanctum::actingAs($s['driver']);

    $this->post("/api/shipments/{$shipment->id}/deliver", deliveryBody(['occurred_at' => '2026-10-09T08:59:00+00:00']), ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('errors.occurred_at.0', 'La entrega no puede ser anterior a la salida.');
    $this->post("/api/shipments/{$shipment->id}/deliver", deliveryBody(['occurred_at' => '2026-10-09T09:45:00+00:00']), ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.arrived_at', '2026-10-09T09:45:00+00:00');
});

it('la foto de entrega cuenta para el máximo de fotos y, si no cabe, no guarda nada', function () {
    config(['gesfar.shipments.max_photos' => 1]);
    $s = deliveryScenario();
    $shipment = deliveryShipment($s, Shipment::STATUS_IN_TRANSIT, ['departed_at' => now()->subHour()]);
    inTenant($s['tenant'], fn () => app(FileStorage::class)->store($shipment, UploadedFile::fake()->image('antes.jpg'), File::CATEGORY_PHOTO, $s['driver']));
    Sanctum::actingAs($s['driver']);

    $this->post("/api/shipments/{$shipment->id}/deliver", deliveryBody(['photo' => UploadedFile::fake()->image('entrega.jpg')]), ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('errors.photo.0', 'Este albarán ya tiene el máximo de 1 fotos.');
    $this->post("/api/shipments/{$shipment->id}/deliver", deliveryBody(['photo' => pdfUpload('entrega.pdf')]), ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('errors.photo.0', 'La foto debe ser una imagen JPG, PNG o WEBP.');

    expect(inTenant($s['tenant'], fn () => $shipment->files()->count()))->toBe(1)
        ->and(Storage::disk('files')->allFiles())->toHaveCount(1)
        ->and(inTenant($s['tenant'], fn () => $shipment->signature()->exists()))->toBeFalse();
});

it('salida y entrega solo desde su estado: 422 INVALID_TRANSITION', function () {
    $s = deliveryScenario();
    Sanctum::actingAs($s['owner']);

    foreach (['draft', 'pending', 'in_transit', 'delivered', 'failed', 'cancelled', 'returned'] as $status) {
        $shipment = deliveryShipment($s, $status, ['has_room_cooler' => false, 'room_cooler_serial' => null]);

        if ($status !== 'pending') {
            $this->postJson("/api/shipments/{$shipment->id}/depart")->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
        }

        if ($status !== 'in_transit') {
            $this->post("/api/shipments/{$shipment->id}/deliver", deliveryBody(['room_temp' => null]), ['Accept' => 'application/json'])
                ->assertStatus(422)
                ->assertJsonPath('code', 'INVALID_TRANSITION');
        }
    }

    expect(Storage::disk('files')->allFiles())->toBe([]);
});

it('la firma se descarga con URL firmada si se ve el albarán y nunca se borra por /files', function () {
    $s = deliveryScenario();
    $shipment = deliveryShipment($s, Shipment::STATUS_IN_TRANSIT, ['departed_at' => now()->subHour()]);
    Sanctum::actingAs($s['driver']);
    $fileId = $this->post("/api/shipments/{$shipment->id}/deliver", deliveryBody(), ['Accept' => 'application/json'])->assertOk()
        ->json('data.signature.file_id');

    Sanctum::actingAs($s['pharmacist']);
    $this->getJson("/api/files/{$fileId}/url")->assertOk()->assertJsonStructure(['data' => ['url', 'expires_at']]);
    Sanctum::actingAs($s['pharmacistB']);
    $this->getJson("/api/files/{$fileId}/url")->assertNotFound();
    $this->deleteJson("/api/files/{$fileId}")->assertNotFound();
    Sanctum::actingAs($s['owner']);
    $this->deleteJson("/api/files/{$fileId}")->assertForbidden()
        ->assertJsonPath('message', 'La firma y las fotos de un albarán no se pueden borrar.');

    assertTenantIsolation($this, deliveryScenario()['owner'], $fileId, ['show' => '/api/files/{id}/url', 'delete' => '/api/files/{id}']);
});

it('aísla salida y entrega entre clientes', function () {
    $s = deliveryScenario();
    $shipment = deliveryShipment($s, Shipment::STATUS_PENDING);

    assertTenantIsolation($this, deliveryScenario()['owner'], $shipment->id, ['post' => [
        '/api/shipments/{id}/depart',
        '/api/shipments/{id}/deliver',
    ]]);
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Shipments/ShipmentDeliveryTest.php`
Resultado esperado: FAIL con 404/405 en `/depart` y `/deliver` y `Class "App\Rules\PngDataUri" not found`.

- [ ] **Paso 3: Archivos: `FileStorage` y `FilePolicy`**

`api/app/Services/Files/FileStorage.php`:
- Añadir `use App\Models\Shipment;`.
- Cambiar la firma de `store()` a `public function store(Pharmacy|User|Center|Shipment $owner, UploadedFile $upload, string $category, ?User $uploader): File`.
- Añadir este método tras `store()`:

```php
    /**
     * Guarda un contenido ya en memoria (la firma PNG decodificada) con la misma ruta y fila que store().
     * La extensión y el MIME los fija quien llama, que ya ha validado el contenido.
     */
    public function storeContents(
        Pharmacy|User|Center|Shipment $owner,
        string $contents,
        string $originalName,
        string $mime,
        string $extension,
        string $category,
        ?User $uploader,
    ): File {
        $path = sprintf('tenants/%d/%s/%d/%s.%s', $this->context->id(), $owner->getTable(), $owner->id, Str::uuid()->toString(), $extension);

        $this->disk()->put($path, $contents);

        try {
            return $owner->files()->create([
                'category' => $category,
                'disk' => self::DISK,
                'path' => $path,
                'original_name' => self::cleanName($originalName),
                'mime' => $mime,
                'size' => strlen($contents),
                'uploaded_by' => $uploader?->id,
            ]);
        } catch (Throwable $e) {
            $this->disk()->delete($path);

            throw $e;
        }
    }
```

`api/app/Policies/FilePolicy.php`:
- Añadir `use App\Models\Shipment;` y `use App\Support\Api\ErrorCode;`.
- En `view()`, añadir antes de la primera rama `$owner instanceof User`:

```php
            // Firma y fotos de un albarán: las ve quien ve el albarán (no en la papelera: fileable es null → 404).
            $owner instanceof Shipment => $this->ownerAbility($user, 'view', $owner),
```

- En `delete()`, añadir antes de la primera rama `$owner instanceof User`:

```php
            $owner instanceof Shipment => $this->shipmentFileDeletion($user, $owner),
```

- Añadir el método y ampliar el tipo de `ownerAbility()`:

```php
    /**
     * La firma y las fotos de un albarán son prueba de la entrega: no se borran (403 si se ve el albarán, 404 si no).
     * Solo desaparecen con el borrado definitivo del albarán.
     */
    private function shipmentFileDeletion(User $user, Shipment $shipment): Response
    {
        $view = $this->ownerAbility($user, 'view', $shipment);

        return $view->allowed()
            ? Response::deny('La firma y las fotos de un albarán no se pueden borrar.', ErrorCode::Forbidden->value)
            : $view;
    }

    private function ownerAbility(User $user, string $ability, Pharmacy|User|Center|Shipment $owner): Response
    {
        return Gate::forUser($user)->inspect($ability, $owner);
    }
```

(sustituye al `ownerAbility()` existente, que solo admitía `Pharmacy|User|Center`).

- [ ] **Paso 4: Regla de la firma, `occurred_at` y evidencias**

`api/app/Rules/PngDataUri.php`:

```php
<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Firma de entrega: `data:image/png;base64,...` que decodifica (base64 estricto), empieza por la firma PNG y pesa
 * como mucho gesfar.shipments.signature_max_bytes (1 MB). Se comprueba la longitud antes de decodificar.
 */
final class PngDataUri implements ValidationRule
{
    public const PREFIX = 'data:image/png;base64,';

    private const PNG_MAGIC = "\x89PNG\r\n\x1a\n";

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && strlen($value) > self::maxEncodedLength()) {
            $fail('La firma no puede superar 1 MB.');

            return;
        }

        $png = is_string($value) ? self::decode($value) : null;

        if ($png === null) {
            $fail('La firma debe ser una imagen PNG.');

            return;
        }

        if (strlen($png) > self::maxBytes()) {
            $fail('La firma no puede superar 1 MB.');
        }
    }

    /**
     * Bytes de la imagen, o null si no es un data URI PNG válido.
     */
    public static function decode(string $value): ?string
    {
        if (! str_starts_with($value, self::PREFIX)) {
            return null;
        }

        $bytes = base64_decode(substr($value, strlen(self::PREFIX)), true);

        return is_string($bytes) && str_starts_with($bytes, self::PNG_MAGIC) ? $bytes : null;
    }

    private static function maxBytes(): int
    {
        return (int) config('gesfar.shipments.signature_max_bytes');
    }

    private static function maxEncodedLength(): int
    {
        return strlen(self::PREFIX) + 4 * (int) ceil(self::maxBytes() / 3);
    }
}
```

`api/app/Support/Shipments/OccurredAt.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Shipments;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Momento de un hito (salida, entrega, lectura de temperatura). Permite registrar después lo que pasó antes (hito 5,
 * §3.2): por defecto ahora; no puede ser futuro (con el margen de gesfar.shipments.clock_tolerance_minutes) ni anterior
 * al hito previo. Siempre en UTC: Eloquent guardaría la hora local de una fecha con desfase.
 */
final class OccurredAt
{
    public const FUTURE = 'La fecha y hora no pueden ser futuras.';

    public static function resolve(?string $value, string $field, ?CarbonInterface $notBefore = null, string $beforeMessage = ''): Carbon
    {
        $at = $value === null ? now() : Carbon::parse($value)->utc();
        $limit = now()->addMinutes((int) config('gesfar.shipments.clock_tolerance_minutes'));

        if ($at->greaterThan($limit)) {
            throw ValidationException::withMessages([$field => [self::FUTURE]]);
        }

        if ($notBefore !== null && $at->lessThan($notBefore)) {
            throw ValidationException::withMessages([$field => [$beforeMessage]]);
        }

        return $at;
    }
}
```

`api/app/Services/Shipments/Delivery.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Shipments;

use Illuminate\Http\UploadedFile;

/**
 * Datos de la entrega ya validados (DeliverShipmentRequest::delivery()). signaturePng son los bytes de la imagen.
 */
final readonly class Delivery
{
    public function __construct(
        public ?string $occurredAt,
        public string $signerName,
        public ?string $signerIdDocument,
        public string $signaturePng,
        public ?float $roomTemp,
        public ?float $coldChainTemp,
        public ?UploadedFile $photo,
    ) {}
}
```

`api/app/Services/Shipments/ShipmentEvidence.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Shipments;

use App\Models\File;
use App\Models\Shipment;
use App\Models\ShipmentSignature;
use App\Models\ShipmentTemperatureLog;
use App\Models\User;
use App\Services\Files\FileStorage;
use App\Support\Shipments\TemperatureRanges;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Temperaturas, firma y fotos de un albarán. Estos métodos se llaman con la fila del albarán ya bloqueada
 * (ShipmentWorkflow o los métodos públicos con transacción de la tarea 8).
 */
final class ShipmentEvidence
{
    public const NOT_CARRIED = [
        TemperatureRanges::ROOM => 'El albarán no lleva nevera de ambiente.',
        TemperatureRanges::COLD_CHAIN => 'El albarán no lleva nevera de cadena de frío.',
    ];

    public const MISSING = [
        TemperatureRanges::ROOM => 'Indica la temperatura de la nevera de ambiente.',
        TemperatureRanges::COLD_CHAIN => 'Indica la temperatura de la nevera de cadena de frío.',
    ];

    private const READING_FIELDS = [TemperatureRanges::ROOM => 'room_temp', TemperatureRanges::COLD_CHAIN => 'cold_chain_temp'];

    public function __construct(private readonly FileStorage $files) {}

    public static function carries(Shipment $shipment, string $cooler): bool
    {
        return $cooler === TemperatureRanges::ROOM ? $shipment->has_room_cooler : $shipment->has_cold_chain_cooler;
    }

    /**
     * Temperaturas de la salida o la entrega: la de cada nevera que lleva el albarán es obligatoria y la de una que no
     * lleva da 422. Se validan todas antes de guardar ninguna.
     */
    public function logCoolerReadings(Shipment $shipment, ?float $room, ?float $coldChain, CarbonInterface $at, User $actor): void
    {
        $readings = [TemperatureRanges::ROOM => $room, TemperatureRanges::COLD_CHAIN => $coldChain];
        $errors = [];

        foreach ($readings as $cooler => $value) {
            $carried = self::carries($shipment, $cooler);

            if ($carried && $value === null) {
                $errors[self::READING_FIELDS[$cooler]] = [self::MISSING[$cooler]];
            }

            if (! $carried && $value !== null) {
                $errors[self::READING_FIELDS[$cooler]] = [self::NOT_CARRIED[$cooler]];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        foreach ($readings as $cooler => $value) {
            if ($value !== null) {
                $this->logTemperature($shipment, $cooler, $value, $at, $actor, null);
            }
        }
    }

    /**
     * Una lectura manual. is_out_of_range se calcula aquí con el rango vigente y no cambia si luego cambia el rango.
     */
    public function logTemperature(Shipment $shipment, string $cooler, float $celsius, CarbonInterface $at, User $actor, ?string $notes): ShipmentTemperatureLog
    {
        return $shipment->temperatureLogs()->create([
            'cooler_type' => $cooler,
            'temp_celsius' => $celsius,
            'recorded_at' => $at,
            'is_out_of_range' => TemperatureRanges::isOutOfRange($cooler, $celsius),
            'source' => ShipmentTemperatureLog::SOURCE_MANUAL,
            'recorded_by' => $actor->id,
            'notes' => $notes,
        ]);
    }

    /**
     * La imagen (PNG ya validado) va a files (categoría signature) y la fila de la firma la referencia.
     */
    public function storeSignature(Shipment $shipment, string $png, string $signerName, ?string $document, CarbonInterface $at, User $actor): File
    {
        $file = $this->files->storeContents($shipment, $png, "firma-{$shipment->code}.png", 'image/png', 'png', File::CATEGORY_SIGNATURE, $actor);

        $shipment->signature()->create([
            'type' => ShipmentSignature::TYPE_DELIVERY,
            'signer_name' => $signerName,
            'signer_id_document' => $document,
            'signed_at' => $at,
            'file_id' => $file->id,
        ]);

        return $file;
    }

    public function assertCanAddPhoto(Shipment $shipment): void
    {
        $max = (int) config('gesfar.shipments.max_photos');

        if ($shipment->photos()->count() >= $max) {
            throw ValidationException::withMessages(['photo' => ["Este albarán ya tiene el máximo de {$max} fotos."]]);
        }
    }

    public function storePhoto(Shipment $shipment, UploadedFile $photo, User $actor): File
    {
        $this->assertCanAddPhoto($shipment);

        return $this->files->store($shipment, $photo, File::CATEGORY_PHOTO, $actor);
    }
}
```

- [ ] **Paso 5: Salida y entrega en `ShipmentWorkflow`**

`api/app/Services/Shipments/ShipmentWorkflow.php`:
- Añadir a los `use`:

```php
use App\Models\File;
use App\Support\Shipments\OccurredAt;
use Illuminate\Support\Facades\Storage;
use Throwable;
```

- Sustituir el constructor por:

```php
    public function __construct(
        private readonly TenantLock $lock,
        private readonly DriverEligibility $drivers,
        private readonly ShipmentEvidence $evidence,
    ) {}
```

- Añadir tras `publish()`:

```php
    /**
     * Pendiente → en ruta. departed_at = occurred_at (o ahora); una lectura por cada nevera que lleva.
     */
    public function depart(Shipment $shipment, User $actor, ?string $occurredAt, ?float $roomTemp, ?float $coldChainTemp): Shipment
    {
        return $this->transition($shipment, 'depart', $actor, null, function (Shipment $locked) use ($actor, $occurredAt, $roomTemp, $coldChainTemp): void {
            $at = OccurredAt::resolve($occurredAt, 'occurred_at');
            $this->evidence->logCoolerReadings($locked, $roomTemp, $coldChainTemp, $at, $actor);
            $locked->departed_at = $at;
        });
    }

    /**
     * En ruta → entregado. arrived_at y completed_at = occurred_at (no antes de la salida); firma en files, lecturas de
     * las neveras y foto opcional. Las filas se deshacen con la transacción; los ficheros ya escritos se borran aquí.
     */
    public function deliver(Shipment $shipment, User $actor, Delivery $delivery): Shipment
    {
        /** @var list<File> $stored */
        $stored = [];

        try {
            return $this->transition($shipment, 'deliver', $actor, null, function (Shipment $locked) use ($actor, $delivery, &$stored): void {
                $at = OccurredAt::resolve($delivery->occurredAt, 'occurred_at', $locked->departed_at, 'La entrega no puede ser anterior a la salida.');
                $this->evidence->logCoolerReadings($locked, $delivery->roomTemp, $delivery->coldChainTemp, $at, $actor);

                if ($delivery->photo !== null) {
                    $this->evidence->assertCanAddPhoto($locked);
                }

                $stored[] = $this->evidence->storeSignature($locked, $delivery->signaturePng, $delivery->signerName, $delivery->signerIdDocument, $at, $actor);

                if ($delivery->photo !== null) {
                    $stored[] = $this->evidence->storePhoto($locked, $delivery->photo, $actor);
                }

                $locked->forceFill(['arrived_at' => $at, 'completed_at' => $at]);
            });
        } catch (Throwable $e) {
            foreach ($stored as $file) {
                Storage::disk($file->disk)->delete($file->path);
            }

            throw $e;
        }
    }
```

- [ ] **Paso 6: Peticiones, controlador y rutas**

`api/app/Http/Requests/Shipments/ShipmentPhotoRules.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Shipments;

/**
 * Foto de un albarán (entrega o suelta): imagen por su contenido, hasta gesfar.shipments.photo_max_kb (10 MB).
 */
final class ShipmentPhotoRules
{
    /**
     * @return array<string, list<string>>
     */
    public static function rules(bool $required): array
    {
        return ['photo' => [
            $required ? 'required' : 'nullable',
            'file',
            'max:'.(int) config('gesfar.shipments.photo_max_kb'),
            'mimetypes:image/jpeg,image/png,image/webp',
        ]];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'photo.mimetypes' => 'La foto debe ser una imagen JPG, PNG o WEBP.',
            'photo.max' => 'La foto no puede superar los 10 MB.',
        ];
    }
}
```

`api/app/Http/Requests/Shipments/DepartShipmentRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Shipments;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Salida. Qué temperaturas hacen falta depende de las neveras del albarán y lo decide ShipmentEvidence con la fila
 * bloqueada; aquí solo el formato y el rango físico (−30 a 60 °C).
 */
class DepartShipmentRequest extends FormRequest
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
            'occurred_at' => ['nullable', 'date'],
            'room_temp' => ['nullable', 'numeric', 'between:-30,60'],
            'cold_chain_temp' => ['nullable', 'numeric', 'between:-30,60'],
        ];
    }

    public function occurredAt(): ?string
    {
        $value = $this->validated('occurred_at');

        return is_string($value) ? $value : null;
    }

    public function roomTemp(): ?float
    {
        return $this->temperature('room_temp');
    }

    public function coldChainTemp(): ?float
    {
        return $this->temperature('cold_chain_temp');
    }

    private function temperature(string $field): ?float
    {
        $value = $this->validated($field);

        return is_numeric($value) ? (float) $value : null;
    }
}
```

`api/app/Http/Requests/Shipments/DeliverShipmentRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Shipments;

use App\Rules\PngDataUri;
use App\Services\Shipments\Delivery;
use Illuminate\Http\UploadedFile;

/**
 * Entrega (multipart/form-data): lo de la salida más quién recibe, la firma PNG en base64 y una foto opcional.
 */
class DeliverShipmentRequest extends DepartShipmentRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'signer_name' => ['required', 'string', 'max:255'],
            'signer_id_document' => ['nullable', 'string', 'max:50'],
            'signature' => ['required', 'string', new PngDataUri],
            ...ShipmentPhotoRules::rules(required: false),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ShipmentPhotoRules::messages();
    }

    public function delivery(): Delivery
    {
        $png = PngDataUri::decode((string) $this->validated('signature'));
        assert($png !== null);
        $document = $this->validated('signer_id_document');
        $photo = $this->file('photo');

        return new Delivery(
            occurredAt: $this->occurredAt(),
            signerName: (string) $this->validated('signer_name'),
            signerIdDocument: is_string($document) ? $document : null,
            signaturePng: $png,
            roomTemp: $this->roomTemp(),
            coldChainTemp: $this->coldChainTemp(),
            photo: $photo instanceof UploadedFile ? $photo : null,
        );
    }
}
```

`api/app/Http/Controllers/Shipments/ShipmentActionController.php`: añadir a los `use` `use App\Http\Requests\Shipments\DeliverShipmentRequest;` y `use App\Http\Requests\Shipments\DepartShipmentRequest;`, y tras `publish()`:

```php
    public function depart(DepartShipmentRequest $request, Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail($this->workflow->depart(
            $shipment,
            $this->actor($request),
            $request->occurredAt(),
            $request->roomTemp(),
            $request->coldChainTemp(),
        ));
    }

    public function deliver(DeliverShipmentRequest $request, Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail($this->workflow->deliver($shipment, $this->actor($request), $request->delivery()));
    }
```

`api/routes/api.php`: tras la ruta `publish`:

```php
    Route::post('/shipments/{shipment}/depart', [ShipmentActionController::class, 'depart'])->can('depart', 'shipment');
    Route::post('/shipments/{shipment}/deliver', [ShipmentActionController::class, 'deliver'])->can('deliver', 'shipment');
```

- [ ] **Paso 7: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Shipments tests/Feature/Files tests/Feature/Security/RouteAuditTest.php`
Resultado esperado: PASS.

- [ ] **Paso 8: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): salida y entrega de albaranes con temperaturas, firma PNG y foto

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 8: Lecturas de temperatura y fotos sueltas

**Archivos:**
- Modificar: `api/app/Services/Shipments/ShipmentEvidence.php`
- Crear: `api/app/Http/Requests/Shipments/StoreTemperatureLogRequest.php`, `StoreShipmentPhotoRequest.php`
- Crear: `api/app/Http/Controllers/Shipments/ShipmentEvidenceController.php`
- Modificar: `api/routes/api.php`
- Test: `api/tests/Feature/Shipments/ShipmentEvidenceTest.php`

**Interfaces:**
- Consume: `ShipmentEvidence::{carries, logTemperature, storePhoto, NOT_CARRIED}`, `OccurredAt::resolve()`, `ShipmentStateMachine::isFinal()`, `ShipmentPhotoRules`, `TemperatureRanges::COOLERS`.
- Produce: `ShipmentEvidence::addTemperature(Shipment, User, string $cooler, float $celsius, ?string $recordedAt, ?string $notes): Shipment` y `addPhoto(Shipment, User, UploadedFile): Shipment` (transacción + fila bloqueada + estado no final, si no 422 `INVALID_TRANSITION`); `ShipmentEvidenceController::{temperature, photo}`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Shipments/ShipmentEvidenceTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\File;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/**
 * @return array{tenant: Tenant, a: Pharmacy, owner: User, pharmacist: User, driver: User, viewer: User, center: Center}
 */
function evidenceScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER);
    $viewer = makeTenantUser($tenant, ['shipments.view']);
    foreach ([$pharmacist, $driver, $viewer] as $user) {
        $user->pharmacies()->attach($a->id);
    }
    $center = makeCenter($tenant, [$a]);

    return compact('tenant', 'a', 'owner', 'pharmacist', 'driver', 'viewer', 'center');
}

/**
 * @param  array{tenant: Tenant, a: Pharmacy, driver: User, center: Center}  $s
 * @param  array<string, mixed>  $attributes
 */
function evidenceShipment(array $s, string $status = Shipment::STATUS_IN_TRANSIT, array $attributes = []): Shipment
{
    return makeShipment($s['tenant'], $s['a'], $s['center'], [
        'status' => $status, 'driver_id' => $s['driver']->id, 'has_room_cooler' => true, 'has_cold_chain_cooler' => false, ...$attributes,
    ]);
}

it('añade una lectura: fuera de rango calculado en el servidor, no el que envía el cliente', function () {
    $this->travelTo(Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    $s = evidenceScenario();
    $shipment = evidenceShipment($s);
    Sanctum::actingAs($s['driver']);

    $this->postJson("/api/shipments/{$shipment->id}/temperature-logs", [
        'cooler_type' => 'room', 'temp_celsius' => 27.5, 'is_out_of_range' => false, 'notes' => 'Parada en gasolinera',
    ])->assertOk()
        ->assertJsonPath('data.temperature_logs.0.temp_celsius', 27.5)
        ->assertJsonPath('data.temperature_logs.0.is_out_of_range', true)
        ->assertJsonPath('data.temperature_logs.0.recorded_at', '2026-10-09T10:00:00+00:00')
        ->assertJsonPath('data.temperature_logs.0.notes', 'Parada en gasolinera')
        ->assertJsonPath('data.temperature_logs.0.source', 'manual');

    $this->postJson("/api/shipments/{$shipment->id}/temperature-logs", [
        'cooler_type' => 'room', 'temp_celsius' => 18, 'recorded_at' => '2026-10-09T11:30:00+02:00',
    ])->assertOk()
        ->assertJsonPath('data.temperature_logs.0.recorded_at', '2026-10-09T09:30:00+00:00')
        ->assertJsonPath('data.temperature_logs.0.is_out_of_range', false);
});

it('el fuera de rango guardado no cambia si luego cambia el rango', function () {
    $s = evidenceScenario();
    $shipment = evidenceShipment($s);
    Sanctum::actingAs($s['driver']);
    $this->postJson("/api/shipments/{$shipment->id}/temperature-logs", ['cooler_type' => 'room', 'temp_celsius' => 27.5])->assertOk();

    config(['gesfar.shipments.temperature_ranges.room' => ['min' => 15, 'max' => 30]]);

    $this->getJson("/api/shipments/{$shipment->id}")->assertOk()
        ->assertJsonPath('data.temperature_logs.0.is_out_of_range', true)
        ->assertJsonPath('data.temperature_ranges.room', ['min' => 15, 'max' => 30]);
});

it('rechaza la lectura de una nevera que no lleva, fuera de −30 a 60 °C, futura o en un albarán cerrado', function () {
    $this->travelTo(Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    $s = evidenceScenario();
    $shipment = evidenceShipment($s);
    $delivered = evidenceShipment($s, Shipment::STATUS_DELIVERED);
    Sanctum::actingAs($s['pharmacist']);
    $post = fn (Shipment $target, array $body) => $this->postJson("/api/shipments/{$target->id}/temperature-logs", $body);

    $post($shipment, ['cooler_type' => 'cold_chain', 'temp_celsius' => 5])->assertStatus(422)
        ->assertJsonPath('errors.cooler_type.0', 'El albarán no lleva nevera de cadena de frío.');
    $post($shipment, ['cooler_type' => 'freezer', 'temp_celsius' => 5])->assertStatus(422)->assertJsonValidationErrors('cooler_type');
    $post($shipment, ['cooler_type' => 'room', 'temp_celsius' => 60.5])->assertStatus(422)->assertJsonValidationErrors('temp_celsius');
    $post($shipment, ['cooler_type' => 'room', 'temp_celsius' => -31])->assertStatus(422)->assertJsonValidationErrors('temp_celsius');
    $post($shipment, ['cooler_type' => 'room', 'temp_celsius' => 20, 'recorded_at' => '2026-10-09T10:10:00+00:00'])->assertStatus(422)
        ->assertJsonPath('errors.recorded_at.0', 'La fecha y hora no pueden ser futuras.');
    $post($delivered, ['cooler_type' => 'room', 'temp_celsius' => 20])->assertStatus(422)
        ->assertJsonPath('code', 'INVALID_TRANSITION')
        ->assertJsonPath('message', 'No se pueden registrar temperaturas en un albarán cerrado.');

    expect(inTenant($s['tenant'], fn () => $shipment->temperatureLogs()->count() + $delivered->temperatureLogs()->count()))->toBe(0);
});

it('sube fotos sueltas hasta el máximo, solo imágenes de hasta 10 MB y no en un albarán cerrado', function () {
    config(['gesfar.shipments.max_photos' => 2]);
    $s = evidenceScenario();
    $shipment = evidenceShipment($s, Shipment::STATUS_PENDING);
    $cancelled = evidenceShipment($s, Shipment::STATUS_CANCELLED);
    Sanctum::actingAs($s['driver']);
    $upload = fn (Shipment $target, UploadedFile $photo) => $this->post("/api/shipments/{$target->id}/photos", ['photo' => $photo], ['Accept' => 'application/json']);

    $upload($shipment, UploadedFile::fake()->image('carga.jpg'))->assertOk()
        ->assertJsonPath('data.photos.0.original_name', 'carga.jpg')
        ->assertJsonPath('data.photos.0.uploaded_by.id', $s['driver']->id);
    $upload($shipment, UploadedFile::fake()->image('precinto.png'))->assertOk()->assertJsonCount(2, 'data.photos');
    $upload($shipment, UploadedFile::fake()->image('otra.jpg'))->assertStatus(422)
        ->assertJsonPath('errors.photo.0', 'Este albarán ya tiene el máximo de 2 fotos.');

    $other = evidenceShipment($s, Shipment::STATUS_PENDING);
    $upload($other, pdfUpload('foto.pdf'))->assertStatus(422)->assertJsonPath('errors.photo.0', 'La foto debe ser una imagen JPG, PNG o WEBP.');
    $upload($other, UploadedFile::fake()->create('enorme.jpg', 10241, 'image/jpeg'))->assertStatus(422)
        ->assertJsonPath('errors.photo.0', 'La foto no puede superar los 10 MB.');
    $upload($cancelled, UploadedFile::fake()->image('tarde.jpg'))->assertStatus(422)
        ->assertJsonPath('message', 'No se pueden añadir fotos a un albarán cerrado.');

    $photos = inTenant($s['tenant'], fn () => $shipment->photos()->get());
    expect($photos)->toHaveCount(2)
        ->and($photos->every(fn (File $file): bool => $file->category === File::CATEGORY_PHOTO))->toBeTrue()
        ->and(Storage::disk('files')->allFiles())->toHaveCount(2);
});

it('las fotos se ven con URL firmada y no se borran por /files', function () {
    $s = evidenceScenario();
    $shipment = evidenceShipment($s);
    Sanctum::actingAs($s['driver']);
    $fileId = $this->post("/api/shipments/{$shipment->id}/photos", ['photo' => UploadedFile::fake()->image('carga.jpg')], ['Accept' => 'application/json'])
        ->assertOk()->json('data.photos.0.file_id');

    $this->getJson("/api/files/{$fileId}/url")->assertOk();
    Sanctum::actingAs($s['pharmacist']);
    $this->deleteJson("/api/files/{$fileId}")->assertForbidden();
});

it('exige su permiso y aísla entre clientes', function () {
    $s = evidenceScenario();
    $shipment = evidenceShipment($s);
    Sanctum::actingAs($s['viewer']);

    $this->postJson("/api/shipments/{$shipment->id}/temperature-logs", ['cooler_type' => 'room', 'temp_celsius' => 20])->assertForbidden();
    $this->post("/api/shipments/{$shipment->id}/photos", ['photo' => UploadedFile::fake()->image('a.jpg')], ['Accept' => 'application/json'])->assertForbidden();

    assertTenantIsolation($this, evidenceScenario()['owner'], $shipment->id, ['post' => [
        '/api/shipments/{id}/temperature-logs',
        '/api/shipments/{id}/photos',
    ]]);
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Shipments/ShipmentEvidenceTest.php`
Resultado esperado: FAIL con 404/405 en `/temperature-logs` y `/photos`.

- [ ] **Paso 3: Implementar**

`api/app/Services/Shipments/ShipmentEvidence.php`: añadir a los `use`:

```php
use App\Exceptions\ApiException;
use App\Support\Shipments\OccurredAt;
use App\Support\Shipments\ShipmentStateMachine;
use Illuminate\Support\Facades\DB;
```

y estos métodos tras `storePhoto()`:

```php
    /**
     * Lectura suelta (POST /shipments/{id}/temperature-logs): en estados no finales y para una nevera que lleve.
     */
    public function addTemperature(Shipment $shipment, User $actor, string $cooler, float $celsius, ?string $recordedAt, ?string $notes): Shipment
    {
        return DB::transaction(function () use ($shipment, $actor, $cooler, $celsius, $recordedAt, $notes): Shipment {
            $locked = $this->lockOpen($shipment, 'No se pueden registrar temperaturas en un albarán cerrado.');

            if (! self::carries($locked, $cooler)) {
                throw ValidationException::withMessages(['cooler_type' => [self::NOT_CARRIED[$cooler]]]);
            }

            $this->logTemperature($locked, $cooler, $celsius, OccurredAt::resolve($recordedAt, 'recorded_at'), $actor, $notes);

            return $locked;
        });
    }

    /**
     * Foto suelta (POST /shipments/{id}/photos): en estados no finales, hasta el máximo. La foto es lo último que se
     * escribe en la transacción (FileStorage::store ya borra el fichero si falla su fila).
     */
    public function addPhoto(Shipment $shipment, User $actor, UploadedFile $photo): Shipment
    {
        return DB::transaction(function () use ($shipment, $actor, $photo): Shipment {
            $locked = $this->lockOpen($shipment, 'No se pueden añadir fotos a un albarán cerrado.');
            $this->storePhoto($locked, $photo, $actor);

            return $locked;
        });
    }

    /**
     * Fila bloqueada (las fotos se cuentan sin carreras) y estado no final (si no, 422 INVALID_TRANSITION).
     */
    private function lockOpen(Shipment $shipment, string $message): Shipment
    {
        $locked = Shipment::query()->whereKey($shipment->id)->lockForUpdate()->firstOrFail();

        if (ShipmentStateMachine::isFinal($locked->status)) {
            throw ApiException::invalidTransition($message);
        }

        return $locked;
    }
```

`api/app/Http/Requests/Shipments/StoreTemperatureLogRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Shipments;

use App\Support\Shipments\TemperatureRanges;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTemperatureLogRequest extends FormRequest
{
    /**
     * La ruta ya autoriza con `can:`.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * is_out_of_range no se acepta: lo calcula el servidor.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'cooler_type' => ['required', 'string', Rule::in(TemperatureRanges::COOLERS)],
            'temp_celsius' => ['required', 'numeric', 'between:-30,60'],
            'recorded_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function cooler(): string
    {
        return (string) $this->validated('cooler_type');
    }

    public function celsius(): float
    {
        return (float) $this->validated('temp_celsius');
    }

    public function recordedAt(): ?string
    {
        $value = $this->validated('recorded_at');

        return is_string($value) ? $value : null;
    }

    public function notes(): ?string
    {
        $value = $this->validated('notes');

        return is_string($value) ? $value : null;
    }
}
```

`api/app/Http/Requests/Shipments/StoreShipmentPhotoRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Shipments;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class StoreShipmentPhotoRequest extends FormRequest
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
        return ShipmentPhotoRules::rules(required: true);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ShipmentPhotoRules::messages();
    }

    public function photo(): UploadedFile
    {
        $photo = $this->file('photo');
        assert($photo instanceof UploadedFile);

        return $photo;
    }
}
```

`api/app/Http/Controllers/Shipments/ShipmentEvidenceController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shipments;

use App\Http\Controllers\Controller;
use App\Http\Requests\Shipments\StoreShipmentPhotoRequest;
use App\Http\Requests\Shipments\StoreTemperatureLogRequest;
use App\Http\Resources\ShipmentResource;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Shipments\ShipmentEvidence;
use Illuminate\Http\Request;

/**
 * Lecturas de temperatura y fotos sueltas. Responden 200 con la ficha actualizada.
 */
class ShipmentEvidenceController extends Controller
{
    public function __construct(private readonly ShipmentEvidence $evidence) {}

    public function temperature(StoreTemperatureLogRequest $request, Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail($this->evidence->addTemperature(
            $shipment,
            $this->actor($request),
            $request->cooler(),
            $request->celsius(),
            $request->recordedAt(),
            $request->notes(),
        ));
    }

    public function photo(StoreShipmentPhotoRequest $request, Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail($this->evidence->addPhoto($shipment, $this->actor($request), $request->photo()));
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
```

`api/routes/api.php`: añadir `use App\Http\Controllers\Shipments\ShipmentEvidenceController;` y, tras la ruta `cancel`:

```php
    Route::post('/shipments/{shipment}/temperature-logs', [ShipmentEvidenceController::class, 'temperature'])->can('addTemperature', 'shipment');
    Route::post('/shipments/{shipment}/photos', [ShipmentEvidenceController::class, 'photo'])->can('addPhoto', 'shipment');
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Shipments tests/Feature/Security/RouteAuditTest.php`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): lecturas de temperatura y fotos de albaranes

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 9: Email al conductor (`ShipmentAssignedMail`) al publicar y al reasignar un pendiente

**Archivos:**
- Crear: `api/app/Notifications/Shipments/ShipmentAssignedMail.php`
- Crear: `api/app/Services/Shipments/DriverNotifier.php`
- Modificar: `api/app/Services/Shipments/ShipmentWorkflow.php`, `api/app/Services/Shipments/ShipmentService.php`
- Modificar: `api/tests/Feature/Notifications/MarkdownInjectionTest.php`
- Test: `api/tests/Feature/Shipments/ShipmentAssignedMailTest.php`

**Interfaces:**
- Consume: `SetTenantContext`, `TenantContext`, `ShipmentWorkflow::publish()`, `ShipmentService::update()`.
- Produce:
  - `ShipmentAssignedMail(int $tenantId, int $shipmentId, string $code, string $pharmacyName, string $centerName, ?Carbon $scheduledAt)`: notificación en cola, `ShouldBeEncrypted`, `afterCommit`, middleware `SetTenantContext`; `url(): string` → `{front_url}/albaranes/{id}`.
  - `DriverNotifier::assigned(Shipment $shipment): void` (no hace nada sin conductor).
  - `ShipmentWorkflow::publish()` avisa al conductor; `ShipmentService::update()` avisa al nuevo conductor si un pendiente cambia de conductor. Constructores finales: `ShipmentWorkflow(TenantLock, DriverEligibility, ShipmentEvidence, DriverNotifier)` y `ShipmentService(TenantLock, DriverEligibility, ShipmentWorkflow, DriverNotifier)`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Shipments/ShipmentAssignedMailTest.php`:

```php
<?php

declare(strict_types=1);

use App\Jobs\Middleware\SetTenantContext;
use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\Shipments\ShipmentAssignedMail;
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
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $otherDriver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Bruno', 'last_name' => 'Bajo']);
    foreach ([$pharmacist, $driver, $otherDriver] as $user) {
        $user->pharmacies()->attach($a->id);
    }
    $center = makeCenter($tenant, [$a], ['nombre_centro' => 'Residencia Los Olivos']);

    return compact('tenant', 'a', 'pharmacist', 'driver', 'otherDriver', 'center');
}

it('publicar con conductor le envía el email en cola, con el cliente en el contexto', function () {
    $s = assignedMailScenario();
    $draft = makeShipment($s['tenant'], $s['a'], $s['center'], ['code' => 'ALB-2026-0007', 'driver_id' => $s['driver']->id]);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/shipments/{$draft->id}/publish")->assertOk();

    Notification::assertSentTo($s['driver'], ShipmentAssignedMail::class, function (ShipmentAssignedMail $mail) use ($s, $draft): bool {
        $middleware = $mail->middleware($s['driver'], 'mail');

        return $mail->shipmentId === $draft->id
            && $mail->code === 'ALB-2026-0007'
            && $mail->pharmacyName === 'Farmacia Norte'
            && $mail->centerName === 'Residencia Los Olivos'
            && $middleware[0] instanceof SetTenantContext
            && $middleware[0]->tenantId === $s['tenant']->id;
    });
    Notification::assertSentTimes(ShipmentAssignedMail::class, 1);
    Notification::assertNotSentTo($s['otherDriver'], ShipmentAssignedMail::class);
});

it('crear con publish: true envía un email; crear un borrador, ninguno', function () {
    $s = assignedMailScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson('/api/shipments', shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['driver']->id]))->assertCreated();
    Notification::assertNothingSent();

    $this->postJson('/api/shipments', shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['driver']->id, 'publish' => true]))->assertCreated();
    Notification::assertSentTimes(ShipmentAssignedMail::class, 1);
});

it('reasignar un pendiente avisa solo al nuevo conductor; guardarlo sin cambiar de conductor no reenvía nada', function () {
    $s = assignedMailScenario();
    $pending = makeShipment($s['tenant'], $s['a'], $s['center'], ['status' => Shipment::STATUS_PENDING, 'driver_id' => $s['driver']->id]);
    Sanctum::actingAs($s['pharmacist']);

    $this->putJson("/api/shipments/{$pending->id}", shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['driver']->id, 'notes' => 'Portón trasero']))->assertOk();
    Notification::assertNothingSent();

    $this->putJson("/api/shipments/{$pending->id}", shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['otherDriver']->id]))->assertOk();
    Notification::assertSentTo($s['otherDriver'], ShipmentAssignedMail::class);
    Notification::assertNotSentTo($s['driver'], ShipmentAssignedMail::class);
    Notification::assertSentTimes(ShipmentAssignedMail::class, 1);
});

it('cambiar el conductor de un borrador no envía nada (el aviso llega al publicar)', function () {
    $s = assignedMailScenario();
    $draft = makeShipment($s['tenant'], $s['a'], $s['center'], ['driver_id' => $s['driver']->id]);
    Sanctum::actingAs($s['pharmacist']);

    $this->putJson("/api/shipments/{$draft->id}", shipmentPayload($s['a']->id, $s['center']->id, ['driver_id' => $s['otherDriver']->id]))->assertOk();

    Notification::assertNothingSent();
});

it('el email lleva código, farmacia, centro, fecha en Madrid y el botón a la ficha', function () {
    $s = assignedMailScenario();
    $mail = new ShipmentAssignedMail($s['tenant']->id, 12, 'ALB-2026-0007', 'Farmacia Norte', 'Residencia Los Olivos', Carbon::parse('2026-07-01 08:00:00', 'UTC'));
    $message = $mail->toMail($s['driver']);
    $html = (string) $message->render();

    expect($message->subject)->toBe('Nuevo albarán asignado: ALB-2026-0007')
        ->and($message->actionText)->toBe('Ver albarán')
        ->and($message->actionUrl)->toBe(config('gesfar.app.front_url').'/albaranes/12')
        ->and($html)->toContain('ALB-2026-0007')
        ->toContain('Farmacia Norte')
        ->toContain('Residencia Los Olivos')
        ->toContain('01/07/2026 10:00');

    $unscheduled = (string) (new ShipmentAssignedMail($s['tenant']->id, 12, 'ALB-2026-0008', 'Farmacia Norte', 'Residencia Los Olivos', null))
        ->toMail($s['driver'])->render();
    expect($unscheduled)->toContain('Sin fecha programada');
});

it('va en cola, cifrado y después del commit', function () {
    $mail = new ShipmentAssignedMail(1, 12, 'ALB-2026-0007', 'Farmacia Norte', 'Residencia Los Olivos', null);

    expect($mail)->toBeInstanceOf(ShouldQueue::class)
        ->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($mail->afterCommit)->toBeTrue()
        ->and($mail->via(new User))->toBe(['mail']);
});
```

`api/tests/Feature/Notifications/MarkdownInjectionTest.php`: añadir `use App\Notifications\Shipments\ShipmentAssignedMail;` y esta prueba antes de «las notificaciones con enlaces vivos se cifran en la cola»:

```php
it('no convierte en enlace el nombre de la farmacia ni del centro en el aviso al conductor', function () {
    $mail = new ShipmentAssignedMail(1, 12, 'ALB-2026-0001', EVIL_LINK, EVIL_LINK, null);

    $html = renderedHtml($mail->toMail(new User(['name' => 'Ana'])));

    expect($html)->not->toContain('href="https://evil.example"')->and($html)->toContain('Verifica tu cuenta');
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Shipments/ShipmentAssignedMailTest.php tests/Feature/Notifications`
Resultado esperado: FAIL con `Class "App\Notifications\Shipments\ShipmentAssignedMail" not found`.

- [ ] **Paso 3: Implementar la notificación y el aviso**

`api/app/Notifications/Shipments/ShipmentAssignedMail.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Shipments;

use App\Jobs\Middleware\SetTenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * Aviso al conductor de un albarán publicado o reasignado (hito 5, §3.5). Lleva datos ya resueltos (no modelos): se
 * envía después del commit y dentro del cliente (SetTenantContext); si el cliente se ha purgado, se descarta.
 */
class ShipmentAssignedMail extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $shipmentId,
        public readonly string $code,
        public readonly string $pharmacyName,
        public readonly string $centerName,
        public readonly ?Carbon $scheduledAt,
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
     * @return list<object>
     */
    public function middleware(object $notifiable, string $channel): array
    {
        return [new SetTenantContext($this->tenantId)];
    }

    public function url(): string
    {
        return (string) config('gesfar.app.front_url').'/albaranes/'.$this->shipmentId;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $scheduled = $this->scheduledAt === null
            ? 'Sin fecha programada'
            : 'Fecha programada: '.$this->scheduledAt->copy()->timezone((string) config('gesfar.app.display_timezone'))->format('d/m/Y H:i');

        return (new MailMessage)
            ->subject("Nuevo albarán asignado: {$this->code}")
            ->greeting('Hola')
            ->line("Se te ha asignado el albarán {$this->code}.")
            ->line("Farmacia: {$this->pharmacyName}")
            ->line("Centro: {$this->centerName}")
            ->line($scheduled)
            ->action('Ver albarán', $this->url());
    }
}
```

`api/app/Services/Shipments/DriverNotifier.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Shipments;

use App\Models\Shipment;
use App\Models\User;
use App\Notifications\Shipments\ShipmentAssignedMail;
use App\Support\Tenancy\TenantContext;

/**
 * Único aviso del hito 5: email al conductor al publicar un albarán o al reasignarle uno pendiente. El resto de avisos
 * (salida, entrega, temperatura…) son del hito 6.
 */
final class DriverNotifier
{
    public function __construct(private readonly TenantContext $context) {}

    public function assigned(Shipment $shipment): void
    {
        $driver = $shipment->driver_id === null ? null : User::query()->inCurrentTenant()->find($shipment->driver_id);

        if ($driver === null) {
            return;
        }

        // Se recargan: la edición pudo cambiar la farmacia o el centro.
        $shipment->load(['pharmacy', 'center']);

        $driver->notify(new ShipmentAssignedMail(
            tenantId: $this->context->id(),
            shipmentId: $shipment->id,
            code: $shipment->code,
            pharmacyName: (string) $shipment->pharmacy?->name,
            centerName: (string) $shipment->center?->nombre_centro,
            scheduledAt: $shipment->scheduled_at,
        ));
    }
}
```

`api/app/Services/Shipments/ShipmentWorkflow.php`:
- Sustituir el constructor por:

```php
    public function __construct(
        private readonly TenantLock $lock,
        private readonly DriverEligibility $drivers,
        private readonly ShipmentEvidence $evidence,
        private readonly DriverNotifier $notifier,
    ) {}
```

- Sustituir `publish()` por:

```php
    /**
     * Borrador → pendiente. Exige un conductor que pueda hacer el reparto (activo, con shipments.deliver y con la
     * farmacia) y le envía el email (en cola, después del commit). Bloquea antes el cliente: desactivar o borrar al
     * conductor (UserService) también lo bloquea.
     */
    public function publish(Shipment $shipment, User $actor): Shipment
    {
        return DB::transaction(function () use ($shipment, $actor): Shipment {
            $this->lock->acquire();

            $published = $this->transition($shipment, 'publish', $actor, null, function (Shipment $locked): void {
                if ($locked->driver_id === null) {
                    throw ValidationException::withMessages(['driver_id' => [DriverEligibility::MISSING]]);
                }

                if (! $this->drivers->canDeliver($locked->driver_id, $locked->pharmacy_id)) {
                    throw ValidationException::withMessages(['driver_id' => [DriverEligibility::NOT_ASSIGNABLE]]);
                }
            });

            $this->notifier->assigned($published);

            return $published;
        });
    }
```

`api/app/Services/Shipments/ShipmentService.php`:
- Sustituir el constructor por:

```php
    public function __construct(
        private readonly TenantLock $lock,
        private readonly DriverEligibility $drivers,
        private readonly ShipmentWorkflow $workflow,
        private readonly DriverNotifier $notifier,
    ) {}
```

- En `update()`, sustituir desde `$this->assertDriver($attributes, $locked, $actor);` hasta el `return $locked->refresh();` final por:

```php
            $this->assertDriver($attributes, $locked, $actor);
            // Solo un pendiente avisa al cambiar de conductor; un borrador avisa al publicarse.
            $reassigned = $locked->status === Shipment::STATUS_PENDING && $locked->driver_id !== $attributes['driver_id'];
            $locked->fill($attributes)->forceFill(['updated_by' => $actor->id])->save();
            $this->syncItems($locked, $items);

            if ($publish && $locked->status === Shipment::STATUS_DRAFT) {
                return $this->workflow->publish($locked, $actor);
            }

            $locked->refresh();

            if ($reassigned) {
                $this->notifier->assigned($locked);
            }

            return $locked;
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Shipments tests/Feature/Notifications`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): email en cola al conductor al publicar o reasignar un albarán

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 10: PDF del albarán (`GET /shipments/{id}/pdf`)

**Archivos:**
- Crear: `api/app/Services/Shipments/ShipmentReport.php`
- Crear: `api/resources/views/reports/shipment.blade.php`
- Crear: `api/app/Http/Controllers/Shipments/ShipmentPdfController.php`
- Modificar: `api/routes/api.php`
- Test: `api/tests/Feature/Shipments/ShipmentReportTest.php`

**Interfaces:**
- Consume: `Shipment::{STATUS_LABELS, TYPE_LABELS}`, `TemperatureRanges::{LABELS, describe}`, `ShipmentEvidence::storeSignature()`, `TenantContext`, dompdf (`Barryvdh\DomPDF\Facade\Pdf`).
- Produce: `ShipmentReport::{CLOSING_REASON_LABELS, data(Shipment $shipment): array, filename(Shipment $shipment): string}`; vista `reports.shipment`. `config/cors.php` ya expone `Content-Disposition` (hito 4).

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Shipments/ShipmentReportTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\ShipmentStatusHistory;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Shipments\ShipmentEvidence;
use App\Services\Shipments\ShipmentReport;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

/**
 * «Farmacias Ruzafa»: ALB-2026-0007 entregado por Ana Ruiz desde «Farmacia Norte» a «Residencia Los Olivos», con dos
 * líneas (una devuelta), dos lecturas (una fuera de rango), firma y observaciones.
 *
 * @return array{tenant: Tenant, owner: User, viewer: User, pharmacistB: User, shipment: Shipment}
 */
function shipmentReportScenario(): array
{
    $tenant = makeTenant(['name' => 'Farmacias Ruzafa']);
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $viewer = makeTenantUser($tenant, ['shipments.view']);
    $pharmacistB = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $driver->pharmacies()->attach($a->id);
    $viewer->pharmacies()->attach($a->id);
    $pharmacistB->pharmacies()->attach($b->id);
    $center = makeCenter($tenant, [$a], [
        'nombre_centro' => 'Residencia Los Olivos', 'direccion' => 'C/ Mayor 1', 'zip' => '41001', 'ciudad' => 'Sevilla', 'provincia' => 'Sevilla',
    ]);
    $shipment = makeShipment($tenant, $a, $center, [
        'code' => 'ALB-2026-0007', 'status' => Shipment::STATUS_DELIVERED, 'driver_id' => $driver->id,
        'scheduled_at' => '2026-07-01 06:00:00', 'departed_at' => '2026-07-01 06:30:00',
        'arrived_at' => '2026-07-01 08:00:00', 'completed_at' => '2026-07-01 08:00:00',
        'num_packages' => 3, 'has_room_cooler' => true, 'room_cooler_serial' => 'R-9', 'notes' => 'Entregar en recepción',
    ]);

    inTenant($tenant, function () use ($shipment, $driver): void {
        $shipment->items()->create(['position' => 0, 'name' => 'Omeprazol 20mg', 'national_code' => '123456', 'quantity' => 2, 'batch' => 'L1', 'expiry_date' => '2027-01-31']);
        $returned = $shipment->items()->create(['position' => 1, 'name' => 'Insulina', 'quantity' => 1, 'requires_cold_chain' => true]);
        $returned->forceFill(['is_returned' => true, 'return_reason' => 'Caja dañada'])->save();
        $shipment->temperatureLogs()->create(['cooler_type' => 'room', 'temp_celsius' => 27.5, 'recorded_at' => '2026-07-01 06:30:00', 'is_out_of_range' => true]);
        $shipment->temperatureLogs()->create(['cooler_type' => 'room', 'temp_celsius' => 20, 'recorded_at' => '2026-07-01 08:00:00', 'is_out_of_range' => false]);
        app(ShipmentEvidence::class)->storeSignature($shipment, base64_decode(SIGNATURE_PNG_BASE64), 'María López', '12345678Z', Carbon::parse('2026-07-01 08:00:00', 'UTC'), $driver);
    });

    return compact('tenant', 'owner', 'viewer', 'pharmacistB', 'shipment');
}

function shipmentReportHtml(Tenant $tenant, Shipment $shipment): string
{
    return inTenant($tenant, fn () => view('reports.shipment', app(ShipmentReport::class)->data($shipment))->render());
}

it('descarga el PDF con el nombre Albaran_{code}.pdf, también desde la papelera', function () {
    $s = shipmentReportScenario();
    Sanctum::actingAs($s['owner']);

    $response = $this->get("/api/shipments/{$s['shipment']->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');

    expect($response->headers->get('Content-Disposition'))->toContain('attachment')->toContain('Albaran_ALB-2026-0007.pdf')
        ->and(str_starts_with((string) $response->getContent(), '%PDF'))->toBeTrue();

    inTenant($s['tenant'], fn () => $s['shipment']->delete());
    $this->get("/api/shipments/{$s['shipment']->id}/pdf")->assertOk();
});

it('exige shipments.download_pdf y ver el albarán; aislado entre clientes', function () {
    $s = shipmentReportScenario();

    Sanctum::actingAs($s['viewer']);
    $this->getJson("/api/shipments/{$s['shipment']->id}/pdf")->assertForbidden();
    Sanctum::actingAs($s['pharmacistB']);
    $this->getJson("/api/shipments/{$s['shipment']->id}/pdf")->assertNotFound();

    assertTenantIsolation($this, shipmentReportScenario()['owner'], $s['shipment']->id, ['show' => '/api/shipments/{id}/pdf']);
});

it('pinta cabecera, origen, destino, tiempos en Madrid, carga, líneas, temperaturas, firma y observaciones', function () {
    $this->travelTo(Carbon::parse('2026-07-01 10:30:00', 'UTC'));
    $s = shipmentReportScenario();

    expect(shipmentReportHtml($s['tenant'], $s['shipment']))
        ->toContain('<p class="meta">Farmacias Ruzafa</p>')
        ->toContain('<h1>Albarán ALB-2026-0007</h1>')
        ->toContain('Estado: Entregado · Tipo: Residencia · Generado el 01/07/2026 12:30')
        ->toContain('<tr><th>Farmacia</th><td>Farmacia Norte</td></tr>')
        ->toContain('<tr><th>Conductor</th><td>Ana Ruiz</td></tr>')
        ->toContain('<tr><th>Centro</th><td>Residencia Los Olivos</td></tr>')
        ->toContain('<tr><th>Dirección</th><td>C/ Mayor 1, 41001 Sevilla, Sevilla</td></tr>')
        ->toContain('<tr><th>Programado</th><td>01/07/2026 08:00</td></tr>')
        ->toContain('<tr><th>Salida</th><td>01/07/2026 08:30</td></tr>')
        ->toContain('<tr><th>Llegada</th><td>01/07/2026 10:00</td></tr>')
        ->toContain('<tr><th>Bultos</th><td>3</td></tr>')
        ->toContain('<td>Omeprazol 20mg</td><td>123456</td><td>2</td><td>L1</td><td>31/01/2027</td><td>No</td><td></td>')
        ->toContain('<td>Insulina</td><td></td><td>1</td><td></td><td></td><td>Sí</td><td>Devuelta: Caja dañada</td>')
        ->toContain('<tr><th>Nevera de ambiente</th><td>Nº de serie: R-9 · Rango: 15–25 °C</td></tr>')
        ->toContain('<td class="out">27,50 °C (fuera de rango: 15–25 °C)</td>')
        ->toContain('<td class="">20,00 °C</td>')
        ->toContain('src="data:image/png;base64,'.SIGNATURE_PNG_BASE64.'"')
        ->toContain('<tr><th>Recibido por</th><td>María López</td></tr>')
        ->toContain('<tr><th>DNI</th><td>12345678Z</td></tr>')
        ->toContain('<tr><th>Fecha</th><td>01/07/2026 10:00</td></tr>')
        ->toContain('<h2>Observaciones</h2>')
        ->toContain('Entregar en recepción')
        ->not->toContain('Motivo de');
});

it('pinta el motivo de la cancelación, el fallo o la devolución', function () {
    $s = shipmentReportScenario();
    inTenant($s['tenant'], function () use ($s): void {
        $s['shipment']->forceFill(['status' => Shipment::STATUS_CANCELLED])->save();
        ShipmentStatusHistory::record($s['shipment'], Shipment::STATUS_PENDING, Shipment::STATUS_CANCELLED, $s['owner'], 'Centro cerrado por obras');
    });

    expect(shipmentReportHtml($s['tenant'], $s['shipment']))
        ->toContain('Estado: Cancelado')
        ->toContain('<h2>Motivo de la cancelación</h2>')
        ->toContain('<p>Centro cerrado por obras</p>');
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Shipments/ShipmentReportTest.php`
Resultado esperado: FAIL con 404 en `/pdf` y `Class "App\Services\Shipments\ShipmentReport" not found`.

- [ ] **Paso 3: Implementar**

`api/app/Services/Shipments/ShipmentReport.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Shipments;

use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShipmentStatusHistory;
use App\Models\ShipmentTemperatureLog;
use App\Support\Shipments\TemperatureRanges;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Storage;

/**
 * Datos del PDF del albarán (hito 5, §3.6): cabecera, origen y conductor, destino, tiempos, carga, líneas (devueltas
 * marcadas), neveras y temperaturas (fuera de rango en rojo con el rango), firma, motivo de cierre y observaciones.
 * Sin fotos ni historial completo. Las fechas, en display_timezone.
 */
final class ShipmentReport
{
    public const CLOSING_REASON_LABELS = [
        Shipment::STATUS_CANCELLED => 'Motivo de la cancelación',
        Shipment::STATUS_FAILED => 'Motivo del fallo',
        Shipment::STATUS_RETURNED => 'Motivo de la devolución',
    ];

    public function __construct(private readonly TenantContext $context) {}

    /**
     * @return array<string, mixed>
     */
    public function data(Shipment $shipment): array
    {
        $shipment->load(['pharmacy', 'center', 'driver', 'items', 'temperatureLogs', 'signature.file', 'statusHistory']);
        $center = $shipment->center;
        $driver = $shipment->driver;

        return [
            'tenant_name' => $this->context->tenant()->name,
            'shipment' => $shipment,
            'status_label' => Shipment::STATUS_LABELS[$shipment->status] ?? $shipment->status,
            'type_label' => Shipment::TYPE_LABELS[$shipment->type] ?? $shipment->type,
            'pharmacy_name' => (string) $shipment->pharmacy?->name,
            'driver_name' => $driver === null ? null : trim($driver->name.' '.$driver->last_name),
            'center' => $center === null ? null : [
                'name' => $center->nombre_centro,
                'address' => implode(', ', array_filter([
                    (string) $center->getAttribute('direccion'),
                    trim($center->getAttribute('zip').' '.$center->ciudad),
                    (string) $center->provincia,
                ], fn (string $part): bool => $part !== '')),
            ],
            'times' => [
                ['label' => 'Programado', 'value' => $this->date($shipment->scheduled_at)],
                ['label' => 'Salida', 'value' => $this->date($shipment->departed_at)],
                ['label' => 'Llegada', 'value' => $this->date($shipment->arrived_at)],
                ['label' => 'Cierre', 'value' => $this->date($shipment->completed_at)],
            ],
            'load' => [
                ['label' => 'Bultos', 'value' => (string) $shipment->num_packages],
                ['label' => 'Contenedores', 'value' => (string) $shipment->num_containers],
                ['label' => 'Nº de serie de los contenedores', 'value' => $shipment->container_serials ?? '—'],
                ['label' => 'Caja de alimentación', 'value' => $shipment->has_food_box ? 'Sí' : 'No'],
                ['label' => 'Pañales', 'value' => $shipment->has_diapers ? 'Sí' : 'No'],
                ['label' => 'Otros productos', 'value' => $shipment->other_products ?? '—'],
                ['label' => 'Documentación incluida', 'value' => $shipment->documentation_included ? 'Sí' : 'No'],
            ],
            'items' => $shipment->items->map(fn (ShipmentItem $item): array => [
                'name' => $item->name,
                'national_code' => $item->national_code,
                'quantity' => $item->quantity,
                'batch' => $item->batch,
                'expiry_date' => $item->expiry_date?->format('d/m/Y'),
                'cold_chain' => $item->requires_cold_chain ? 'Sí' : 'No',
                'returned' => $item->is_returned ? 'Devuelta'.($item->return_reason !== null ? ': '.$item->return_reason : '') : '',
            ])->values()->all(),
            'coolers' => $this->coolers($shipment),
            'temperatures' => $shipment->temperatureLogs->map(fn (ShipmentTemperatureLog $log): array => [
                'cooler' => TemperatureRanges::LABELS[$log->cooler_type] ?? $log->cooler_type,
                'value' => number_format((float) $log->temp_celsius, 2, ',', '').' °C',
                'recorded_at' => $this->date($log->recorded_at),
                'out_of_range' => $log->is_out_of_range,
                'range' => TemperatureRanges::describe($log->cooler_type),
            ])->values()->all(),
            'signature' => $this->signature($shipment),
            'closing_reason' => $this->closingReason($shipment),
            'generated_at' => $this->date(now()),
        ];
    }

    public function filename(Shipment $shipment): string
    {
        return "Albaran_{$shipment->code}.pdf";
    }

    /**
     * @return list<array{label: string, serial: string|null, range: string}>
     */
    private function coolers(Shipment $shipment): array
    {
        $coolers = [];

        if ($shipment->has_room_cooler) {
            $coolers[] = ['label' => TemperatureRanges::LABELS[TemperatureRanges::ROOM], 'serial' => $shipment->room_cooler_serial, 'range' => TemperatureRanges::describe(TemperatureRanges::ROOM)];
        }

        if ($shipment->has_cold_chain_cooler) {
            $coolers[] = ['label' => TemperatureRanges::LABELS[TemperatureRanges::COLD_CHAIN], 'serial' => $shipment->cold_chain_cooler_serial, 'range' => TemperatureRanges::describe(TemperatureRanges::COLD_CHAIN)];
        }

        return $coolers;
    }

    /**
     * La imagen va incrustada (data URI): dompdf no puede pedir la URL firmada.
     *
     * @return array{image: string|null, name: string, document: string|null, signed_at: string|null}|null
     */
    private function signature(Shipment $shipment): ?array
    {
        $signature = $shipment->signature;

        if ($signature === null) {
            return null;
        }

        $file = $signature->file;
        $contents = $file === null ? null : Storage::disk($file->disk)->get($file->path);

        return [
            'image' => $contents === null ? null : 'data:image/png;base64,'.base64_encode($contents),
            'name' => $signature->signer_name,
            'document' => $signature->signer_id_document,
            'signed_at' => $this->date($signature->signed_at),
        ];
    }

    /**
     * Motivo de la última transición a cancelado, fallido o devuelto, si tiene.
     *
     * @return array{label: string, reason: string}|null
     */
    private function closingReason(Shipment $shipment): ?array
    {
        $row = $shipment->statusHistory
            ->filter(fn (ShipmentStatusHistory $h): bool => isset(self::CLOSING_REASON_LABELS[$h->to_status]) && $h->reason !== null)
            ->last();

        return $row === null ? null : ['label' => self::CLOSING_REASON_LABELS[$row->to_status], 'reason' => (string) $row->reason];
    }

    private function date(?CarbonInterface $date): ?string
    {
        return $date?->copy()->timezone((string) config('gesfar.app.display_timezone'))->format('d/m/Y H:i');
    }
}
```

`api/resources/views/reports/shipment.blade.php`:

```blade
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Albarán {{ $shipment->code }}</title>
<style>
    @page { margin: 16mm 14mm; }
    body { font-family: "DejaVu Sans", sans-serif; font-size: 10px; color: #1f2937; }
    h1 { font-size: 18px; margin: 0 0 2px; }
    h2 { font-size: 12px; margin: 14px 0 6px; padding-bottom: 3px; border-bottom: 1px solid #9ca3af; }
    table { width: 100%; border-collapse: collapse; }
    th, td { text-align: left; padding: 3px 6px 3px 0; vertical-align: top; }
    .data th { width: 35%; font-weight: normal; color: #4b5563; }
    .grid th { font-weight: bold; border-bottom: 1px solid #d1d5db; }
    .grid td { border-bottom: 1px solid #f3f4f6; }
    .meta { color: #6b7280; margin: 0 0 6px; }
    .out { color: #b91c1c; font-weight: bold; }
    .signature img { max-width: 220px; max-height: 110px; border: 1px solid #d1d5db; }
</style>
</head>
<body>
<p class="meta">{{ $tenant_name }}</p>
<h1>Albarán {{ $shipment->code }}</h1>
<p class="meta">Estado: {{ $status_label }} · Tipo: {{ $type_label }} · Generado el {{ $generated_at }}</p>

<h2>Origen y conductor</h2>
<table class="data">
<tr><th>Farmacia</th><td>{{ $pharmacy_name }}</td></tr>
<tr><th>Conductor</th><td>{{ $driver_name ?? 'Sin asignar' }}</td></tr>
</table>

<h2>Destino</h2>
@if ($center !== null)
<table class="data">
<tr><th>Centro</th><td>{{ $center['name'] }}</td></tr>
<tr><th>Dirección</th><td>{{ $center['address'] !== '' ? $center['address'] : '—' }}</td></tr>
</table>
@else
<p>Sin centro.</p>
@endif

<h2>Tiempos</h2>
<table class="data">
@foreach ($times as $row)
<tr><th>{{ $row['label'] }}</th><td>{{ $row['value'] ?? '—' }}</td></tr>
@endforeach
</table>

<h2>Carga</h2>
<table class="data">
@foreach ($load as $row)
<tr><th>{{ $row['label'] }}</th><td>{{ $row['value'] }}</td></tr>
@endforeach
</table>

<h2>Líneas</h2>
@if ($items === [])
<p>Sin líneas.</p>
@else
<table class="grid">
<tr><th>Medicamento</th><th>CN</th><th>Cantidad</th><th>Lote</th><th>Caducidad</th><th>Frío</th><th>Devolución</th></tr>
@foreach ($items as $item)
<tr><td>{{ $item['name'] }}</td><td>{{ $item['national_code'] }}</td><td>{{ $item['quantity'] }}</td><td>{{ $item['batch'] }}</td><td>{{ $item['expiry_date'] }}</td><td>{{ $item['cold_chain'] }}</td><td>{{ $item['returned'] }}</td></tr>
@endforeach
</table>
@endif

<h2>Neveras y temperaturas</h2>
@if ($coolers === [])
<p>No lleva neveras.</p>
@else
<table class="data">
@foreach ($coolers as $cooler)
<tr><th>{{ $cooler['label'] }}</th><td>Nº de serie: {{ $cooler['serial'] ?? '—' }} · Rango: {{ $cooler['range'] }}</td></tr>
@endforeach
</table>
@endif
@if ($temperatures !== [])
<table class="grid">
<tr><th>Nevera</th><th>Temperatura</th><th>Fecha</th></tr>
@foreach ($temperatures as $reading)
<tr><td>{{ $reading['cooler'] }}</td><td class="{{ $reading['out_of_range'] ? 'out' : '' }}">{{ $reading['value'] }}{{ $reading['out_of_range'] ? ' (fuera de rango: '.$reading['range'].')' : '' }}</td><td>{{ $reading['recorded_at'] }}</td></tr>
@endforeach
</table>
@endif

@if ($signature !== null)
<h2>Firma de entrega</h2>
<table class="data signature">
@if ($signature['image'] !== null)
<tr><th>Firma</th><td><img src="{{ $signature['image'] }}" alt="Firma"></td></tr>
@endif
<tr><th>Recibido por</th><td>{{ $signature['name'] }}</td></tr>
<tr><th>DNI</th><td>{{ $signature['document'] ?? '—' }}</td></tr>
<tr><th>Fecha</th><td>{{ $signature['signed_at'] }}</td></tr>
</table>
@endif

@if ($closing_reason !== null)
<h2>{{ $closing_reason['label'] }}</h2>
<p>{{ $closing_reason['reason'] }}</p>
@endif

@if ($shipment->notes !== null)
<h2>Observaciones</h2>
<p>{{ $shipment->notes }}</p>
@endif
</body>
</html>
```

`api/app/Http/Controllers/Shipments/ShipmentPdfController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shipments;

use App\Http\Controllers\Controller;
use App\Models\Shipment;
use App\Services\Shipments\ShipmentReport;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;

class ShipmentPdfController extends Controller
{
    public function __invoke(Shipment $shipment, ShipmentReport $report): Response
    {
        return Pdf::loadView('reports.shipment', $report->data($shipment))
            ->setPaper('a4', 'portrait')
            ->download($report->filename($shipment));
    }
}
```

`api/routes/api.php`: añadir `use App\Http\Controllers\Shipments\ShipmentPdfController;` y, tras la ruta `photos`:

```php
    Route::get('/shipments/{shipment}/pdf', ShipmentPdfController::class)->withTrashed()->can('downloadPdf', 'shipment');
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Shipments tests/Feature/Security/RouteAuditTest.php`
Resultado esperado: PASS.

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): PDF del albarán con temperaturas fuera de rango y firma

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 11: Papelera, restauración, borrado definitivo y purga (`ShipmentsPurger`)

**Archivos:**
- Modificar: `api/app/Services/Shipments/ShipmentService.php`
- Modificar: `api/app/Http/Controllers/Shipments/ShipmentController.php`
- Modificar: `api/routes/api.php`
- Crear: `api/app/Services/Purge/ShipmentsPurger.php`
- Modificar: `api/app/Providers/AppServiceProvider.php`
- Modificar: `api/tests/Feature/Billing/PurgeTenantsTest.php`
- Test: `api/tests/Feature/Shipments/ShipmentTrashTest.php`

**Interfaces:**
- Consume: `ShipmentStateMachine::isFinal()`, `Shipment::DRIVING_STATUSES`, `HasFiles::files()`, `TenantLock`, `ShipmentEvidence::{storeSignature, storePhoto}`.
- Produce:
  - `ShipmentService::DESTINATION_GONE`, `delete(Shipment): void` (409 si está pendiente o en ruta), `restore(Shipment): Shipment` (422 si es un borrador cuya farmacia o centro está en la papelera), `forceDelete(Shipment): void` (409 si no está en la papelera; borra filas hijas, `files` y, tras el commit, los ficheros).
  - `ShipmentController::{destroy, restore, forceDestroy}`.
  - `ShipmentsPurger` (primero del tag `gesfar.purgers`: `shipment_signatures.file_id` apunta a `files`, que purga `FilesPurger`).

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Shipments/ShipmentTrashTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\File;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\ShipmentStatusHistory;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Shipments\ShipmentEvidence;
use App\Services\Shipments\ShipmentService;
use App\Support\Permissions\BaseRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * Farmacia A con farmacéutico (borra y restaura, sin borrado definitivo), conductora y un usuario que solo envía a la
 * papelera (keeper).
 *
 * @return array{tenant: Tenant, a: Pharmacy, owner: User, pharmacist: User, driver: User, keeper: User, center: Center}
 */
function shipmentTrashScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER);
    $keeper = makeTenantUser($tenant, ['shipments.view', 'shipments.delete']);
    foreach ([$pharmacist, $driver, $keeper] as $user) {
        $user->pharmacies()->attach($a->id);
    }
    $center = makeCenter($tenant, [$a]);

    return compact('tenant', 'a', 'owner', 'pharmacist', 'driver', 'keeper', 'center');
}

/**
 * @param  array{tenant: Tenant, a: Pharmacy, driver: User, center: Center}  $s
 */
function trashShipment(array $s, string $status, bool $trashed = false): Shipment
{
    $shipment = makeShipment($s['tenant'], $s['a'], $s['center'], ['status' => $status, 'driver_id' => $s['driver']->id]);

    if ($trashed) {
        inTenant($s['tenant'], fn () => $shipment->delete());
    }

    return $shipment;
}

function isTrashed(Tenant $tenant, Shipment $shipment): bool
{
    return inTenant($tenant, fn (): bool => Shipment::withTrashed()->findOrFail($shipment->id)->trashed());
}

it('solo van a la papelera borradores y albaranes cerrados', function () {
    $s = shipmentTrashScenario();
    Sanctum::actingAs($s['pharmacist']);

    foreach ([Shipment::STATUS_PENDING, Shipment::STATUS_IN_TRANSIT] as $status) {
        $shipment = trashShipment($s, $status);
        $this->deleteJson("/api/shipments/{$shipment->id}")->assertStatus(409)
            ->assertJsonPath('code', 'RESOURCE_IN_USE')
            ->assertJsonPath('message', 'Solo se pueden eliminar borradores y albaranes cerrados. Cancélalo o ciérralo antes.');
        expect(isTrashed($s['tenant'], $shipment))->toBeFalse();
    }

    foreach ([Shipment::STATUS_DRAFT, Shipment::STATUS_DELIVERED, Shipment::STATUS_CANCELLED] as $status) {
        $shipment = trashShipment($s, $status);
        $this->deleteJson("/api/shipments/{$shipment->id}")->assertNoContent();
        expect(isTrashed($s['tenant'], $shipment))->toBeTrue();
    }

    Sanctum::actingAs($s['driver']);
    $this->deleteJson('/api/shipments/'.trashShipment($s, Shipment::STATUS_DELIVERED)->id)->assertForbidden();
});

it('restaura un albarán de la papelera; sin shipments.restore, 403', function () {
    $s = shipmentTrashScenario();
    $shipment = trashShipment($s, Shipment::STATUS_DELIVERED, trashed: true);

    Sanctum::actingAs($s['keeper']);
    $this->postJson("/api/shipments/{$shipment->id}/restore")->assertForbidden();

    Sanctum::actingAs($s['pharmacist']);
    $this->postJson("/api/shipments/{$shipment->id}/restore")->assertOk()
        ->assertJsonPath('data.deleted_at', null)
        ->assertJsonPath('data.abilities.delete', true);
    $this->postJson("/api/shipments/{$shipment->id}/restore")->assertOk();

    expect(isTrashed($s['tenant'], $shipment))->toBeFalse();
});

it('un borrador cuyo centro se borró mientras estaba en la papelera no se restaura; uno cerrado, sí', function () {
    $s = shipmentTrashScenario();
    $draft = trashShipment($s, Shipment::STATUS_DRAFT, trashed: true);
    $delivered = trashShipment($s, Shipment::STATUS_DELIVERED, trashed: true);
    Sanctum::actingAs($s['owner']);

    // Los borradores de la papelera no bloquean borrar el centro.
    $this->deleteJson("/api/centers/{$s['center']->id}")->assertNoContent();

    $this->postJson("/api/shipments/{$draft->id}/restore")->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonPath('message', ShipmentService::DESTINATION_GONE);
    $this->postJson("/api/shipments/{$delivered->id}/restore")->assertOk();

    expect(isTrashed($s['tenant'], $draft))->toBeTrue();
});

it('el borrado definitivo exige shipments.force_delete y la papelera, y borra filas, firma y fotos', function () {
    $s = shipmentTrashScenario();
    $shipment = trashShipment($s, Shipment::STATUS_DELIVERED);
    $files = inTenant($s['tenant'], function () use ($s, $shipment): array {
        $shipment->items()->create(['position' => 0, 'name' => 'Omeprazol', 'quantity' => 1]);
        $shipment->temperatureLogs()->create(['cooler_type' => 'room', 'temp_celsius' => 20, 'recorded_at' => now(), 'is_out_of_range' => false]);
        ShipmentStatusHistory::record($shipment, Shipment::STATUS_IN_TRANSIT, Shipment::STATUS_DELIVERED, $s['driver'], null);
        $evidence = app(ShipmentEvidence::class);

        return [
            $evidence->storeSignature($shipment, base64_decode(SIGNATURE_PNG_BASE64), 'María', null, now(), $s['driver']),
            $evidence->storePhoto($shipment, UploadedFile::fake()->image('entrega.jpg'), $s['driver']),
        ];
    });

    Sanctum::actingAs($s['pharmacist']);
    $this->deleteJson("/api/shipments/{$shipment->id}/force")->assertForbidden();

    Sanctum::actingAs($s['owner']);
    $this->deleteJson("/api/shipments/{$shipment->id}/force")->assertStatus(409)
        ->assertJsonPath('message', 'Envía el albarán a la papelera antes de eliminarlo definitivamente.');
    $this->deleteJson("/api/shipments/{$shipment->id}")->assertNoContent();
    $this->deleteJson("/api/shipments/{$shipment->id}/force")->assertNoContent();

    expect(DB::table('shipments')->where('id', $shipment->id)->count())->toBe(0);
    foreach (['shipment_items', 'shipment_temperature_logs', 'shipment_signatures', 'shipment_status_history'] as $table) {
        expect(DB::table($table)->where('shipment_id', $shipment->id)->count())->toBe(0, "Quedan filas en {$table}");
    }
    expect(DB::table('files')->whereIn('id', array_map(fn (File $file): int => $file->id, $files))->count())->toBe(0)
        ->and(Storage::disk('files')->allFiles())->toBe([]);
});

it('el borrado definitivo no libera el número del albarán', function () {
    $this->travelTo(Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    $s = shipmentTrashScenario();
    Sanctum::actingAs($s['owner']);
    $payload = shipmentPayload($s['a']->id, $s['center']->id);

    $id = $this->postJson('/api/shipments', $payload)->assertCreated()->assertJsonPath('data.code', 'ALB-2026-0001')->json('data.id');
    $this->deleteJson("/api/shipments/{$id}")->assertNoContent();
    $this->deleteJson("/api/shipments/{$id}/force")->assertNoContent();

    $this->postJson('/api/shipments', $payload)->assertCreated()->assertJsonPath('data.code', 'ALB-2026-0002');
});

it('las acciones sobre un albarán de la papelera responden 404', function () {
    $s = shipmentTrashScenario();
    $draft = trashShipment($s, Shipment::STATUS_DRAFT, trashed: true);
    Sanctum::actingAs($s['owner']);

    $this->postJson("/api/shipments/{$draft->id}/publish")->assertNotFound();
    $this->postJson("/api/shipments/{$draft->id}/cancel")->assertNotFound();
    $this->putJson("/api/shipments/{$draft->id}", shipmentPayload($s['a']->id, $s['center']->id))->assertNotFound();
    $this->getJson("/api/shipments/{$draft->id}")->assertOk();
});

it('aísla la papelera entre clientes', function () {
    $s = shipmentTrashScenario();
    $draft = trashShipment($s, Shipment::STATUS_DRAFT);
    $trashed = trashShipment($s, Shipment::STATUS_DELIVERED, trashed: true);
    $intruder = shipmentTrashScenario()['owner'];

    assertTenantIsolation($this, $intruder, $draft->id, ['delete' => '/api/shipments/{id}']);
    assertTenantIsolation($this, $intruder, $trashed->id, [
        'post' => ['/api/shipments/{id}/restore'],
        'delete' => '/api/shipments/{id}/force',
        'list' => '/api/shipments?filter[trashed]=only',
    ]);
});
```

`api/tests/Feature/Billing/PurgeTenantsTest.php`:
- Añadir a los `use`:

```php
use App\Models\Shipment;
use App\Models\ShipmentStatusHistory;
use App\Models\TenantSequence;
use App\Services\Shipments\ShipmentEvidence;
use Illuminate\Http\UploadedFile;
```

- En `fullTenant()`, antes de `return $tenant;`, añadir:

```php
    // Albaranes (hito 5): uno entregado con todas sus tablas hijas, firma y foto, otro en la papelera y la secuencia.
    $delivered = makeShipment($tenant, $pharmacy, $center, ['status' => Shipment::STATUS_DELIVERED, 'driver_id' => $owner->id, 'created_by' => $owner->id]);
    inTenant($tenant, function () use ($delivered, $owner): void {
        DB::transaction(fn (): int => TenantSequence::next('shipments.2026'));
        $delivered->items()->create(['position' => 0, 'name' => 'Omeprazol', 'quantity' => 1]);
        $delivered->temperatureLogs()->create(['cooler_type' => 'room', 'temp_celsius' => 20, 'recorded_at' => now(), 'is_out_of_range' => false, 'recorded_by' => $owner->id]);
        $delivered->locations()->create(['lat' => 39.47, 'lng' => -0.37, 'recorded_at' => now()]);
        ShipmentStatusHistory::record($delivered, null, Shipment::STATUS_DRAFT, $owner, null);
        app(ShipmentEvidence::class)->storeSignature($delivered, base64_decode(SIGNATURE_PNG_BASE64), 'María', null, now(), $owner);
        app(ShipmentEvidence::class)->storePhoto($delivered, UploadedFile::fake()->image('foto.jpg'), $owner);
    });
    $trashedShipment = makeShipment($tenant, $pharmacy, $center);
    inTenant($tenant, fn () => $trashedShipment->delete());
```

- En «borra todos los datos del cliente vencido…», sustituir `->and($survivor('files'))->toBe(2)` por:

```php
        ->and($survivor('files'))->toBe(4)
        ->and($survivor('shipments'))->toBe(2)
        ->and($survivor('shipment_items'))->toBe(1)
        ->and($survivor('shipment_signatures'))->toBe(1)
        ->and($survivor('tenant_sequences'))->toBe(1)
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Shipments/ShipmentTrashTest.php tests/Feature/Billing/PurgeTenantsTest.php`
Resultado esperado: FAIL con 405 en `DELETE /api/shipments/{id}` y, en la purga, una violación de clave ajena (`shipments.pharmacy_id`, o `shipment_signatures.file_id` al purgar `files`).

- [ ] **Paso 3: Servicio**

`api/app/Services/Shipments/ShipmentService.php`: añadir a los `use`:

```php
use App\Exceptions\ApiException;
use App\Models\Center;
use App\Models\File;
use App\Models\Pharmacy;
use App\Support\Api\ErrorCode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
```

y añadir la constante y los métodos:

```php
    public const DESTINATION_GONE = 'La farmacia o el centro de este borrador se han eliminado. Restáuralos antes de recuperarlo.';

    /**
     * A la papelera solo van borradores y albaranes cerrados; los pendientes y en ruta se cancelan o se cierran antes.
     */
    public function delete(Shipment $shipment): void
    {
        DB::transaction(function () use ($shipment): void {
            $locked = Shipment::query()->whereKey($shipment->id)->lockForUpdate()->firstOrFail();

            if (in_array($locked->status, Shipment::DRIVING_STATUSES, true)) {
                throw new ApiException(ErrorCode::ResourceInUse, 'Solo se pueden eliminar borradores y albaranes cerrados. Cancélalo o ciérralo antes.', 409);
            }

            $locked->delete();
        });
    }

    /**
     * Saca de la papelera. Un borrador vuelve a estar «sin cerrar» (bloquea borrar su centro y su farmacia): si alguno
     * de los dos se borró mientras tanto, 422. Bloquea el cliente, como el borrado de centros y farmacias.
     */
    public function restore(Shipment $shipment): Shipment
    {
        return DB::transaction(function () use ($shipment): Shipment {
            $this->lock->acquire();
            $locked = Shipment::withTrashed()->whereKey($shipment->id)->lockForUpdate()->firstOrFail();

            if (! $locked->trashed()) {
                return $locked;
            }

            if (! ShipmentStateMachine::isFinal($locked->status) && ! $this->destinationAlive($locked)) {
                throw new ApiException(ErrorCode::ValidationFailed, self::DESTINATION_GONE, 422);
            }

            $locked->restore();

            return $locked;
        });
    }

    /**
     * Borrado definitivo desde la papelera: las tablas hijas caen en cascada; la firma y las fotos (files) se borran
     * aquí y sus ficheros, después del commit (si la transacción se deshace, siguen en el disco).
     */
    public function forceDelete(Shipment $shipment): void
    {
        /** @var Collection<int, File> $files */
        $files = DB::transaction(function () use ($shipment): Collection {
            $locked = Shipment::withTrashed()->whereKey($shipment->id)->lockForUpdate()->firstOrFail();

            if (! $locked->trashed()) {
                throw new ApiException(ErrorCode::ResourceInUse, 'Envía el albarán a la papelera antes de eliminarlo definitivamente.', 409);
            }

            $files = $locked->files()->get();
            // Primero el albarán (con él, shipment_signatures, que apunta a files) y después las filas de files.
            $locked->forceDelete();
            File::query()->whereKey($files->modelKeys())->delete();

            return $files->toBase();
        });

        foreach ($files as $file) {
            Storage::disk($file->disk)->delete($file->path);
        }
    }

    private function destinationAlive(Shipment $shipment): bool
    {
        return Pharmacy::query()->whereKey($shipment->pharmacy_id)->exists()
            && ($shipment->center_id === null || Center::query()->whereKey($shipment->center_id)->exists());
    }
```

- [ ] **Paso 4: Controlador y rutas**

`api/app/Http/Controllers/Shipments/ShipmentController.php`: añadir `use Illuminate\Http\Response;` y estos métodos tras `update()`:

```php
    public function destroy(Shipment $shipment): Response
    {
        $this->shipments->delete($shipment);

        return response()->noContent();
    }

    public function restore(Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail($this->shipments->restore($shipment));
    }

    public function forceDestroy(Shipment $shipment): Response
    {
        $this->shipments->forceDelete($shipment);

        return response()->noContent();
    }
```

`api/routes/api.php`: tras la ruta `PUT /shipments/{shipment}`:

```php
    Route::delete('/shipments/{shipment}', [ShipmentController::class, 'destroy'])->can('delete', 'shipment');
    Route::post('/shipments/{shipment}/restore', [ShipmentController::class, 'restore'])->withTrashed()->can('restore', 'shipment');
    Route::delete('/shipments/{shipment}/force', [ShipmentController::class, 'forceDestroy'])->withTrashed()->can('forceDelete', 'shipment');
```

- [ ] **Paso 5: Purga**

`api/app/Services/Purge/ShipmentsPurger.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Purge;

use App\Contracts\TenantDataPurger;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Albaranes del cliente (también los de la papelera), sus tablas hijas y las secuencias. Va el PRIMERO del tag:
 * shipment_signatures apunta a files (FilesPurger) y shipments a centers (CentersPurger), pharmacies y users
 * (CoreTenantPurger). La firma y las fotos son filas de files (FilesPurger) y sus ficheros están bajo
 * tenants/{id}, que borra TenantFilesPurger después del commit.
 */
final class ShipmentsPurger implements TenantDataPurger
{
    private const TABLES = [
        'shipment_locations',
        'shipment_signatures',
        'shipment_status_history',
        'shipment_temperature_logs',
        'shipment_items',
        'shipments',
        'tenant_sequences',
    ];

    public function purge(Tenant $tenant): void
    {
        foreach (self::TABLES as $table) {
            DB::table($table)->where('tenant_id', $tenant->id)->delete();
        }
    }
}
```

`api/app/Providers/AppServiceProvider.php`: añadir `use App\Services\Purge\ShipmentsPurger;` y sustituir la línea del tag por:

```php
        // Los purgadores de módulos van en ESTE mismo array, ANTES de CoreTenantPurger (tag() añade al final).
        // ShipmentsPurger, el primero: la firma de un albarán apunta a files y los albaranes, a centros y farmacias.
        $this->app->tag([ShipmentsPurger::class, FilesPurger::class, CentersPurger::class, CoreTenantPurger::class], 'gesfar.purgers');
```

- [ ] **Paso 6: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Shipments tests/Feature/Billing/PurgeTenantsTest.php tests/Feature/Security/RouteAuditTest.php`
Resultado esperado: PASS.

- [ ] **Paso 7: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): papelera, restauración y borrado definitivo de albaranes y su purga

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 12: Centros, farmacias y conductores en uso (409 `RESOURCE_IN_USE`)

**Archivos:**
- Modificar: `api/app/Services/Centers/CenterService.php`
- Modificar: `api/app/Services/Pharmacies/PharmacyService.php`
- Modificar: `api/app/Services/Users/UserService.php`
- Test: `api/tests/Feature/Shipments/ShipmentsInUseTest.php`

**Interfaces:**
- Consume: `Shipment::{OPEN_STATUSES, DRIVING_STATUSES, STATUS_DRAFT}`, `TenantLock`, `ApiException`, `ErrorCode::ResourceInUse`.
- Produce: `CenterService::delete()` (ahora en transacción con `TenantLock`), `PharmacyService::assertNoOpenShipments()`, `UserService::assertNotDriving()`; al borrar un usuario, sus borradores (también los de la papelera) quedan con `driver_id = null`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`api/tests/Feature/Shipments/ShipmentsInUseTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * Farmacias A y B; «Residencia AB» atendida por las dos (borrar A no la deja sin farmacia). Conductora en A.
 *
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, owner: User, driver: User, center: Center}
 */
function inUseScenario(): array
{
    $tenant = makeTenant();
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER);
    $driver->pharmacies()->attach($a->id);
    $center = makeCenter($tenant, [$a, $b], ['nombre_centro' => 'Residencia AB']);

    return compact('tenant', 'a', 'b', 'owner', 'driver', 'center');
}

/**
 * @param  array{tenant: Tenant, a: Pharmacy, driver: User, center: Center}  $s
 */
function inUseShipment(array $s, string $status, bool $trashed = false): Shipment
{
    $shipment = makeShipment($s['tenant'], $s['a'], $s['center'], ['status' => $status, 'driver_id' => $s['driver']->id]);

    if ($trashed) {
        inTenant($s['tenant'], fn () => $shipment->delete());
    }

    return $shipment;
}

it('no borra un centro con albaranes sin cerrar', function () {
    $s = inUseScenario();
    inUseShipment($s, Shipment::STATUS_DRAFT);
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/centers/{$s['center']->id}")->assertStatus(409)
        ->assertJsonPath('code', 'RESOURCE_IN_USE')
        ->assertJsonPath('message', 'Este centro tiene 1 albarán sin cerrar.');

    inUseShipment($s, Shipment::STATUS_IN_TRANSIT);
    $this->deleteJson("/api/centers/{$s['center']->id}")->assertStatus(409)
        ->assertJsonPath('message', 'Este centro tiene 2 albaranes sin cerrar.');
});

it('un centro con solo albaranes cerrados o borradores en la papelera sí se borra', function () {
    $s = inUseScenario();
    inUseShipment($s, Shipment::STATUS_DELIVERED);
    inUseShipment($s, Shipment::STATUS_CANCELLED);
    inUseShipment($s, Shipment::STATUS_DRAFT, trashed: true);
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/centers/{$s['center']->id}")->assertNoContent();
});

it('no borra una farmacia con albaranes sin cerrar; con los cerrados, sí', function () {
    $s = inUseScenario();
    $shipment = inUseShipment($s, Shipment::STATUS_PENDING);
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/pharmacies/{$s['a']->id}")->assertStatus(409)
        ->assertJsonPath('code', 'RESOURCE_IN_USE')
        ->assertJsonPath('message', 'Esta farmacia tiene 1 albarán sin cerrar.');

    inTenant($s['tenant'], fn () => $shipment->forceFill(['status' => Shipment::STATUS_DELIVERED])->save());
    $this->deleteJson("/api/pharmacies/{$s['a']->id}")->assertNoContent();
});

it('no borra ni desactiva al conductor de albaranes pendientes o en ruta', function () {
    $s = inUseScenario();
    inUseShipment($s, Shipment::STATUS_PENDING);
    Sanctum::actingAs($s['owner']);

    $this->postJson("/api/users/{$s['driver']->id}/deactivate")->assertStatus(409)
        ->assertJsonPath('code', 'RESOURCE_IN_USE')
        ->assertJsonPath('message', 'Es el conductor de 1 albarán pendiente o en ruta. Reasígnalo antes.');

    inUseShipment($s, Shipment::STATUS_IN_TRANSIT);
    $this->deleteJson("/api/users/{$s['driver']->id}")->assertStatus(409)
        ->assertJsonPath('message', 'Es el conductor de 2 albaranes pendientes o en ruta. Reasígnalos antes.');

    expect($s['driver']->fresh()?->active)->toBeTrue()
        ->and($s['driver']->fresh()?->trashed())->toBeFalse();
});

it('con solo borradores se desactiva; al borrarlo, sus borradores quedan sin conductor y los cerrados lo conservan', function () {
    $s = inUseScenario();
    $draft = inUseShipment($s, Shipment::STATUS_DRAFT);
    $trashedDraft = inUseShipment($s, Shipment::STATUS_DRAFT, trashed: true);
    $delivered = inUseShipment($s, Shipment::STATUS_DELIVERED);
    Sanctum::actingAs($s['owner']);

    $this->postJson("/api/users/{$s['driver']->id}/deactivate")->assertOk();
    $this->deleteJson("/api/users/{$s['driver']->id}")->assertNoContent();

    $driverOf = fn (Shipment $shipment) => inTenant($s['tenant'], fn () => Shipment::withTrashed()->findOrFail($shipment->id)->driver_id);

    expect($driverOf($draft))->toBeNull()
        ->and($driverOf($trashedDraft))->toBeNull()
        ->and($driverOf($delivered))->toBe($s['driver']->id);
});
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `./vendor/bin/pest tests/Feature/Shipments/ShipmentsInUseTest.php`
Resultado esperado: FAIL: los borrados y la desactivación responden 204/200 en lugar de 409, y los borradores conservan el conductor.

- [ ] **Paso 3: Implementar**

`api/app/Services/Centers/CenterService.php`: añadir a los `use` `use App\Exceptions\ApiException;`, `use App\Models\Shipment;` y `use App\Support\Api\ErrorCode;`, y sustituir `delete()` por:

```php
    /**
     * Borrado lógico: conserva farmacias, técnicos y documentos para poder restaurarlo. Con albaranes sin cerrar
     * (borrador, pendiente o en ruta, fuera de la papelera) responde 409 (hito 5, §2). Bloquea el cliente: el alta,
     * la edición y la restauración de albaranes también lo bloquean.
     */
    public function delete(Center $center): void
    {
        DB::transaction(function () use ($center): void {
            $this->lock->acquire();
            $open = Shipment::query()->where('center_id', $center->id)->whereIn('status', Shipment::OPEN_STATUSES)->count();

            if ($open > 0) {
                throw new ApiException(ErrorCode::ResourceInUse, $open === 1
                    ? 'Este centro tiene 1 albarán sin cerrar.'
                    : "Este centro tiene {$open} albaranes sin cerrar.", 409);
            }

            $center->delete();
        });
    }
```

`api/app/Services/Pharmacies/PharmacyService.php`: añadir `use App\Models\Shipment;`; en `delete()`, tras `$this->assertNotExclusiveForCenters($pharmacy);`, añadir `$this->assertNoOpenShipments($pharmacy);`, y el método:

```php
    /**
     * Una farmacia con albaranes sin cerrar (borrador, pendiente o en ruta, fuera de la papelera) no se borra (hito 5, §2).
     */
    private function assertNoOpenShipments(Pharmacy $pharmacy): void
    {
        $open = Shipment::query()->where('pharmacy_id', $pharmacy->id)->whereIn('status', Shipment::OPEN_STATUSES)->count();

        if ($open === 0) {
            return;
        }

        throw new ApiException(ErrorCode::ResourceInUse, $open === 1
            ? 'Esta farmacia tiene 1 albarán sin cerrar.'
            : "Esta farmacia tiene {$open} albaranes sin cerrar.", 409);
    }
```

`api/app/Services/Users/UserService.php`: añadir `use App\Models\Shipment;` y:
- En `deactivate()`, tras `$this->assertNotLastOwner($target);`, añadir `$this->assertNotDriving($target);`.
- En `delete()`, tras `$this->assertNotLastOwner($target);`, añadir:

```php
            $this->assertNotDriving($target);
            // Sus borradores (también los de la papelera) quedan sin conductor; los cerrados conservan quién los repartió.
            Shipment::withTrashed()->where('driver_id', $target->id)->where('status', Shipment::STATUS_DRAFT)->update(['driver_id' => null]);
```

- Añadir el método antes de `assertNotLastOwner()`:

```php
    /**
     * Un conductor con albaranes pendientes o en ruta no se borra ni se desactiva (hito 5, §2). Se llama con el cliente
     * bloqueado (TenantLock): publicar y reasignar albaranes también lo bloquean.
     */
    private function assertNotDriving(User $target): void
    {
        $count = Shipment::query()->where('driver_id', $target->id)->whereIn('status', Shipment::DRIVING_STATUSES)->count();

        if ($count === 0) {
            return;
        }

        throw new ApiException(ErrorCode::ResourceInUse, $count === 1
            ? 'Es el conductor de 1 albarán pendiente o en ruta. Reasígnalo antes.'
            : "Es el conductor de {$count} albaranes pendientes o en ruta. Reasígnalos antes.", 409);
    }
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `./vendor/bin/pest tests/Feature/Shipments tests/Feature/Centers tests/Feature/Pharmacies tests/Feature/Users`
Resultado esperado: PASS (las pruebas existentes de centros, farmacias y usuarios siguen pasando: sin albaranes no cambia nada).

- [ ] **Paso 5: Suite, lint, análisis y commit**

```bash
composer format
composer test && composer lint && composer analyse
cd .. && git add api && git commit -m "feat(api): centros, farmacias y conductores con albaranes en uso no se borran

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 13: Documentación (CLAUDE.md) y comprobación final

**Archivos:**
- Modificar: `CLAUDE.md`

**Interfaces:**
- Consume: todo lo anterior.
- Produce: reglas de albaranes en CLAUDE.md para los hitos siguientes (6: avisos y auditoría; fase 2: app móvil).

- [ ] **Paso 1: Actualizar CLAUDE.md**

En «Reglas de arquitectura», añadir tras la viñeta **Rutas públicas con token**:

```markdown
- **Albaranes:** especificación `docs/superpowers/specs/2026-10-09-gesfar-hito5-albaranes-design.md`. Las transiciones viven solo en `App\Support\Shipments\ShipmentStateMachine` (la usan `ShipmentWorkflow` y `ShipmentAbilities`, que calcula las `abilities` de la ficha). Toda acción vuelve a leer la fila con `lockForUpdate` dentro de `DB::transaction` y revalida el estado (422 `INVALID_TRANSITION`). Alta, edición, publicar y restaurar bloquean antes el cliente con `TenantLock`, como borrar centros, farmacias y usuarios (o desactivarlos), que responden 409 `RESOURCE_IN_USE` con albaranes sin cerrar (centro y farmacia: borrador, pendiente o en ruta; conductor: pendiente o en ruta). El código `ALB-{año}-{0000}` sale de `TenantSequence::next()` (`tenant_sequences`, por cliente y clave, dentro de la transacción del alta; el año en `display_timezone`). Conductor asignable: `DriverEligibility` (activo, con `shipments.deliver`, ve la farmacia y es visible para quien asigna; sin `users.view`, solo uno mismo); publicar solo exige que pueda repartir. `Shipment::visibleTo`: farmacias visibles y, con `shipments.view_assigned_only` (salvo el Titular), solo los suyos que no son borradores. Las fechas que llegan con desfase se pasan a UTC antes de guardarlas (`OccurredAt`, `SaveShipmentRequest`). Firma (PNG en base64, `PngDataUri`) y fotos van en `files` (`signature`, `photo`) y no se borran por `/files`; rangos de temperatura en `config/gesfar/shipments.php` (`TemperatureRanges`) e `is_out_of_range` se calcula al guardar. Email al conductor: `ShipmentAssignedMail` vía `DriverNotifier` (publicar y reasignar un pendiente). `ShipmentsPurger` va el primero del tag `gesfar.purgers` (la firma apunta a `files`).
```

En la viñeta de helpers de prueba (`tests/Pest.php`), añadir tras `geocoder()`: «, `makeShipment($tenant, $farmacia, $centro, $atributos)`, `shipmentPayload($pharmacyId, $centerId, $overrides)` y `signatureDataUri()` (con `SIGNATURE_PNG_BASE64`)».

- [ ] **Paso 2: Comprobación final**

Ejecutar desde `api/`:

```bash
php artisan migrate:fresh --force && php artisan gesfar:sync-permissions
composer test
composer lint
composer analyse
php artisan route:list --path=api/shipments
```

Resultado esperado: todas las pruebas en verde, Pint sin cambios, Larastan sin errores y las 17 rutas de «Rutas finales» en ese orden (con `driver-candidates` antes de `{shipment}`).

- [ ] **Paso 3: Commit**

```bash
git add CLAUDE.md && git commit -m "docs: reglas de albaranes en CLAUDE.md

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

## Decisiones donde la especificación no concreta

- **Publicar revalida al conductor sin mirar quién publica.** Al publicar se exige que el conductor pueda repartir (activo, con `shipments.deliver` y con la farmacia), no que sea visible para quien publica: la visibilidad cuenta al **asignar** (alta o cambio de conductor), no al publicar algo ya asignado.
- **Editar sin cambiar de conductor no lo revalida**, salvo que cambie la farmacia (entonces debe poder repartir para la nueva). Así, quien no tiene `users.view` puede editar un pendiente reenviando el `driver_id` que la web le devuelve, y un borrador con un conductor que ha dejado de ser asignable se puede seguir editando (publicar sí falla).
- **El permiso `shipments.deliver` cuenta por rol o directo**, como `checkPermissionTo` en el resto del proyecto (la especificación dice «cuyo rol tiene»; con permisos directos el resultado es el mismo para los roles base).
- **`changed_at` del historial es la hora en que se registra el cambio.** La hora real de la salida y la entrega (`occurred_at`) va en `departed_at`, `arrived_at` y `completed_at`; así el historial no se desordena cuando se registra algo con retraso.
- **`occurred_at` de la salida** solo tiene la comprobación de futuro: la especificación solo fija «anterior al hito previo» para la entrega (`departed_at`), y un albarán creado a posteriori puede tener una salida anterior a su alta.
- **`completed_at`** es la hora de la entrega en `delivered` y la del registro en `failed`, `returned` y `cancelled`.
- **Temperatura de una nevera que no se lleva** en la salida o la entrega: 422 (no se ignora), igual que en `POST /temperature-logs`.
- **Ficha y PDF de un albarán de la papelera** se sirven (`withTrashed`); sus acciones y su edición responden 404 y sus archivos, 404 por `/files/{id}/url` (la ficha dueña está borrada, como en centros).
- **Restaurar un borrador** cuya farmacia o centro está en la papelera: 422 `VALIDATION_FAILED` (los borradores de la papelera no bloquean ese borrado y, restaurados, quedarían «sin cerrar» apuntando a un centro borrado). Un albarán cerrado se restaura siempre. Restaurar uno que no está en la papelera responde 200 sin cambios, como los centros.
- **Borrado definitivo** solo desde la papelera (409 `RESOURCE_IN_USE` si no). No reutiliza el número: la secuencia nunca retrocede.
- **Concurrencia de los 409 de uso.** Alta, edición, publicar y restaurar albaranes bloquean el cliente con `TenantLock`, y `CenterService::delete` pasa a hacerlo (ya lo hacían `PharmacyService::delete` y `UserService::deactivate/delete`): un alta o una publicación no se cuelan entre la comprobación de «albaranes sin cerrar» y el borrado.
- **Mensajes con N = 1** en singular («1 albarán sin cerrar», «1 albarán pendiente o en ruta. Reasígnalo antes.»), como el 409 de farmacia exclusiva del hito 4.
- **Contadores y sí/no ausentes** en el cuerpo valen 0 y `false` (el contrato los envía siempre; el `PUT` sigue siendo de cuerpo completo).
- **Filtros de fecha inválidos** (`2026-02-31`, texto) se ignoran, como el resto de filtros desconocidos.
- **`ShipmentsPurger` va el primero** del tag (antes que `FilesPurger`, no solo antes que `CentersPurger`): `shipment_signatures.file_id` apunta a `files`. Los ficheros de firma y fotos están bajo `tenants/{id}` y los borra `TenantFilesPurger`, sin registro aparte.
- **`destination` y `shipment_locations`** se crean y se purgan, pero ninguna ruta los usa en este hito.

## Autorrevisión

**1. Cobertura de la especificación:**

| Requisito | Tarea |
|---|---|
| §3.1 Tablas con `tenant_id` y `BelongsToTenant` (también hijas), columnas, índices, FK restrict a farmacia y centro, `shipment_photos` no se crea | 1 |
| §3.1 `tenant_sequences` y `TenantSequence::next()` con `lockForUpdate`; código `ALB-{año}-{0000}`, año en `display_timezone`, 5 cifras tras 9999 | 1 |
| §2 Rangos en `config/gesfar/shipments.php`; `is_out_of_range` al guardar y no cambia con el rango | 1, 7, 8 |
| §3.4 `Shipment::visibleTo/isVisibleTo` (farmacias visibles; conductor restringido sin borradores; Titular sin restricción); `ShipmentPolicy` 404/403 | 2 |
| §3.2 `ShipmentStateMachine` único; 422 `INVALID_TRANSITION`; estados finales | 2, 4, 7 |
| §3.3 `abilities` según estado, permisos y papelera | 2 |
| §2 Conductor asignable (activo, `shipments.deliver`, ve la farmacia, visible para quien asigna; sin `users.view` solo uno mismo); `GET /shipments/driver-candidates` | 3, 5 |
| §3.2 Publicar (conductor obligatorio y asignable, email), fallida, devolución (líneas de este albarán), cancelar; historial con usuario, motivo y fecha; `completed_at` | 4, 9 |
| §3.3 `POST /shipments` (borrador, `publish: true`, dos filas de historial), `PUT` (solo draft/pending, sustitución de líneas, ids de este albarán, pendiente con conductor, reasignación con email); validación del cuerpo y `domicilio` rechazado; centro atendido por la farmacia y visible | 5, 9 |
| §3.3 `GET /shipments` (filtros, fechas por día en Madrid, papelera con 403, búsqueda, orden, fila con farmacia, centro, conductor y líneas) | 6 |
| §3.2 Salida y entrega: `occurred_at` (futuro con 5 min de margen, no antes de la salida), temperaturas según neveras, firma PNG ≤ 1 MB en `files`, foto opcional | 7 |
| §3.3 `POST /temperature-logs` y `POST /photos` (no finales, nevera llevada, −30 a 60 °C, imagen ≤ 10 MB, máximo 20) | 7, 8 |
| §2 Firma y fotos en `files` (`HasFiles`), descarga por URL firmada, `FilePolicy` delega en `ShipmentPolicy`, no se borran | 7, 8 |
| §3.5 `ShipmentAssignedMail` (cola, `ShouldBeEncrypted`, `afterCommit`, `SetTenantContext`, markdown seguro; asunto, contenido y botón) | 9 |
| §3.6 PDF A4 `Albaran_{code}.pdf` con todas las secciones | 10 |
| §3.3 Papelera: borrar (solo draft o final, si no 409), restaurar (`shipments.restore`), borrado definitivo con ficheros (`shipments.force_delete`) | 11 |
| §3.7 `ShipmentsPurger` (y `PurgeTenantsTest`) | 11 |
| §3.7 409 en centro, farmacia y usuario (borrar y desactivar); borradores sin conductor al borrar un usuario | 12 |
| §3.7 `RouteAuditTest` cubre las rutas nuevas (cada tarea la ejecuta) | 2–11 |
| §5 Pruebas de API: aislamiento en albaranes, acciones, temperaturas, fotos, PDF, archivos y candidatos; visibilidad; validación; estados; código; edición; papelera; en uso; temperaturas; PDF; email; purga | 1–12 |
| §1 Fuera de alcance: domicilio, avisos del hito 6, GPS | Solo columnas/tablas reservadas (1) |

**2. Marcadores pendientes:** no hay «TBD», «TODO» ni pasos sin código. Los pasos que modifican un archivo existente indican el punto exacto e incluyen el código que se añade o sustituye.

**3. Coherencia de tipos y nombres:**
- **Tarea 1:** `TenantSequence::next(string): int`, `ShipmentCodes::next(): string`, constantes de `Shipment` (`STATUS_*`, `TYPE_*`, `FORM_TYPES`, `FORM_FIELDS`, `OPEN_STATUSES`, `DRIVING_STATUSES`, `FINAL_STATUSES`, `STATUS_LABELS`, `TYPE_LABELS`), `ShipmentStatusHistory::record()`, `File::CATEGORY_SIGNATURE|PHOTO`, `TemperatureRanges::{ROOM, COLD_CHAIN, COOLERS, LABELS, all, for, isOutOfRange, describe}`, `makeShipment()`, `shipmentPayload()`, `signatureDataUri()`, `SIGNATURE_PNG_BASE64`. Se usan con esos nombres en las tareas 2 a 12.
- **Tarea 2:** abilities de la Policy `viewAny`, `create`, `assignDriver`, `view`, `update`, `delete`, `restore`, `forceDelete`, `publish`, `depart`, `deliver`, `fail`, `registerReturn`, `cancel`, `addTemperature`, `addPhoto`, `downloadPdf`; las rutas de «Rutas finales» usan exactamente esos nombres. Acciones de la máquina: `publish`, `depart`, `deliver`, `fail`, `return`, `cancel` (las mismas claves en `ShipmentAbilities`). `ShipmentResource::detail(Shipment)` y `person(?User)`.
- **Tarea 3:** `DriverEligibility::{eligible, candidates, canDeliver, canAssign, NOT_ASSIGNABLE, MISSING}`; las tareas 4 y 5 usan `canDeliver`, `canAssign` y los dos mensajes.
- **Tarea 4:** `ShipmentWorkflow::{publish, fail, markReturned, cancel}` y el privado `transition()`; la 7 añade `depart` y `deliver` y cambia el constructor a `(TenantLock, DriverEligibility, ShipmentEvidence)`; la 9 a `(TenantLock, DriverEligibility, ShipmentEvidence, DriverNotifier)`. `ReturnShipmentRequest::ITEM_NOT_IN_SHIPMENT` lo reutiliza `SaveShipmentRequest`.
- **Tarea 5:** `SaveShipmentRequest::{CENTER_NOT_SERVED, shipmentAttributes, itemRows, wantsPublish}`, `ShipmentService::{PENDING_NEEDS_DRIVER, create, update}`; la 9 cambia el constructor a `(TenantLock, DriverEligibility, ShipmentWorkflow, DriverNotifier)`; la 11 añade `DESTINATION_GONE`, `delete`, `restore`, `forceDelete`.
- **Tarea 7:** `ShipmentEvidence::{NOT_CARRIED, MISSING, carries, logCoolerReadings, logTemperature, storeSignature, assertCanAddPhoto, storePhoto}` (la 8 añade `addTemperature`, `addPhoto`; la 10 y la 11 usan `storeSignature` y `storePhoto` en sus pruebas), `OccurredAt::{FUTURE, resolve}`, `PngDataUri::{PREFIX, decode}`, `Delivery`, `ShipmentPhotoRules::{rules, messages}`, `FileStorage::storeContents()`.
- **Tarea 9:** `ShipmentAssignedMail` con propiedades públicas `tenantId`, `shipmentId`, `code`, `pharmacyName`, `centerName`, `scheduledAt`; `DriverNotifier::assigned()`.
- **Tarea 10:** `ShipmentReport::{data, filename, CLOSING_REASON_LABELS}` y la vista `reports.shipment`.
- **Orden de rutas:** `GET /shipments` (6), `driver-candidates` (3) y `POST /shipments` (5) van antes de `GET /shipments/{shipment}` (2).
- **Helpers de prueba con nombres únicos:** `nextSequenceValue`, `nextShipmentCode`, `shipmentVisibilityScenario`, `visibleShipmentCodes`, `shipmentDetailScenario`, `updateShipmentRow`, `driverCandidatesScenario`, `candidateNames`, `workflowScenario`, `workflowShipment`, `shipmentHistoryRows`, `shipmentStatus`, `shipmentFormScenario`, `formPayload`, `shipmentListScenario`, `listedShipmentCodes`, `deliveryScenario`, `deliveryShipment`, `deliveryBody`, `evidenceScenario`, `evidenceShipment`, `assignedMailScenario`, `shipmentReportScenario`, `shipmentReportHtml`, `shipmentTrashScenario`, `trashShipment`, `isTrashed`, `inUseScenario` e `inUseShipment`; en `tests/Pest.php`, `makeShipment`, `shipmentPayload`, `signatureDataUri` y la constante `SIGNATURE_PNG_BASE64`. Ninguno choca con los existentes (`centersScenario`, `fullTenant`, `tablesWith`, `renderedHtml`, `pharmacyScenario`…).

**4. Review Focus:** cada punto tiene su prueba en la tarea que posee el código:
1. Fechas con desfase: tarea 5 («guarda en UTC una fecha programada con desfase horario»), tarea 6 («las fechas filtran por día de Madrid…»), tarea 7 («occurred_at admite 5 minutos de margen… y se guarda en UTC») y tarea 8 (`recorded_at` con `+02:00`).
2. Cambio de año y números: tarea 1 («el código es ALB-{año}-{0000} con el año de Madrid…», «si la transacción… se deshace, el número no se consume»), tarea 5 («con publish: true… no consume número») y tarea 11 («el borrado definitivo no libera el número»).
3. Conductor que deja de ser asignable: tarea 4 («no publica si el conductor dejó de ser asignable», tres casos) y tarea 5 («un pendiente no se queda sin conductor, y cambiar su farmacia revalida al conductor»).
4. Restaurar un borrador con el centro borrado: tarea 11 («un borrador cuyo centro se borró mientras estaba en la papelera no se restaura; uno cerrado, sí»).
5. Mismo conductor sin revalidar ni reenviar: tarea 5 («reenviar el mismo conductor no lo revalida…») y tarea 9 («reasignar un pendiente avisa solo al nuevo conductor; guardarlo sin cambiar de conductor no reenvía nada»).
