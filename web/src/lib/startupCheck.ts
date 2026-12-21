/**
 * Comprobaciones de arranque del servidor Node (spec §4.2), solo en el servidor (`instrumentation.ts`). En producción
 * la web no arranca sin una `API_URL` válida, sin la clave real de Cloudflare Turnstile ni sin `INTERNAL_PROXY_SECRET`. No se hacen al compilar
 * (`next build`).
 *
 * Next solo registra un error de `register()` y sigue sirviendo (todo con 500): se termina el proceso para que el
 * contenedor no quede «en marcha» y Dokploy muestre el fallo.
 */

type Env = Record<string, string | undefined>

const LOCAL_HOSTS = new Set(['localhost', '127.0.0.1'])

/** `API_URL` debe ser una URL https (http solo con localhost o 127.0.0.1): sin ella la web apuntaría a localhost. */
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

/**
 * Claves de pruebas de Cloudflare Turnstile: `1x00000000000000000000AA`/`…BB` (siempre aceptan), `2x…AB`/`…BB`
 * (siempre bloquean) y `3x00000000000000000000FF` (fuerza el reto). Las reales empiezan por `0x`.
 */
const TURNSTILE_TEST_KEY = /^[123]x/i

/** `TURNSTILE_SITE_KEY` debe ser una clave real: la API rechaza los tokens de las de pruebas (alta y invitaciones). */
export function validateTurnstileSiteKey(env: Env): string {
  const raw = env.TURNSTILE_SITE_KEY?.trim()

  if (!raw) {
    throw new Error('Falta TURNSTILE_SITE_KEY: la web no arranca sin la clave de Cloudflare Turnstile.')
  }

  if (TURNSTILE_TEST_KEY.test(raw)) {
    throw new Error(
      `TURNSTILE_SITE_KEY es una clave de pruebas de Cloudflare («${raw}»): en producción hace falta la clave real.`
    )
  }

  return raw
}

/**
 * `INTERNAL_PROXY_SECRET` (el mismo valor que en la API): sin él, la API cuenta todos los logins como la IP del
 * contenedor `web` y un anónimo puede bloquear el login de toda la plataforma.
 */
export function validateInternalProxySecret(env: Env): string {
  const raw = env.INTERNAL_PROXY_SECRET?.trim()

  if (!raw) {
    throw new Error(
      'Falta INTERNAL_PROXY_SECRET: la web no arranca sin el secreto compartido con la API (openssl rand -hex 32).'
    )
  }

  return raw
}

export function checkStartup(env: Env = process.env): void {
  if (env.NODE_ENV !== 'production' || env.NEXT_PHASE === 'phase-production-build') return

  const errors: string[] = []

  for (const validate of [validateApiUrl, validateTurnstileSiteKey, validateInternalProxySecret]) {
    try {
      validate(env)
    } catch (error) {
      errors.push(error instanceof Error ? error.message : String(error))
    }
  }

  if (errors.length > 0) {
    for (const message of errors) console.error(message)
    process.exit(1)
  }
}
