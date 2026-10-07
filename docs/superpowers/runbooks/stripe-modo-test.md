# Stripe en modo test (Gesfar)

## Configuración inicial (una vez)
1. En el dashboard de Stripe, en modo **test**:
   - crear el producto "Gesfar";
   - crear tres precios **recurrentes mensuales, por unidad, en EUR**: "Farmacia", "Centro" y "Trabajador";
   - crear un **Tax Rate** "IVA 21 %" exclusivo (no incluido en el precio).
2. Configurar el **Customer Portal**: habilitar el método de pago, las facturas y la cancelación, y **deshabilitar el cambio de plan**.
3. En `api/.env`, rellenar `STRIPE_KEY`, `STRIPE_SECRET`, `STRIPE_PRICE_PHARMACY`, `STRIPE_PRICE_CENTER`, `STRIPE_PRICE_USER` y `STRIPE_TAX_RATE_ID`.
4. Webhooks en local:
   ```bash
   stripe login
   stripe listen --forward-to localhost:8001/api/stripe/webhook
   ```
   Copiar el `whsec_…` que imprime en `STRIPE_WEBHOOK_SECRET`.

## Verificación manual
| # | Paso | Resultado esperado |
|---|---|---|
| 1 | `GET /api/public/pricing` | Precios reales de Stripe |
| 2 | Alta autónoma en `/registro` | Cuenta en prueba y email de contraseña en el log |
| 3 | "Activar suscripción" con la tarjeta `4242 4242 4242 4242` | Webhook → `billing_status=active` y límites del plan |
| 4 | Cambiar plan (+1 centro) | Prorrateo en Stripe y `max_centers` actualizado |
| 5 | Portal | Se ve la factura con IVA 21 % |
| 6 | Cambiar la tarjeta a `4000 0000 0000 0341` y forzar el cobro (`stripe trigger invoice.payment_failed` o avanzar el reloj con un *test clock*) | `past_due` y email de cobro fallido |
| 7 | Cancelar en el portal (inmediata) | `expired`, fecha de borrado y email |
| 8 | Pagar estando la cuenta bloqueada (reactivación) | Webhook → `billing_status=active` y borrado anulado |

## Requisitos de producción

**Importante:** En producción se DEBE:
1. Configurar `STRIPE_WEBHOOK_SECRET` con la clave del webhook de Stripe (el Stripe webhook rechaza requests con 500 si está vacío fuera de local/testing)
2. Ejecutar continuamente `php artisan schedule:work` o configurar una tarea cron con `php artisan schedule:run` para que se ejecuten los comandos programados (`expire-trials`, `billing-reminders`, `purge-tenants`)
