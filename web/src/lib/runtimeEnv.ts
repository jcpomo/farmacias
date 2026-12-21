/**
 * Configuración pública leída al arrancar (hito 8, spec §4.2): una sola imagen sirve staging y producción. El servidor
 * la lee de `process.env` (`API_URL`, `TURNSTILE_SITE_KEY`, `APP_RELEASE`) y el navegador de `window.__GESFAR_ENV__`,
 * que pinta el layout raíz (`RuntimeEnvScript`). Solo valores públicos: nunca secretos.
 *
 * Sin alias `@/` ni validaciones de arranque (esas van en `startupCheck.ts`, solo en el servidor): lo importa el
 * código del cliente.
 */

export type PublicEnv = {
  apiUrl: string
  turnstileSiteKey: string
  /** Versión desplegada (SHA de la imagen); `null` en local. */
  release: string | null
}

declare global {
  interface Window {
    __GESFAR_ENV__?: PublicEnv
  }
}

type Env = Record<string, string | undefined>

/** URL de la API en local (`php artisan serve --port=8001`) y en las pruebas. */
export const DEFAULT_API_URL = 'http://localhost:8001/api'
/** Clave de pruebas de Cloudflare (siempre acepta). Solo sirve en local, donde la API no tiene secreto. */
export const TURNSTILE_TEST_SITE_KEY = '1x00000000000000000000AA'

function value(env: Env, key: string): string | null {
  return env[key]?.trim() || null
}

/** Valores públicos a partir de las variables del servidor; las vacías toman el valor de local. */
export function serverPublicEnv(env: Env = process.env): PublicEnv {
  return {
    apiUrl: value(env, 'API_URL') ?? DEFAULT_API_URL,
    turnstileSiteKey: value(env, 'TURNSTILE_SITE_KEY') ?? TURNSTILE_TEST_SITE_KEY,
    release: value(env, 'APP_RELEASE'),
  }
}

const LOCAL_ENV: PublicEnv = serverPublicEnv({})

/**
 * Navegador de producción sin `window.__GESFAR_ENV__` (p. ej. la página de `global-error.tsx` tras fallar el layout
 * raíz en el servidor): sin URL de la API, así nada sale hacia `localhost` del equipo del usuario. El cliente de la
 * API rechaza las peticiones con `apiUrl` vacía.
 */
export const MISSING_ENV: PublicEnv = { apiUrl: '', turnstileSiteKey: '', release: null }

/**
 * En el servidor, las variables del proceso en cada llamada; en el navegador, las que pintó el layout. Sin ellas, los
 * valores de local solo fuera de producción (desarrollo y pruebas); en producción, `MISSING_ENV`.
 */
export function publicEnv(): PublicEnv {
  if (typeof window === 'undefined') return serverPublicEnv()

  return window.__GESFAR_ENV__ ?? (process.env.NODE_ENV === 'production' ? MISSING_ENV : LOCAL_ENV)
}

/**
 * Script que define `window.__GESFAR_ENV__`. `<` va como `<`, así ningún valor puede cerrar el `<script>` (ni
 * abrir un comentario HTML); el JSON resultante es el mismo.
 */
export function runtimeEnvScript(env: PublicEnv): string {
  return `window.__GESFAR_ENV__=${JSON.stringify(env).replace(/</g, '\\u003c')};`
}
