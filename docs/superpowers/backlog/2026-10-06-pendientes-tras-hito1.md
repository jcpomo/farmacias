# Pendientes tras el hito 1

Salen de las revisiones del hito 1 (cimientos de la API y de la web). Cada punto indica en qué hito hay que resolverlo. Los planes de esos hitos deben incluirlos de forma explícita.

## Hito 3 (farmacias, usuarios, roles y perfil; antes llamado hito 2)

### API
Resuelto en el plan 3A (`docs/superpowers/plans/2026-10-08-hito3a-farmacias-usuarios-api.md`):
- `TenantExists`;
- perfil sin `active`;
- reenvío de la invitación;
- `SetTenantContext`;
- `assertTenantIsolation`;
- auditoría de `can:` en `RouteAuditTest`.

### Web
- Extraer un hook `useServerList` y un componente `DataTable` compartidos: paginación, ordenación en servidor, búsqueda con debounce de verdad, `Alert` de error con reintentar, filas accesibles con teclado y `sortingOrder={['asc','desc']}`.
- Pruebas de `createApiClient`: cabecera Bearer, un solo 401 y que un 401 sin token no cierre la sesión.
- Pasar los esquemas de Zod a `z.email()`.
- `aria-label` del avatar: "Cuenta de {nombre}".
- Tratar `ERR_CANCELED` aparte de `NETWORK_ERROR`.

## Hito 4 (centros y albaranes)

### API
- Al asignar usuarios a centros (`center_user`), comprobar que los dos lados son del mismo cliente con la regla `TenantExists`. La tabla pivote no lo impide.

## Hito 7 (despliegue; antes llamado hito 6)

### API
- `trustProxies` para Dokploy/Traefik (los limitadores de rate dependen de la IP del cliente).
- CAPTCHA (Turnstile) en registro y solicitud de demostración.
- `afterCommit` en las notificaciones de facturación encoladas dentro de transacciones.
- Eventos Stripe fuera de orden.
- Mapping de errores de Stripe a 502/503.
- `queue:work` debe ejecutarse en producción, porque los emails de facturación van en cola.
- `roles.team_id` NOT NULL y con FK a `tenants`.
- Limitador de login por IP, entre todos los emails (password spraying).
- Impedir en la base de datos un `is_superadmin` con `tenant_id`.
- Resetear el team de Spatie (`setPermissionsTeamId(null)`) al terminar cada petición si se usan workers de larga vida (Octane o FrankenPHP worker). Viene del hito 3.
- Archivos en S3 real (o MinIO): comprobar la URL firmada con `ResponseContentDisposition`, y que la versión de libmagic del servidor detecta DOCX, XLSX, ODT y ODS con su MIME propio (si no, salen como `application/zip` y se rechazan).
- Rellenar `FILES_DISK=s3` y las variables `AWS_*` en producción.

### Web
- **Revisión legal obligatoria** de `web/src/content/legal.ts` (condiciones y privacidad) y datos del responsable antes de abrir el registro público.
- Verifactu / facturación española: decidir con el gestor si las facturas de Stripe bastan o se integra un programa homologado.
- Configurar en producción: precios y Tax Rate de Stripe, Customer Portal (sin cambio de plan), endpoint de webhook y `STRIPE_WEBHOOK_SECRET`, `schedule:work`/cron para los comandos de cobro.
- CSP completa en la web, y que `NEXT_PUBLIC_API_URL` sea obligatoria en el build de producción.
- Configurar `sharp` (optimización de imágenes).
- Pruebas de extremo a extremo con Playwright: login, y la sesión que se cierra tras un 401.
- Seguridad de las cabeceras: decidir HSTS `preload` cuando el dominio sea definitivo.

## Pulido de suscripciones (pendiente tras hito 2)

- Web: un 422 en `plan.*` del alta vuelve al paso 1 sin explicar el error (mostrar aviso).
- Web: pruebas del bloqueo en el layout `(app)/(main)`, de `TenantBillingCard` y de `PlanSelector` (resta, valores fuera de rango).
- Web: en las acciones de facturación de plataforma, mantener abierto el diálogo si la API responde 422.
- Web: `SessionGuard` cierra sesión sin `callbackUrl` (volver a la página tras entrar).
- Web: helpers de formulario duplicados entre features; segundo botón en la pantalla de bloqueo.
- API: reintentar el email de «cuenta bloqueada» si falló al encolarse; acciones de ciclo de vida y webhook ya usan bloqueo, revisar eventos de Stripe fuera de orden.
- Verificar con Stripe en modo test (runbook): expiración de Checkouts abiertos, importe/fecha de la próxima factura y tarjeta tras Checkout.

## Pulido tras el hito 3

- API: validación de formato de IBAN/NIF en farmacias.
- API: throttle en `PUT /me/password`.
- API: comprobar `Content-Disposition` en la URL firmada de archivos en S3 real (el disco local la ignora).
