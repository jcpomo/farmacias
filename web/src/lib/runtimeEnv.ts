/**
 * Configuración pública leída al arrancar (hito 8, spec §4.2): una sola imagen sirve staging y producción. El servidor
 * la lee de `process.env` (`API_URL`, `TURNSTILE_SITE_KEY`, `APP_RELEASE`) y el navegador de `window.__GESFAR_ENV__`,
 * que pinta el layout raíz (`RuntimeEnvScript`). Solo valores públicos: nunca secretos.
 *
 * Sin alias `@/`: lo importa también `instrumentation.ts`.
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
 * En el servidor, las variables del proceso en cada llamada; en el navegador, las que pintó el layout (sin ellas, las
 * de local: solo pasa en las pruebas).
 */
export function publicEnv(): PublicEnv {
  if (typeof window === 'undefined') return serverPublicEnv()

  return window.__GESFAR_ENV__ ?? LOCAL_ENV
}

/**
 * Script que define `window.__GESFAR_ENV__`. `<` va como `<`, así ningún valor puede cerrar el `<script>` (ni
 * abrir un comentario HTML); el JSON resultante es el mismo.
 */
export function runtimeEnvScript(env: PublicEnv): string {
  return `window.__GESFAR_ENV__=${JSON.stringify(env).replace(/</g, '\\u003c')};`
}

const LOCAL_HOSTS = new Set(['localhost', '127.0.0.1'])

/**
 * Validación de arranque en producción (`instrumentation.ts`): sin `API_URL` la web apuntaría a localhost. Debe ser
 * una URL https (http solo con localhost o 127.0.0.1).
 */
export function validateApiUrl(env: Env): string {
  const raw = env.API_URL?.trim()

  if (!raw) {
    throw new Error('Falta API_URL: la web no arranca sin la URL de la API (p. ej. https://api.<dominio>/api).')
  }

  let url: URL
  try {
    url = new URL(raw)
  } catch {
    throw new Error(`API_URL no es una URL válida: «${raw}».`)
  }

  const isLocalHttp = url.protocol === 'http:' && LOCAL_HOSTS.has(url.hostname)

  if (url.protocol !== 'https:' && !isLocalHttp) {
    throw new Error(`API_URL debe empezar por https:// (http:// solo con localhost): «${raw}».`)
  }

  return raw
}
