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

## Hito 4 (centros y albaranes)

### API
Resuelto en el plan 4A (`docs/superpowers/plans/2026-10-09-hito4a-centros-api.md`): `center_user` se escribe con `TenantExists` + `VisibleTo` y comprobando que el centro es visible para el técnico (`TechnicianAssignments`).

## Hito 7 (despliegue; antes llamado hito 6)

### API
- `trustProxies` para Dokploy/Traefik (los limitadores de rate dependen de la IP del cliente).
- Geocodificado: en producción, la caché y el limitador global de 1 petición/segundo a Nominatim necesitan un almacén compartido entre procesos (redis o database), no `file`/`array`.
- CAPTCHA (Turnstile) en registro, solicitud de demostración y envío de la invitación pública de centros (`POST /public/center-invitations/{token}`, hito 4).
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
- `DB_CONNECTION=mysql` también en producción (MariaDB): con el driver `mariadb` las columnas `uuid()` pasan al tipo nativo `UUID` y los ids de los avisos (`Str::orderedUuid`) dejan de ordenarse por tiempo.
- Guardar `APP_KEY` (y `APP_PREVIOUS_KEYS`) fuera del servidor y aparte de las copias: desde el hito 6B hay campos cifrados con ella (incidencias) que sin la clave no se pueden recuperar.
- Vaciar la cola antes de desplegar el hito 6A: los trabajos antiguos de `ShipmentAssignedMail` fallarían porque la clase ya no existe.

### Web
- **Revisión legal obligatoria** de `web/src/content/legal.ts` (condiciones y privacidad) y datos del responsable antes de abrir el registro público.
- Verifactu / facturación española: decidir con el gestor si las facturas de Stripe bastan o se integra un programa homologado.
- Configurar en producción: precios y Tax Rate de Stripe, Customer Portal (sin cambio de plan), endpoint de webhook y `STRIPE_WEBHOOK_SECRET`, `schedule:work`/cron para los comandos de cobro.
- CSP completa en la web, y que `API_URL` sea obligatoria en producción (hecho en el hito 8: se lee al arrancar y la imagen no arranca sin ella).
- Configurar `sharp` (optimización de imágenes).
- Pruebas de extremo a extremo con Playwright: login, y la sesión que se cierra tras un 401.
- Seguridad de las cabeceras: decidir HSTS `preload` cuando el dominio sea definitivo.

### Copias de seguridad y recuperación
- Copia completa diaria de MariaDB, comprimida y cifrada, fuera del servidor (S3 u otro proveedor; Dokploy trae copias programadas).
- Recuperación a un momento exacto: copiar también los binlogs de MariaDB.
- Retención: 7 diarias, 4 semanales y 12 mensuales.
- Versionado del bucket S3 de archivos (documentos, fotos y firmas).
- Prueba de restauración mensual en una base aparte, con su procedimiento escrito en `docs/superpowers/runbooks/`.
- Procedimiento escrito para recuperar los datos de un solo cliente: restaurar la copia en una base temporal y copiar solo sus filas por `tenant_id`.

### Seguridad de los datos
- Usuario de MariaDB de la API con permisos mínimos (sin DDL ni administración); la base sin acceso desde internet, solo desde la API.
- Cifrado de los campos sensibles en la base (cast `encrypted` de Laravel), obligatorio antes de guardar datos de pacientes (albaranes a domicilio).
- Verificación en dos pasos (TOTP) para Titulares y Super-administradores.
- Actualizaciones de seguridad del servidor y de las dependencias (`composer audit`, `pnpm audit` en CI).
- Los adjuntos de incidencias pueden contener datos de salud: cifrado del bucket en reposo (SSE) y nombres de archivo; la exportación por cliente debe incluir las incidencias descifradas.

## Hito 6 o 7: exportación por cliente
- Comando `gesfar:export-tenant {id}` que genera un ZIP con todos los datos y archivos del cliente: portabilidad del RGPD, baja de un cliente y copia antes de la purga de los 30 días.

## Pulido de suscripciones (pendiente tras hito 2)

- Web: un 422 en `plan.*` del alta vuelve al paso 1 sin explicar el error (mostrar aviso).
- Web: pruebas del bloqueo en el layout `(app)/(main)`, de `TenantBillingCard` y de `PlanSelector` (resta, valores fuera de rango).
- Web: en las acciones de facturación de plataforma, mantener abierto el diálogo si la API responde 422.
- Web: `SessionGuard` cierra sesión sin `callbackUrl` (volver a la página tras entrar).
- Web: segundo botón en la pantalla de bloqueo.
- API: reintentar el email de «cuenta bloqueada» si falló al encolarse; acciones de ciclo de vida y webhook ya usan bloqueo, revisar eventos de Stripe fuera de orden.
- Verificar con Stripe en modo test (runbook): expiración de Checkouts abiertos, importe/fecha de la próxima factura y tarjeta tras Checkout.

## Pulido tras el hito 3

- API: validación de formato de IBAN/NIF en farmacias.
- API: throttle en `PUT /me/password`.
- API: comprobar `Content-Disposition` en la URL firmada de archivos en S3 real (el disco local la ignora).
- Web: la URL firmada del avatar caduca a los 5 minutos; si la página queda abierta, la foto deja de verse hasta que se vuelve a pedir `me` (lo mitiga el refetch al volver a la pestaña).
- Web: invalidaciones entre features que faltan (datos desfasados durante el `staleTime` de 30 s). Editar o borrar una farmacia no invalida `userKeys.all`; editar o borrar un rol tampoco. Las mutaciones de usuarios no invalidan `roleKeys.list` (`users_count`), y las del perfil y el avatar no tocan `userKeys.detail(me.id)` ni `userKeys.lists`. Sacar las claves a un `queryKeys.ts` común para evitar ciclos de imports.
- Web: confirmar antes de borrar el avatar.
- Web: pruebas de cancelar la reactivación y del límite del plan al activar desde el diálogo.
- Web: `UserForm` sin aviso si falla `GET /roles` (select vacío) y sin estado de carga; `ReactivateDialog` se ofrece a quien solo tiene `users.create` (activar exige `users.update`).
- Web: en el Autocomplete de sistemas de la farmacia se pierde lo escrito si no se pulsa Enter antes de guardar (`autoSelect` o confirmar en `onBlur`).
- Web: `PermissionMatrix` deduce las restricciones por el nombre en vez de usar `permission.restriction` de la API.
- Web: `num_*` de la farmacia hasta 65535 también en el navegador (hoy lo valida la API).
- Web: en «Mi perfil», el aviso «Para cambiar tu email, pide al titular» no tiene sentido para el propio Titular (ofrecerle cambiarlo o otro texto).
- Web: el título de la pestaña de la ficha de rol es genérico («Roles»); usar el nombre del rol.

## Pulido tras el hito 4

- `RoleCeiling`: quien tiene una restricción (`*_assigned_only`) puede asignar un rol sin ella (más alcance que el suyo). Exigir que las restricciones del actor estén también en el rol destino, salvo el Titular.

## Tras el hito 4 (web)

- Candidatos a técnico (`useTechnicianCandidates`) y opciones de «Centros asignados» (`useCenterChoices`): se piden 100 como máximo. Con más, buscar en el servidor desde el propio campo. En el formulario de usuario, el resto de centros se asigna desde «Asignar técnicos» del centro.
- `useUnsavedChangesGuard` no intercepta el botón «Atrás» del navegador (no hay evento de navegación en el App Router); el borrador del asistente evita perder el alta.
- El borrador del asistente de centros (datos de contacto) queda en `sessionStorage` hasta cerrar la pestaña; borrarlo al cerrar sesión.
- Informe PDF: si la API responde con error, el cuerpo llega como `blob` y se muestra un aviso genérico; leer el JSON del blob para enseñar el mensaje de la API.
- Pestaña activa de la ficha del centro en la URL (`?tab=`), como la de farmacias.
- Confirmar antes de quitar la ubicación o la foto del centro.

## Tras el hito 4 (invitación pública de centros)

- Borrador en `sessionStorage` en `/invitacion-centro/[token]` (el asistente interno ya lo tiene; el aviso de cambios sin guardar ya está).
- Enlace, en la ficha del centro, a la invitación de la que viene (`center_invitation_id`).
- `trustProxies` (hito 7) es requisito antes de producción también para `throttle:center-invitation`: sin él, todas las peticiones públicas comparten la IP del proxy y el cupo de 30/min. (El CAPTCHA del envío ya está apuntado en el hito 7.)
- `SessionGuard` (providers) expulsa al login a quien abre una página pública (`/invitacion-centro`, `/registro`) con una sesión ya revocada; omitirlo en las rutas de `(public)`.
- Retención: borrar o anonimizar el email de las invitaciones cerradas (usadas, caducadas o revocadas) pasado un plazo.
- El email de alta de centro enlaza a la ficha aunque quien invitó ya no la vea (acabará en 404).

## Tras el hito 5 (web)

- Filtro «Conductor» del listado de albaranes: usa `GET /users` (exige `users.view`) y lista hasta 100 usuarios, conductores o no. Si se necesita, un endpoint de conductores del cliente.
- Selector «Centro» del formulario de albaranes: usa `GET /centers` (exige `centers.view`) con los 100 primeros. Quien crea albaranes sin `centers.view` no puede elegir centro.
- Domicilio (`type = domicilio`): fuera del hito 5; la web solo tiene su etiqueta.

## Tras el hito 6A (notificaciones)
- Pista visual en los interruptores de «Avisos por email» mientras se guarda (ahora solo `aria-disabled`, sin aspecto deshabilitado).
- Mover `afterCommit()` al constructor de `BillingNotification` antes de añadir avisos nuevos de facturación.

## Tras el hito 6B (web)
- Selector de centro del alta de incidencias limitado a los 100 primeros de `GET /centers` (el de `?center_id=` se añade aparte): búsqueda en servidor si algún cliente tiene más.
- `RichTextView` monta un editor de Tiptap por cada texto: si la línea de tiempo de una incidencia se hace larga, pintar el HTML guardado con un render estático (mismo esquema, sin editor).

## Peticiones del usuario (2026-10-14)
- Web: en la pestaña «Usuarios» de la ficha de farmacia, botón «Asignar usuarios» (diálogo para añadir o quitar usuarios de esa farmacia), con las mismas reglas que el formulario de usuario: techo de privilegios, se conservan las farmacias que quien edita no ve, al menos una farmacia por usuario y `update()` de la sesión si se edita uno mismo. Hoy solo se asigna desde Usuarios → Editar → «Farmacias». En una rama aparte.
