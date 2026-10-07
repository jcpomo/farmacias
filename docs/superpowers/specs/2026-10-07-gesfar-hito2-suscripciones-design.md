# Gesfar — Diseño del hito 2: alta autónoma, prueba de 15 días y suscripción con Stripe

- **Fecha:** 2026-10-07
- **Estado:** pendiente de revisión
- **Especificación base:** `docs/superpowers/specs/2026-10-06-gesfar-fase1-design.md`. Este documento la amplía y, donde se contradicen, la sustituye. Ver §11.

## 1. Objetivo y decisiones del responsable

**Objetivo:** que una farmacia pueda darse de alta sola, probar Gesfar 15 días sin tarjeta y pasar a pagar con Stripe una suscripción que se calcula por cantidades.

**Lo que ha decidido el responsable:**
- Se cobra con Stripe desde el principio, con una estructura completa y automática.
- El plan es "a medida". El farmacéutico, o el Super-administrador cuando lo da de alta, indica cuántas **farmacias**, **centros** y **trabajadores** necesita, y el sistema calcula el precio.
- Hay un **periodo de prueba de 15 días**. Si al terminar no se paga, la cuenta y **todos sus datos se borran** pasado un plazo, para no acumular clientes que no pagan.

**Decisiones técnicas tomadas en este diseño** (el responsable delegó en ellas):
- La prueba **no pide tarjeta**, para no poner fricciones al alta. Se paga con Stripe Checkout al activar.
- La facturación es mensual. Los precios viven en Stripe y el código está preparado para añadir facturación anual sin rediseñar.
- **Plazo de borrado:** 30 días después de que la prueba caduque o de que la cuenta quede impagada. Se envían avisos por email cuando faltan 7 días y 1 día.
- **"Trabajadores"** son todos los usuarios no eliminados de la cuenta, **incluido el Titular**. Mínimo 1.
- Las cantidades mínimas son: farmacias ≥ 1, centros ≥ 0, trabajadores ≥ 1. Las máximas, por el autoservicio: 50, 200 y 500 respectivamente. Por encima, se trata como venta directa con el Super-administrador.
- Se usa **Laravel Cashier (Stripe)**. El modelo facturable es `Tenant`, no `User`.
- El IVA va con un **tipo impositivo fijo del 21 %** configurado en Stripe (Tax Rate). Los precios se muestran sin IVA y con el IVA desglosado. Checkout recoge la razón social, el NIF/CIF (tax ID) y la dirección de facturación.

**Fuera del alcance:** cupones y descuentos, facturación anual activa, varias monedas, Stripe Tax automático, crear farmacias, centros o usuarios adicionales desde la interfaz (hitos 3 y 4) y cumplimiento de Verifactu (ver §10).

## 2. Modelo de datos

### 2.1 Campos nuevos en `tenants`

| Campo | Tipo | Uso |
|---|---|---|
| `billing_status` | string(20), índice | `trialing`, `active`, `past_due`, `expired`, `complimentary` (ver §3) |
| `trial_ends_at` | timestamp null | Fin de la prueba |
| `billing_blocked_at` | timestamp null | Momento en que pasó a `expired` (punto de partida del borrado) |
| `purge_scheduled_at` | timestamp null | `billing_blocked_at + 30 días` |
| `max_pharmacies` | unsigned small int | Límite contratado |
| `max_centers` | unsigned small int | Límite contratado |
| `max_users` | unsigned small int | Límite contratado |
| `billing_email` | string null | Email de facturación; por defecto, el de contacto |
| columnas de Cashier | — | `stripe_id`, `pm_type`, `pm_last_four` (la migración de Cashier, adaptada a `tenants`) |

También se crean las tablas de Cashier `subscriptions` y `subscription_items`, relacionadas con `tenant_id` (migraciones de Cashier publicadas y adaptadas: `Cashier::useCustomerModel(Tenant::class)`). Estas tablas son de **plataforma**: no llevan el scope `BelongsToTenant` y solo se consultan a través del modelo `Tenant`.

### 2.2 Relación con `status`

El campo `tenants.status` (`active`, `suspended`, `cancelled`) del hito 1 se mantiene como **decisión administrativa** del Super-administrador. `billing_status` es el **estado de cobro**. El acceso (§4) combina los dos.

## 3. Estados de cobro y transiciones

| Estado | Significado | Cómo se entra |
|---|---|---|
| `trialing` | En prueba | Alta autónoma o manual |
| `active` | Suscripción pagada y al corriente | Webhook `customer.subscription.created/updated` con estado Stripe `active` |
| `past_due` | Ha fallado un cobro y Stripe está reintentando | Webhook con estado Stripe `past_due` |
| `expired` | Prueba caducada sin pagar, o suscripción cancelada o impagada definitivamente | Comando diario (prueba caducada) o webhook `customer.subscription.deleted` / estado `unpaid` / `canceled` |
| `complimentary` | Cortesía: sin Stripe, con límites fijados a mano | Lo marca el Super-administrador |

**Transiciones:**
- `trialing → active` al pagar en Checkout.
- `trialing → expired` cuando `trial_ends_at < now()` (comando `gesfar:expire-trials`, se ejecuta cada hora).
- `active ↔ past_due` según los webhooks.
- `past_due → expired` cuando Stripe cancela la suscripción o la marca como `unpaid` tras agotar los reintentos.
- `expired → active` si paga antes del borrado: puede volver a hacer Checkout desde la pantalla de bloqueo. Al hacerlo se borran `billing_blocked_at` y `purge_scheduled_at`.
- Cualquier estado `→ complimentary`, y `complimentary → trialing` con una prueba nueva, las hace el Super-administrador.
- Al entrar en `expired` se rellenan `billing_blocked_at = now()` y `purge_scheduled_at = now() + 30 días`, y se envía un email al Titular.

**Fuente de verdad:** para `active`, `past_due` y `expired` por cancelación, lo es **Stripe**, a través de sus webhooks. Gesfar nunca marca `active` basándose solo en la redirección de éxito de Checkout. Esa página muestra "Estamos confirmando tu pago…" y consulta el estado hasta que llega el webhook.

## 4. Control de acceso

Se amplía `AccountAccess` del hito 1:

1. Si `status != active` (decisión de la plataforma): 403 `TENANT_SUSPENDED`. Es el comportamiento actual.
2. Si `billing_status` es `trialing`, `active`, `past_due` o `complimentary`: acceso normal.
3. Si `billing_status` es `expired`: el login **sí funciona**, pero las rutas del grupo `tenant` devuelven **402 `SUBSCRIPTION_REQUIRED`**, salvo las rutas de facturación (§6.3) y `/auth/me`.
   - Solo el Titular puede usar las rutas de facturación. Los demás usuarios ven en la web una pantalla de "cuenta pendiente de pago, avisa al titular".

Se añade el código de error `SUBSCRIPTION_REQUIRED` (402) a `ErrorCode` y al contrato §6 de la especificación base.

La sesión de login (`SessionPayload`) añade el bloque:

```json
"billing": { "status": "trialing", "trial_ends_at": "2026-10-22T10:00:00Z", "purge_scheduled_at": null, "limits": { "pharmacies": 2, "centers": 2, "users": 4 } }
```

## 5. Precios y cálculo

- En Stripe hay un **producto "Gesfar"** con tres **precios recurrentes mensuales por unidad**: farmacia, centro y trabajador. Sus IDs se configuran en `config/gesfar/billing.php` desde el entorno (`STRIPE_PRICE_PHARMACY`, `STRIPE_PRICE_CENTER`, `STRIPE_PRICE_USER`), junto con `STRIPE_TAX_RATE_ID`.
- `GET /api/public/pricing` devuelve los importes unitarios en céntimos, la moneda (`eur`) y el % de IVA. Los lee de Stripe y los guarda en caché 1 hora. Si Stripe no responde, usa la última caché o devuelve 503 con un mensaje claro.
- **Cálculo** (`PlanCalculator`, una función pura en la API y otra igual en la web para el cálculo en vivo):
  - `subtotal = farmacias × precio_farmacia + centros × precio_centro + trabajadores × precio_trabajador`
  - `iva = round(subtotal × 21 %)`
  - `total = subtotal + iva`

  El importe que se cobra de verdad lo calcula siempre Stripe. El de Gesfar es solo informativo.

## 6. Flujos

### 6.1 Alta autónoma (pública)

- **Página `/registro` en la web**, en tres pasos:
  1. **Tu plan:** cantidades de farmacias, centros y trabajadores, con el precio mensual calculado en vivo.
  2. **Tu farmacia:** nombre comercial de la cuenta, CIF opcional, nombre de la primera farmacia, provincia y teléfono.
  3. **Tus datos:** nombre, apellidos, email, aceptación de la política de privacidad y de las condiciones del servicio, y un campo trampa.
- **`POST /api/public/signup`**, limitado a 3 peticiones por minuto y 10 por hora por IP:
  - Valida los datos y que el email no exista en ninguna cuenta. Si existe, responde 422 en `owner.email` con el mensaje genérico de "email en uso" del hito 3: no revela de qué cuenta es.
  - Reutiliza `TenantProvisioningService`, que se amplía para recibir el plan. Crea el cliente con `billing_status = trialing`, `trial_ends_at = now() + 15 días` y los límites, junto con la primera farmacia, los roles y el Titular, y envía el email de crear contraseña.
  - **No crea nada en Stripe todavía:** el cliente de Stripe se crea al ir a Checkout. Así no se acumulan clientes vacíos en Stripe.
  - Responde 201 con un mensaje: "Revisa tu email para crear tu contraseña".
- Se guarda el consentimiento (`terms_accepted_at`, `privacy_accepted_at` y la IP) en una tabla `tenant_consents` de plataforma.
- La web pública de marketing puede enlazar a `/registro`. El formulario de solicitud de demo del hito 1 se mantiene.

### 6.2 Alta por el Super-administrador

- El formulario de alta del hito 1 añade las cantidades del plan y el tipo de alta: **"Prueba 15 días"**, la opción por defecto, o **"Cortesía"** (`complimentary`, sin Stripe).
- La conversión de una solicitud de demo sigue igual y además rellena el plan.

### 6.3 Mi suscripción (Titular)

Lleva el permiso nuevo `billing.manage`, solo para el rol Titular (protegido).

| Endpoint | Función |
|---|---|
| `GET /api/billing` | Estado, prueba, límites, uso actual (farmacias, centros y usuarios contados), próxima factura (`upcoming invoice` de Stripe si hay suscripción), tarjeta (`pm_last_four`) |
| `POST /api/billing/checkout` `{pharmacies, centers, users}` | Crea el cliente de Stripe si no existe y una sesión de Checkout en modo suscripción con las tres líneas y sus cantidades, el tax rate, `tax_id_collection` y `billing_address_collection: required`. Devuelve `{url}`. Si queda prueba, la suscripción se crea con `trial_end = trial_ends_at`, de modo que no se cobra hasta que termine la prueba. |
| `PUT /api/billing/plan` `{pharmacies, centers, users}` | Solo con suscripción `active`. Actualiza las cantidades de los tres items con prorrateo (`create_prorations`). **No se puede bajar por debajo del uso actual**: responde 422 `PLAN_BELOW_USAGE` con el detalle, por ejemplo "Tienes 3 usuarios; elimina usuarios antes de reducir". |
| `POST /api/billing/portal` | Devuelve la URL del Customer Portal de Stripe, para tarjeta y facturas. En el portal está desactivado cambiar el plan, que se hace desde Gesfar. |

**Pantallas de la web:**
- **"Mi suscripción":** estado, días de prueba, uso frente a límites con barras, botón "Activar suscripción" o "Cambiar plan", y "Facturas y método de pago", que lleva al portal.
- **Aviso permanente en la cabecera** mientras dura la prueba ("Te quedan 9 días de prueba · Activar") y en `past_due` ("No hemos podido cobrar tu suscripción · Actualizar método de pago").
- **Pantalla de bloqueo** (`expired`): explica la situación y la fecha de borrado.
  - El Titular ve "Activar suscripción" y "Facturas y método de pago".
  - El resto de usuarios ve "Tu cuenta está pendiente de pago. Avisa al titular".

### 6.4 Webhooks

- `POST /api/stripe/webhook` usa el controlador de Cashier ampliado. Se verifica la firma con `STRIPE_WEBHOOK_SECRET` y la ruta queda fuera de `auth:sanctum`; se añade a la lista pública de `RouteAuditTest`.
- **Eventos que se tratan:**
  - `checkout.session.completed`: enlaza el `stripe_id` si hacía falta.
  - `customer.subscription.created`, `updated` y `deleted`: sincronizan `billing_status` (§3) y los **límites a partir de las cantidades de los items**. Los límites contratados vienen siempre de Stripe.
  - `invoice.payment_failed`: email al Titular.
  - `invoice.paid`: si estaba `past_due`, pasa a `active`.
- **Idempotencia:** tabla `stripe_events` (id del evento, tipo, `processed_at`). Un evento repetido se ignora.
- El procesamiento corre dentro de `TenantContext::runAs($tenant)`, que es lo que necesitan los emails y la auditoría futura.

### 6.5 Caducidad y borrado

- **`gesfar:expire-trials`**, cada hora: los clientes `trialing` con `trial_ends_at < now()` pasan a `expired`, como en §3.
- **Avisos por email al Titular:**
  - **Durante la prueba:** a 3 días de terminar y el día en que termina.
  - **Tras el bloqueo:** al bloquear, a falta de 7 días para el borrado y a falta de 1 día.

  Los envía el comando `gesfar:billing-reminders`, que corre a diario y guarda los avisos enviados para no repetirlos (tabla `tenant_notices`: `tenant_id`, `type`, `sent_at`).
- **`gesfar:purge-tenants`**, a diario: borra los clientes con `purge_scheduled_at < now()` y `billing_status = expired`.
  - **Qué borra:** todas las filas de cliente (en orden de dependencias: tokens, usuarios, roles del team, farmacias, pivotes, archivos de S3 bajo `tenants/{id}/`, y en hitos siguientes centros, albaranes e incidencias) y el propio `tenant`. Las `demo_requests` enlazadas quedan con `tenant_id = null`.
  - **En Stripe:** si existe el cliente, se cancela cualquier suscripción. El cliente de Stripe no se borra, porque sus facturas deben conservarse.
  - **Registro:** se escribe en un log de plataforma (`platform_events`: tipo `tenant_purged`, id, nombre, fecha) **sin datos personales**.
  - **Estructura:** el borrado se organiza con una interfaz `TenantDataPurger`. Cada módulo (hito 3 en adelante) registra su propio purgador, y una prueba comprueba que no queda ninguna fila con ese `tenant_id` en ninguna tabla que tenga la columna.
- El Super-administrador puede **posponer el borrado** (más días) o **forzarlo** desde la ficha del cliente, con una confirmación que exige escribir el nombre del cliente.

## 7. Plataforma (Super-administrador)

- **Listado de clientes:** columnas nuevas de estado de cobro y fin de prueba, y filtro por `billing_status`.
- **Ficha del cliente:**
  - Bloque de suscripción: estado, plan, uso, enlace al cliente en el dashboard de Stripe y fecha de borrado si existe.
  - **Acciones:** ampliar prueba (+N días, solo en `trialing` o `expired`, y entonces vuelve a `trialing`), marcar como cortesía con límites, quitar cortesía (nueva prueba de 15 días) y posponer o forzar el borrado.
- **Límites manuales:** solo en `complimentary` o `trialing`. Con suscripción activa, los límites vienen de Stripe.

## 8. Aplicación de los límites

- El hito 2 deja **el servicio `PlanLimits`** con `assertCanAdd(Tenant, resource: 'pharmacies'|'centers'|'users', count = 1)`, que lanza 422 `PLAN_LIMIT_REACHED` con el mensaje "Has alcanzado el máximo de {recurso} de tu plan. Amplía tu plan en Mi suscripción". También deja `usage(Tenant)`.
- En el hito 2 lo usa el alta (que crea 1 farmacia y 1 usuario). Los hitos 3 y 4 lo llaman al crear farmacias, usuarios y centros.
- Al reducir el plan, la API valida que el uso no supere los nuevos límites (`PLAN_BELOW_USAGE`).

## 9. Pruebas

- **API (Pest):**
  - Stripe **siempre simulado**: un `BillingGateway` propio encapsula las llamadas a Stripe y Cashier, con una implementación falsa en las pruebas.
  - Webhooks probados con payloads de ejemplo firmados con un secreto de prueba.
  - Escenarios:
    - alta autónoma;
    - límites y uso;
    - Checkout con y sin prueba restante;
    - cambio de plan por debajo del uso;
    - transiciones de §3;
    - acceso 402 en `expired` con las rutas de facturación permitidas;
    - comandos de caducidad, avisos y borrado (sin filas residuales);
    - idempotencia de webhooks;
    - aislamiento: un Titular no ve ni toca la facturación de otro cliente.
- **Web (Vitest):** calculadora de precio, esquemas del registro, banner de prueba según los días restantes y pantalla de bloqueo según el rol.
- **Manual con Stripe en modo test** (`stripe listen --forward-to localhost:8001/api/stripe/webhook`): alta, Checkout con la tarjeta 4242, cambio de plan, cobro fallido con la tarjeta 4000 0000 0000 0341, portal y cancelación.

## 10. Riesgos y avisos al responsable

- **Verifactu / facturación en España:** la normativa antifraude obliga a que el software de facturación cumpla Verifactu (fechas de entrada en vigor 2026–2027 según el tipo de contribuyente). Las facturas de Stripe **no están adaptadas a Verifactu**. Conviene validarlo con el gestor. Puede ser necesario emitir las facturas con un programa homologado, integrado o manual, usando Stripe solo para cobrar. **Fuera del alcance de este hito.**
- **IVA:** un tipo fijo del 21 % vale para clientes en la Península y Baleares. Canarias, Ceuta y Melilla tienen otro régimen: se revisará antes de vender allí.
- **Borrado irreversible:** el borrado a los 30 días es definitivo. Lo mitigan los avisos por email y que el Super-administrador puede posponerlo.
- **Necesitamos claves de Stripe en modo test** del responsable (o crear la cuenta) para la prueba manual. Las pruebas automáticas no las necesitan.

## 11. Cambios en la especificación base

- §1: "Alta de clientes manual" queda sustituido por **alta autónoma con prueba y alta manual**. "Pagos online y Stripe" sale de "fuera del alcance".
- §3.3: la alta manual también define el plan y el tipo (prueba o cortesía).
- §6: códigos nuevos `SUBSCRIPTION_REQUIRED` (402), `PLAN_LIMIT_REACHED` (422) y `PLAN_BELOW_USAGE` (422).
- §10: hitos renumerados.
  1. ✅ Cimientos.
  2. Suscripciones (este documento).
  3. Farmacias, usuarios, roles, perfil y archivos.
  4. Centros.
  5. Albaranes.
  6. Incidencias, notificaciones, panel y auditoría.
  7. Despliegue.
- Catálogo de permisos: se añade `billing.manage`, solo para Titular.
