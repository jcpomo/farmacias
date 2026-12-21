# Stripe en modo test (Gesfar)

## Configuración inicial (una vez)
1. En el dashboard de Stripe, en modo **test**:
   - crear el producto "Gesfar";
   - crear tres precios **recurrentes mensuales, por unidad, en EUR**: "Farmacia", "Centro" y "Trabajador";
   - crear un **Tax Rate** "IVA 21 %" exclusivo (no incluido en el precio).
2. Configurar el **Customer Portal**: habilitar el método de pago, las facturas y la cancelación, y **deshabilitar el cambio de plan**.
   - En **Billing → Subscriptions and emails → "If all retries for a payment fail"**, elegir **cancel the subscription** (no "mark as unpaid" ni "leave past-due"). Así, cuando se agotan los reintentos, la suscripción queda cancelada, la cuenta pasa a `expired` y el Titular puede volver a hacer Checkout desde la pantalla de bloqueo. Con `unpaid` la suscripción sigue "viva" y la API rechaza el nuevo Checkout (`can_checkout=false`).
3. En `api/.env`, rellenar `STRIPE_KEY`, `STRIPE_SECRET`, `STRIPE_PRICE_PHARMACY`, `STRIPE_PRICE_CENTER`, `STRIPE_PRICE_USER` y `STRIPE_TAX_RATE_ID`.
4. Webhooks en local (la API se sirve en el puerto 8001: `php artisan serve --port=8001`, y la web apunta a ella con `API_URL=http://localhost:8001/api` en `web/.env.local` o al arrancarla: `API_URL=http://localhost:8001/api pnpm dev`):
   ```bash
   php artisan serve --port=8001
   php artisan queue:work            # sin worker no sale ningún email
   stripe login
   stripe listen --forward-to localhost:8001/api/stripe/webhook
   ```
   Copiar el `whsec_…` que imprime `stripe listen` en `STRIPE_WEBHOOK_SECRET` (solo vale para local).

## Verificación manual
| # | Paso | Resultado esperado |
|---|---|---|
| 1 | `GET /api/public/pricing` | Precios reales de Stripe |
| 2 | Alta autónoma en `/registro` | Cuenta en prueba y email de contraseña en el log |
| 3 | "Activar suscripción" con la tarjeta `4242 4242 4242 4242` | Webhook → `billing_status=active` y límites del plan |
| 3b | Tras el paso 3, `GET /api/billing` | `card` trae la marca y los 4 últimos dígitos. Si sale `null`, Checkout ha guardado la tarjeta solo en la suscripción y no como método por defecto del cliente: anotarlo como incidencia (hay que sincronizarla con `updateDefaultPaymentMethodFromStripe()` o ajustar el Checkout) |
| 3c | Abrir "Activar suscripción" dos veces (dos pestañas) e intentar pagar en la primera | La primera sesión aparece caducada en Stripe y no se puede pagar: solo la última es pagable |
| 4 | Cambiar plan (+1 centro) | Prorrateo en Stripe y `max_centers` actualizado |
| 5 | Portal | Se ve la factura con IVA 21 % |
| 6 | Cambiar la tarjeta a `4000 0000 0000 0341` y forzar el cobro (`stripe trigger invoice.payment_failed` o avanzar el reloj con un *test clock*) | `past_due` y email de cobro fallido |
| 7 | Cancelar en el portal (inmediata) | `expired`, fecha de borrado y email |
| 8 | Pagar estando la cuenta bloqueada (reactivación) | Webhook → `billing_status=active` y borrado anulado |

## Requisitos de producción

**Importante:** En producción se DEBE:
1. **Webhook de Stripe.** Crear el endpoint en el dashboard de Stripe (modo **live**): *Developers → Webhooks → Add endpoint* con la URL `https://<api>/api/stripe/webhook` (o `php artisan cashier:webhook --url=https://<api>/api/stripe/webhook`, que lo crea con los eventos por defecto de Cashier; **esos no incluyen `invoice.payment_failed`**, que hay que añadir después en el dashboard). Debe enviar al menos estos eventos:
   - `customer.subscription.created`
   - `customer.subscription.updated`
   - `customer.subscription.deleted`
   - `customer.updated`
   - `customer.deleted`
   - `invoice.payment_failed`
   - `invoice.payment_action_required`
2. **`STRIPE_WEBHOOK_SECRET`** con el *signing secret* (`whsec_…`) de **ese endpoint** (*Developers → Webhooks → el endpoint → Signing secret*), no el que imprime `stripe listen`. Si está vacío fuera de local/testing, el webhook responde 500 a todo.
3. **Cola en marcha.** Todos los emails de facturación (cuenta bloqueada, avisos de borrado a 7 y 1 días, fin de prueba, cobro fallido) y el de crear contraseña del alta autónoma van en cola (`QUEUE_CONNECTION=database`). Sin worker no sale ninguno y las cuentas se borran sin avisar. Ejecutar de forma supervisada (supervisor, servicio de Dokploy…):
   ```bash
   php artisan queue:work --tries=3 --backoff=60
   ```
   y vigilar la tabla `failed_jobs`.
4. **Planificador.** Ejecutar continuamente `php artisan schedule:work`, o una tarea cron con `php artisan schedule:run` cada minuto, para que se ejecuten `gesfar:expire-trials`, `gesfar:billing-reminders` y `gesfar:purge-tenants`.
5. **Reintentos de cobro:** "If all retries for a payment fail" → **cancel the subscription** (ver configuración inicial, paso 2).
6. **Opcional:** `STRIPE_DASHBOARD_URL=https://dashboard.stripe.com`. Solo se usa para el enlace al cliente de Stripe en la ficha de plataforma; por defecto apunta al modo test (`https://dashboard.stripe.com/test`).
