# Pendientes tras el hito 1

Salen de las revisiones del hito 1 (cimientos de la API y de la web). Cada punto indica en qué hito hay que resolverlo. Los planes de esos hitos deben incluirlos de forma explícita.

## Hito 3 (farmacias, usuarios, roles y perfil; antes llamado hito 2)

### API
- Al asignar usuarios a farmacias o centros (`pharmacy_user`, `center_user`), comprobar que los dos lados son del mismo cliente con la regla `TenantExists`. La tabla pivote no lo impide.
- Los endpoints de autoperfil no deben poder cambiar `active` (`User::$fillable` lo incluye para la gestión que hace el titular).
- Endpoint para reenviar el enlace de "crear contraseña". También sirve para los emails que fallen tras el commit del alta.
- Middleware de cliente para los jobs en cola (§3.2.2): restaurar `TenantContext` y el team de Spatie, y olvidar las relaciones `roles` y `permissions` cacheadas al cambiar de cliente.
- Resetear el team de Spatie al terminar cada petición si en algún momento se usan workers de larga vida (Octane/FrankenPHP worker).
- Helper de Pest reutilizable para el aislamiento (§3.2.8), que cubra listar, ver, editar, borrar y enlazar entre los clientes A y B.
- Ampliar `RouteAuditTest` para exigir una Policy en las rutas de cliente.

### Web
- Extraer un hook `useServerList` y un componente `DataTable` compartidos: paginación, ordenación en servidor, búsqueda con debounce de verdad, `Alert` de error con reintentar, filas accesibles con teclado y `sortingOrder={['asc','desc']}`.
- Pruebas de `createApiClient`: cabecera Bearer, un solo 401 y que un 401 sin token no cierre la sesión.
- Pasar los esquemas de Zod a `z.email()`.
- `aria-label` del avatar: "Cuenta de {nombre}".
- Tratar `ERR_CANCELED` aparte de `NETWORK_ERROR`.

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

### Web
- **Revisión legal obligatoria** de `web/src/content/legal.ts` (condiciones y privacidad) y datos del responsable antes de abrir el registro público.
- Verifactu / facturación española: decidir con el gestor si las facturas de Stripe bastan o se integra un programa homologado.
- Configurar en producción: precios y Tax Rate de Stripe, Customer Portal (sin cambio de plan), endpoint de webhook y `STRIPE_WEBHOOK_SECRET`, `schedule:work`/cron para los comandos de cobro.
- CSP completa en la web, y que `NEXT_PUBLIC_API_URL` sea obligatoria en el build de producción.
- Configurar `sharp` (optimización de imágenes).
- Pruebas de extremo a extremo con Playwright: login, y la sesión que se cierra tras un 401.
- Seguridad de las cabeceras: decidir HSTS `preload` cuando el dominio sea definitivo.
