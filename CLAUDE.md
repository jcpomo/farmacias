# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Qué es

**Gesfar**: SaaS multi-cliente para farmacias independientes (centros, farmacias, usuarios, albaranes, incidencias). Producto independiente de Activadosis (`/Users/pomo/Documents/App/Activadosis`), del que se reutiliza el dominio, no el código. Diseño completo y decisiones: `docs/superpowers/specs/2026-10-06-gesfar-fase1-design.md`. Planes por hito: `docs/superpowers/plans/`.

## Estructura

- `api/`: Laravel 12 (PHP 8.4). API pura; se despliega en Dokploy.
- `web/`: Next.js 16 + MUI 7; se despliega en Vercel.
- `mobile/`: Expo (fase 2).

## Comandos (api/)

```bash
php artisan serve                      # http://localhost:8000
composer test                          # Pest (BD gesfar_test en MariaDB local)
./vendor/bin/pest --filter="texto"     # una prueba
composer lint / composer format        # Pint
composer analyse                       # Larastan nivel 6
php artisan gesfar:sync-permissions    # tras cambiar config/gesfar/permissions.php
php artisan migrate --force && php artisan gesfar:sync-permissions   # despliegue/instalación: sin esto no se pueden dar de alta clientes
php artisan gesfar:create-superadmin   # usuario de plataforma
php artisan db:seed --class=LocalDemoSeeder   # cliente de prueba (solo local)
```

## Reglas de arquitectura (no negociables)

- **Multi-cliente con BD compartida.** Todo modelo de cliente usa el trait `App\Support\Tenancy\BelongsToTenant`: scope global fail-closed (sin cliente en el contexto, lanza `MissingTenantContextException`) y `tenant_id` autorrellenado. `tenant_id` nunca va en `$fillable`.
- `tenant_id` es inmutable tras crear el registro (el trait lanza `LogicException` si se intenta cambiar).
- Prohibido `insert()`/`upsert()` masivos en modelos de cliente: saltan el autorrellenado de `tenant_id`.
- El cliente actual sale **solo** de `auth()->user()->tenant_id`, a través del grupo de middleware `tenant` (`ResolveTenant` + `EnsureTenantActive`). Nunca de la URL, cabeceras ni body.
- `User` **no** lleva el scope global, porque el login busca por email. Para consultar usuarios de un cliente se usa `User::inCurrentTenant()`.
- Plataforma (Super-administrador, `users.is_superadmin`, `tenant_id = null`): rutas `api/platform/*` con el middleware `platform`. No ve datos operativos de los clientes.
- Fuera del ciclo HTTP (jobs, comandos, seeders) se usa `app(TenantContext::class)->runAs($tenant, fn () => ...)`.
- Permisos: Spatie en modo teams (`team_id = tenant_id`). El catálogo vive en `config/gesfar/permissions.php` y los roles base en `config/gesfar/default_roles.php`. El rol `Titular` está protegido y siempre tiene todos los permisos.
- Organización del código: Controller fino → FormRequest → Policy → Service → Model → Resource. Sin repositorios.
- Errores: lanzar `App\Exceptions\ApiException(ErrorCode::X, 'mensaje', status)`. El renderer produce `{message, code, errors?}`. Respuestas correctas `{data}` y listados `ApiResponse::paginated()` (`{data, meta}`).
- Listados: leer parámetros con `ListQuery::stringParam()` (nunca castear `$request->string()` sobre query params), buscar con `ListQuery::like()` y comprobar filtros con `!== null`.
- Filtros: `?filter[campo]=` leídos con `ListQuery::filter()`.
- Toda ruta nueva queda cubierta por `tests/Feature/Security/RouteAuditTest.php`. Cada módulo de cliente añade pruebas de aislamiento: un usuario del cliente A no ve, edita, borra ni enlaza recursos del cliente B (404/422).
- Helpers de prueba (`tests/Pest.php`): `makeTenant()`, `makeTenantUser($tenant, $permissions, $role)` e `inTenant($tenant, fn)`.

## Convenciones

- Textos al usuario en español; código en inglés.
- Commits convencionales en español: `feat(api): …`, `fix(web): …`.
- Las ramas `main` (producción) y `develop` (staging) solo reciben PR.
