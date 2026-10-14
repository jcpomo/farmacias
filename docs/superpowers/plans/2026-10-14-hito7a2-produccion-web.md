# Hito 7A-2: Plan de implementación de la preparación para producción en la web

> **Para agentes que ejecuten este plan:** usad obligatoriamente la sub-skill superpowers:subagent-driven-development (recomendada) o superpowers:executing-plans para ir tarea por tarea. Los pasos usan casillas (`- [ ]`) para el seguimiento.

**Objetivo (Goal):** dejar la web lista para producción: login en dos pasos con next-auth, «Verificación en dos pasos» en el perfil (y en la seguridad de la plataforma), configuración obligatoria en `/configurar-verificacion` antes de entrar en la aplicación o en la plataforma, «Restablecer verificación en dos pasos» en la ficha de usuario, Cloudflare Turnstile en el alta y en la invitación pública de centros, CSP con nonce y cabeceras de seguridad, build que falla sin `NEXT_PUBLIC_API_URL`, `sharp` en producción, `SessionGuard` que no expulsa en las páginas públicas y el tipo de ficha «Cliente» en el filtro de la auditoría.

**Arquitectura (Architecture):**
- **Cabeceras:** `src/lib/security/headers.ts` (sin alias `@/`, porque lo importa `next.config.ts`) define las cabeceras fijas (`SECURITY_HEADERS`, servidas desde `next.config.ts`), la CSP (`buildCsp`) y la comprobación de `NEXT_PUBLIC_API_URL` (`requireApiUrl`, que `next.config.ts` llama en `next build`). La CSP lleva un nonce por petición, así que la pone `src/proxy.ts` (el antiguo `middleware` de Next 16), que también pasa el nonce a Next en la cabecera de la petición; Next lo pone solo en sus scripts. `API_URL` se muda a `src/lib/api/url.ts` para que el proxy no arrastre Axios.
- **Sesión:** `SessionData.two_factor: {enabled, required}`. `src/lib/auth/twoFactor.ts` (`needsTwoFactorSetup`, `homePath`, `challengeFromError`, `TWO_FACTOR_SETUP_PATH`, `CHALLENGE_PREFIX`) lo usan `requireTenantSession`/`requirePlatformSession` (todas las páginas y layouts de cliente y plataforma llevan a `/configurar-verificacion` mientras la verificación obligatoria está pendiente) y la página nueva, en su propio grupo `(setup)` con `requireTwoFactorSetupSession()`.
- **next-auth:** dos proveedores Credentials: `credentials` (`POST /auth/login`; si la API pide el código, `authorize` lanza `TWO_FACTOR_CHALLENGE:<reto>`) y `two-factor` (`POST /auth/two-factor` con `code` o `recovery_code`). El callback `jwt` acepta `update({accessToken})` para sustituir el token de solo configuración por el completo que devuelve `POST /me/two-factor/confirm`, solo si `/auth/me` lo acepta y es del mismo usuario.
- **Feature `src/features/twoFactor/`:** `api.ts` (mutaciones de `/me/two-factor*`), `qr.ts` (QR en SVG con `qrcode`, en el navegador), `RecoveryCodes`, `TwoFactorSetupFlow` (QR → código → códigos, compartido por `/configurar-verificacion` y el perfil), `TwoFactorSetupView`, `PasswordPromptDialog` y `TwoFactorCard` (perfil y `/platform/seguridad`).
- **Turnstile:** `src/features/captcha/CaptchaField.tsx` envuelve `@marsidev/react-turnstile`; quien lo monta guarda el token y, tras cualquier error de la API, cambia su `key` (widget nuevo, token nuevo). En las pruebas, `vitest.setup.ts` sustituye la librería por `src/test/turnstile.tsx` (`fakeTurnstile`).

**Stack técnico (Tech Stack):** Next.js 16.3 (App Router, Turbopack, `proxy.ts`), React 19 con React Compiler, MUI 7, TanStack Query 5, NextAuth 4.24, React Hook Form + Zod 4, Vitest + Testing Library (jsdom), pnpm 11. Dependencias nuevas (versiones comprobadas con `pnpm view` el 2026-10-14): `qrcode` `^1.5.4` y `@types/qrcode` `^1.5.6` (desarrollo), `@marsidev/react-turnstile` `^1.6.2`, `sharp` `^0.35.5`.

**Especificación (Spec):** `docs/superpowers/specs/2026-10-14-gesfar-hito7-despliegue-design.md`, §4.6 completo y la parte web de §7. El contrato de la API es la sección «Contrato para la web (7A-2)» y las «Desviaciones del contrato» de `docs/superpowers/plans/2026-10-14-hito7a1-produccion-api.md`, que se ejecuta **antes** que este plan en la rama `feature/hito7-despliegue`. Las tareas 1–8 se prueban con la API simulada; la prueba en el navegador (tarea 9) necesita 7A-1 terminado. No toca la API, Docker ni la CI (`.github/workflows/web.yml` lo cambia 7B).

## Desviaciones del contrato

Ninguna en rutas, campos ni códigos de la API: se usan tal cual los de 7A-1. Concreciones de la web donde la spec no llega o no encaja con Next 16:

1. **La CSP va en `src/proxy.ts`, no en `next.config.ts`.** Next exige un nonce (o `'unsafe-inline'`) para sus scripts en línea, y un nonce por petición solo puede ponerlo el proxy. `next.config.ts` sirve el resto de cabeceras (HSTS `max-age=31536000; includeSubDomains` sin `preload`, `nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy` mínima y `X-Frame-Options: DENY`, que ya estaba). Todas las páginas ya eran dinámicas (el layout raíz lee la sesión), así que el nonce no cambia el renderizado. `script-src 'self' 'nonce-…' 'strict-dynamic' https://challenges.cloudflare.com` (+ `'unsafe-eval'` solo en `next dev`); `style-src 'self' 'unsafe-inline'` (Emotion y Leaflet; un nonce en `style-src` anularía `'unsafe-inline'`); `img-src` con la API (URL firmadas del disco local y avatares) y el bucket por la variable **nueva `FILES_ORIGIN`** (leída en ejecución por el proxy; vacía en local); `connect-src` con la API, Turnstile y `https://api.stripe.com`; `frame-src` Turnstile, `https://js.stripe.com` y `https://checkout.stripe.com`; `upgrade-insecure-requests` solo si la API va por https. La protección de las páginas sigue en los layouts (regla de `CLAUDE.md`): el proxy solo pone cabeceras.
2. **`NEXT_PUBLIC_API_URL` obligatoria solo en `next build`:** `next.config.ts` la exige en la fase `PHASE_PRODUCTION_BUILD`, salvo cuando la carga `next typegen` (`pnpm typecheck` usa la misma fase y en la CI no tiene la variable). Se valida que sea una URL `http(s)`. El valor por defecto de `src/lib/api/url.ts` (`http://localhost:8001/api`) sigue sirviendo en `next dev` y en Vitest.
3. **Login en dos pasos con dos proveedores Credentials** (`credentials` y `two-factor`). next-auth solo devuelve un texto de error al formulario: el reto viaja como `TWO_FACTOR_CHALLENGE:<reto>` (solo letras y números; lo valida `challengeFromError`) y los 422 del segundo paso se traducen a códigos propios de la web `INVALID_TWO_FACTOR_CODE` / `INVALID_RECOVERY_CODE`; un 422 en `errors.challenge` se trata como `TWO_FACTOR_CHALLENGE_EXPIRED`. Los mensajes salen de `es.ts` (copias de los de la API), no del cuerpo de la respuesta.
4. **Cambio de token al confirmar:** `TwoFactorSetupFlow` llama a `update({accessToken: data.token})` si la API devuelve `token` y a `update()` si devuelve `null`. El callback `jwt` solo acepta el token nuevo si `GET /auth/me` responde 200 con el mismo `user.id`; si no, conserva el anterior (que, borrado por la API, cerrará la sesión en el siguiente refresco).
5. **`/configurar-verificacion` en su propio grupo `(setup)`** (ni en `(app)` ni en la plataforma, cuyos layouts redirigen a ella). El bloqueo vive en `requireTenantSession` y `requirePlatformSession`, así cubre los layouts y también las páginas que las llaman; `redirectIfAuthenticated` (login, alta) también lleva allí. Una cookie anterior al despliegue (sin `two_factor`) no bloquea hasta que el callback `jwt` la refresca (5 min). La campana no se monta: la página no usa `AppShell`.
6. **Super-administrador:** no tiene perfil; se añade `/platform/seguridad` («Seguridad de la cuenta» en su menú) con la misma `TwoFactorCard` (para él la verificación es siempre obligatoria: solo puede regenerar los códigos).
7. **Solicitud de demostración:** este repositorio no tiene ese formulario (lo envía la web de marketing, fuera del repo; spec del hito 2). `CaptchaField` queda listo para reutilizarse, pero aquí solo se monta en el alta (`/registro`) y en la invitación pública. Desde 7A-1 la API exige `captcha_token` también en `POST /public/demo-requests`: **la web de marketing debe añadir el widget antes del despliegue** (anotarlo en el runbook de instalación de 7B/7C).
8. **Clave pública de Turnstile:** variable **nueva `NEXT_PUBLIC_TURNSTILE_SITE_KEY`**. Vacía, se usa la clave de pruebas de Cloudflare (`1x00000000000000000000AA`, siempre acepta) para que `next dev` funcione sin cuenta; en staging y producción la API (con secreto real) rechaza esos tokens, así que no pasa en silencio. No se exige en el build para no romper la CI de `web.yml` (la toca 7B). 7B debe añadir `NEXT_PUBLIC_TURNSTILE_SITE_KEY` y `FILES_ORIGIN` a Vercel.
9. **Token nuevo tras un error = widget nuevo (`key`).** No se usa `ref.reset()` de la librería: el lint de React Compiler (`react-hooks/refs`) prohíbe leer un ref dentro del callback de `handleSubmit`. Al cambiar la `key`, Turnstile monta otro widget y entrega otro token. El widget solo se monta en el último paso de cada formulario (el token caduca a los 5 minutos).
10. **Restablecer desde la ficha:** el botón sale si la sesión tiene el rol «Titular», la ficha no es la propia y `two_factor_enabled` es `true`; la ficha muestra además «Verificación en dos pasos: Activada/Desactivada». Los 403/422 se muestran con el mensaje de la API y la ficha se vuelve a pedir (`onSettled`).
11. **Sin trato especial del 403 `TWO_FACTOR_REQUIRED` en `useApi`:** con la desviación 2 de 7A-1 solo lo recibe el token de solo configuración, que nunca llega a las páginas que llaman a la API. Los 502/503 de Stripe ya se muestran con el mensaje de la API (`SubscriptionView` y `ChangePlanDialog` usan `toApiError(error).message`): sin tarea.
12. **`sharp`** como dependencia de producción (`^0.35.5`); `pnpm-workspace.yaml` mantiene `allowBuilds: sharp: false` (usa los binarios precompilados `@img/sharp-*`, no compila nada al instalar).

## Global Constraints (restricciones globales)

- Se mantienen las reglas de la web de `CLAUDE.md`: TS estricto sin `any` ni `@ts-ignore`; `import type` para los tipos; textos en `src/i18n/es.ts`; TanStack Query con `useApi()`; errores con `toApiError`/`applyFieldErrors`; React Compiler (nada de `watch()`, ni `setState` síncrono en un `useEffect`, ni leer refs durante el render o en callbacks de `handleSubmit`); páginas de servidor finas; nunca `component={Link}` de `next/link` en un componente de MUI dentro de una página de servidor; la protección de páginas en los layouts y en `require*Session()`, no en el proxy.
- Valores literales de la spec y del contrato 7A-1:
  - sesión `two_factor: {enabled, required}`; token de solo configuración si `required && !enabled`; página `/configurar-verificacion`;
  - login: `POST /auth/login` → `{data: {two_factor: true, challenge}}`; `POST /auth/two-factor` `{challenge, code}` o `{challenge, recovery_code}`; 401 `TWO_FACTOR_CHALLENGE_EXPIRED`; 422 en `errors.code` / `errors.recovery_code`; 429;
  - `POST /me/two-factor` → `{secret, otpauth_url}`; `POST /me/two-factor/confirm {code}` → `{recovery_codes, token}`; `POST /me/two-factor/recovery-codes {password}` → `{recovery_codes}`; `DELETE /me/two-factor {password}` → 204 (403 `FORBIDDEN` si es obligatoria);
  - `DELETE /users/{id}/two-factor` → 204; `two_factor_enabled` en `TenantUser`;
  - `captcha_token` en `POST /public/signup` y `POST /public/center-invitations/{token}`; 422 `errors.captcha_token`; 503 `CAPTCHA_UNAVAILABLE`; tras **cualquier** error, token nuevo;
  - cabeceras: `Strict-Transport-Security: max-age=31536000; includeSubDomains` (sin `preload`), `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy` mínima; CSP con `default-src 'self'`;
  - tipo de ficha de auditoría `tenant` con etiqueta «Cliente» (sin página que enlazar).
- **Dependencias:** solo `qrcode@^1.5.4`, `@types/qrcode@^1.5.6` (dev), `@marsidev/react-turnstile@^1.6.2` y `sharp@^0.35.5`. Ninguna otra (ni pnpm ni composer). Este plan no toca la API, Docker ni `.github/`.
- **Ningún comando destructivo contra la base de desarrollo `gesfar`** (ni `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `db:wipe`, `DROP`, ni seeders que vacían tablas). Ninguna tarea ejecuta `php artisan migrate` ni otro comando contra `gesfar`; la prueba en el navegador (tarea 9) solo usa la interfaz y, si hace falta un cliente, `php artisan db:seed --class=LocalDemoSeeder` (solo añade).
- Nada de credenciales reales: `.env.example` lleva solo nombres de variables y valores vacíos o de ejemplo.
- Pest no aplica; en Vitest los helpers locales de cada archivo de prueba tienen nombres propios. El sustituto de Turnstile (`src/test/turnstile.tsx`) es global: ninguna prueba importa la librería real.
- `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test` en verde al final de cada tarea; `pnpm build` además en las tareas 1 y 9. Los comandos de `pnpm` se lanzan desde `web/`; los de git, desde la raíz (`cd ..`).
- Commits convencionales en español (`feat(web): …`, `test(web): …`, `docs: …`) con el trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Review Focus (puntos de atención en la revisión)

1. **El token de solo configuración nunca pinta la aplicación:** con `two_factor: {required: true, enabled: false}`, toda página de cliente (también `/suscripcion` y las de `requireTenantPermission`), toda página de plataforma, `/login` y `/registro` llevan a `/configurar-verificacion`; esa página, con la verificación ya activa o sin obligación, lleva a `/` o `/platform`; sin sesión, a `/login`. Una cookie antigua sin `two_factor` no rompe nada. Lo prueban la tarea 2 (`session.test.ts`, `twoFactor.test.ts`) y la 9 (navegador).
2. **El cambio de token al confirmar:** la sesión pasa al token completo de `data.token` (si no, el siguiente refresco cerraría la sesión porque la API borró el viejo) y nadie puede colar desde el navegador un token rechazado por `/auth/me` o de otro usuario. Lo prueban la tarea 3 (`options.test.ts`) y la 5 (`TwoFactorSetupFlow.test.tsx`: `update({accessToken})` con token y `update()` sin él).
3. **El segundo paso del login con entradas reales:** código con espacios, de 5 cifras, con letras; código de recuperación en minúsculas o con guion; código incorrecto (se queda en el paso con el error en el campo), reto caducado o usado (vuelve al email con aviso), 429 (aviso sin salir), «Volver al acceso». Lo prueban la tarea 3 (`authorize`) y la 4 (`LoginForm.test.tsx`).
4. **Turnstile de un solo uso y fallos de Cloudflare:** sin token no se envía (mensaje junto al widget); un 422 `captcha_token` se pinta junto al widget y el reintento lleva otro token; un 503 `CAPTCHA_UNAVAILABLE` o cualquier otro error también monta un widget nuevo; el token viaja como `captcha_token` en el alta y en la invitación. Lo prueba la tarea 7 (`SignupWizard.test.tsx`, `PublicCenterInvitation.test.tsx`, `PublicCenterFlow.test.tsx`).
5. **La CSP no rompe la aplicación ni se queda abierta:** cada script de Next lleva el nonce (29 de 29 en `/login` en la comprobación previa), sin `'unsafe-eval'` en producción, con la API, el bucket, las teselas, Turnstile y Stripe permitidos y nonce distinto en cada petición; el build falla sin `NEXT_PUBLIC_API_URL` pero `pnpm typecheck` no. Lo prueban la tarea 1 (`headers.test.ts`, `proxy.test.ts`, build sin la variable) y la 9 (consola del navegador sin violaciones de CSP en login, mapa, fotos, Turnstile y Stripe).

## Mapa de archivos

| Tarea | Crear | Modificar |
|---|---|---|
| 1 | `lib/security/{headers.ts,headers.test.ts}`, `lib/api/url.ts`, `proxy.ts`, `proxy.test.ts` | `next.config.ts`, `lib/api/client.ts`, `package.json`, `pnpm-lock.yaml`, `.env.example` |
| 2 | `lib/auth/{twoFactor.ts,twoFactor.test.ts,publicPaths.ts,publicPaths.test.ts}` | `lib/api/types.ts`, `test/fixtures.ts`, `lib/auth/{session.ts,session.test.ts,SessionGuard.tsx,SessionGuard.test.tsx}` |
| 3 | — | `lib/auth/{options.ts,options.test.ts,loginErrors.ts,loginErrors.test.ts}`, `i18n/es.ts` |
| 4 | `features/auth/{TwoFactorChallengeForm.tsx,LoginForm.test.tsx}` | `features/auth/{LoginForm.tsx,schemas.ts}`, `i18n/es.ts` |
| 5 | `features/twoFactor/{qr.ts,qr.test.ts,api.ts,RecoveryCodes.tsx,RecoveryCodes.test.tsx,TwoFactorSetupFlow.tsx,TwoFactorSetupFlow.test.tsx,TwoFactorSetupView.tsx}`, `lib/clipboard.ts`, `app/(setup)/configurar-verificacion/page.tsx` | `lib/api/types.ts`, `i18n/es.ts`, `package.json`, `pnpm-lock.yaml` |
| 6 | `features/twoFactor/{PasswordPromptDialog.tsx,TwoFactorCard.tsx,TwoFactorCard.test.tsx}`, `app/(platform)/platform/seguridad/page.tsx` | `features/profile/ProfileView.tsx`, `components/layout/{UserMenu.tsx,UserMenu.test.tsx}`, `i18n/es.ts` |
| 7 | `features/captcha/{CaptchaField.tsx,CaptchaField.test.tsx}`, `test/turnstile.tsx` | `vitest.setup.ts`, `features/signup/{schemas.ts,schemas.test.ts,SignupWizard.tsx,SignupWizard.test.tsx}`, `features/centerInvitations/{publicApi.ts,PublicCenterWizard.tsx,PublicCenterInvitation.test.tsx,PublicCenterFlow.test.tsx}`, `i18n/es.ts`, `package.json`, `pnpm-lock.yaml`, `.env.example` |
| 8 | — | `lib/api/types.ts`, `test/fixtures.ts`, `features/users/{api.ts,UserDetail.tsx,UserDetail.test.tsx}`, `features/audit/{labels.ts,labels.test.ts}`, `i18n/es.ts` |
| 9 | — | `CLAUDE.md` |

(Rutas relativas a `web/src/`, salvo `next.config.ts`, `package.json`, `pnpm-lock.yaml`, `.env.example` y `vitest.setup.ts`, en `web/`, y `CLAUDE.md`, en la raíz.)

Todo el código de este plan se escribió y se ejecutó sobre una copia de `web/` con las dependencias nuevas instaladas antes de escribir el plan: `prettier --check`, `eslint`, `pnpm typecheck` y las 934 pruebas de Vitest en verde; `pnpm build` falla sin `NEXT_PUBLIC_API_URL` y pasa con ella (todas las rutas dinámicas, `/configurar-verificacion` y `/platform/seguridad` incluidas, y «ƒ Proxy (Middleware)»); con `next start`, `/login` sirve la CSP y los 29 `<script>` llevan el nonce.

---
### Task 1: Cabeceras de seguridad, CSP con nonce, `NEXT_PUBLIC_API_URL` obligatoria y `sharp`

**Files:**
- Create: `web/src/lib/security/headers.ts`, `web/src/lib/api/url.ts`, `web/src/proxy.ts`
- Test: `web/src/lib/security/headers.test.ts`, `web/src/proxy.test.ts`
- Modify: `web/next.config.ts` (entero), `web/src/lib/api/client.ts:1-5`, `web/package.json`, `web/pnpm-lock.yaml`, `web/.env.example`

**Interfaces:**
- Consumes: nada de otras tareas.
- Produces:
  - `SECURITY_HEADERS: readonly {key: string; value: string}[]`; `buildCsp(options: {nonce: string; apiUrl: string; filesOrigin?: string; isDev: boolean}): string`; `requireApiUrl(env: Record<string, string | undefined>): string` (lanza `Error` en español); `TURNSTILE_ORIGIN`, `OSM_TILES_ORIGIN` (`@/lib/security/headers`);
  - `API_URL: string` en `@/lib/api/url` (y reexportado por `@/lib/api/client`, como hasta ahora);
  - `proxy(request: NextRequest): NextResponse` y `config.matcher` en `src/proxy.ts`;
  - variable de entorno nueva `FILES_ORIGIN` (opcional, leída en ejecución).

- [ ] **Step 1: Dependencia `sharp`**

Run (desde `web/`): `pnpm add sharp@^0.35.5`
Expected: `package.json` gana `"sharp": "^0.35.5"` en `dependencies` y `pnpm-lock.yaml` cambia. `pnpm-workspace.yaml` no se toca (`allowBuilds: sharp: false`: usa los binarios precompilados `@img/sharp-*`).

- [ ] **Step 2: Escribir las pruebas que fallan**

Crear `web/src/lib/security/headers.test.ts`:

```ts
import { buildCsp, requireApiUrl, SECURITY_HEADERS } from './headers'

function directives(csp: string): Map<string, string[]> {
  return new Map(
    csp.split('; ').map(entry => {
      const [name, ...sources] = entry.split(' ')

      return [name, sources]
    })
  )
}

describe('buildCsp', () => {
  const base = { nonce: 'abc123', apiUrl: 'https://api.gesfar.test/api', isDev: false }

  it('permite la API, Turnstile, Stripe, las teselas y el bucket, y nada más', () => {
    const csp = directives(buildCsp({ ...base, filesOrigin: 'https://files.s3.eu-south-2.amazonaws.com/' }))

    expect(csp.get('default-src')).toEqual(["'self'"])
    expect(csp.get('script-src')).toEqual([
      "'self'",
      "'nonce-abc123'",
      "'strict-dynamic'",
      'https://challenges.cloudflare.com',
    ])
    expect(csp.get('connect-src')).toEqual([
      "'self'",
      'https://api.gesfar.test',
      'https://challenges.cloudflare.com',
      'https://api.stripe.com',
    ])
    expect(csp.get('img-src')).toEqual([
      "'self'",
      'data:',
      'blob:',
      'https://tile.openstreetmap.org',
      'https://api.gesfar.test',
      'https://files.s3.eu-south-2.amazonaws.com',
    ])
    expect(csp.get('frame-src')).toEqual([
      'https://challenges.cloudflare.com',
      'https://js.stripe.com',
      'https://checkout.stripe.com',
    ])
    expect(csp.get('style-src')).toEqual(["'self'", "'unsafe-inline'"])
    expect(csp.get('object-src')).toEqual(["'none'"])
    expect(csp.get('frame-ancestors')).toEqual(["'none'"])
    expect(csp.has('upgrade-insecure-requests')).toBe(true)
  })

  it('en desarrollo admite eval y la recarga en caliente; con la API en http no fuerza https', () => {
    const csp = directives(buildCsp({ ...base, apiUrl: 'http://localhost:8001/api', isDev: true }))

    expect(csp.get('script-src')).toContain("'unsafe-eval'")
    expect(csp.get('connect-src')).toContain('ws:')
    expect(csp.get('connect-src')).toContain('http://localhost:8001')
    expect(csp.has('upgrade-insecure-requests')).toBe(false)
  })

  it('en producción no admite eval ni orígenes repetidos', () => {
    const csp = buildCsp({ ...base, filesOrigin: 'https://api.gesfar.test' })

    expect(csp).not.toContain('unsafe-eval')
    expect(
      directives(csp)
        .get('img-src')
        ?.filter(source => source === 'https://api.gesfar.test')
    ).toHaveLength(1)
  })
})

describe('requireApiUrl', () => {
  it('devuelve la URL si es http(s)', () => {
    expect(requireApiUrl({ NEXT_PUBLIC_API_URL: 'https://api.gesfar.test/api' })).toBe('https://api.gesfar.test/api')
  })

  it('falla sin ella, vacía, mal formada o con otro protocolo', () => {
    expect(() => requireApiUrl({})).toThrow(/Falta NEXT_PUBLIC_API_URL/)
    expect(() => requireApiUrl({ NEXT_PUBLIC_API_URL: '  ' })).toThrow(/Falta NEXT_PUBLIC_API_URL/)
    expect(() => requireApiUrl({ NEXT_PUBLIC_API_URL: 'api.gesfar.test' })).toThrow(/no es una URL válida/)
    expect(() => requireApiUrl({ NEXT_PUBLIC_API_URL: 'ftp://api.gesfar.test' })).toThrow(/https:\/\//)
  })
})

describe('SECURITY_HEADERS', () => {
  it('HSTS de un año con subdominios y sin preload', () => {
    const hsts = SECURITY_HEADERS.find(header => header.key === 'Strict-Transport-Security')

    expect(hsts?.value).toBe('max-age=31536000; includeSubDomains')
  })

  it('nosniff y referrer de la spec', () => {
    expect(SECURITY_HEADERS).toContainEqual({ key: 'X-Content-Type-Options', value: 'nosniff' })
    expect(SECURITY_HEADERS).toContainEqual({ key: 'Referrer-Policy', value: 'strict-origin-when-cross-origin' })
  })
})
```

Crear `web/src/proxy.test.ts` (entorno `node`: `NextRequest` necesita el `Request` de Node):

```ts
// @vitest-environment node
import { NextRequest } from 'next/server'

import { proxy } from './proxy'

function nonceOf(csp: string | null): string | undefined {
  return csp?.match(/'nonce-([^']+)'/)?.[1]
}

describe('proxy (CSP)', () => {
  it('pone la CSP con un nonce en la respuesta y se lo pasa a Next en la petición', () => {
    const response = proxy(new NextRequest('http://localhost:3000/login'))
    const csp = response.headers.get('Content-Security-Policy')
    const nonce = nonceOf(csp)

    expect(nonce).toBeTruthy()
    expect(response.headers.get('x-middleware-request-x-nonce')).toBe(nonce)
    expect(response.headers.get('x-middleware-request-content-security-policy')).toBe(csp)
  })

  it('cada petición lleva un nonce distinto', () => {
    const first = nonceOf(proxy(new NextRequest('http://localhost:3000/')).headers.get('Content-Security-Policy'))
    const second = nonceOf(proxy(new NextRequest('http://localhost:3000/')).headers.get('Content-Security-Policy'))

    expect(first).not.toBe(second)
  })
})
```

- [ ] **Step 3: Ejecutarlas y ver que fallan**

Run: `pnpm test src/lib/security src/proxy.test.ts`
Expected: FAIL, «Failed to resolve import "./headers"» y «Failed to resolve import "./proxy"».

- [ ] **Step 4: Cabeceras y CSP**

Crear `web/src/lib/security/headers.ts`:

```ts
/**
 * Cabeceras de seguridad de la web (hito 7, spec §4.6). Sin alias `@/`: este archivo lo importa también
 * `next.config.ts`, que Next carga fuera del empaquetador.
 */

export type HeaderEntry = { key: string; value: string }

/** Cabeceras fijas de todas las páginas (`next.config.ts`). La CSP va aparte: lleva un nonce por petición (`proxy.ts`). */
export const SECURITY_HEADERS: readonly HeaderEntry[] = [
  { key: 'X-Frame-Options', value: 'DENY' },
  { key: 'X-Content-Type-Options', value: 'nosniff' },
  { key: 'Referrer-Policy', value: 'strict-origin-when-cross-origin' },
  { key: 'Permissions-Policy', value: 'camera=(), microphone=(), geolocation=(), payment=(), usb=()' },
  // Sin `preload` (spec §4.6): se puede retirar si el dominio cambia.
  { key: 'Strict-Transport-Security', value: 'max-age=31536000; includeSubDomains' },
]

export const TURNSTILE_ORIGIN = 'https://challenges.cloudflare.com'
export const OSM_TILES_ORIGIN = 'https://tile.openstreetmap.org'
const STRIPE_API_ORIGIN = 'https://api.stripe.com'
const STRIPE_FRAME_ORIGINS = ['https://js.stripe.com', 'https://checkout.stripe.com']

export type CspOptions = {
  nonce: string
  /** `NEXT_PUBLIC_API_URL`: las peticiones a la API y las URL firmadas del disco local de archivos. */
  apiUrl: string
  /** Origen del bucket de archivos (URL firmadas de S3: fotos, avatares). Vacío en local. */
  filesOrigin?: string
  isDev: boolean
}

function originOf(url: string): string {
  return new URL(url).origin
}

/**
 * CSP de la spec §4.6. Next exige el nonce para sus scripts en línea; `'strict-dynamic'` deja cargar los que esos
 * scripts añaden (trozos de Next y el de Turnstile). Los estilos en línea (Emotion, Leaflet) necesitan
 * `'unsafe-inline'`: un nonce en `style-src` lo anularía.
 */
export function buildCsp({ nonce, apiUrl, filesOrigin, isDev }: CspOptions): string {
  const api = originOf(apiUrl)
  const files = filesOrigin ? [originOf(filesOrigin)] : []
  const directives: [string, string[]][] = [
    ['default-src', ["'self'"]],
    [
      'script-src',
      ["'self'", `'nonce-${nonce}'`, "'strict-dynamic'", TURNSTILE_ORIGIN, ...(isDev ? ["'unsafe-eval'"] : [])],
    ],
    ['style-src', ["'self'", "'unsafe-inline'"]],
    ['img-src', ["'self'", 'data:', 'blob:', OSM_TILES_ORIGIN, api, ...files]],
    ['font-src', ["'self'"]],
    ['connect-src', ["'self'", api, TURNSTILE_ORIGIN, STRIPE_API_ORIGIN, ...(isDev ? ['ws:'] : [])]],
    ['frame-src', [TURNSTILE_ORIGIN, ...STRIPE_FRAME_ORIGINS]],
    ['object-src', ["'none'"]],
    ['base-uri', ["'self'"]],
    ['form-action', ["'self'"]],
    ['frame-ancestors', ["'none'"]],
  ]
  const policy = directives.map(([name, sources]) => `${name} ${[...new Set(sources)].join(' ')}`)

  // Con la API en https (staging y producción) nada debe cargarse por http.
  if (api.startsWith('https://')) policy.push('upgrade-insecure-requests')

  return policy.join('; ')
}

/** El build de producción falla sin `NEXT_PUBLIC_API_URL` (spec §4.6): Next la incrusta en el código al compilar. */
export function requireApiUrl(env: Record<string, string | undefined>): string {
  const value = env.NEXT_PUBLIC_API_URL?.trim()

  if (!value) {
    throw new Error(
      'Falta NEXT_PUBLIC_API_URL: la web no se construye sin la URL de la API (p. ej. https://api.<dominio>/api).'
    )
  }

  let url: URL
  try {
    url = new URL(value)
  } catch {
    throw new Error(`NEXT_PUBLIC_API_URL no es una URL válida: «${value}».`)
  }

  if (url.protocol !== 'https:' && url.protocol !== 'http:') {
    throw new Error(`NEXT_PUBLIC_API_URL debe empezar por https:// (o http:// en local): «${value}».`)
  }

  return value
}
```

- [ ] **Step 5: `API_URL` en su propio módulo**

Crear `web/src/lib/api/url.ts`:

```ts
/**
 * URL de la API. En el build de producción es obligatoria (`next.config.ts` falla sin ella); el valor por defecto solo
 * sirve en local y en las pruebas.
 */
export const API_URL = process.env.NEXT_PUBLIC_API_URL ?? 'http://localhost:8001/api'
```

En `web/src/lib/api/client.ts`, sustituir:

```ts
import { toApiError } from './errors'

export const API_URL = process.env.NEXT_PUBLIC_API_URL ?? 'http://localhost:8001/api'
```

por:

```ts
import { toApiError } from './errors'
import { API_URL } from './url'

export { API_URL }
```

(El resto del archivo no cambia; quien importa `API_URL` de `@/lib/api/client` sigue funcionando.)

- [ ] **Step 6: Proxy con la CSP**

Crear `web/src/proxy.ts`:

```ts
import { NextResponse, type NextRequest } from 'next/server'

import { API_URL } from '@/lib/api/url'
import { buildCsp } from '@/lib/security/headers'

/**
 * CSP con un nonce nuevo en cada petición (spec §4.6): Next lo lee de la cabecera de la petición y lo pone en sus
 * scripts. Solo cabeceras: la protección de las páginas sigue en los layouts de servidor.
 */
export function proxy(request: NextRequest) {
  const nonce = Buffer.from(crypto.randomUUID()).toString('base64')
  const csp = buildCsp({
    nonce,
    apiUrl: API_URL,
    filesOrigin: process.env.FILES_ORIGIN,
    isDev: process.env.NODE_ENV === 'development',
  })

  const headers = new Headers(request.headers)
  headers.set('x-nonce', nonce)
  headers.set('Content-Security-Policy', csp)

  const response = NextResponse.next({ request: { headers } })
  response.headers.set('Content-Security-Policy', csp)

  return response
}

export const config = {
  matcher: [
    {
      // Ni las rutas de next-auth (JSON) ni los estáticos; tampoco los prefetch de `next/link`.
      source: '/((?!api|_next/static|_next/image|favicon.ico).*)',
      missing: [
        { type: 'header', key: 'next-router-prefetch' },
        { type: 'header', key: 'purpose', value: 'prefetch' },
      ],
    },
  ],
}
```

- [ ] **Step 7: `next.config.ts`**

Sustituir `web/next.config.ts` entero por:

```ts
import type { NextConfig } from 'next'
import { PHASE_PRODUCTION_BUILD } from 'next/constants'

import { requireApiUrl, SECURITY_HEADERS } from './src/lib/security/headers'

export default function nextConfig(phase: string): NextConfig {
  // La URL de la API se incrusta al compilar: sin ella la web apuntaría a localhost en producción. `next typegen`
  // (`pnpm typecheck`) carga la configuración con la misma fase y no compila nada: ahí no se exige.
  if (phase === PHASE_PRODUCTION_BUILD && !process.argv.includes('typegen')) requireApiUrl(process.env)

  return {
    poweredByHeader: false,
    async headers() {
      return [
        { source: '/:path*', headers: [...SECURITY_HEADERS] },
        // El token va en la URL de la invitación pública: ni Referer ni indexación.
        {
          source: '/invitacion-centro/:path*',
          headers: [
            { key: 'Referrer-Policy', value: 'no-referrer' },
            { key: 'X-Robots-Tag', value: 'noindex, nofollow' },
          ],
        },
      ]
    },
  }
}
```

(Cambios respecto del actual: la configuración pasa a ser una función de la fase; las cabeceras salen de `SECURITY_HEADERS`, con HSTS de un año en lugar de dos y `payment=(), usb=()` en `Permissions-Policy`; se mantiene el bloque de `/invitacion-centro/:path*`.)

- [ ] **Step 8: `.env.example`**

Añadir al final de `web/.env.example`:

```dotenv
# Origen del bucket de archivos para la CSP (img-src), p. ej. https://<bucket>.s3.eu-south-2.amazonaws.com. Vacío en local.
FILES_ORIGIN=
```

- [ ] **Step 9: Ejecutar las pruebas**

Run: `pnpm test src/lib/security src/proxy.test.ts src/lib/api`
Expected: PASS (las de `headers.test.ts` y `proxy.test.ts`, y las de `src/lib/api` siguen en verde).

- [ ] **Step 10: El build exige la URL de la API y `typecheck` no**

Run (desde `web/`, apartando un momento `.env.local`, que la define):

```bash
mv .env.local /tmp/gesfar-web-env.local.bak
NEXTAUTH_SECRET=x pnpm build; echo "exit=$?"
pnpm typecheck; echo "exit=$?"
NEXT_PUBLIC_API_URL=https://api.example.test/api NEXTAUTH_URL=http://localhost:3000 NEXTAUTH_SECRET=x pnpm build; echo "exit=$?"
mv /tmp/gesfar-web-env.local.bak .env.local
```

Expected: el primer build termina con `exit=1` y «Error: Falta NEXT_PUBLIC_API_URL: la web no se construye sin la URL de la API…»; `pnpm typecheck` con `exit=0` («✓ Types generated successfully»); el segundo build con `exit=0`, todas las rutas `ƒ (Dynamic)` y la línea `ƒ Proxy (Middleware)`. Comprobar que `.env.local` ha vuelto a su sitio.

- [ ] **Step 11: La CSP llega con el nonce en todos los scripts**

Run (desde `web/`, con el build del paso anterior):

```bash
(NEXTAUTH_URL=http://localhost:3999 NEXTAUTH_SECRET=x npx next start -p 3999 > /tmp/gesfar-next-start.log 2>&1 &)
for i in $(seq 1 15); do curl -s -o /dev/null http://localhost:3999/login && break; sleep 1; done
curl -s -D /tmp/gesfar-login.headers -o /tmp/gesfar-login.html http://localhost:3999/login
grep -i -E "content-security-policy|strict-transport-security" /tmp/gesfar-login.headers
echo "scripts: $(grep -o '<script[^>]*>' /tmp/gesfar-login.html | wc -l) con nonce: $(grep -o '<script[^>]*nonce=[^>]*>' /tmp/gesfar-login.html | wc -l)"
pkill -f "next start -p 3999"
```

Expected: `content-security-policy: default-src 'self'; script-src 'self' 'nonce-…' 'strict-dynamic' https://challenges.cloudflare.com; …; upgrade-insecure-requests`, `Strict-Transport-Security: max-age=31536000; includeSubDomains` y el mismo número de scripts que de scripts con nonce.

- [ ] **Step 12: Comprobaciones y commit**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test`
Expected: todo en verde.

```bash
cd .. && git add web/package.json web/pnpm-lock.yaml web/next.config.ts web/.env.example web/src/proxy.ts web/src/proxy.test.ts web/src/lib/security web/src/lib/api/url.ts web/src/lib/api/client.ts
git commit -m "$(cat <<'MSG'
feat(web): CSP con nonce, cabeceras de seguridad y NEXT_PUBLIC_API_URL obligatoria en el build

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 2: `two_factor` en la sesión, bloqueo hasta configurarla y `SessionGuard` en las páginas públicas

**Files:**
- Create: `web/src/lib/auth/twoFactor.ts`, `web/src/lib/auth/publicPaths.ts`
- Test: `web/src/lib/auth/twoFactor.test.ts`, `web/src/lib/auth/publicPaths.test.ts`
- Modify: `web/src/lib/api/types.ts` (`SessionData`), `web/src/test/fixtures.ts` (`makeAccount`), `web/src/lib/auth/session.ts`, `web/src/lib/auth/session.test.ts`, `web/src/lib/auth/SessionGuard.tsx` (entero), `web/src/lib/auth/SessionGuard.test.tsx`

**Interfaces:**
- Consumes: nada de otras tareas.
- Produces:
  - `type SessionTwoFactor = {enabled: boolean; required: boolean}` y `SessionData.two_factor: SessionTwoFactor` (`@/lib/api/types`); `makeAccount()` con `two_factor: {enabled: false, required: false}`;
  - `TWO_FACTOR_SETUP_PATH = '/configurar-verificacion'`, `CHALLENGE_PREFIX = 'TWO_FACTOR_CHALLENGE:'`, `needsTwoFactorSetup(account: Pick<SessionData, 'two_factor'>): boolean`, `homePath(account: Pick<SessionData, 'user'>): string`, `challengeFromError(error: string | null | undefined): string | null` (`@/lib/auth/twoFactor`);
  - `requireTwoFactorSetupSession(): Promise<AuthenticatedSession>` (`@/lib/auth/session`); `requireTenantSession`, `requirePlatformSession` y `redirectIfAuthenticated` llevan a `/configurar-verificacion` con la verificación pendiente;
  - `isPublicPath(pathname: string | null): boolean` (`@/lib/auth/publicPaths`).

La página `/configurar-verificacion` se crea en la tarea 5; hasta entonces la redirección da 404 en local (no se despliega nada entre tareas).

- [ ] **Step 1: Tipo de la sesión y fixture**

En `web/src/lib/api/types.ts`, sustituir:

```ts
export type SessionData = {
  user: { id: number; name: string; last_name: string | null; email: string; is_superadmin: boolean }
```

por:

```ts
/**
 * Verificación en dos pasos de la sesión (hito 7, contrato 7A-1). Con `required && !enabled` el token de la sesión es
 * de solo configuración: la API responde 403 `TWO_FACTOR_REQUIRED` a todo salvo `/auth/me`, `/auth/logout` y
 * `/me/two-factor*`.
 */
export type SessionTwoFactor = { enabled: boolean; required: boolean }

export type SessionData = {
  user: { id: number; name: string; last_name: string | null; email: string; is_superadmin: boolean }
  two_factor: SessionTwoFactor
```

En `web/src/test/fixtures.ts`, dentro de `makeAccount`, añadir tras la línea `user: { id: 1, name: 'Ana', … },`:

```ts
    two_factor: { enabled: false, required: false },
```

- [ ] **Step 2: Escribir las pruebas que fallan**

Crear `web/src/lib/auth/twoFactor.test.ts`:

```ts
import { makeAccount } from '@/test/fixtures'

import { challengeFromError, homePath, needsTwoFactorSetup } from './twoFactor'

describe('needsTwoFactorSetup', () => {
  it('solo si es obligatoria y no está activada', () => {
    expect(needsTwoFactorSetup(makeAccount({ two_factor: { required: true, enabled: false } }))).toBe(true)
    expect(needsTwoFactorSetup(makeAccount({ two_factor: { required: true, enabled: true } }))).toBe(false)
    expect(needsTwoFactorSetup(makeAccount({ two_factor: { required: false, enabled: false } }))).toBe(false)
  })

  it('una cookie anterior al hito 7 (sin two_factor) no rompe ni bloquea', () => {
    const legacy = { ...makeAccount(), two_factor: undefined } as unknown as ReturnType<typeof makeAccount>

    expect(needsTwoFactorSetup(legacy)).toBe(false)
  })
})

describe('homePath', () => {
  it('plataforma para el Super-administrador y el inicio para el resto', () => {
    expect(homePath(makeAccount())).toBe('/')
    expect(homePath(makeAccount({ user: { ...makeAccount().user, is_superadmin: true } }))).toBe('/platform')
  })
})

describe('challengeFromError', () => {
  it('extrae el reto del error de next-auth', () => {
    const challenge = 'a1'.repeat(32)

    expect(challengeFromError(`TWO_FACTOR_CHALLENGE:${challenge}`)).toBe(challenge)
  })

  it('cualquier otro error, vacío o con caracteres raros no es un reto', () => {
    expect(challengeFromError('INVALID_CREDENTIALS')).toBeNull()
    expect(challengeFromError(undefined)).toBeNull()
    expect(challengeFromError('TWO_FACTOR_CHALLENGE:')).toBeNull()
    expect(challengeFromError('TWO_FACTOR_CHALLENGE:abc/../x')).toBeNull()
  })
})
```

Crear `web/src/lib/auth/publicPaths.test.ts`:

```ts
import { isPublicPath } from './publicPaths'

describe('isPublicPath', () => {
  it('reconoce las páginas de (public)', () => {
    expect(isPublicPath('/registro')).toBe(true)
    expect(isPublicPath(`/invitacion-centro/${'a'.repeat(64)}`)).toBe(true)
    expect(isPublicPath('/legal/privacidad')).toBe(true)
  })

  it('no confunde rutas parecidas ni las de la aplicación', () => {
    expect(isPublicPath('/registros')).toBe(false)
    expect(isPublicPath('/perfil')).toBe(false)
    expect(isPublicPath('/')).toBe(false)
    expect(isPublicPath(null)).toBe(false)
  })
})
```

En `web/src/lib/auth/session.test.ts`, sustituir la línea `import { requireTenantPermission } from './session'` por:

```ts
import {
  redirectIfAuthenticated,
  requirePlatformSession,
  requireTenantPermission,
  requireTenantSession,
  requireTwoFactorSetupSession,
} from './session'
```

y añadir al final del archivo:

```ts
describe('verificación en dos pasos pendiente', () => {
  const pending = { required: true, enabled: false }
  const admin = (twoFactor = pending) =>
    makeAccount({ user: { ...makeAccount().user, is_superadmin: true }, tenant: null, two_factor: twoFactor })

  it('las páginas de cliente y de plataforma llevan a /configurar-verificacion', async () => {
    serverSession.mockResolvedValue({
      accessToken: 't',
      account: makeAccount({ two_factor: pending }),
      expires: 'x',
    } as never)
    await expect(requireTenantSession()).rejects.toThrow('REDIRECT:/configurar-verificacion')
    await expect(requireTenantPermission([])).rejects.toThrow('REDIRECT:/configurar-verificacion')
    await expect(redirectIfAuthenticated()).rejects.toThrow('REDIRECT:/configurar-verificacion')

    serverSession.mockResolvedValue({ accessToken: 't', account: admin(), expires: 'x' } as never)
    await expect(requirePlatformSession()).rejects.toThrow('REDIRECT:/configurar-verificacion')
  })

  it('/configurar-verificacion exige la verificación pendiente; si no, cada uno a su inicio', async () => {
    serverSession.mockResolvedValue({
      accessToken: 't',
      account: makeAccount({ two_factor: pending }),
      expires: 'x',
    } as never)
    await expect(requireTwoFactorSetupSession()).resolves.toMatchObject({ accessToken: 't' })

    const done = { required: true, enabled: true }
    serverSession.mockResolvedValue({
      accessToken: 't',
      account: makeAccount({ two_factor: done }),
      expires: 'x',
    } as never)
    await expect(requireTwoFactorSetupSession()).rejects.toThrow('REDIRECT:/')

    serverSession.mockResolvedValue({ accessToken: 't', account: admin(done), expires: 'x' } as never)
    await expect(requireTwoFactorSetupSession()).rejects.toThrow('REDIRECT:/platform')

    serverSession.mockResolvedValue(null as never)
    await expect(requireTwoFactorSetupSession()).rejects.toThrow('REDIRECT:/login')
  })

  it('activada u opcional no cambia nada', async () => {
    const account = makeAccount({ two_factor: { required: true, enabled: true } })
    serverSession.mockResolvedValue({ accessToken: 't', account, expires: 'x' } as never)

    await expect(requireTenantSession()).resolves.toMatchObject({ account })
  })
})
```

En `web/src/lib/auth/SessionGuard.test.tsx`, sustituir el bloque de mocks del principio:

```ts
const signOut = vi.fn()
const useSession = vi.fn()
vi.mock('next-auth/react', () => ({
  signOut: (...args: unknown[]) => signOut(...args),
  useSession: () => useSession(),
}))
```

por:

```ts
const signOut = vi.fn()
const useSession = vi.fn()
let pathname = '/'
vi.mock('next-auth/react', () => ({
  signOut: (...args: unknown[]) => signOut(...args),
  useSession: () => useSession(),
}))
vi.mock('next/navigation', () => ({ usePathname: () => pathname }))
```

añadir `pathname = '/'` como primera línea del `beforeEach` y, antes del `})` que cierra el `describe`, la prueba:

```tsx
  it('en las páginas públicas no expulsa al login con una sesión revocada', () => {
    useSession.mockReturnValue({ status: 'authenticated', data: { user: {}, expires: 'x' } })

    for (pathname of ['/registro', `/invitacion-centro/${'a'.repeat(64)}`, '/legal/privacidad'])
      render(<SessionGuard />)

    expect(signOut).not.toHaveBeenCalled()
  })
```

- [ ] **Step 3: Ejecutarlas y ver que fallan**

Run: `pnpm test src/lib/auth`
Expected: FAIL: «Failed to resolve import "./twoFactor"», «… "./publicPaths"», «requireTwoFactorSetupSession is not a function» y la de páginas públicas con `signOut` llamado 1 vez.

- [ ] **Step 4: Utilidades de la verificación y páginas públicas**

Crear `web/src/lib/auth/twoFactor.ts`:

```ts
import type { SessionData } from '@/lib/api/types'

/** Página a la que llevan los layouts mientras la verificación obligatoria no está configurada. */
export const TWO_FACTOR_SETUP_PATH = '/configurar-verificacion'

/**
 * `authorize` de next-auth solo puede devolver un texto de error: el reto del login en dos pasos viaja como
 * `TWO_FACTOR_CHALLENGE:<reto>` y el formulario lo recupera con `challengeFromError`.
 */
export const CHALLENGE_PREFIX = 'TWO_FACTOR_CHALLENGE:'

const CHALLENGE_PATTERN = /^[A-Za-z0-9]+$/

/**
 * La sesión tiene el token de solo configuración. `?.`: una cookie anterior al hito 7 no trae `two_factor` hasta que
 * el callback `jwt` la refresca (5 min).
 */
export function needsTwoFactorSetup(account: Pick<SessionData, 'two_factor'>): boolean {
  return account.two_factor?.required === true && account.two_factor.enabled !== true
}

export function homePath(account: Pick<SessionData, 'user'>): string {
  return account.user.is_superadmin ? '/platform' : '/'
}

export function challengeFromError(error: string | null | undefined): string | null {
  if (!error?.startsWith(CHALLENGE_PREFIX)) return null

  const challenge = error.slice(CHALLENGE_PREFIX.length)

  return CHALLENGE_PATTERN.test(challenge) ? challenge : null
}
```

Crear `web/src/lib/auth/publicPaths.ts`:

```ts
/** Páginas del grupo `(public)`: se abren sin sesión aunque el navegador tenga una revocada. */
const PUBLIC_PREFIXES = ['/registro', '/invitacion-centro', '/legal'] as const

export function isPublicPath(pathname: string | null): boolean {
  if (!pathname) return false

  return PUBLIC_PREFIXES.some(prefix => pathname === prefix || pathname.startsWith(`${prefix}/`))
}
```

- [ ] **Step 5: Bloqueo en `session.ts`**

En `web/src/lib/auth/session.ts`, añadir el import tras `import { hasAny } from './permissions'`:

```ts
import { homePath, needsTwoFactorSetup, TWO_FACTOR_SETUP_PATH } from './twoFactor'
```

y sustituir `requireTenantSession`, `requirePlatformSession` y `redirectIfAuthenticated` por:

```ts
/**
 * Con el token de solo configuración (verificación obligatoria sin activar) ninguna página de cliente ni de
 * plataforma se pinta: todas llevan a `/configurar-verificacion` (spec §4.6).
 */
export async function requireTenantSession(): Promise<AuthenticatedSession> {
  const session = await getSession()

  if (!session) redirect('/login')
  if (needsTwoFactorSetup(session.account)) redirect(TWO_FACTOR_SETUP_PATH)
  if (session.account.user.is_superadmin) redirect('/platform')

  return session
}

export async function requirePlatformSession(): Promise<AuthenticatedSession> {
  const session = await getSession()

  if (!session) redirect('/login')
  if (needsTwoFactorSetup(session.account)) redirect(TWO_FACTOR_SETUP_PATH)
  if (!session.account.user.is_superadmin) redirect('/')

  return session
}

/** `/configurar-verificacion`: solo con la verificación pendiente; si ya está, a su inicio. */
export async function requireTwoFactorSetupSession(): Promise<AuthenticatedSession> {
  const session = await getSession()

  if (!session) redirect('/login')
  if (!needsTwoFactorSetup(session.account)) redirect(homePath(session.account))

  return session
}

export async function redirectIfAuthenticated(): Promise<void> {
  const session = await getSession()

  if (session) redirect(needsTwoFactorSetup(session.account) ? TWO_FACTOR_SETUP_PATH : homePath(session.account))
}
```

(`requireTenantPermission` no cambia: ya pasa por `requireTenantSession`.)

- [ ] **Step 6: `SessionGuard` sin expulsar en `(public)`**

Sustituir `web/src/lib/auth/SessionGuard.tsx` entero por:

```tsx
'use client'

import { signOut, useSession } from 'next-auth/react'
import { usePathname } from 'next/navigation'
import { useEffect } from 'react'

import { handleUnauthorized } from '@/lib/api/unauthorized'

import { isPublicPath } from './publicPaths'

/**
 * Si /auth/me revoca la sesión (401 o 403 suspendida/desactivada), NextAuth sigue devolviendo una sesión
 * autenticada pero sin `account`: se cierra una sola vez y se vuelve al login en lugar de pintar la app rota. En las
 * páginas públicas (alta, invitación de centros, textos legales) no se expulsa a nadie: no usan la sesión.
 */
export function SessionGuard() {
  const { data, status } = useSession()
  const pathname = usePathname()
  const revoked = status === 'authenticated' && !data?.account
  const publicPage = isPublicPath(pathname)

  useEffect(() => {
    if (revoked && !publicPage) handleUnauthorized(() => signOut({ callbackUrl: '/login' }))
  }, [revoked, publicPage])

  return null
}
```

- [ ] **Step 7: Ejecutar las pruebas**

Run: `pnpm test src/lib/auth`
Expected: PASS.

- [ ] **Step 8: Comprobaciones y commit**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test`
Expected: todo en verde (`makeAccount` ya trae `two_factor`, así que ninguna prueba existente cambia).

```bash
cd .. && git add web/src/lib/api/types.ts web/src/test/fixtures.ts web/src/lib/auth
git commit -m "$(cat <<'MSG'
feat(web): two_factor en la sesión, bloqueo hasta configurarla y SessionGuard sin expulsar en páginas públicas

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 3: next-auth: login en dos pasos y cambio de token al confirmar

**Files:**
- Modify: `web/src/lib/auth/options.ts` (entero), `web/src/lib/auth/options.test.ts` (entero), `web/src/lib/auth/loginErrors.ts`, `web/src/lib/auth/loginErrors.test.ts`, `web/src/i18n/es.ts` (`auth.errors`)

**Interfaces:**
- Consumes: `CHALLENGE_PREFIX` (`@/lib/auth/twoFactor`, tarea 2), `API_URL` (`@/lib/api/url`, tarea 1), `makeAccount` con `two_factor` (tarea 2).
- Produces:
  - proveedor `credentials` (`signIn('credentials', {email, password, redirect: false})`): sin verificación, sesión; con ella, `result.error = 'TWO_FACTOR_CHALLENGE:<reto>'`;
  - proveedor `two-factor` (`signIn('two-factor', {challenge, code} | {challenge, recovery_code}, redirect: false)`); errores `INVALID_TWO_FACTOR_CODE`, `INVALID_RECOVERY_CODE`, `TWO_FACTOR_CHALLENGE_EXPIRED`, `TOO_MANY_REQUESTS`, `USER_DISABLED`, `TENANT_SUSPENDED`, `NETWORK_ERROR`;
  - `twoFactorErrorCode({status, body}): string` (exportada para pruebas);
  - callback `jwt`: `useSession().update({accessToken})` cambia al token nuevo si `/auth/me` lo acepta y es del mismo usuario;
  - `loginErrorMessage()` traduce los tres códigos nuevos; `es.auth.errors.{invalidCode, invalidRecoveryCode, challengeExpired}`.

- [ ] **Step 1: Textos**

En `web/src/i18n/es.ts`, en `auth.errors`, añadir tras `generic: 'No se ha podido iniciar sesión. Inténtalo de nuevo.',`:

```ts
      invalidCode: 'El código no es correcto.',
      invalidRecoveryCode: 'El código de recuperación no es correcto o ya se ha usado.',
      challengeExpired: 'La verificación ha caducado. Vuelve a iniciar sesión.',
```

- [ ] **Step 2: Escribir las pruebas que fallan**

Sustituir `web/src/lib/auth/options.test.ts` entero por (conserva las pruebas existentes del callback `jwt` y de las cookies y añade las del cambio de token y de `authorize`):

```ts
import type { JWT } from 'next-auth/jwt'

import type { SessionData } from '@/lib/api/types'

import { makeAccount } from '@/test/fixtures'

import { authOptions } from './options'
import type * as refreshModule from './refreshAccount'
import { REFRESH_INTERVAL_MS, RETRY_AFTER_ERROR_MS, refreshAccount, type RefreshResult } from './refreshAccount'

vi.mock('./refreshAccount', async importOriginal => ({
  ...(await importOriginal<typeof refreshModule>()),
  refreshAccount: vi.fn(),
}))

const refresh = vi.mocked(refreshAccount)
const NOW = new Date('2026-10-10T10:00:00Z').getTime()
const oldAccount = { user: { id: 1 }, billing: { status: 'trialing' } } as unknown as SessionData
const newAccount = { user: { id: 1 }, billing: { status: 'active' } } as unknown as SessionData

type JwtParams = { token: JWT; user?: unknown; trigger?: 'signIn' | 'signUp' | 'update'; session?: unknown }

function jwt({ token, user, trigger, session }: JwtParams): Promise<JWT> {
  const callback = authOptions.callbacks!.jwt! as unknown as (params: JwtParams) => Promise<JWT>

  return callback({ token, user, trigger, session })
}

const session = (refreshedAt: number): JWT => ({ accessToken: 'tok', account: oldAccount, refreshedAt })

describe('authOptions.callbacks.jwt', () => {
  beforeEach(() => {
    vi.useFakeTimers({ now: NOW })
    refresh.mockReset()
  })
  afterEach(() => vi.useRealTimers())

  it('al iniciar sesión guarda token, cuenta y refreshedAt sin llamar a /auth/me', async () => {
    const token = await jwt({ token: {}, user: { accessToken: 'tok', account: oldAccount }, trigger: 'signIn' })

    expect(token).toMatchObject({ accessToken: 'tok', account: oldAccount, refreshedAt: NOW })
    expect(refresh).not.toHaveBeenCalled()
  })

  it('no refresca antes de 5 minutos', async () => {
    const token = await jwt({ token: session(NOW - REFRESH_INTERVAL_MS + 1) })

    expect(refresh).not.toHaveBeenCalled()
    expect(token.account).toBe(oldAccount)
  })

  it('refresca a los 5 minutos', async () => {
    refresh.mockResolvedValue({ status: 'ok', account: newAccount })

    const token = await jwt({ token: session(NOW - REFRESH_INTERVAL_MS) })

    expect(refresh).toHaveBeenCalledWith('tok')
    expect(token).toMatchObject({ account: newAccount, refreshedAt: NOW })
  })

  it('update() fuerza el refresco aunque no hayan pasado 5 minutos', async () => {
    refresh.mockResolvedValue({ status: 'ok', account: newAccount })

    const token = await jwt({ token: session(NOW - 1000), trigger: 'update' })

    expect(refresh).toHaveBeenCalledTimes(1)
    expect(token.account).toBe(newAccount)
  })

  it('si la sesión está revocada (401 o 403 suspendida/desactivada) vacía el token', async () => {
    refresh.mockResolvedValue({ status: 'revoked' } satisfies RefreshResult)

    const token = await jwt({ token: session(NOW - REFRESH_INTERVAL_MS) })

    expect(token.accessToken).toBeUndefined()
    expect(token.account).toBeUndefined()
  })

  it('ante un fallo transitorio conserva la cuenta y reintenta en un minuto, no en cada render', async () => {
    refresh.mockResolvedValue({ status: 'error' })

    const token = await jwt({ token: session(NOW - REFRESH_INTERVAL_MS) })

    expect(token).toMatchObject({ accessToken: 'tok', account: oldAccount })
    expect(token.refreshedAt).toBe(NOW - REFRESH_INTERVAL_MS + RETRY_AFTER_ERROR_MS)

    await jwt({ token })
    expect(refresh).toHaveBeenCalledTimes(1)

    vi.setSystemTime(NOW + RETRY_AFTER_ERROR_MS)
    await jwt({ token })
    expect(refresh).toHaveBeenCalledTimes(2)
  })
})

describe('authOptions.callbacks.jwt: token nuevo al confirmar la verificación', () => {
  const confirmed = { ...newAccount, two_factor: { enabled: true, required: true } } as SessionData

  beforeEach(() => refresh.mockReset())

  it('update({accessToken}) cambia al token completo si /auth/me lo acepta y es del mismo usuario', async () => {
    refresh.mockResolvedValue({ status: 'ok', account: confirmed })

    const token = await jwt({ token: session(NOW), trigger: 'update', session: { accessToken: 'full' } })

    expect(refresh).toHaveBeenCalledWith('full')
    expect(token).toMatchObject({ accessToken: 'full', account: confirmed })
  })

  it('no acepta un token que /auth/me rechaza ni uno de otro usuario', async () => {
    refresh.mockResolvedValue({ status: 'revoked' })
    expect(await jwt({ token: session(NOW), trigger: 'update', session: { accessToken: 'bad' } })).toMatchObject({
      accessToken: 'tok',
      account: oldAccount,
    })

    refresh.mockResolvedValue({ status: 'ok', account: { ...confirmed, user: { id: 2 } } as SessionData })
    expect(await jwt({ token: session(NOW), trigger: 'update', session: { accessToken: 'other' } })).toMatchObject({
      accessToken: 'tok',
      account: oldAccount,
    })
  })

  it('sin accessToken en los datos, update() refresca como siempre', async () => {
    refresh.mockResolvedValue({ status: 'ok', account: newAccount })

    const token = await jwt({ token: session(NOW), trigger: 'update', session: { other: true } })

    expect(refresh).toHaveBeenCalledWith('tok')
    expect(token.account).toBe(newAccount)
  })
})

type Authorize = (credentials: Record<string, string> | undefined, req: unknown) => Promise<unknown>

function authorize(id: string): (credentials: Record<string, string>) => Promise<unknown> {
  const provider = authOptions.providers
    .map(entry => entry as unknown as { options: { id: string; authorize: Authorize } })
    .find(entry => entry.options.id === id)

  if (!provider) throw new Error(`Sin proveedor ${id}`)

  return credentials => provider.options.authorize(credentials, {})
}

describe('authorize (login en dos pasos)', () => {
  const fetchMock = vi.fn()
  const reply = (status: number, body: unknown) =>
    fetchMock.mockResolvedValueOnce(new Response(JSON.stringify(body), { status }))
  const sessionBody = { data: { token: '15|abc', ...makeAccount({ two_factor: { enabled: true, required: true } }) } }
  const sentBody = () =>
    JSON.parse(String((fetchMock.mock.calls[0]?.[1] as RequestInit).body)) as Record<string, unknown>
  const sentUrl = () => String(fetchMock.mock.calls[0]?.[0])

  beforeEach(() => {
    fetchMock.mockReset()
    vi.stubGlobal('fetch', fetchMock)
  })
  afterEach(() => vi.unstubAllGlobals())

  it('sin verificación, el login devuelve la sesión con su token', async () => {
    reply(200, sessionBody)

    const user = await authorize('credentials')({ email: 'ana@farmacia.com', password: 'secreta1' })

    expect(sentUrl()).toMatch(/\/auth\/login$/)
    expect(sentBody()).toEqual({ email: 'ana@farmacia.com', password: 'secreta1', device_name: 'web' })
    expect(user).toMatchObject({ id: '1', accessToken: '15|abc', account: { two_factor: { enabled: true } } })
  })

  it('con la verificación activada devuelve el reto como error', async () => {
    const challenge = 'x'.repeat(64)
    reply(200, { data: { two_factor: true, challenge } })

    await expect(authorize('credentials')({ email: 'a@b.es', password: 'p' })).rejects.toThrow(
      `TWO_FACTOR_CHALLENGE:${challenge}`
    )
  })

  it('los errores del login siguen llegando por su código', async () => {
    reply(401, { message: 'x', code: 'INVALID_CREDENTIALS' })

    await expect(authorize('credentials')({ email: 'a@b.es', password: 'p' })).rejects.toThrow('INVALID_CREDENTIALS')
  })

  it('el segundo paso envía el reto con el código o con el código de recuperación', async () => {
    reply(200, sessionBody)
    await expect(authorize('two-factor')({ challenge: 'r', code: '123456' })).resolves.toMatchObject({
      accessToken: '15|abc',
    })
    expect(sentUrl()).toMatch(/\/auth\/two-factor$/)
    expect(sentBody()).toEqual({ challenge: 'r', code: '123456' })

    fetchMock.mockReset()
    reply(200, sessionBody)
    await authorize('two-factor')({ challenge: 'r', code: '', recovery_code: 'K7MX-Q2RT9P' })
    expect(sentBody()).toEqual({ challenge: 'r', recovery_code: 'K7MX-Q2RT9P' })
  })

  it('traduce los errores del segundo paso', async () => {
    const run = () => authorize('two-factor')({ challenge: 'r', code: '000000' })

    reply(422, { code: 'VALIDATION_FAILED', errors: { code: ['El código no es correcto.'] } })
    await expect(run()).rejects.toThrow('INVALID_TWO_FACTOR_CODE')
    reply(422, { code: 'VALIDATION_FAILED', errors: { recovery_code: ['No es correcto.'] } })
    await expect(run()).rejects.toThrow('INVALID_RECOVERY_CODE')
    reply(401, { code: 'TWO_FACTOR_CHALLENGE_EXPIRED' })
    await expect(run()).rejects.toThrow('TWO_FACTOR_CHALLENGE_EXPIRED')
    reply(422, { code: 'VALIDATION_FAILED', errors: { challenge: ['Obligatorio.'] } })
    await expect(run()).rejects.toThrow('TWO_FACTOR_CHALLENGE_EXPIRED')
    reply(429, { code: 'TOO_MANY_REQUESTS' })
    await expect(run()).rejects.toThrow('TOO_MANY_REQUESTS')
    fetchMock.mockRejectedValueOnce(new TypeError('fetch failed'))
    await expect(run()).rejects.toThrow('NETWORK_ERROR')
  })
})

describe('authOptions.cookies', () => {
  it('usa nombres propios (gesfar.*) para no chocar con otra app de next-auth en otro puerto de localhost', () => {
    expect(authOptions.cookies?.sessionToken?.name).toMatch(/^(__Secure-)?gesfar\.session-token$/)
    expect(authOptions.cookies?.callbackUrl?.name).toMatch(/^(__Secure-)?gesfar\.callback-url$/)
    expect(authOptions.cookies?.csrfToken?.name).toMatch(/^(__Host-)?gesfar\.csrf-token$/)
    expect(authOptions.useSecureCookies).toBe(authOptions.cookies?.sessionToken?.options.secure)
  })
})
```

En `web/src/lib/auth/loginErrors.test.ts`, añadir a la tabla de `it.each`, tras `['NETWORK_ERROR', es.errors.network],`:

```ts
    ['INVALID_TWO_FACTOR_CODE', es.auth.errors.invalidCode],
    ['INVALID_RECOVERY_CODE', es.auth.errors.invalidRecoveryCode],
    ['TWO_FACTOR_CHALLENGE_EXPIRED', es.auth.errors.challengeExpired],
```

- [ ] **Step 3: Ejecutarlas y ver que fallan**

Run: `pnpm test src/lib/auth/options.test.ts src/lib/auth/loginErrors.test.ts`
Expected: FAIL: «Sin proveedor two-factor», el reto no llega como error, el token no cambia con `update({accessToken})` y los tres códigos nuevos dan el mensaje genérico.

- [ ] **Step 4: Implementar los proveedores y el cambio de token**

Sustituir `web/src/lib/auth/options.ts` entero por:

```ts
import type { NextAuthOptions, User } from 'next-auth'
import CredentialsProvider from 'next-auth/providers/credentials'

import type { SessionData } from '@/lib/api/types'
import { API_URL } from '@/lib/api/url'

import { authCookies, secureCookies } from './cookies'
import { needsRefresh, REFRESH_INTERVAL_MS, refreshAccount, RETRY_AFTER_ERROR_MS } from './refreshAccount'
import { CHALLENGE_PREFIX } from './twoFactor'

type SessionBody = { data: SessionData & { token: string } }
type ApiResult = { ok: boolean; status: number; body: unknown }

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null
}

function errorCode(body: unknown): string {
  return isRecord(body) && typeof body.code === 'string' ? body.code : 'UNKNOWN'
}

async function postJson(path: string, payload: Record<string, unknown>): Promise<ApiResult> {
  let response: Response

  try {
    response = await fetch(`${API_URL}${path}`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify(payload),
    })
  } catch {
    throw new Error('NETWORK_ERROR')
  }

  return { ok: response.ok, status: response.status, body: await response.json().catch(() => null) }
}

/** `{data: {two_factor: true, challenge}}`: la contraseña es correcta y falta el código (contrato 7A-1). */
function challengeOf(body: unknown): string | null {
  if (!isRecord(body) || !isRecord(body.data)) return null

  const { two_factor: twoFactor, challenge } = body.data

  return twoFactor === true && typeof challenge === 'string' ? challenge : null
}

function toUser(body: unknown): User {
  const { token, ...account } = (body as SessionBody).data

  return {
    id: String(account.user.id),
    email: account.user.email,
    name: account.user.name,
    accessToken: token,
    account,
  }
}

/**
 * Error de `POST /auth/two-factor` → código para `loginErrorMessage`. El 422 trae el campo que falló (`code` o
 * `recovery_code`); un 422 sobre `challenge` es un reto que ya no sirve, como el 401.
 */
export function twoFactorErrorCode({ status, body }: Pick<ApiResult, 'status' | 'body'>): string {
  const fields = isRecord(body) && isRecord(body.errors) ? body.errors : {}

  if (status === 422 && 'challenge' in fields) return 'TWO_FACTOR_CHALLENGE_EXPIRED'
  if (status === 422 && 'recovery_code' in fields) return 'INVALID_RECOVERY_CODE'
  if (status === 422) return 'INVALID_TWO_FACTOR_CODE'

  return errorCode(body)
}

/** `update({accessToken})`: al confirmar con el token de solo configuración la API lo sustituye por uno completo. */
function swappedToken(data: unknown): string | null {
  return isRecord(data) && typeof data.accessToken === 'string' && data.accessToken !== '' ? data.accessToken : null
}

const SECURE_COOKIES = secureCookies()

export const authOptions: NextAuthOptions = {
  session: { strategy: 'jwt', maxAge: 60 * 60 * 8 },
  useSecureCookies: SECURE_COOKIES,
  cookies: authCookies(SECURE_COOKIES),
  pages: { signIn: '/login' },
  providers: [
    CredentialsProvider({
      id: 'credentials',
      name: 'Gesfar',
      credentials: { email: { type: 'email' }, password: { type: 'password' } },
      async authorize(credentials) {
        const result = await postJson('/auth/login', {
          email: credentials?.email,
          password: credentials?.password,
          device_name: 'web',
        })

        if (!result.ok) throw new Error(errorCode(result.body))

        // Con la verificación activada no hay sesión todavía: el formulario pide el código con el reto.
        const challenge = challengeOf(result.body)
        if (challenge) throw new Error(`${CHALLENGE_PREFIX}${challenge}`)

        return toUser(result.body)
      },
    }),
    CredentialsProvider({
      id: 'two-factor',
      name: 'Gesfar (verificación en dos pasos)',
      credentials: { challenge: { type: 'text' }, code: { type: 'text' }, recovery_code: { type: 'text' } },
      async authorize(credentials) {
        const payload = credentials?.recovery_code
          ? { challenge: credentials.challenge, recovery_code: credentials.recovery_code }
          : { challenge: credentials?.challenge, code: credentials?.code }
        const result = await postJson('/auth/two-factor', payload)

        if (!result.ok) throw new Error(twoFactorErrorCode(result))

        return toUser(result.body)
      },
    }),
  ],
  callbacks: {
    async jwt({ token, user, trigger, session }) {
      if (user) {
        token.accessToken = user.accessToken
        token.account = user.account
        token.refreshedAt = Date.now()

        return token
      }

      const swapped = trigger === 'update' ? swappedToken(session) : null

      if (swapped) {
        const result = await refreshAccount(swapped)

        // Solo un token válido del mismo usuario: desde el navegador no se puede colar otra sesión.
        if (result.status === 'ok' && result.account.user.id === token.account?.user.id) {
          token.accessToken = swapped
          token.account = result.account
          token.refreshedAt = Date.now()
        }

        return token
      }

      if (token.accessToken && (trigger === 'update' || needsRefresh(token.refreshedAt, Date.now()))) {
        const result = await refreshAccount(token.accessToken)

        if (result.status === 'ok') {
          token.account = result.account
          token.refreshedAt = Date.now()
        } else if (result.status === 'revoked') {
          // 401 (token revocado o caducado) o 403 TENANT_SUSPENDED/USER_DISABLED: la sesión deja de ser válida.
          delete token.account
          delete token.accessToken
        } else {
          // Fallo transitorio (API caída, timeout): se conserva la cuenta y se reintenta en un minuto.
          token.refreshedAt = Date.now() - REFRESH_INTERVAL_MS + RETRY_AFTER_ERROR_MS
        }
      }

      return token
    },
    async session({ session, token }) {
      if (token.accessToken && token.account) {
        session.accessToken = token.accessToken
        session.account = token.account
      }

      return session
    },
  },
  events: {
    async signOut({ token }) {
      if (!token.accessToken) return

      await fetch(`${API_URL}/auth/logout`, {
        method: 'POST',
        headers: { Authorization: `Bearer ${token.accessToken}`, Accept: 'application/json' },
      }).catch(() => undefined)
    },
  },
}
```

En `web/src/lib/auth/loginErrors.ts`, añadir tras el `case 'TOO_MANY_REQUESTS':` (y su `return`):

```ts
    case 'INVALID_TWO_FACTOR_CODE':
      return es.auth.errors.invalidCode
    case 'INVALID_RECOVERY_CODE':
      return es.auth.errors.invalidRecoveryCode
    case 'TWO_FACTOR_CHALLENGE_EXPIRED':
      return es.auth.errors.challengeExpired
```

- [ ] **Step 5: Ejecutar las pruebas**

Run: `pnpm test src/lib/auth`
Expected: PASS.

- [ ] **Step 6: Comprobaciones y commit**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test`
Expected: todo en verde.

```bash
cd .. && git add web/src/lib/auth web/src/i18n/es.ts
git commit -m "$(cat <<'MSG'
feat(web): login en dos pasos en next-auth y cambio al token completo al confirmar la verificación

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 4: Formulario de acceso en dos pasos

**Files:**
- Create: `web/src/features/auth/TwoFactorChallengeForm.tsx`
- Test: `web/src/features/auth/LoginForm.test.tsx`
- Modify: `web/src/features/auth/LoginForm.tsx` (entero), `web/src/features/auth/schemas.ts`, `web/src/i18n/es.ts` (`auth.twoFactor`)

**Interfaces:**
- Consumes: proveedores `credentials` y `two-factor` (tarea 3), `challengeFromError` (tarea 2), `loginErrorMessage` (tarea 3).
- Produces:
  - `totpCode` y `recoveryCode` (refinamientos de `z.string()`), `totpCodeSchema`, `recoveryCodeSchema` (`z.object({code})`), `type TwoFactorCodeInput = {code: string}` (`@/features/auth/schemas`; la tarea 5 reutiliza `totpCodeSchema`);
  - `TwoFactorChallengeForm({challenge, onSuccess, onRestart: (message: string | null) => void})`;
  - `es.auth.twoFactor.{appIntro, recoveryIntro, codeLabel, recoveryLabel, submit, useRecovery, useApp, back, codeFormat, recoveryFormat}`.

- [ ] **Step 1: Textos y esquemas**

En `web/src/i18n/es.ts`, dentro de `auth`, añadir antes de `forgot: {`:

```ts
    twoFactor: {
      appIntro: 'Escribe el código de 6 cifras que muestra tu app de autenticación.',
      recoveryIntro: 'Escribe uno de tus códigos de recuperación. Cada uno sirve una sola vez.',
      codeLabel: 'Código de verificación',
      recoveryLabel: 'Código de recuperación',
      submit: 'Verificar',
      useRecovery: 'Usar un código de recuperación',
      useApp: 'Usar el código de la app',
      back: 'Volver al acceso',
      codeFormat: 'Escribe los 6 números que muestra tu app.',
      recoveryFormat: 'Los códigos de recuperación tienen 10 letras o números.',
    },
```

En `web/src/features/auth/schemas.ts`, añadir antes de `export const forgotSchema`:

```ts
/** Código de la app (6 cifras; la API admite espacios). Lo usan el login y la configuración de la verificación. */
export const totpCode = z
  .string()
  .refine(value => /^\d{6}$/.test(value.replace(/\s/g, '')), es.auth.twoFactor.codeFormat)

/** Código de recuperación: 10 letras o números; la API admite minúsculas, espacios y guiones. */
export const recoveryCode = z
  .string()
  .refine(value => /^[A-Za-z0-9]{10}$/.test(value.replace(/[\s-]/g, '')), es.auth.twoFactor.recoveryFormat)

export const totpCodeSchema = z.object({ code: totpCode })
export const recoveryCodeSchema = z.object({ code: recoveryCode })
export type TwoFactorCodeInput = z.infer<typeof totpCodeSchema>
```

- [ ] **Step 2: Escribir las pruebas que fallan**

Crear `web/src/features/auth/LoginForm.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'

import { LoginForm } from './LoginForm'

const signIn = vi.fn()
const replace = vi.fn()
const refresh = vi.fn()

vi.mock('next-auth/react', () => ({ signIn: (...args: unknown[]) => signIn(...args) }))
vi.mock('next/navigation', () => ({ useRouter: () => ({ replace, refresh }) }))

const t = es.auth.twoFactor
const CHALLENGE = 'c'.repeat(64)

async function submitCredentials() {
  await userEvent.type(screen.getByLabelText(es.auth.login.email), 'ana@farmacia.com')
  await userEvent.type(screen.getByLabelText(es.auth.login.password), 'secreta1')
  await userEvent.click(screen.getByRole('button', { name: es.auth.login.submit }))
}

async function reachCodeStep() {
  signIn.mockResolvedValueOnce({ ok: false, error: `TWO_FACTOR_CHALLENGE:${CHALLENGE}` })
  render(<LoginForm callbackUrl="/albaranes" />)
  await submitCredentials()

  return screen.findByLabelText(t.codeLabel)
}

describe('LoginForm', () => {
  beforeEach(() => vi.clearAllMocks())

  it('sin verificación entra directamente y vuelve a la página de origen', async () => {
    signIn.mockResolvedValueOnce({ ok: true, error: null })
    render(<LoginForm callbackUrl="/albaranes" />)

    await submitCredentials()

    expect(signIn).toHaveBeenCalledWith('credentials', {
      email: 'ana@farmacia.com',
      password: 'secreta1',
      redirect: false,
    })
    expect(replace).toHaveBeenCalledWith('/albaranes')
    expect(refresh).toHaveBeenCalled()
  })

  it('las credenciales incorrectas siguen en el primer paso con su aviso', async () => {
    signIn.mockResolvedValueOnce({ ok: false, error: 'INVALID_CREDENTIALS' })
    render(<LoginForm />)

    await submitCredentials()

    expect(await screen.findByText(es.auth.errors.invalidCredentials)).toBeInTheDocument()
    expect(screen.queryByLabelText(t.codeLabel)).not.toBeInTheDocument()
  })

  it('con verificación pide el código y completa el acceso con el reto', async () => {
    const field = await reachCodeStep()
    expect(replace).not.toHaveBeenCalled()
    expect(field).toHaveFocus()
    expect(field).toHaveAttribute('autocomplete', 'one-time-code')

    signIn.mockResolvedValueOnce({ ok: true, error: null })
    await userEvent.type(field, '123 456')
    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(signIn).toHaveBeenLastCalledWith('two-factor', { challenge: CHALLENGE, code: '123 456', redirect: false })
    expect(replace).toHaveBeenCalledWith('/albaranes')
  })

  it('valida el formato antes de llamar y pinta el código incorrecto en el campo', async () => {
    const field = await reachCodeStep()

    await userEvent.type(field, '12345')
    await userEvent.click(screen.getByRole('button', { name: t.submit }))
    expect(await screen.findByText(t.codeFormat)).toBeInTheDocument()
    expect(signIn).toHaveBeenCalledTimes(1)

    signIn.mockResolvedValueOnce({ ok: false, error: 'INVALID_TWO_FACTOR_CODE' })
    await userEvent.type(field, '6')
    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(await screen.findByText(es.auth.errors.invalidCode)).toBeInTheDocument()
    expect(field).toHaveAttribute('aria-invalid', 'true')
    expect(replace).not.toHaveBeenCalled()
  })

  it('admite un código de recuperación y vuelve al código de la app', async () => {
    await reachCodeStep()

    await userEvent.click(screen.getByRole('button', { name: t.useRecovery }))
    signIn.mockResolvedValueOnce({ ok: true, error: null })
    await userEvent.type(screen.getByLabelText(t.recoveryLabel), 'k7mx-q2rt9p')
    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(signIn).toHaveBeenLastCalledWith('two-factor', {
      challenge: CHALLENGE,
      recovery_code: 'k7mx-q2rt9p',
      redirect: false,
    })

    await userEvent.click(screen.getByRole('button', { name: t.useApp }))
    expect(screen.getByLabelText(t.codeLabel)).toHaveValue('')
  })

  it('un código de recuperación usado se pinta en su campo', async () => {
    await reachCodeStep()
    await userEvent.click(screen.getByRole('button', { name: t.useRecovery }))

    signIn.mockResolvedValueOnce({ ok: false, error: 'INVALID_RECOVERY_CODE' })
    await userEvent.type(screen.getByLabelText(t.recoveryLabel), 'K7MXQ2RT9P')
    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(await screen.findByText(es.auth.errors.invalidRecoveryCode)).toBeInTheDocument()
  })

  it('un reto caducado vuelve al email y la contraseña con el aviso', async () => {
    const field = await reachCodeStep()

    signIn.mockResolvedValueOnce({ ok: false, error: 'TWO_FACTOR_CHALLENGE_EXPIRED' })
    await userEvent.type(field, '123456')
    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(await screen.findByText(es.auth.errors.challengeExpired)).toBeInTheDocument()
    expect(screen.getByLabelText(es.auth.login.password)).toBeInTheDocument()
    expect(screen.queryByLabelText(t.codeLabel)).not.toBeInTheDocument()
  })

  it('demasiados intentos se avisan sin salir del paso; «Volver al acceso» regresa sin aviso', async () => {
    const field = await reachCodeStep()

    signIn.mockResolvedValueOnce({ ok: false, error: 'TOO_MANY_REQUESTS' })
    await userEvent.type(field, '123456')
    await userEvent.click(screen.getByRole('button', { name: t.submit }))
    expect(await screen.findByText(es.auth.errors.tooManyRequests)).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.back }))
    expect(screen.getByLabelText(es.auth.login.password)).toBeInTheDocument()
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
  })
})
```

- [ ] **Step 3: Ejecutarlas y ver que fallan**

Run: `pnpm test src/features/auth/LoginForm.test.tsx`
Expected: FAIL: la prueba sin verificación pasa, pero las del código no encuentran «Código de verificación» (el formulario actual muestra «No se ha podido iniciar sesión…»).

- [ ] **Step 4: Segundo paso**

Crear `web/src/features/auth/TwoFactorChallengeForm.tsx`:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Alert, Button, Stack, TextField, Typography } from '@mui/material'
import { signIn } from 'next-auth/react'
import { useState } from 'react'
import { useForm } from 'react-hook-form'

import { es } from '@/i18n/es'
import { loginErrorMessage } from '@/lib/auth/loginErrors'

import { recoveryCodeSchema, totpCodeSchema, type TwoFactorCodeInput } from './schemas'

const t = es.auth.twoFactor

type Mode = 'app' | 'recovery'

type Props = {
  challenge: string
  onSuccess: () => void
  /** Vuelve al formulario de email y contraseña, con un aviso (reto caducado) o sin él («Volver al acceso»). */
  onRestart: (message: string | null) => void
}

/** Segundo paso del login (contrato 7A-1): código de la app o de recuperación contra `POST /auth/two-factor`. */
export function TwoFactorChallengeForm({ challenge, onSuccess, onRestart }: Props) {
  const [mode, setMode] = useState<Mode>('app')

  // Un formulario por modo (`key`): cada uno con su esquema y sin arrastrar lo escrito en el otro.
  return (
    <ChallengeCodeForm
      key={mode}
      mode={mode}
      challenge={challenge}
      onSuccess={onSuccess}
      onRestart={onRestart}
      onSwitch={setMode}
    />
  )
}

function ChallengeCodeForm({
  mode,
  challenge,
  onSuccess,
  onRestart,
  onSwitch,
}: Props & { mode: Mode; onSwitch: (mode: Mode) => void }) {
  const [error, setError] = useState<string | null>(null)
  const recovery = mode === 'recovery'
  const form = useForm<TwoFactorCodeInput>({
    resolver: zodResolver(recovery ? recoveryCodeSchema : totpCodeSchema),
    defaultValues: { code: '' },
  })

  const onSubmit = form.handleSubmit(async ({ code }) => {
    setError(null)
    const result = await signIn('two-factor', {
      challenge,
      ...(recovery ? { recovery_code: code } : { code }),
      redirect: false,
    })

    if (result && !result.error) {
      onSuccess()

      return
    }

    const failure = result?.error

    if (failure === 'TWO_FACTOR_CHALLENGE_EXPIRED') onRestart(loginErrorMessage(failure))
    else if (failure === 'INVALID_TWO_FACTOR_CODE' || failure === 'INVALID_RECOVERY_CODE')
      form.setError('code', { type: 'server', message: loginErrorMessage(failure) })
    else setError(loginErrorMessage(failure))
  })

  return (
    <Stack component="form" spacing={2} onSubmit={onSubmit} noValidate>
      {error && <Alert severity="error">{error}</Alert>}
      <Typography color="text.secondary">{recovery ? t.recoveryIntro : t.appIntro}</Typography>
      <TextField
        label={recovery ? t.recoveryLabel : t.codeLabel}
        autoComplete={recovery ? 'off' : 'one-time-code'}
        autoFocus
        slotProps={{
          htmlInput: recovery ? { autoCapitalize: 'characters', spellCheck: false } : { inputMode: 'numeric' },
        }}
        {...form.register('code')}
        error={!!form.formState.errors.code}
        helperText={form.formState.errors.code?.message}
      />
      <Button type="submit" variant="contained" size="large" disabled={form.formState.isSubmitting}>
        {t.submit}
      </Button>
      <Button onClick={() => onSwitch(recovery ? 'app' : 'recovery')}>{recovery ? t.useApp : t.useRecovery}</Button>
      <Button onClick={() => onRestart(null)} color="inherit">
        {t.back}
      </Button>
    </Stack>
  )
}
```

Sustituir `web/src/features/auth/LoginForm.tsx` entero por:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Alert, Button, Link as MuiLink, Stack, TextField } from '@mui/material'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { signIn } from 'next-auth/react'
import { useState } from 'react'
import { useForm } from 'react-hook-form'

import { es } from '@/i18n/es'
import { loginErrorMessage } from '@/lib/auth/loginErrors'
import { safeCallbackUrl } from '@/lib/auth/safeCallbackUrl'
import { challengeFromError } from '@/lib/auth/twoFactor'

import { loginSchema, type LoginInput } from './schemas'
import { TwoFactorChallengeForm } from './TwoFactorChallengeForm'

export function LoginForm({ callbackUrl }: { callbackUrl?: string }) {
  const router = useRouter()
  const [challenge, setChallenge] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)

  const finish = () => {
    // El layout de destino redirige a /platform si es super-administrador y a /configurar-verificacion si la
    // verificación es obligatoria y aún no está activada.
    router.replace(safeCallbackUrl(callbackUrl))
    router.refresh()
  }

  if (challenge) {
    return (
      <TwoFactorChallengeForm
        challenge={challenge}
        onSuccess={finish}
        onRestart={message => {
          setChallenge(null)
          setError(message)
        }}
      />
    )
  }

  return <CredentialsForm error={error} onError={setError} onChallenge={setChallenge} onSuccess={finish} />
}

type CredentialsProps = {
  error: string | null
  onError: (message: string | null) => void
  onChallenge: (challenge: string) => void
  onSuccess: () => void
}

function CredentialsForm({ error, onError, onChallenge, onSuccess }: CredentialsProps) {
  const { register, handleSubmit, formState } = useForm<LoginInput>({
    resolver: zodResolver(loginSchema),
    defaultValues: { email: '', password: '' },
  })

  const onSubmit = handleSubmit(async values => {
    onError(null)
    const result = await signIn('credentials', { ...values, redirect: false })

    if (result && !result.error) {
      onSuccess()

      return
    }

    const challenge = challengeFromError(result?.error)

    if (challenge) onChallenge(challenge)
    else onError(loginErrorMessage(result?.error))
  })

  return (
    <Stack component="form" spacing={2} onSubmit={onSubmit} noValidate>
      {error && <Alert severity="error">{error}</Alert>}
      <TextField
        label={es.auth.login.email}
        type="email"
        autoComplete="email"
        autoFocus
        {...register('email')}
        error={!!formState.errors.email}
        helperText={formState.errors.email?.message}
      />
      <TextField
        label={es.auth.login.password}
        type="password"
        autoComplete="current-password"
        {...register('password')}
        error={!!formState.errors.password}
        helperText={formState.errors.password?.message}
      />
      <Button type="submit" variant="contained" size="large" disabled={formState.isSubmitting}>
        {es.auth.login.submit}
      </Button>
      <MuiLink component={Link} href="/forgot-password" variant="body2" textAlign="center">
        {es.auth.login.forgot}
      </MuiLink>
      <MuiLink component={Link} href="/registro" variant="body2" textAlign="center">
        {es.auth.login.noAccount}
      </MuiLink>
    </Stack>
  )
}
```

- [ ] **Step 5: Ejecutar las pruebas**

Run: `pnpm test src/features/auth`
Expected: PASS (las 8 de `LoginForm.test.tsx` y las de `schemas.test.ts` y `PasswordForm.test.tsx`).

- [ ] **Step 6: Comprobaciones y commit**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test`
Expected: todo en verde.

```bash
cd .. && git add web/src/features/auth web/src/i18n/es.ts
git commit -m "$(cat <<'MSG'
feat(web): formulario de acceso en dos pasos con código de la app o de recuperación

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 5: Configurar la verificación: QR, códigos de recuperación y `/configurar-verificacion`

**Files:**
- Create: `web/src/features/twoFactor/{qr.ts,api.ts,RecoveryCodes.tsx,TwoFactorSetupFlow.tsx,TwoFactorSetupView.tsx}`, `web/src/lib/clipboard.ts`, `web/src/app/(setup)/configurar-verificacion/page.tsx`
- Test: `web/src/features/twoFactor/{qr.test.ts,RecoveryCodes.test.tsx,TwoFactorSetupFlow.test.tsx}`
- Modify: `web/src/lib/api/types.ts`, `web/src/i18n/es.ts` (bloque `twoFactor`), `web/package.json`, `web/pnpm-lock.yaml`

**Interfaces:**
- Consumes: `totpCodeSchema`, `TwoFactorCodeInput` (tarea 4); `update({accessToken})` del callback `jwt` (tarea 3); `requireTwoFactorSetupSession`, `homePath` (tarea 2); `AuthCard` (`@/features/auth/AuthCard`); `saveBlob` (`@/features/files/download`).
- Produces:
  - `type TwoFactorSetup = {secret: string; otpauth_url: string}`, `type TwoFactorConfirmation = {recovery_codes: string[]; token: string | null}` (`@/lib/api/types`);
  - `qrDataUrl(text: string): Promise<string>` (`data:image/svg+xml…`), `formatSecret(secret: string): string`;
  - `useStartTwoFactor()` (→ `TwoFactorSetupWithQr = TwoFactorSetup & {qr: string}`), `useConfirmTwoFactor()` (`mutateAsync(code)` → `TwoFactorConfirmation`), `useRegenerateRecoveryCodes()` (`mutateAsync(password)` → `string[]`), `useDisableTwoFactor()` (`mutateAsync(password)` → `void`);
  - `copyText(text: string): Promise<boolean>` (`@/lib/clipboard`);
  - `RecoveryCodes({codes})`, `recoveryCodesText(codes): string`; `TwoFactorSetupFlow({onDone, onCancel?})`; `TwoFactorSetupView({home})`;
  - página `/configurar-verificacion` (grupo `(setup)`);
  - textos `es.twoFactor.*` (también los de la tarjeta de la tarea 6).

- [ ] **Step 1: Dependencias**

Run (desde `web/`): `pnpm add qrcode@^1.5.4 && pnpm add -D @types/qrcode@^1.5.6`
Expected: `"qrcode": "^1.5.4"` en `dependencies` y `"@types/qrcode": "^1.5.6"` en `devDependencies`.

- [ ] **Step 2: Tipos y textos**

En `web/src/lib/api/types.ts`, añadir justo antes de `export type Tenant = {`:

```ts
/** `POST /me/two-factor`: secreto base32 (para escribirlo a mano) y URI `otpauth://` del QR. */
export type TwoFactorSetup = { secret: string; otpauth_url: string }

/** `POST /me/two-factor/confirm`. `token` solo si se confirmó con el token de solo configuración (la API lo borra). */
export type TwoFactorConfirmation = { recovery_codes: string[]; token: string | null }
```

En `web/src/i18n/es.ts`, añadir tras el bloque `account: { … },`:

```ts
  twoFactor: {
    title: 'Verificación en dos pasos',
    on: 'Activada',
    off: 'Desactivada',
    enabledHelp: 'Al entrar te pedimos, además de la contraseña, un código de tu app de autenticación.',
    disabledHelp:
      'Protege tu cuenta pidiendo, además de la contraseña, un código de una app de autenticación (Google Authenticator, Microsoft Authenticator, 1Password…).',
    requiredHelp: 'Es obligatoria para tu rol: no se puede desactivar.',
    activate: 'Activar',
    intro:
      'Necesitas una app de autenticación en el móvil (Google Authenticator, Microsoft Authenticator, 1Password…). Te mostraremos un código QR para añadir tu cuenta.',
    start: 'Empezar',
    scanStep: '1. Escanea este código QR con tu app de autenticación.',
    qrAlt: 'Código QR para añadir Gesfar a tu app de autenticación',
    manualKey: '¿No puedes escanearlo? Escribe esta clave en la app:',
    copyKey: 'Copiar clave',
    keyCopied: 'Clave copiada.',
    copyFailed: 'No se ha podido copiar. Selecciona el texto y cópialo a mano.',
    codeStep: '2. Escribe el código de 6 cifras que muestra la app.',
    codeLabel: 'Código de la app',
    confirm: 'Activar verificación',
    enabledDone: 'Verificación en dos pasos activada.',
    codesTitle: 'Códigos de recuperación',
    codesIntro:
      'Si pierdes el móvil, podrás entrar con uno de estos códigos. Cada uno sirve una sola vez. Guárdalos en un lugar seguro.',
    codesOnce: 'No los volverás a ver: cópialos o descárgalos ahora.',
    codesListLabel: 'Tus códigos de recuperación',
    copyCodes: 'Copiar',
    codesCopied: 'Códigos copiados.',
    downloadCodes: 'Descargar',
    codesFileName: 'gesfar-codigos-recuperacion.txt',
    codesFileHeader: 'Códigos de recuperación de Gesfar. Cada uno sirve una sola vez.',
    codesSaved: 'He guardado los códigos',
    regenerate: 'Generar códigos nuevos',
    regenerateTitle: 'Generar códigos de recuperación nuevos',
    regenerateMessage: 'Los códigos anteriores dejarán de servir. Escribe tu contraseña para continuar.',
    disable: 'Desactivar',
    disableTitle: 'Desactivar la verificación en dos pasos',
    disableMessage: 'Para entrar solo se pedirá la contraseña. Escribe tu contraseña para continuar.',
    disabledDone: 'Verificación en dos pasos desactivada.',
    password: 'Contraseña',
    setupTitle: 'Activa la verificación en dos pasos',
    setupSubtitle: 'Tu cuenta la exige para proteger los datos. Configúrala para continuar.',
  },
```

- [ ] **Step 3: Escribir las pruebas que fallan**

Crear `web/src/features/twoFactor/qr.test.ts` (usa la librería real: el SVG no necesita `canvas`):

```ts
import { formatSecret, qrDataUrl } from './qr'

describe('qrDataUrl', () => {
  it('genera un SVG en una URL data: sin salir del navegador', async () => {
    const url = await qrDataUrl('otpauth://totp/Gesfar:ana%40farmacia.es?secret=JBSWY3DPEHPK3PXP&issuer=Gesfar')

    expect(url.startsWith('data:image/svg+xml;charset=utf-8,')).toBe(true)
    expect(decodeURIComponent(url.split(',')[1] ?? '')).toContain('<svg')
  })
})

describe('formatSecret', () => {
  it('agrupa de cuatro en cuatro', () => {
    expect(formatSecret('JBSWY3DPEHPK3PXP')).toBe('JBSW Y3DP EHPK 3PXP')
    expect(formatSecret('ABCDEF')).toBe('ABCD EF')
    expect(formatSecret('')).toBe('')
  })
})
```

Crear `web/src/features/twoFactor/RecoveryCodes.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'

import { RecoveryCodes, recoveryCodesText } from './RecoveryCodes'

const saveBlob = vi.fn()
const enqueueSnackbar = vi.fn()
vi.mock('@/features/files/download', () => ({ saveBlob: (...args: unknown[]) => saveBlob(...args) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))

const t = es.twoFactor
const CODES = ['K7MXQ2RT9P', 'A1B2C3D4E5']

describe('RecoveryCodes', () => {
  beforeEach(() => vi.clearAllMocks())

  it('lista los códigos y los copia todos, uno por línea', async () => {
    const writeText = vi.fn().mockResolvedValue(undefined)
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true })
    render(<RecoveryCodes codes={CODES} />)

    expect(screen.getByRole('list', { name: t.codesListLabel })).toHaveTextContent('K7MXQ2RT9PA1B2C3D4E5')
    await userEvent.click(screen.getByRole('button', { name: t.copyCodes }))

    expect(writeText).toHaveBeenCalledWith('K7MXQ2RT9P\nA1B2C3D4E5')
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.codesCopied, { variant: 'success' })
  })

  it('sin portapapeles avisa de copiarlos a mano', async () => {
    Object.defineProperty(navigator, 'clipboard', { value: undefined, configurable: true })
    render(<RecoveryCodes codes={CODES} />)

    await userEvent.click(screen.getByRole('button', { name: t.copyCodes }))

    expect(enqueueSnackbar).toHaveBeenCalledWith(t.copyFailed, { variant: 'warning' })
  })

  it('los descarga en un .txt con su cabecera', async () => {
    render(<RecoveryCodes codes={CODES} />)

    await userEvent.click(screen.getByRole('button', { name: t.downloadCodes }))

    const [blob, name] = saveBlob.mock.calls[0] as [Blob, string]
    expect(name).toBe(t.codesFileName)
    expect(await blob.text()).toBe(recoveryCodesText(CODES))
    expect(recoveryCodesText(CODES)).toBe(`${t.codesFileHeader}\n\nK7MXQ2RT9P\nA1B2C3D4E5\n`)
  })
})
```

Crear `web/src/features/twoFactor/TwoFactorSetupFlow.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'

import { TwoFactorSetupFlow } from './TwoFactorSetupFlow'

const start = vi.fn()
const confirm = vi.fn()
const update = vi.fn()
const enqueueSnackbar = vi.fn()

vi.mock('next-auth/react', () => ({ useSession: () => ({ update }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useStartTwoFactor: () => ({ mutateAsync: start, isPending: false }),
  useConfirmTwoFactor: () => ({ mutateAsync: confirm }),
}))

const t = es.twoFactor
const CODES = Array.from({ length: 10 }, (_, i) => `CODE${String(i).padStart(6, '0')}`)
const SETUP = { secret: 'JBSWY3DPEHPK3PXP', otpauth_url: 'otpauth://totp/x', qr: 'data:image/svg+xml;charset=utf-8,QR' }

async function reachCode() {
  start.mockResolvedValue(SETUP)
  await userEvent.click(screen.getByRole('button', { name: t.start }))

  return screen.findByLabelText(t.codeLabel)
}

describe('TwoFactorSetupFlow', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    update.mockResolvedValue(null)
  })

  it('muestra el QR y la clave, confirma con el token nuevo y enseña los códigos una vez', async () => {
    const onDone = vi.fn()
    render(<TwoFactorSetupFlow onDone={onDone} />)

    const field = await reachCode()
    expect(screen.getByRole('img', { name: t.qrAlt })).toHaveAttribute('src', SETUP.qr)
    expect(screen.getByText('JBSW Y3DP EHPK 3PXP')).toBeInTheDocument()

    confirm.mockResolvedValue({ recovery_codes: CODES, token: '16|nuevo' })
    await userEvent.type(field, '123456')
    await userEvent.click(screen.getByRole('button', { name: t.confirm }))

    expect(confirm).toHaveBeenCalledWith('123456')
    expect(update).toHaveBeenCalledWith({ accessToken: '16|nuevo' })
    expect(await screen.findByRole('list', { name: t.codesListLabel })).toHaveTextContent(CODES[0])
    expect(onDone).not.toHaveBeenCalled()

    await userEvent.click(screen.getByRole('button', { name: t.codesSaved }))
    expect(onDone).toHaveBeenCalled()
  })

  it('con un token normal (perfil) solo refresca la sesión', async () => {
    render(<TwoFactorSetupFlow onDone={vi.fn()} />)
    const field = await reachCode()

    confirm.mockResolvedValue({ recovery_codes: CODES, token: null })
    await userEvent.type(field, '123456')
    await userEvent.click(screen.getByRole('button', { name: t.confirm }))

    expect(update).toHaveBeenCalledWith(undefined)
    expect(await screen.findByText(t.enabledDone)).toBeInTheDocument()
  })

  it('valida el formato y pinta el código incorrecto de la API en el campo', async () => {
    render(<TwoFactorSetupFlow onDone={vi.fn()} />)
    const field = await reachCode()

    await userEvent.type(field, 'abc')
    await userEvent.click(screen.getByRole('button', { name: t.confirm }))
    expect(await screen.findByText(es.auth.twoFactor.codeFormat)).toBeInTheDocument()
    expect(confirm).not.toHaveBeenCalled()

    confirm.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'x', { code: ['El código no es correcto. Comprueba la hora del móvil.'] })
    )
    await userEvent.clear(field)
    await userEvent.type(field, '654321')
    await userEvent.click(screen.getByRole('button', { name: t.confirm }))

    expect(await screen.findByText('El código no es correcto. Comprueba la hora del móvil.')).toBeInTheDocument()
    expect(update).not.toHaveBeenCalled()
  })

  it('si el secreto ya no vale (INVALID_TRANSITION) avisa y vuelve a empezar', async () => {
    render(<TwoFactorSetupFlow onDone={vi.fn()} />)
    const field = await reachCode()

    confirm.mockRejectedValue(new ApiError(422, 'INVALID_TRANSITION', 'Primero genera el código QR.'))
    await userEvent.type(field, '123456')
    await userEvent.click(screen.getByRole('button', { name: t.confirm }))

    expect(enqueueSnackbar).toHaveBeenCalledWith('Primero genera el código QR.', { variant: 'error' })
    expect(await screen.findByRole('button', { name: t.start })).toBeInTheDocument()
  })

  it('si ya estaba activada al empezar, avisa y refresca la sesión', async () => {
    start.mockRejectedValue(new ApiError(422, 'INVALID_TRANSITION', 'La verificación en dos pasos ya está activada.'))
    render(<TwoFactorSetupFlow onDone={vi.fn()} />)

    await userEvent.click(screen.getByRole('button', { name: t.start }))

    expect(enqueueSnackbar).toHaveBeenCalledWith('La verificación en dos pasos ya está activada.', { variant: 'error' })
    expect(update).toHaveBeenCalledWith()
  })

  it('«Cancelar» solo si quien lo monta lo ofrece', async () => {
    const onCancel = vi.fn()
    const { unmount } = render(<TwoFactorSetupFlow onDone={vi.fn()} onCancel={onCancel} />)
    await userEvent.click(screen.getByRole('button', { name: es.common.cancel }))
    expect(onCancel).toHaveBeenCalled()
    unmount()

    render(<TwoFactorSetupFlow onDone={vi.fn()} />)
    expect(screen.queryByRole('button', { name: es.common.cancel })).not.toBeInTheDocument()
  })
})
```

- [ ] **Step 4: Ejecutarlas y ver que fallan**

Run: `pnpm test src/features/twoFactor`
Expected: FAIL: «Failed to resolve import "./qr"», «… "./RecoveryCodes"» y «… "./TwoFactorSetupFlow"».

- [ ] **Step 5: QR, portapapeles y API**

Crear `web/src/features/twoFactor/qr.ts`:

```ts
import QRCode from 'qrcode'

/**
 * QR de la URI `otpauth://` generado en el navegador (spec §4.6): el secreto no sale hacia ningún servicio externo.
 * SVG como `data:` (lo admite `img-src` de la CSP), sin `canvas`.
 */
export async function qrDataUrl(text: string): Promise<string> {
  const svg = await QRCode.toString(text, { type: 'svg', errorCorrectionLevel: 'M', margin: 1 })

  return `data:image/svg+xml;charset=utf-8,${encodeURIComponent(svg)}`
}

/** `JBSWY3DPEHPK3PXP` → `JBSW Y3DP EHPK 3PXP`: más fácil de copiar a mano. */
export function formatSecret(secret: string): string {
  return secret.match(/.{1,4}/g)?.join(' ') ?? secret
}
```

Crear `web/src/lib/clipboard.ts`:

```ts
/** Copia al portapapeles. `false` sin permiso, sin contexto seguro (http) o sin la API: quien llama avisa. */
export async function copyText(text: string): Promise<boolean> {
  try {
    await navigator.clipboard.writeText(text)

    return true
  } catch {
    return false
  }
}
```

Crear `web/src/features/twoFactor/api.ts`:

```ts
'use client'

import { useMutation } from '@tanstack/react-query'

import type { TwoFactorConfirmation, TwoFactorSetup } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

import { qrDataUrl } from './qr'

export type TwoFactorSetupWithQr = TwoFactorSetup & { qr: string }

/** `POST /me/two-factor`: secreto nuevo sin confirmar (el anterior deja de valer) y su QR ya dibujado. */
export function useStartTwoFactor() {
  const api = useApi()

  return useMutation({
    mutationFn: async (): Promise<TwoFactorSetupWithQr> => {
      const setup = (await api.post<{ data: TwoFactorSetup }>('/me/two-factor')).data.data

      return { ...setup, qr: await qrDataUrl(setup.otpauth_url) }
    },
  })
}

export function useConfirmTwoFactor() {
  const api = useApi()

  return useMutation({
    mutationFn: async (code: string) =>
      (await api.post<{ data: TwoFactorConfirmation }>('/me/two-factor/confirm', { code })).data.data,
  })
}

export function useRegenerateRecoveryCodes() {
  const api = useApi()

  return useMutation({
    mutationFn: async (password: string) =>
      (await api.post<{ data: { recovery_codes: string[] } }>('/me/two-factor/recovery-codes', { password })).data.data
        .recovery_codes,
  })
}

/** `DELETE /me/two-factor` con la contraseña en el cuerpo (204). */
export function useDisableTwoFactor() {
  const api = useApi()

  return useMutation({
    mutationFn: async (password: string) => {
      await api.delete('/me/two-factor', { data: { password } })
    },
  })
}
```

- [ ] **Step 6: Componentes**

Crear `web/src/features/twoFactor/RecoveryCodes.tsx`:

```tsx
'use client'

import ContentCopyOutlined from '@mui/icons-material/ContentCopyOutlined'
import DownloadOutlined from '@mui/icons-material/DownloadOutlined'
import { Alert, Box, Button, Stack, Typography } from '@mui/material'
import { useSnackbar } from 'notistack'

import { saveBlob } from '@/features/files/download'
import { es } from '@/i18n/es'
import { copyText } from '@/lib/clipboard'

const t = es.twoFactor

export function recoveryCodesText(codes: readonly string[]): string {
  return `${t.codesFileHeader}\n\n${codes.join('\n')}\n`
}

/** Los 10 códigos de recuperación, que la API solo enseña una vez: copiar o descargar en el momento. */
export function RecoveryCodes({ codes }: { codes: readonly string[] }) {
  const { enqueueSnackbar } = useSnackbar()

  const copy = async () => {
    if (await copyText(codes.join('\n'))) enqueueSnackbar(t.codesCopied, { variant: 'success' })
    else enqueueSnackbar(t.copyFailed, { variant: 'warning' })
  }

  const download = () =>
    saveBlob(new Blob([recoveryCodesText(codes)], { type: 'text/plain;charset=utf-8' }), t.codesFileName)

  return (
    <Stack spacing={2}>
      <Typography>{t.codesIntro}</Typography>
      <Alert severity="warning">{t.codesOnce}</Alert>
      <Box
        component="ol"
        aria-label={t.codesListLabel}
        sx={{
          m: 0,
          p: 2,
          listStyle: 'none',
          display: 'grid',
          gridTemplateColumns: 'repeat(2, 1fr)',
          gap: 1,
          bgcolor: 'action.hover',
          borderRadius: 1,
          fontFamily: 'monospace',
          fontSize: '1rem',
        }}
      >
        {codes.map(code => (
          <li key={code}>{code}</li>
        ))}
      </Box>
      <Stack direction="row" spacing={1}>
        <Button variant="outlined" startIcon={<ContentCopyOutlined />} onClick={() => void copy()}>
          {t.copyCodes}
        </Button>
        <Button variant="outlined" startIcon={<DownloadOutlined />} onClick={download}>
          {t.downloadCodes}
        </Button>
      </Stack>
    </Stack>
  )
}
```

Crear `web/src/features/twoFactor/TwoFactorSetupFlow.tsx`:

```tsx
'use client'

import ContentCopyOutlined from '@mui/icons-material/ContentCopyOutlined'
import { zodResolver } from '@hookform/resolvers/zod'
import { Alert, Box, Button, Stack, TextField, Typography } from '@mui/material'
import { useSession } from 'next-auth/react'
import { useSnackbar } from 'notistack'
import { useState } from 'react'
import { useForm } from 'react-hook-form'

import { totpCodeSchema, type TwoFactorCodeInput } from '@/features/auth/schemas'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'
import { copyText } from '@/lib/clipboard'

import { useConfirmTwoFactor, useStartTwoFactor, type TwoFactorSetupWithQr } from './api'
import { formatSecret } from './qr'
import { RecoveryCodes } from './RecoveryCodes'

const t = es.twoFactor

type Props = {
  /** Tras ver los códigos de recuperación («He guardado los códigos»). */
  onDone: () => void
  /** Solo antes de confirmar (perfil); la página obligatoria no lo ofrece. */
  onCancel?: () => void
}

/**
 * Activar la verificación (spec §4.6): QR y clave, código de la app y, una sola vez, los códigos de recuperación.
 * Al confirmar refresca la sesión; si la API devuelve un token nuevo (se confirmó con el de solo configuración), la
 * sesión pasa a usarlo con `update({accessToken})`.
 */
export function TwoFactorSetupFlow({ onDone, onCancel }: Props) {
  const { update } = useSession()
  const { enqueueSnackbar } = useSnackbar()
  const start = useStartTwoFactor()
  const confirm = useConfirmTwoFactor()
  const [setup, setSetup] = useState<TwoFactorSetupWithQr | null>(null)
  const [codes, setCodes] = useState<string[] | null>(null)
  const form = useForm<TwoFactorCodeInput>({ resolver: zodResolver(totpCodeSchema), defaultValues: { code: '' } })

  const begin = async () => {
    try {
      setSetup(await start.mutateAsync())
    } catch (error) {
      const apiError = toApiError(error)
      enqueueSnackbar(apiError.message, { variant: 'error' })
      // 422 INVALID_TRANSITION: ya estaba activada (otra pestaña); la sesión lo refleja al refrescarse.
      if (apiError.code === 'INVALID_TRANSITION') await update()
    }
  }

  const onConfirm = form.handleSubmit(async ({ code }) => {
    try {
      const result = await confirm.mutateAsync(code)
      await update(result.token ? { accessToken: result.token } : undefined)
      setCodes(result.recovery_codes)
    } catch (error) {
      const apiError = toApiError(error)

      if (applyFieldErrors(apiError, form.setError, ['code'])) return
      // «Primero genera el código QR…»: el secreto ya no vale (se generó otro en otra pestaña); se vuelve a empezar.
      if (apiError.code === 'INVALID_TRANSITION') setSetup(null)
      enqueueSnackbar(apiError.message, { variant: 'error' })
    }
  })

  const copySecret = async (secret: string) => {
    if (await copyText(secret)) enqueueSnackbar(t.keyCopied, { variant: 'success' })
    else enqueueSnackbar(t.copyFailed, { variant: 'warning' })
  }

  if (codes) {
    return (
      <Stack spacing={2}>
        <Alert severity="success">{t.enabledDone}</Alert>
        <Typography variant="h3" component="h2">
          {t.codesTitle}
        </Typography>
        <RecoveryCodes codes={codes} />
        <Button variant="contained" onClick={onDone}>
          {t.codesSaved}
        </Button>
      </Stack>
    )
  }

  if (!setup) {
    return (
      <Stack spacing={2}>
        <Typography>{t.intro}</Typography>
        <Stack direction="row" spacing={1}>
          <Button variant="contained" onClick={() => void begin()} disabled={start.isPending}>
            {t.start}
          </Button>
          {onCancel && <Button onClick={onCancel}>{es.common.cancel}</Button>}
        </Stack>
      </Stack>
    )
  }

  return (
    <Stack component="form" spacing={2} onSubmit={onConfirm} noValidate>
      <Typography>{t.scanStep}</Typography>
      <Box component="img" src={setup.qr} alt={t.qrAlt} sx={{ width: 200, height: 200, alignSelf: 'center' }} />
      <Typography variant="body2" color="text.secondary">
        {t.manualKey}
      </Typography>
      <Stack direction="row" spacing={1} alignItems="center" flexWrap="wrap" useFlexGap>
        <Typography fontFamily="monospace" fontSize="1.05rem" sx={{ wordBreak: 'break-all' }}>
          {formatSecret(setup.secret)}
        </Typography>
        <Button size="small" startIcon={<ContentCopyOutlined />} onClick={() => void copySecret(setup.secret)}>
          {t.copyKey}
        </Button>
      </Stack>
      <Typography>{t.codeStep}</Typography>
      <TextField
        label={t.codeLabel}
        autoComplete="one-time-code"
        autoFocus
        slotProps={{ htmlInput: { inputMode: 'numeric' } }}
        {...form.register('code')}
        error={!!form.formState.errors.code}
        helperText={form.formState.errors.code?.message}
      />
      <Stack direction="row" spacing={1}>
        <Button type="submit" variant="contained" disabled={form.formState.isSubmitting}>
          {t.confirm}
        </Button>
        {onCancel && <Button onClick={onCancel}>{es.common.cancel}</Button>}
      </Stack>
    </Stack>
  )
}
```

Crear `web/src/features/twoFactor/TwoFactorSetupView.tsx`:

```tsx
'use client'

import { Button, Stack } from '@mui/material'
import { useRouter } from 'next/navigation'
import { signOut } from 'next-auth/react'

import { es } from '@/i18n/es'

import { TwoFactorSetupFlow } from './TwoFactorSetupFlow'

/**
 * `/configurar-verificacion`: sin menú ni campana (el token aún no abre nada más). Al terminar va a su inicio; el
 * layout de destino ya ve la sesión con la verificación activada.
 */
export function TwoFactorSetupView({ home }: { home: string }) {
  const router = useRouter()

  return (
    <Stack spacing={2}>
      <TwoFactorSetupFlow
        onDone={() => {
          router.replace(home)
          router.refresh()
        }}
      />
      <Button color="inherit" onClick={() => void signOut({ callbackUrl: '/login' })}>
        {es.common.logout}
      </Button>
    </Stack>
  )
}
```

- [ ] **Step 7: Página `/configurar-verificacion`**

Crear `web/src/app/(setup)/configurar-verificacion/page.tsx`:

```tsx
import type { Metadata } from 'next'

import { AuthCard } from '@/features/auth/AuthCard'
import { TwoFactorSetupView } from '@/features/twoFactor/TwoFactorSetupView'
import { es } from '@/i18n/es'
import { requireTwoFactorSetupSession } from '@/lib/auth/session'
import { homePath } from '@/lib/auth/twoFactor'

export const metadata: Metadata = { title: es.twoFactor.setupTitle }

/** Fuera de `(app)` y de la plataforma: sus layouts traen aquí mientras la verificación obligatoria esté pendiente. */
export default async function TwoFactorSetupPage() {
  const { account } = await requireTwoFactorSetupSession()

  return (
    <AuthCard title={es.twoFactor.setupTitle} subtitle={es.twoFactor.setupSubtitle}>
      <TwoFactorSetupView home={homePath(account)} />
    </AuthCard>
  )
}
```

(Grupo propio `(setup)`, sin layout: hereda solo el raíz, así que no monta `AppShell` ni la campana, que pedirían rutas bloqueadas para el token de solo configuración.)

- [ ] **Step 8: Ejecutar las pruebas**

Run: `pnpm test src/features/twoFactor`
Expected: PASS (2 de `qr.test.ts`, 3 de `RecoveryCodes.test.tsx`, 6 de `TwoFactorSetupFlow.test.tsx`).

- [ ] **Step 9: Comprobaciones y commit**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test`
Expected: todo en verde.

```bash
cd .. && git add web/package.json web/pnpm-lock.yaml web/src/lib/api/types.ts web/src/i18n/es.ts web/src/lib/clipboard.ts web/src/features/twoFactor "web/src/app/(setup)"
git commit -m "$(cat <<'MSG'
feat(web): configurar la verificación en dos pasos con QR y códigos de recuperación, y página obligatoria

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 6: «Verificación en dos pasos» en el perfil y en la seguridad de la plataforma

**Files:**
- Create: `web/src/features/twoFactor/PasswordPromptDialog.tsx`, `web/src/features/twoFactor/TwoFactorCard.tsx`, `web/src/app/(platform)/platform/seguridad/page.tsx`
- Test: `web/src/features/twoFactor/TwoFactorCard.test.tsx`
- Modify: `web/src/features/profile/ProfileView.tsx`, `web/src/components/layout/UserMenu.tsx`, `web/src/components/layout/UserMenu.test.tsx`, `web/src/i18n/es.ts` (`account.security`)

**Interfaces:**
- Consumes: `useRegenerateRecoveryCodes`, `useDisableTwoFactor`, `RecoveryCodes`, `TwoFactorSetupFlow` y `es.twoFactor` (tarea 5); `SessionData.two_factor` (tarea 2); `StatusChip` (`@/components/data/StatusChip`); `requirePlatformSession`.
- Produces: `PasswordPromptDialog({title, message, confirmLabel, color?, onSubmit: (password) => Promise<void>, onFailure: (error: ApiError) => void, onClose})`; `TwoFactorCard()` (lee `two_factor` de la sesión); página `/platform/seguridad`; `es.account.security`.

- [ ] **Step 1: Texto**

En `web/src/i18n/es.ts`, en `account`, añadir tras `profile: 'Mi perfil',`:

```ts
    security: 'Seguridad de la cuenta',
```

- [ ] **Step 2: Escribir las pruebas que fallan**

Crear `web/src/features/twoFactor/TwoFactorCard.test.tsx`:

```tsx
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount } from '@/test/fixtures'

import { TwoFactorCard } from './TwoFactorCard'

const regenerate = vi.fn()
const disable = vi.fn()
const update = vi.fn()
const enqueueSnackbar = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account }, update }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useRegenerateRecoveryCodes: () => ({ mutateAsync: regenerate }),
  useDisableTwoFactor: () => ({ mutateAsync: disable }),
}))
vi.mock('./TwoFactorSetupFlow', () => ({
  TwoFactorSetupFlow: ({ onDone, onCancel }: { onDone: () => void; onCancel?: () => void }) => (
    <div>
      <button onClick={onDone}>flujo terminado</button>
      <button onClick={onCancel}>flujo cancelado</button>
    </div>
  ),
}))

const t = es.twoFactor
const CODES = Array.from({ length: 10 }, (_, i) => `NEW${String(i).padStart(7, '0')}`)

async function openDialog(button: string) {
  await userEvent.click(screen.getByRole('button', { name: button }))

  return screen.getByRole('dialog')
}

describe('TwoFactorCard', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    update.mockResolvedValue(null)
  })

  it('desactivada: «Activar» abre el flujo y al terminar avisa', async () => {
    account = makeAccount({ two_factor: { enabled: false, required: false } })
    render(<TwoFactorCard />)

    expect(screen.getByText(t.off)).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: t.activate }))
    await userEvent.click(screen.getByRole('button', { name: 'flujo terminado' }))

    expect(enqueueSnackbar).toHaveBeenCalledWith(t.enabledDone, { variant: 'success' })
    expect(screen.getByRole('button', { name: t.activate })).toBeInTheDocument()
  })

  it('obligatoria: se puede regenerar pero no desactivar', () => {
    account = makeAccount({ two_factor: { enabled: true, required: true } })
    render(<TwoFactorCard />)

    expect(screen.getByText(t.on)).toBeInTheDocument()
    expect(screen.getByText(t.requiredHelp)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: t.regenerate })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.disable })).not.toBeInTheDocument()
  })

  it('regenerar pide la contraseña y enseña los códigos nuevos', async () => {
    account = makeAccount({ two_factor: { enabled: true, required: true } })
    regenerate.mockResolvedValue(CODES)
    render(<TwoFactorCard />)

    const dialog = await openDialog(t.regenerate)
    await userEvent.type(within(dialog).getByLabelText(t.password), 'secreta1')
    await userEvent.click(within(dialog).getByRole('button', { name: t.regenerate }))

    expect(regenerate).toHaveBeenCalledWith('secreta1')
    expect(await screen.findByRole('list', { name: t.codesListLabel })).toHaveTextContent(CODES[9])
    await userEvent.click(screen.getByRole('button', { name: t.codesSaved }))
  })

  it('una contraseña incorrecta se pinta en el campo y el diálogo sigue abierto', async () => {
    account = makeAccount({ two_factor: { enabled: true, required: false } })
    disable.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'x', { password: ['La contraseña no es correcta.'] })
    )
    render(<TwoFactorCard />)

    const dialog = await openDialog(t.disable)
    await userEvent.type(within(dialog).getByLabelText(t.password), 'mala')
    await userEvent.click(within(dialog).getByRole('button', { name: t.disable }))

    expect(await within(dialog).findByText('La contraseña no es correcta.')).toBeInTheDocument()
    expect(screen.getByRole('dialog')).toBeInTheDocument()
    expect(update).not.toHaveBeenCalled()
  })

  it('desactivar con la contraseña refresca la sesión', async () => {
    account = makeAccount({ two_factor: { enabled: true, required: false } })
    disable.mockResolvedValue(undefined)
    render(<TwoFactorCard />)

    const dialog = await openDialog(t.disable)
    await userEvent.type(within(dialog).getByLabelText(t.password), 'secreta1')
    await userEvent.click(within(dialog).getByRole('button', { name: t.disable }))

    expect(disable).toHaveBeenCalledWith('secreta1')
    expect(update).toHaveBeenCalled()
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.disabledDone, { variant: 'success' })
  })

  it('si la API la declara obligatoria (403) avisa, cierra y refresca la sesión', async () => {
    account = makeAccount({ two_factor: { enabled: true, required: false } })
    disable.mockRejectedValue(
      new ApiError(403, 'FORBIDDEN', 'La verificación en dos pasos es obligatoria para tu rol.')
    )
    render(<TwoFactorCard />)

    const dialog = await openDialog(t.disable)
    await userEvent.type(within(dialog).getByLabelText(t.password), 'secreta1')
    await userEvent.click(within(dialog).getByRole('button', { name: t.disable }))

    expect(enqueueSnackbar).toHaveBeenCalledWith('La verificación en dos pasos es obligatoria para tu rol.', {
      variant: 'error',
    })
    expect(update).toHaveBeenCalled()
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
  })

  it('sin la contraseña no llama a la API', async () => {
    account = makeAccount({ two_factor: { enabled: true, required: false } })
    render(<TwoFactorCard />)

    const dialog = await openDialog(t.disable)
    await userEvent.click(within(dialog).getByRole('button', { name: t.disable }))

    expect(await within(dialog).findByText(es.validation.required)).toBeInTheDocument()
    expect(disable).not.toHaveBeenCalled()
  })
})
```

En `web/src/components/layout/UserMenu.test.tsx`, sustituir la prueba `'el Super-administrador no tiene página de perfil en este hito'` por:

```tsx
  it('el Super-administrador no tiene perfil: su menú lleva a la seguridad de la cuenta', async () => {
    account = makeAccount({ user: { ...makeAccount().user, is_superadmin: true }, tenant: null })
    render(<UserMenu />)

    await userEvent.click(screen.getByRole('button', { name: es.account.menuAria('Ana') }))

    expect(screen.queryByRole('menuitem', { name: es.account.profile })).not.toBeInTheDocument()
    expect(screen.getByRole('menuitem', { name: es.account.security })).toHaveAttribute('href', '/platform/seguridad')
  })
```

- [ ] **Step 3: Ejecutarlas y ver que fallan**

Run: `pnpm test src/features/twoFactor/TwoFactorCard.test.tsx src/components/layout/UserMenu.test.tsx`
Expected: FAIL: «Failed to resolve import "./TwoFactorCard"» y no hay elemento de menú «Seguridad de la cuenta».

- [ ] **Step 4: Diálogo de contraseña y tarjeta**

Crear `web/src/features/twoFactor/PasswordPromptDialog.tsx`:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Button, Dialog, DialogActions, DialogContent, DialogContentText, DialogTitle, TextField } from '@mui/material'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { es } from '@/i18n/es'
import { toApiError, type ApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'

const schema = z.object({ password: z.string().min(1, es.validation.required) })
type PasswordInput = z.infer<typeof schema>

type Props = {
  title: string
  message: string
  confirmLabel: string
  color?: 'primary' | 'error'
  /** Lanza el error de la API: un 422 en `password` se pinta en el campo y el diálogo sigue abierto. */
  onSubmit: (password: string) => Promise<void>
  /** Cualquier otro error: quien lo monta avisa y lo cierra. */
  onFailure: (error: ApiError) => void
  onClose: () => void
}

/** Pide la contraseña antes de regenerar los códigos o desactivar la verificación. Se monta al abrirse. */
export function PasswordPromptDialog({
  title,
  message,
  confirmLabel,
  color = 'primary',
  onSubmit,
  onFailure,
  onClose,
}: Props) {
  const { register, handleSubmit, setError, formState } = useForm<PasswordInput>({
    resolver: zodResolver(schema),
    defaultValues: { password: '' },
  })

  const submit = handleSubmit(async ({ password }) => {
    try {
      await onSubmit(password)
    } catch (error) {
      const apiError = toApiError(error)

      if (!applyFieldErrors(apiError, setError, ['password'])) onFailure(apiError)
    }
  })

  return (
    <Dialog open onClose={formState.isSubmitting ? undefined : onClose} maxWidth="xs" fullWidth>
      <form onSubmit={submit} noValidate>
        <DialogTitle>{title}</DialogTitle>
        <DialogContent>
          <DialogContentText mb={2}>{message}</DialogContentText>
          <TextField
            label={es.twoFactor.password}
            type="password"
            autoComplete="current-password"
            autoFocus
            fullWidth
            {...register('password')}
            error={!!formState.errors.password}
            helperText={formState.errors.password?.message}
          />
        </DialogContent>
        <DialogActions>
          <Button onClick={onClose} disabled={formState.isSubmitting}>
            {es.common.cancel}
          </Button>
          <Button type="submit" variant="contained" color={color} disabled={formState.isSubmitting}>
            {confirmLabel}
          </Button>
        </DialogActions>
      </form>
    </Dialog>
  )
}
```

Crear `web/src/features/twoFactor/TwoFactorCard.tsx`:

```tsx
'use client'

import {
  Button,
  Card,
  CardContent,
  Dialog,
  DialogActions,
  DialogContent,
  DialogTitle,
  Stack,
  Typography,
} from '@mui/material'
import { useSession } from 'next-auth/react'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { StatusChip } from '@/components/data/StatusChip'
import { es } from '@/i18n/es'
import type { ApiError } from '@/lib/api/errors'

import { useDisableTwoFactor, useRegenerateRecoveryCodes } from './api'
import { PasswordPromptDialog } from './PasswordPromptDialog'
import { RecoveryCodes } from './RecoveryCodes'
import { TwoFactorSetupFlow } from './TwoFactorSetupFlow'

const t = es.twoFactor

type Mode = 'idle' | 'setup' | 'regenerate' | 'disable'

/**
 * «Verificación en dos pasos» del perfil y de la seguridad de la plataforma (spec §4.6). El estado sale de la sesión
 * (`two_factor`), que se refresca tras cada cambio.
 */
export function TwoFactorCard() {
  const { data, update } = useSession()
  const { enqueueSnackbar } = useSnackbar()
  const regenerate = useRegenerateRecoveryCodes()
  const disable = useDisableTwoFactor()
  const [mode, setMode] = useState<Mode>('idle')
  const [codes, setCodes] = useState<string[] | null>(null)
  const status = data?.account?.two_factor

  if (!status) return null

  const failed = (error: ApiError) => {
    setMode('idle')
    enqueueSnackbar(error.message, { variant: 'error' })
    // 422 INVALID_TRANSITION (otra pestaña la cambió) o 403 (pasó a ser obligatoria): la sesión estaba desfasada.
    void update()
  }

  return (
    <Card>
      <CardContent>
        <Stack direction="row" spacing={1} alignItems="center" mb={2}>
          <Typography variant="h3">{t.title}</Typography>
          <StatusChip label={status.enabled ? t.on : t.off} color={status.enabled ? 'success' : 'default'} />
        </Stack>
        {mode === 'setup' ? (
          <TwoFactorSetupFlow
            onCancel={() => setMode('idle')}
            onDone={() => {
              setMode('idle')
              enqueueSnackbar(t.enabledDone, { variant: 'success' })
            }}
          />
        ) : status.enabled ? (
          <Stack spacing={2} alignItems="flex-start">
            <Typography color="text.secondary">{t.enabledHelp}</Typography>
            {status.required && <Typography color="text.secondary">{t.requiredHelp}</Typography>}
            <Stack direction="row" spacing={1}>
              <Button variant="outlined" onClick={() => setMode('regenerate')}>
                {t.regenerate}
              </Button>
              {!status.required && (
                <Button variant="outlined" color="error" onClick={() => setMode('disable')}>
                  {t.disable}
                </Button>
              )}
            </Stack>
          </Stack>
        ) : (
          <Stack spacing={2} alignItems="flex-start">
            <Typography color="text.secondary">{t.disabledHelp}</Typography>
            <Button variant="contained" onClick={() => setMode('setup')}>
              {t.activate}
            </Button>
          </Stack>
        )}
      </CardContent>
      {mode === 'regenerate' && (
        <PasswordPromptDialog
          title={t.regenerateTitle}
          message={t.regenerateMessage}
          confirmLabel={t.regenerate}
          onSubmit={async password => {
            setCodes(await regenerate.mutateAsync(password))
            setMode('idle')
          }}
          onFailure={failed}
          onClose={() => setMode('idle')}
        />
      )}
      {mode === 'disable' && (
        <PasswordPromptDialog
          title={t.disableTitle}
          message={t.disableMessage}
          confirmLabel={t.disable}
          color="error"
          onSubmit={async password => {
            await disable.mutateAsync(password)
            setMode('idle')
            enqueueSnackbar(t.disabledDone, { variant: 'success' })
            await update()
          }}
          onFailure={failed}
          onClose={() => setMode('idle')}
        />
      )}
      <Dialog open={codes !== null} maxWidth="sm" fullWidth>
        <DialogTitle>{t.codesTitle}</DialogTitle>
        <DialogContent>{codes && <RecoveryCodes codes={codes} />}</DialogContent>
        <DialogActions>
          <Button variant="contained" onClick={() => setCodes(null)}>
            {t.codesSaved}
          </Button>
        </DialogActions>
      </Dialog>
    </Card>
  )
}
```

- [ ] **Step 5: Perfil, página de la plataforma y menú**

En `web/src/features/profile/ProfileView.tsx`, añadir el import tras el de `NotificationPreferencesCard`:

```ts
import { TwoFactorCard } from '@/features/twoFactor/TwoFactorCard'
```

y montar la tarjeta tras `<PasswordChangeForm />`:

```tsx
          <PasswordChangeForm />
          <TwoFactorCard />
          <NotificationPreferencesCard />
```

Crear `web/src/app/(platform)/platform/seguridad/page.tsx`:

```tsx
import { Stack, Typography } from '@mui/material'
import type { Metadata } from 'next'

import { TwoFactorCard } from '@/features/twoFactor/TwoFactorCard'
import { es } from '@/i18n/es'
import { requirePlatformSession } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.account.security }

/** El Super-administrador no tiene perfil: aquí regenera sus códigos de recuperación. */
export default async function PlatformSecurityPage() {
  await requirePlatformSession()

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.account.security}</Typography>
      <TwoFactorCard />
    </Stack>
  )
}
```

En `web/src/components/layout/UserMenu.tsx`, añadir el icono tras el import de `PersonOutlined`:

```ts
import SecurityOutlined from '@mui/icons-material/SecurityOutlined'
```

y sustituir el bloque `{!user.is_superadmin && ( <MenuItem … href="/perfil" …> … )}` por:

```tsx
        {user.is_superadmin ? (
          <MenuItem component={Link} href="/platform/seguridad" onClick={() => setAnchor(null)}>
            <ListItemIcon>
              <SecurityOutlined fontSize="small" />
            </ListItemIcon>
            {es.account.security}
          </MenuItem>
        ) : (
          <MenuItem component={Link} href="/perfil" onClick={() => setAnchor(null)}>
            <ListItemIcon>
              <PersonOutlined fontSize="small" />
            </ListItemIcon>
            {es.account.profile}
          </MenuItem>
        )}
```

- [ ] **Step 6: Ejecutar las pruebas**

Run: `pnpm test src/features/twoFactor src/components/layout`
Expected: PASS (7 de `TwoFactorCard.test.tsx`, 2 de `UserMenu.test.tsx`).

- [ ] **Step 7: Comprobaciones y commit**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test`
Expected: todo en verde.

```bash
cd .. && git add web/src/features/twoFactor web/src/features/profile/ProfileView.tsx web/src/components/layout "web/src/app/(platform)/platform/seguridad" web/src/i18n/es.ts
git commit -m "$(cat <<'MSG'
feat(web): verificación en dos pasos en el perfil y en la seguridad de la plataforma

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 7: Cloudflare Turnstile en el alta y en la invitación pública de centros

**Files:**
- Create: `web/src/features/captcha/CaptchaField.tsx`, `web/src/test/turnstile.tsx`
- Test: `web/src/features/captcha/CaptchaField.test.tsx`
- Modify: `web/vitest.setup.ts`, `web/src/features/signup/{schemas.ts,schemas.test.ts,SignupWizard.tsx,SignupWizard.test.tsx}`, `web/src/features/centerInvitations/{publicApi.ts,PublicCenterWizard.tsx,PublicCenterInvitation.test.tsx,PublicCenterFlow.test.tsx}`, `web/src/i18n/es.ts` (`captcha`), `web/package.json`, `web/pnpm-lock.yaml`, `web/.env.example`

**Interfaces:**
- Consumes: `es.captcha` (este paso); `applyFieldErrors`, `toApiError`.
- Produces:
  - `CaptchaField({onToken: (token: string | null) => void, error?: string})`, con `role="group"` y nombre «Comprobación de seguridad»; `TURNSTILE_SITE_KEY`, `TURNSTILE_TEST_SITE_KEY` (`@/features/captcha/CaptchaField`);
  - variable nueva `NEXT_PUBLIC_TURNSTILE_SITE_KEY`;
  - `fakeTurnstile` (`@/test/turnstile`): `{autoSolve: boolean; mounts: number; expire(): void; clear(): void}`; el widget n.º 1 da `captcha-ok` y el n.º N, `captcha-ok-N`; `vitest.setup.ts` lo pone en lugar de la librería en todas las pruebas y lo limpia antes de cada una;
  - `signupSchema` con `captcha_token` (en `STEP_FIELDS[2]` y `emptySignup`); `type PublicCenterPayload = CenterStepPayload & {captcha_token: string}` (`publicApi.ts`);
  - `es.captcha.{label, required}`.

- [ ] **Step 1: Dependencia, texto y variable**

Run (desde `web/`): `pnpm add @marsidev/react-turnstile@^1.6.2`
Expected: `"@marsidev/react-turnstile": "^1.6.2"` en `dependencies`.

En `web/src/i18n/es.ts`, añadir antes de `legal: { termsTitle: …`:

```ts
  captcha: {
    label: 'Comprobación de seguridad',
    required: 'Completa la comprobación de seguridad.',
  },
```

En `web/.env.example`, añadir tras `NEXTAUTH_SECRET=…`:

```dotenv
# Cloudflare Turnstile (hito 7). Vacía en local: se usa la clave de pruebas de Cloudflare, que siempre acepta.
# Obligatoria en staging y producción (la API rechaza los tokens de la clave de pruebas).
NEXT_PUBLIC_TURNSTILE_SITE_KEY=
```

- [ ] **Step 2: Sustituto de Turnstile para las pruebas**

Crear `web/src/test/turnstile.tsx`:

```tsx
import type { TurnstileProps } from '@marsidev/react-turnstile'
import { useEffect } from 'react'

type Callbacks = Pick<TurnstileProps, 'onSuccess' | 'onExpire' | 'onError'>

let callbacks: Callbacks = {}

/**
 * Sustituto de `@marsidev/react-turnstile` en todas las pruebas (`vitest.setup.ts`): jsdom no carga el script de
 * Cloudflare. Cada widget montado resuelve la comprobación al momento: el primero con `captcha-ok` y los siguientes
 * (un `key` nuevo tras un error) con `captcha-ok-2`, `captcha-ok-3`… Con `autoSolve = false` no da token.
 */
export const fakeTurnstile = {
  autoSolve: true,
  mounts: 0,
  expire() {
    callbacks.onExpire?.('')
  },
  clear() {
    fakeTurnstile.autoSolve = true
    fakeTurnstile.mounts = 0
    callbacks = {}
  },
}

export function Turnstile({ onSuccess, onExpire, onError }: TurnstileProps) {
  useEffect(() => {
    callbacks = { onSuccess, onExpire, onError }
  }, [onSuccess, onExpire, onError])

  useEffect(() => {
    fakeTurnstile.mounts += 1
    const n = fakeTurnstile.mounts
    if (fakeTurnstile.autoSolve) onSuccess?.(n === 1 ? 'captcha-ok' : `captcha-ok-${n}`)
    // Solo al montarse, como el widget real.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  return <div data-testid="turnstile" />
}
```

Añadir al final de `web/vitest.setup.ts`:

```ts
// El widget de Cloudflare Turnstile no funciona en jsdom: todas las pruebas usan el sustituto de `src/test/turnstile`.
vi.mock('@marsidev/react-turnstile', () => import('./src/test/turnstile'))

beforeEach(async () => {
  const { fakeTurnstile } = await import('./src/test/turnstile')
  fakeTurnstile.clear()
})
```

- [ ] **Step 3: Escribir las pruebas que fallan**

Crear `web/src/features/captcha/CaptchaField.test.tsx`:

```tsx
import { act, render, screen } from '@testing-library/react'

import { es } from '@/i18n/es'
import { fakeTurnstile } from '@/test/turnstile'

import { CaptchaField } from './CaptchaField'

describe('CaptchaField', () => {
  it('entrega el token, lo anula al caducar y un widget nuevo (otra key) da otro', () => {
    const onToken = vi.fn()
    const { rerender } = render(<CaptchaField key={0} onToken={onToken} />)

    expect(onToken).toHaveBeenLastCalledWith('captcha-ok')

    act(() => fakeTurnstile.expire())
    expect(onToken).toHaveBeenLastCalledWith(null)

    rerender(<CaptchaField key={1} onToken={onToken} />)
    expect(onToken).toHaveBeenLastCalledWith('captcha-ok-2')
  })

  it('muestra el error asociado al grupo', () => {
    render(<CaptchaField onToken={vi.fn()} error={es.captcha.required} />)

    expect(screen.getByRole('group', { name: es.captcha.label })).toHaveAccessibleDescription(es.captcha.required)
  })
})
```

En `web/src/features/signup/schemas.test.ts`: añadir `'captcha_token',` al final de la lista de `expect.arrayContaining([...])` (tras `'accept_privacy',`) y `captcha_token: 'captcha-ok',` al objeto de «acepta un alta completa» (tras `accept_privacy: true,`).

En `web/src/features/signup/SignupWizard.test.tsx`: añadir `import { fakeTurnstile } from '@/test/turnstile'` tras el import de `ApiError`; en la primera prueba, sustituir el `expect.objectContaining({ plan: …, accept_terms: true, website: '' })` por:

```ts
      expect.objectContaining({
        plan: { pharmacies: 1, centers: 0, users: 1 },
        accept_terms: true,
        website: '',
        captcha_token: 'captcha-ok',
      })
```

y añadir antes de `it('muestra un aviso amable si el alta está limitada (429)', …)`:

```tsx
  it('sin la comprobación de seguridad resuelta no envía', async () => {
    fakeTurnstile.autoSolve = false
    renderWizard()
    await screen.findByTestId('plan-total')

    await fillAll()

    expect(await screen.findByText(es.captcha.required)).toBeInTheDocument()
    expect(post).not.toHaveBeenCalled()
  })

  it('un token rechazado se muestra junto al widget y el reintento lleva un token nuevo', async () => {
    const expired = 'La comprobación de seguridad ha caducado o no es válida. Vuelve a intentarlo.'
    post
      .mockRejectedValueOnce(new ApiError(422, 'VALIDATION_FAILED', 'x', { captcha_token: [expired] }))
      .mockResolvedValueOnce({ data: { data: { message: 'ok' } } })
    renderWizard()
    await screen.findByTestId('plan-total')

    await fillAll()

    expect(await screen.findByText(expired)).toBeInTheDocument()
    expect(fakeTurnstile.mounts).toBe(2)

    await userEvent.click(screen.getByRole('button', { name: es.signup.submit }))
    expect(post).toHaveBeenLastCalledWith('/public/signup', expect.objectContaining({ captcha_token: 'captcha-ok-2' }))
  })

  it('tras cualquier otro error también pide un token nuevo (503 de Cloudflare)', async () => {
    const unavailable = 'No se ha podido comprobar que no eres un robot. Inténtalo de nuevo en unos minutos.'
    post.mockRejectedValue(new ApiError(503, 'CAPTCHA_UNAVAILABLE', unavailable))
    renderWizard()
    await screen.findByTestId('plan-total')

    await fillAll()

    expect(await screen.findByText(unavailable)).toBeInTheDocument()
    expect(fakeTurnstile.mounts).toBe(2)
  })

```

En `web/src/features/centerInvitations/PublicCenterInvitation.test.tsx`: añadir `import { fakeTurnstile } from '@/test/turnstile'` tras el import de `makeCenterOptions`; en la prueba «exige el consentimiento del paso 7…», añadir `captcha_token: 'captcha-ok',` al cuerpo esperado tras `consentimiento: true,`; y añadir antes de `it('un 429 al enviar avisa de demasiadas peticiones y se puede reintentar', …)`:

```tsx
  it('sin la comprobación de seguridad resuelta no envía y lo dice junto al widget', async () => {
    fakeTurnstile.autoSolve = false
    renderPage()
    await fillUntilLastStep()
    await userEvent.click(screen.getByLabelText('Consentimiento'))

    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(screen.getByRole('group', { name: es.captcha.label })).toHaveAccessibleDescription(es.captcha.required)
    expect(post).not.toHaveBeenCalled()
  })

  it('un token rechazado se muestra junto al widget y el reintento lleva uno nuevo', async () => {
    const expired = 'La comprobación de seguridad ha caducado o no es válida. Vuelve a intentarlo.'
    post
      .mockRejectedValueOnce(new ApiError(422, 'VALIDATION_FAILED', 'x', { captcha_token: [expired] }))
      .mockResolvedValueOnce({ data: { data: { nombre_centro: 'Residencia Los Olivos' } } })
    renderPage()
    await fillUntilLastStep()
    await userEvent.click(screen.getByLabelText('Consentimiento'))

    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(await screen.findByText(expired)).toBeInTheDocument()
    expect(fakeTurnstile.mounts).toBe(2)
    expect(screen.getByRole('heading', { name: c.stepTitles[6] })).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.submit }))
    expect(post).toHaveBeenLastCalledWith(URL, expect.objectContaining({ captcha_token: 'captcha-ok-2' }))
    expect(await screen.findByText(t.doneBody('Residencia Los Olivos'))).toBeInTheDocument()
  })

  it('Cloudflare sin respuesta (503) avisa con el mensaje de la API y pide otro token', async () => {
    const unavailable = 'No se ha podido comprobar que no eres un robot. Inténtalo de nuevo en unos minutos.'
    post.mockRejectedValue(new ApiError(503, 'CAPTCHA_UNAVAILABLE', unavailable))
    renderPage()
    await fillUntilLastStep()
    await userEvent.click(screen.getByLabelText('Consentimiento'))

    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(await screen.findByText(unavailable)).toBeInTheDocument()
    expect(fakeTurnstile.mounts).toBe(2)
  })

```

En `web/src/features/centerInvitations/PublicCenterFlow.test.tsx`, en la primera prueba, añadir tras `expect(body.consentimiento).toBe(true)`:

```ts
    expect(body.captcha_token).toBe('captcha-ok')
```

- [ ] **Step 4: Ejecutarlas y ver que fallan**

Run: `pnpm test src/features/captcha src/features/signup src/features/centerInvitations`
Expected: FAIL: «Failed to resolve import "./CaptchaField"», los cuerpos enviados no llevan `captcha_token` y no aparece «Completa la comprobación de seguridad.».

- [ ] **Step 5: El widget**

Crear `web/src/features/captcha/CaptchaField.tsx`:

```tsx
'use client'

import { Turnstile } from '@marsidev/react-turnstile'
import { FormHelperText, Stack } from '@mui/material'
import { useId } from 'react'

import { es } from '@/i18n/es'

/** Clave de pruebas de Cloudflare (siempre acepta). Solo sirve en local, donde la API no tiene secreto. */
export const TURNSTILE_TEST_SITE_KEY = '1x00000000000000000000AA'
export const TURNSTILE_SITE_KEY = process.env.NEXT_PUBLIC_TURNSTILE_SITE_KEY || TURNSTILE_TEST_SITE_KEY

type Props = {
  /** `null` mientras no hay token válido (cargando, caducado o con error). */
  onToken: (token: string | null) => void
  error?: string
}

/**
 * Cloudflare Turnstile (spec §4.6) para el alta y la invitación pública; el token viaja como `captcha_token`. Es de
 * un solo uso: tras cualquier error de la API quien lo monta cambia su `key` (widget nuevo, token nuevo).
 */
export function CaptchaField({ onToken, error }: Props) {
  const errorId = useId()

  return (
    <Stack spacing={0.5} role="group" aria-label={es.captcha.label} aria-describedby={error ? errorId : undefined}>
      <Turnstile
        siteKey={TURNSTILE_SITE_KEY}
        options={{ language: 'es', theme: 'light', size: 'flexible' }}
        onSuccess={token => onToken(token)}
        onExpire={() => onToken(null)}
        onError={() => onToken(null)}
      />
      {error && (
        <FormHelperText id={errorId} error>
          {error}
        </FormHelperText>
      )}
    </Stack>
  )
}
```

- [ ] **Step 6: Alta (`/registro`)**

En `web/src/features/signup/schemas.ts`:
- en `signupSchema`, tras `website: z.string().optional(),`, añadir:

```ts
  /** Token de Cloudflare Turnstile (hito 7): lo rellena `CaptchaField`, no la persona. */
  captcha_token: z.string().min(1, es.captcha.required),
```

- en `STEP_FIELDS`, el tercer paso pasa a `['owner.name', 'owner.last_name', 'owner.email', 'accept_terms', 'accept_privacy', 'captcha_token']`;
- en `emptySignup`, añadir `captcha_token: '',` tras `website: '',`.

En `web/src/features/signup/SignupWizard.tsx`:
- añadir el import tras el de `usePricing`: `import { CaptchaField } from '@/features/captcha/CaptchaField'`;
- sustituir `const { control, register, handleSubmit, trigger, setError, formState } = useForm<SignupInput>({` por:

```tsx
  // Cambiarla monta un widget de Turnstile nuevo: el token es de un solo uso.
  const [captchaKey, setCaptchaKey] = useState(0)
  const { control, register, handleSubmit, trigger, setError, setValue, formState } = useForm<SignupInput>({
```

- en el `catch` de `onSubmit`, justo tras `const apiError = toApiError(error)`, añadir:

```tsx
      // El token ya se ha gastado (o caducado): cualquier reintento necesita otro.
      setValue('captcha_token', '')
      setCaptchaKey(key => key + 1)
```

- en el paso 3 (el `Stack` con `display: step === 2 ? 'flex' : 'none'`), tras el `.map` de las casillas de condiciones y privacidad y antes del `</Stack>` que lo cierra, añadir:

```tsx
        {step === 2 && (
          <CaptchaField
            key={captchaKey}
            // Sin validar al llegar el token: el error de la API («ha caducado…») sigue a la vista hasta reintentar.
            onToken={token => setValue('captcha_token', token ?? '')}
            error={err('captcha_token')?.message}
          />
        )}
```

(El cuerpo enviado ya es `values`, así que `captcha_token` viaja solo; un 422 `captcha_token` lo pinta `applyFieldErrors` porque está en `SIGNUP_FIELDS` y lleva al paso 3.)

- [ ] **Step 7: Invitación pública de centros**

En `web/src/features/centerInvitations/publicApi.ts`, sustituir:

```ts
export function useSubmitPublicCenter(token: string) {
  return useMutation({
    /** `toCenterPayload(values, 'public')` de 4B: sin `status` ni `pharmacy_ids`, con `consentimiento`. */
    mutationFn: async (payload: CenterStepPayload) =>
```

por:

```ts
/** `toCenterPayload(values, 'public')` de 4B (sin `status` ni `pharmacy_ids`, con `consentimiento`) y el token de Turnstile. */
export type PublicCenterPayload = CenterStepPayload & { captcha_token: string }

export function useSubmitPublicCenter(token: string) {
  return useMutation({
    mutationFn: async (payload: PublicCenterPayload) =>
```

En `web/src/features/centerInvitations/PublicCenterWizard.tsx`:
- añadir `import { CaptchaField } from '@/features/captcha/CaptchaField'` como primer import de `@/features/…`;
- tras `const { fieldsRef, headingRef, focusFirstError, focusStep } = useStepFocus()`, añadir:

```tsx
  // Turnstile (hito 7) solo en el último paso: fuera del formulario de 4B, que comparte el asistente interno.
  const [captchaKey, setCaptchaKey] = useState(0)
  const [captchaToken, setCaptchaToken] = useState<string | null>(null)
  const [captchaError, setCaptchaError] = useState<string | null>(null)
```

- en `goTo`, añadir como primeras líneas:

```tsx
    // Al salir del último paso el widget se desmonta y su token deja de servir.
    if (next !== LAST) setCaptchaToken(null)
```

- sustituir `send` entero por:

```tsx
  const send = async () => {
    setFormError(null)
    setCaptchaError(null)
    const invalid = firstInvalidStep(getValues(), CTX)

    if (invalid !== null) {
      goTo(invalid)
      validate(invalid)

      return
    }

    if (!captchaToken) {
      setCaptchaError(es.captcha.required)

      return
    }

    try {
      const result = await submit.mutateAsync({
        ...toCenterPayload(getValues(), 'public'),
        captcha_token: captchaToken,
      })
      onDone(result.nombre_centro)
    } catch (error) {
      const apiError = toApiError(error)
      // El token ya se ha gastado (o caducado): cualquier reintento necesita otro (widget nuevo).
      setCaptchaToken(null)
      setCaptchaKey(key => key + 1)

      if (apiError.status === 404 || apiError.status === 410) {
        onGone(apiError)

        return
      }

      const captchaMessage = apiError.fieldErrors.captcha_token?.[0]
      if (captchaMessage) {
        setCaptchaError(captchaMessage)

        return
      }

      // Un único POST con los 7 pasos: se vuelve al primer paso con errores (el consentimiento es del 7).
      const first = applyCenterErrors(apiError, setError)
      if (first !== null) {
        goTo(first)
        focusFirstError()

        return
      }

      setFormError(apiError.status === 429 ? t.tooMany : apiError.message)
    }
  }
```

- sustituir el bloque del texto de consentimiento:

```tsx
        {step === LAST && (
          <Typography variant="body2" color="text.secondary">
            {t.consentText(invitation.tenant_name)}
          </Typography>
        )}
```

por:

```tsx
        {step === LAST && (
          <>
            <Typography variant="body2" color="text.secondary">
              {t.consentText(invitation.tenant_name)}
            </Typography>
            <CaptchaField key={captchaKey} onToken={setCaptchaToken} error={captchaError ?? undefined} />
          </>
        )}
```

- [ ] **Step 8: Ejecutar las pruebas**

Run: `pnpm test src/features/captcha src/features/signup src/features/centerInvitations`
Expected: PASS (2 de `CaptchaField.test.tsx`; las existentes y las nuevas del alta y de la invitación).

- [ ] **Step 9: Comprobaciones y commit**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test`
Expected: todo en verde (ninguna otra prueba monta el widget real: lo sustituye `vitest.setup.ts`).

```bash
cd .. && git add web/package.json web/pnpm-lock.yaml web/.env.example web/vitest.setup.ts web/src/test/turnstile.tsx web/src/features/captcha web/src/features/signup web/src/features/centerInvitations web/src/i18n/es.ts
git commit -m "$(cat <<'MSG'
feat(web): Cloudflare Turnstile en el alta y en la invitación pública de centros

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 8: Restablecer la verificación desde la ficha de usuario y tipo de ficha «Cliente» en la auditoría

**Files:**
- Modify: `web/src/lib/api/types.ts` (`TenantUser`, `AuditSubjectType`), `web/src/test/fixtures.ts` (`makeUser`), `web/src/features/users/{api.ts,UserDetail.tsx,UserDetail.test.tsx}`, `web/src/features/audit/{labels.ts,labels.test.ts}`, `web/src/i18n/es.ts` (`users`, `audit.subjectTypes`)

**Interfaces:**
- Consumes: `OWNER_ROLE` (`@/lib/auth/roles`), `ConfirmDialog`, `userKeys`.
- Produces: `TenantUser.two_factor_enabled: boolean` (`makeUser()` con `false`); `useResetTwoFactor(id: number)` (`mutateAsync()` → `void`; invalida `userKeys.detail(id)` y `userKeys.lists` en `onSettled`); `AuditSubjectType` con `'tenant'`; `AUDIT_SUBJECT_TYPES` con `'tenant'` al final; `subjectHref` → `null` para `tenant`; textos `es.users.{actions.resetTwoFactor, twoFactor, twoFactorOn, twoFactorOff, resetTwoFactorTitle, resetTwoFactorConfirm(name), twoFactorReset}` y `es.audit.subjectTypes.tenant`.

- [ ] **Step 1: Tipos, fixture y textos**

En `web/src/lib/api/types.ts`:
- en `TenantUser`, tras `has_password: boolean`, añadir:

```ts
  /** Verificación en dos pasos activada (hito 7): la trae todo `UserResource` (`/users`, `/users/{id}`, `/me`). */
  two_factor_enabled: boolean
```

- sustituir la definición de `AuditSubjectType` (y su comentario) por:

```ts
/** Tipos de ficha de la auditoría (spec 6C §3.1). `auth`: accesos (logins); `tenant`: el propio cliente (hito 7). */
export type AuditSubjectType = 'pharmacy' | 'user' | 'role' | 'center' | 'shipment' | 'incident' | 'auth' | 'tenant'
```

En `web/src/test/fixtures.ts`, en `makeUser`, añadir `two_factor_enabled: false,` tras `has_password: true,`.

En `web/src/i18n/es.ts`:
- en `users`, sustituir `actions: { activate: 'Activar', deactivate: 'Desactivar', resendInvite: 'Reenviar invitación' },` por:

```ts
    actions: {
      activate: 'Activar',
      deactivate: 'Desactivar',
      resendInvite: 'Reenviar invitación',
      resetTwoFactor: 'Restablecer verificación en dos pasos',
    },
```

- en `users`, tras `resendThrottled: …,`, añadir:

```ts
    twoFactor: 'Verificación en dos pasos',
    twoFactorOn: 'Activada',
    twoFactorOff: 'Desactivada',
    resetTwoFactorTitle: 'Restablecer verificación en dos pasos',
    resetTwoFactorConfirm: (name: string) =>
      `Se borrará la verificación en dos pasos de ${name} y se cerrarán todas sus sesiones. Si su rol la exige, tendrá que configurarla de nuevo al entrar. ¿Continuar?`,
    twoFactorReset: 'Verificación en dos pasos restablecida. Se han cerrado sus sesiones.',
```

- en `audit.subjectTypes`, añadir `tenant: 'Cliente',` tras `auth: 'Acceso',` (el orden de las claves es el del filtro).

- [ ] **Step 2: Escribir las pruebas que fallan**

En `web/src/features/audit/labels.test.ts`:
- en «enlace a la ficha solo si el tipo tiene página y hay id», añadir:

```ts
    expect(subjectHref({ type: 'tenant', id: 1, label: 'Farmacias Ruzafa' })).toBeNull()
```

- en «los autores borrados llevan «(eliminado)» y los tipos de ficha, su etiqueta», añadir al final:

```ts
    expect(SUBJECT_TYPE_OPTIONS).toContainEqual({ value: 'tenant', label: 'Cliente' })
```

En `web/src/features/users/UserDetail.test.tsx`:
- añadir `const resetTwoFactor = vi.fn()` tras `const removeUser = vi.fn()`;
- en el `vi.mock('./api', …)`, añadir `useResetTwoFactor: () => ({ mutateAsync: resetTwoFactor, isPending: false }),` tras `useDeleteUser`;
- añadir antes del `})` que cierra `describe('UserDetail', …)`:

```tsx
  describe('restablecer la verificación en dos pasos', () => {
    it('el Titular la restablece a otro usuario que la tiene activada, con confirmación', async () => {
      present({ two_factor_enabled: true })
      resetTwoFactor.mockResolvedValue(undefined)
      render(<UserDetail id={5} />)

      expect(screen.getByText(t.twoFactorOn)).toBeInTheDocument()
      await userEvent.click(screen.getByRole('button', { name: t.actions.resetTwoFactor }))
      const dialog = screen.getByRole('dialog')
      expect(dialog).toHaveTextContent(t.resetTwoFactorConfirm('Luis Pérez'))
      await userEvent.click(within(dialog).getByRole('button', { name: t.actions.resetTwoFactor }))

      expect(resetTwoFactor).toHaveBeenCalled()
      expect(enqueueSnackbar).toHaveBeenCalledWith(t.twoFactorReset, { variant: 'success' })
    })

    it('no se ofrece sin verificación activa, a uno mismo ni a quien no es Titular', () => {
      present({ two_factor_enabled: false })
      const { unmount } = render(<UserDetail id={5} />)
      expect(screen.getByText(t.twoFactorOff)).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: t.actions.resetTwoFactor })).not.toBeInTheDocument()
      unmount()

      present({ id: 1, two_factor_enabled: true })
      const self = render(<UserDetail id={1} />)
      expect(screen.queryByRole('button', { name: t.actions.resetTwoFactor })).not.toBeInTheDocument()
      self.unmount()

      account = makeAccount({ roles: ['Farmacéutico'], permissions: ['users.view', 'users.update', 'users.delete'] })
      present({ two_factor_enabled: true })
      render(<UserDetail id={5} />)
      expect(screen.queryByRole('button', { name: t.actions.resetTwoFactor })).not.toBeInTheDocument()
    })

    it('muestra el motivo de la API si lo rechaza (403 techo, 422 ya restablecida)', async () => {
      present({ two_factor_enabled: true })
      resetTwoFactor.mockRejectedValue(
        new ApiError(422, 'INVALID_TRANSITION', 'Este usuario no tiene activada la verificación en dos pasos.')
      )
      render(<UserDetail id={5} />)

      await userEvent.click(screen.getByRole('button', { name: t.actions.resetTwoFactor }))
      await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: t.actions.resetTwoFactor }))

      expect(enqueueSnackbar).toHaveBeenCalledWith('Este usuario no tiene activada la verificación en dos pasos.', {
        variant: 'error',
      })
    })
  })
```

- [ ] **Step 3: Ejecutarlas y ver que fallan**

Run: `pnpm test src/features/users/UserDetail.test.tsx src/features/audit/labels.test.ts`
Expected: FAIL: no hay botón «Restablecer verificación en dos pasos» ni texto «Activada», y `SUBJECT_TYPE_OPTIONS` no tiene `tenant`.

- [ ] **Step 4: Auditoría**

En `web/src/features/audit/labels.ts`:
- añadir `'tenant',` al final de `AUDIT_SUBJECT_TYPES` (tras `'auth',`);
- sustituir:

```ts
/** Página de cada tipo de ficha; `auth` no tiene. */
const SUBJECT_PATHS: Record<Exclude<AuditSubjectType, 'auth'>, string> = {
```

por:

```ts
/** Tipos de ficha sin página en la web: accesos y el propio cliente (`tenant.exported`). */
type SubjectWithoutPage = 'auth' | 'tenant'

/** Página de cada tipo de ficha; `auth` y `tenant` no tienen. */
const SUBJECT_PATHS: Record<Exclude<AuditSubjectType, SubjectWithoutPage>, string> = {
```

- en `subjectHref`, sustituir `if (subject.type === 'auth' || subject.id === null) return null` por:

```ts
  if (subject.type === 'auth' || subject.type === 'tenant' || subject.id === null) return null
```

- [ ] **Step 5: Restablecer desde la ficha**

En `web/src/features/users/api.ts`, añadir antes de `export function useDeleteUser`:

```ts
/** `DELETE /users/{id}/two-factor` (204; solo Titular): borra su verificación y cierra todas sus sesiones. */
export function useResetTwoFactor(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async () => {
      await api.delete(`/users/${id}/two-factor`)
    },
    // También si falla: un 422 INVALID_TRANSITION dice que la ficha estaba desfasada.
    onSettled: () => {
      void queryClient.invalidateQueries({ queryKey: userKeys.detail(id) })
      void queryClient.invalidateQueries({ queryKey: userKeys.lists })
    },
  })
}
```

En `web/src/features/users/UserDetail.tsx`:
- añadir `import { OWNER_ROLE } from '@/lib/auth/roles'` antes del import de `usePermissions`, y `useResetTwoFactor` al import de `./api`: `import { useDeleteUser, useResetTwoFactor, useUser, useUserAction, type UserAction } from './api'`;
- `type Confirming = 'deactivate' | 'delete' | 'resetTwoFactor' | null`;
- tras `const remove = useDeleteUser(id)`, añadir `const resetTwoFactor = useResetTwoFactor(id)`;
- tras `const canUpdate = can('users.update')`, añadir:

```tsx
  // Solo un Titular restablece la verificación de otro (contrato 7A-1); la propia se gestiona desde el perfil.
  const canResetTwoFactor = !!session?.account?.roles.includes(OWNER_ROLE) && !isSelf && user.two_factor_enabled
```

- antes de `const address = [user.address, …`, añadir:

```tsx
  const onResetTwoFactor = async () => {
    try {
      await resetTwoFactor.mutateAsync()
      enqueueSnackbar(t.twoFactorReset, { variant: 'success' })
    } catch (e) {
      // 403 con el motivo (techo de privilegios) o 422 si ya no la tenía activada: el mensaje de la API.
      enqueueSnackbar(toApiError(e).message, { variant: 'error' })
    } finally {
      setConfirming(null)
    }
  }
```

- en la barra de botones, antes de `{can('users.delete') && !isSelf && (`, añadir:

```tsx
          {canResetTwoFactor && (
            <Button variant="outlined" color="warning" onClick={() => setConfirming('resetTwoFactor')}>
              {t.actions.resetTwoFactor}
            </Button>
          )}
```

- en la tarjeta «Acceso», tras `<Typography mb={2}>{user.role ?? t.noRole}</Typography>`, añadir:

```tsx
              <Typography variant="body2" color="text.secondary">
                {t.twoFactor}
              </Typography>
              <Typography mb={2}>{user.two_factor_enabled ? t.twoFactorOn : t.twoFactorOff}</Typography>
```

- antes del `<ConfirmDialog open={confirming === 'delete'} …`, añadir:

```tsx
      <ConfirmDialog
        open={confirming === 'resetTwoFactor'}
        title={t.resetTwoFactorTitle}
        message={t.resetTwoFactorConfirm(name)}
        confirmLabel={t.actions.resetTwoFactor}
        color="warning"
        loading={resetTwoFactor.isPending}
        onConfirm={() => void onResetTwoFactor()}
        onClose={() => setConfirming(null)}
      />
```

- [ ] **Step 6: Ejecutar las pruebas**

Run: `pnpm test src/features/users src/features/audit`
Expected: PASS.

- [ ] **Step 7: Comprobaciones y commit**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test`
Expected: todo en verde.

```bash
cd .. && git add web/src/lib/api/types.ts web/src/test/fixtures.ts web/src/features/users web/src/features/audit web/src/i18n/es.ts
git commit -m "$(cat <<'MSG'
feat(web): restablecer la verificación en dos pasos desde la ficha y tipo de ficha Cliente en la auditoría

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 9: CLAUDE.md, comprobaciones completas y prueba en el navegador

**Files:**
- Modify: `CLAUDE.md` (raíz)

**Interfaces:**
- Consumes: todo lo anterior y la API de 7A-1 terminada.
- Produces: reglas de la web del hito 7 documentadas.

- [ ] **Step 1: Actualizar `CLAUDE.md`**

En «Reglas de la web»:

- En la línea «Grupos de rutas: …», sustituir `La protección se hace en los layouts de servidor, no en middleware/proxy.` por:

```markdown
La protección se hace en los layouts de servidor, no en middleware/proxy (`src/proxy.ts` solo pone la CSP). `(setup)/configurar-verificacion` (`requireTwoFactorSetupSession`) queda fuera de los dos grupos.
```

- Al final de la línea «Sesión: el callback `jwt` …», añadir:

```markdown
 En las páginas públicas (`isPublicPath`: `/registro`, `/invitacion-centro`, `/legal`) `SessionGuard` no expulsa a nadie.
```

- En la línea «Páginas públicas en `src/app/(public)` …», añadir al final:

```markdown
 Los formularios públicos que envían datos llevan Turnstile (ver «CAPTCHA»).
```

- En la línea «Auditoría (`src/features/audit/` …», sustituir `La ficha enlaza con \`subjectHref\` (no \`auth\` ni sin id).` por `La ficha enlaza con \`subjectHref\` (no \`auth\`, \`tenant\` ni sin id).`

- Añadir al final de «Reglas de la web»:

```markdown
- Cabeceras (hito 7): las fijas en `next.config.ts` (`SECURITY_HEADERS` de `src/lib/security/headers.ts`, sin alias `@/` porque lo carga Next fuera del empaquetador); la CSP, con un nonce por petición, en `src/proxy.ts` (`buildCsp`). Todo origen externo nuevo (script, imagen, iframe, `fetch`) se añade en `buildCsp` y en `headers.test.ts`; nunca `'unsafe-inline'` en `script-src`. `FILES_ORIGIN` (en ejecución) es el bucket de archivos para `img-src`. `next build` falla sin `NEXT_PUBLIC_API_URL` (`requireApiUrl`; `next typegen` no la exige); `API_URL` vive en `src/lib/api/url.ts`.
- Verificación en dos pasos (hito 7, contrato 7A-1): la sesión trae `two_factor: {enabled, required}`; con `needsTwoFactorSetup(account)` el token es de solo configuración y `requireTenantSession`/`requirePlatformSession`/`redirectIfAuthenticated` llevan a `/configurar-verificacion` (nunca pintar `AppShell` ni pedir otra ruta con ese token). Login: proveedor `credentials` (si la API pide el código, el error es `TWO_FACTOR_CHALLENGE:<reto>`, que lee `challengeFromError`) y `two-factor` (`code` o `recovery_code`). Al confirmar, si la API devuelve `token`, `update({accessToken})`: el callback `jwt` solo lo acepta si `/auth/me` responde con el mismo usuario. Todo en `src/features/twoFactor/`: `TwoFactorSetupFlow` (QR en SVG generado en el navegador con `qrcode`, nunca un servicio externo; compartido por la página obligatoria y el perfil), `RecoveryCodes` (se muestran una sola vez: copiar o descargar), `TwoFactorCard` (perfil y `/platform/seguridad`, la «Seguridad de la cuenta» del Super-administrador) y `PasswordPromptDialog` (regenerar y desactivar piden la contraseña; un 422 `password` se queda en el campo). Restablecer la de otro usuario: botón en su ficha solo con el rol Titular, si no es uno mismo y `two_factor_enabled`.
- CAPTCHA (hito 7): `CaptchaField` (`src/features/captcha/`, Cloudflare Turnstile) en el último paso de `/registro` y de la invitación pública; el token viaja como `captcha_token`. Es de un solo uso: tras **cualquier** error de la API se cambia la `key` del widget (no `ref.reset()`: React Compiler no deja leer refs en `handleSubmit`). Un 422 `captcha_token` se pinta junto al widget; sin token no se envía. `NEXT_PUBLIC_TURNSTILE_SITE_KEY` (vacía en local = clave de pruebas de Cloudflare). En Vitest la librería la sustituye siempre `src/test/turnstile.tsx` (`fakeTurnstile`: `autoSolve`, `mounts`, `expire()`; el widget n.º 1 da `captcha-ok` y el n.º N `captcha-ok-N`).
```

- [ ] **Step 2: Comprobaciones completas**

Run (desde `web/`): `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build`
Expected: todo en verde; `pnpm build` lista `/configurar-verificacion` y `/platform/seguridad` (dinámicas) y `ƒ Proxy (Middleware)`. Después, `pnpm audit --prod` → sin vulnerabilidades altas o críticas en las dependencias nuevas (`qrcode`, `@marsidev/react-turnstile`, `sharp`); si aparece alguna, anotarla en el informe para 7B (que añade `pnpm audit --prod` a la CI) sin cambiar versiones fuera de las de la spec.

- [ ] **Step 3: Commit**

```bash
cd .. && git add CLAUDE.md
git commit -m "$(cat <<'MSG'
docs: reglas de la web del hito 7 (cabeceras, verificación en dos pasos y CAPTCHA) en CLAUDE.md

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

Si `pnpm format` cambió archivos de tareas anteriores, añadirlos antes en un commit `style(web): formato de Prettier` con el mismo trailer.

- [ ] **Step 4: Prueba en el navegador (spec §7 «Web») — la hace el controlador**

Requisitos: API de 7A-1 en `http://localhost:8001` (`php artisan serve --port=8001`), `php artisan queue:work` en otra terminal y la web con `pnpm dev`. **No ejecutar ningún comando destructivo contra `gesfar`**: comprobar en `api/.env` que `DB_DATABASE=gesfar` es la de desarrollo y limitarse a acciones por la interfaz (las migraciones de 7A-1 las aplica quien ejecute ese plan, no esta tarea). Si hace falta un cliente, `php artisan db:seed --class=LocalDemoSeeder` (solo añade). En local la API no tiene `TURNSTILE_SECRET_KEY` y acepta cualquier token; la web usa la clave de pruebas de Cloudflare.

Para generar los códigos de la app sin móvil, con el secreto que muestra la página (sin espacios):

```bash
python3 -c 'import base64,hmac,hashlib,struct,time,sys;k=base64.b32decode(sys.argv[1].replace(" ","").upper());h=hmac.new(k,struct.pack(">Q",int(time.time())//30),hashlib.sha1).digest();o=h[-1]&15;print("%06d"%((struct.unpack(">I",h[o:o+4])[0]&0x7fffffff)%1000000))' SECRETO
```

1. **Obligatoria (Titular sin verificación):** entrar con el Titular → `/configurar-verificacion` (sin menú ni campana). Escribir a mano `/albaranes`, `/suscripcion` y `/login` → vuelven a `/configurar-verificacion`. «Empezar» → QR y clave; un código mal → error en el campo; el bueno → «Verificación en dos pasos activada» y 10 códigos; «Descargar» baja `gesfar-codigos-recuperacion.txt`; «He guardado los códigos» → `/` con menú y campana, y la campana carga (el token nuevo funciona: sin 403 en la pestaña Red). Recargar la página: la sesión sigue.
2. **Login en dos pasos:** cerrar sesión y entrar → pide el código; `12345` → error de formato sin petición; un código incorrecto → «El código no es correcto.»; «Usar un código de recuperación» con uno de los descargados escrito en minúsculas y con un guion → entra; repetir con el mismo código → «El código de recuperación no es correcto o ya se ha usado.». Esperar más de 5 minutos en el paso del código y enviar → vuelve al email con «La verificación ha caducado…».
3. **Perfil:** «Verificación en dos pasos» activada y obligatoria (sin «Desactivar»); «Generar códigos nuevos» con una contraseña mal → error en el campo; con la buena → códigos nuevos. Con un usuario sin `roles.manage` ni rol Titular: «Activar» → flujo completo dentro de la tarjeta; «Desactivar» con su contraseña → «Desactivada».
4. **Restablecer:** como Titular, en la ficha de ese usuario sale «Verificación en dos pasos: Activada» y «Restablecer verificación en dos pasos» → confirmación → aviso; en la otra ventana, ese usuario sale al login en su siguiente petición. El botón no sale en la propia ficha ni para un Farmacéutico con `users.update`.
5. **Super-administrador:** entrar → `/configurar-verificacion`; tras configurarla, `/platform`; en su menú «Seguridad de la cuenta» → `/platform/seguridad` con la tarjeta (sin «Desactivar»).
6. **Turnstile:** en `/registro`, el widget aparece en el paso 3 («Tus datos») y el alta se completa; en la invitación pública de un centro, el widget aparece en el paso 7 y el envío funciona. En `/registro` con una sesión revocada en el navegador (borrar el token en la API con `/auth/logout` desde otra pestaña), la página no salta al login.
7. **Cabeceras y CSP:** con la consola abierta, sin errores «Refused to …» de CSP en: login, panel, ficha de un centro con mapa (teselas de OpenStreetMap), foto de un albarán y avatar (URL firmada), el widget de Turnstile y el paso a Stripe Checkout desde `/suscripcion`. En la pestaña Red, la respuesta de `/login` trae `Content-Security-Policy` con `nonce-…` y `'unsafe-eval'` (solo en desarrollo), `Strict-Transport-Security: max-age=31536000; includeSubDomains` y `X-Content-Type-Options: nosniff`.
8. **Auditoría:** en `/auditoria`, el filtro «Tipo de ficha» ofrece «Cliente»; los eventos «Verificación en dos pasos activada/restablecida» y «Código de verificación incorrecto» de los pasos anteriores aparecen con su etiqueta.

---

## Cobertura de la especificación (§4.6 y §7 «Web»)

| Spec | Tarea y prueba |
|---|---|
| §4.6 Login en dos pasos: si la API devuelve `two_factor: true`, el formulario pide el código o uno de recuperación y completa con `POST /auth/two-factor` desde `authorize` | Tareas 3 (`options.test.ts`) y 4 (`LoginForm.test.tsx`) |
| §4.6 Perfil: activar (QR con `qrcode` en el navegador, secreto para copiar), confirmar, códigos una vez (descargar o copiar), regenerar y desactivar si no es obligatoria | Tareas 5 (`qr.test.ts`, `RecoveryCodes.test.tsx`, `TwoFactorSetupFlow.test.tsx`) y 6 (`TwoFactorCard.test.tsx`) |
| §4.6 Obligatoria: el layout `(app)` y el de plataforma llevan a `/configurar-verificacion` y no dejan salir hasta confirmarla | Tareas 2 (`session.test.ts`) y 5 (página); navegador, tarea 9 |
| Contrato 7A-1: el token de configuración se sustituye por `data.token` y la sesión lo usa | Tareas 3 (`options.test.ts`) y 5 (`TwoFactorSetupFlow.test.tsx`) |
| §4.6 Usuarios: «Restablecer verificación en dos pasos» en la ficha (Titular), con confirmación | Tarea 8 (`UserDetail.test.tsx`) |
| §4.6 Turnstile en alta, solicitud de demostración e invitación pública; token como `captcha_token` | Tarea 7 (`SignupWizard.test.tsx`, `PublicCenterInvitation.test.tsx`, `PublicCenterFlow.test.tsx`, `CaptchaField.test.tsx`); la demostración no tiene formulario en este repo (desviación 7) |
| §4.6 Cabeceras: CSP (`default-src`, `connect-src`, `img-src`, `frame-src`, `script-src` con nonce), HSTS sin `preload`, `nosniff`, `Referrer-Policy`, `Permissions-Policy` | Tarea 1 (`headers.test.ts`, `proxy.test.ts`, `next start` + `curl`) y navegador |
| §4.6 `NEXT_PUBLIC_API_URL` obligatoria: el build falla sin ella | Tarea 1 (`headers.test.ts`, paso 10) |
| §4.6 `sharp` como dependencia de producción | Tarea 1, paso 1 |
| §4.6 `SessionGuard` no expulsa al login en `(public)` | Tarea 2 (`SessionGuard.test.tsx`, `publicPaths.test.ts`) |
| Contrato 7A-1 (auditoría): tipo de ficha `tenant` «Cliente» en el filtro | Tarea 8 (`labels.test.ts`) |
| §7 Web: login con código, configuración en el perfil, bloqueo hasta configurarla, restablecer desde la ficha, Turnstile en los formularios públicos, cabeceras | Tareas 1–8 y navegador (tarea 9, paso 4) |

## Variables de entorno nuevas (para 7B)

| Variable | Dónde | Valor en producción |
|---|---|---|
| `NEXT_PUBLIC_TURNSTILE_SITE_KEY` | Vercel (build: se incrusta) | clave pública del widget de Turnstile del dominio (staging: la suya) |
| `FILES_ORIGIN` | Vercel (ejecución del proxy) | origen del bucket de archivos de ese entorno, p. ej. `https://<bucket>.s3.eu-south-2.amazonaws.com` |
| `NEXT_PUBLIC_API_URL` | Vercel (build) | ya existía; ahora el build falla sin ella |

Recordatorio para el runbook de instalación (7B/7C): la web de marketing que envía `POST /public/demo-requests` debe montar Turnstile y enviar `captcha_token` antes de desplegar 7A-1.

## Autorrevisión

1. **Cobertura:** cada punto de §4.6 y la parte web de §7 tiene tarea (tabla anterior); la solicitud de demostración no tiene formulario en el repo (desviación 7). Nada de API, Docker ni CI.
2. **Marcadores:** ningún «TBD», «TODO» ni «como en la tarea N»; todo paso de código lleva el código completo o la sustitución exacta, copiados de una copia de `web/` donde pasaron `prettier --check`, `eslint`, `pnpm typecheck`, las 934 pruebas y `pnpm build`.
3. **Coherencia de nombres y firmas:** `needsTwoFactorSetup`, `homePath`, `challengeFromError`, `TWO_FACTOR_SETUP_PATH`, `CHALLENGE_PREFIX` (tarea 2) iguales en `session.ts`, `options.ts`, `LoginForm` y la página; `requireTwoFactorSetupSession`; proveedores `credentials` y `two-factor` y códigos `INVALID_TWO_FACTOR_CODE`/`INVALID_RECOVERY_CODE`/`TWO_FACTOR_CHALLENGE_EXPIRED` iguales en `options.ts`, `loginErrors.ts` y `TwoFactorChallengeForm`; `totpCodeSchema`/`TwoFactorCodeInput` (tarea 4) en `TwoFactorSetupFlow` (tarea 5); `useStartTwoFactor`, `useConfirmTwoFactor`, `useRegenerateRecoveryCodes`, `useDisableTwoFactor`, `TwoFactorSetupWithQr` (tarea 5) en la tarjeta (tarea 6); `CaptchaField({onToken, error})` + `key` y `fakeTurnstile.{autoSolve, mounts, expire, clear}` (tarea 7); `useResetTwoFactor(id)` (tarea 8).
4. **Review Focus:** las cinco líneas tienen su prueba en la tarea dueña del código (2 y 9; 3 y 5; 3 y 4; 7; 1 y 9).
