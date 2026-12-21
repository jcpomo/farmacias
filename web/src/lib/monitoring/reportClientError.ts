/**
 * Aviso de errores de la web a la API (hito 8, spec §3.3): `POST {API}/client-errors`. Lo usan el navegador
 * (`ErrorReporter`, `error.tsx`, `global-error.tsx`) y el servidor de Next (`onRequestError` de `instrumentation.ts`).
 * Nada de aquí lanza: un fallo al avisar de un error no puede provocar otro.
 *
 * Sin alias `@/`: lo importa `instrumentation.ts`.
 */
import { publicEnv } from '../runtimeEnv'

export type ClientErrorSource = 'web-browser' | 'web-server'

export type ClientErrorReport = {
  source: ClientErrorSource
  message: string
  stack?: string | null
  /** Ruta (o URL) donde ocurrió; se limpia antes de enviarla. */
  path: string
}

/** Cuerpo exacto de `POST /client-errors`: solo estos campos. */
export type ClientErrorPayload = {
  source: ClientErrorSource
  message: string
  stack: string | null
  path: string
  release: string | null
}

/** Longitudes máximas que valida la API (422 si se superan: se recorta antes). */
export const CLIENT_ERROR_LIMITS = { message: 1000, stack: 10_000, path: 2000, release: 64 } as const

/** Como mucho estos avisos por carga de página en el navegador. */
export const MAX_REPORTS_PER_PAGE = 5

/**
 * Cuerpo máximo con `keepalive`: los navegadores comparten un cupo de 64 KB entre todas las peticiones `keepalive` en
 * curso (y `fetch` falla si se supera). Con 5 avisos por carga, 12 000 bytes cada uno caben; uno mayor (pila larga
 * con muchos caracteres no ASCII) se envía sin `keepalive`.
 */
export const KEEPALIVE_MAX_BYTES = 12_000

const NO_MESSAGE = 'Error sin mensaje'
const INVITATION_TOKEN = /(\/invitacion-centro\/)[^/?#\s'"):]+/g
/**
 * Cadena de consulta de una URL o ruta dentro de un texto (mensaje o pila): puede llevar tokens o emails. Conserva
 * `:línea:columna` de los marcos de la pila (`chunk.js?v=1:10:5` → `chunk.js:10:5`).
 */
const QUERY_STRING = /((?:https?:\/\/|\/)[^\s?#'")]*)\?[^\s'")#]*?((?::\d+){1,2})?(?=[\s'")#]|$)/g
const LONE_SURROGATE = /[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(?<![\uD800-\uDBFF])[\uDC00-\uDFFF]/g

function text(value: unknown): string {
  return typeof value === 'string' ? value : ''
}

function withoutInvitationToken(value: string): string {
  return value.replace(INVITATION_TOKEN, '$1[token]')
}

/** Sin consultas ni el token de la invitación; las mitades sueltas de un par sustituto, como U+FFFD. */
function scrub(value: string): string {
  return withoutInvitationToken(value.replace(LONE_SURROGATE, '\uFFFD').replace(QUERY_STRING, '$1$2'))
}

/**
 * Recorta a `max` caracteres (puntos de código, como cuenta la API con `mb_strlen`) sin partir un par sustituto: un
 * medio emoji haría el JSON inválido para PHP y la API respondería 422.
 */
function truncate(value: string, max: number): string {
  if (value.length <= max) return value

  // Un punto de código ocupa como mucho 2 unidades UTF-16: los `max` primeros caben en `2 * max`.
  return Array.from(value.slice(0, 2 * max))
    .slice(0, max)
    .join('')
}

/** Solo la ruta: sin origen, consulta ni fragmento, y con el token de la invitación pública como `[token]`. */
export function cleanPath(raw: string): string {
  let path = text(raw).trim()

  if (/^https?:\/\//i.test(path)) {
    try {
      path = new URL(path).pathname
    } catch {
      path = ''
    }
  }

  path = path.split(/[?#]/)[0] ?? ''

  if (!path.startsWith('/')) return '/'

  return truncate(withoutInvitationToken(path.replace(LONE_SURROGATE, '\uFFFD')), CLIENT_ERROR_LIMITS.path)
}

export function buildClientErrorPayload(report: ClientErrorReport, release: string | null): ClientErrorPayload {
  const message = scrub(text(report.message).trim()) || NO_MESSAGE
  const stack = scrub(text(report.stack).trim())
  const version = release ? release.replace(LONE_SURROGATE, '\uFFFD') : null

  return {
    source: report.source,
    message: truncate(message, CLIENT_ERROR_LIMITS.message),
    stack: stack ? truncate(stack, CLIENT_ERROR_LIMITS.stack) : null,
    path: cleanPath(report.path),
    release: version ? truncate(version, CLIENT_ERROR_LIMITS.release) : null,
  }
}

/** `headers`: cabeceras extra (el servidor de Next reenvía la IP del navegador; ver `internalProxy.ts`). */
type SendOptions = { timeoutMs?: number; headers?: Record<string, string> }

let warned = false

function warnOnce(error: unknown): void {
  if (warned) return
  warned = true

  try {
    console.warn('No se ha podido avisar del error a la API.', error)
  } catch {
    // Sin consola: nada que hacer.
  }
}

/**
 * Envía el aviso (con `keepalive` si cabe en `KEEPALIVE_MAX_BYTES`, para que salga aunque se cierre la página). Sin URL de la API (navegador de producción sin `window.__GESFAR_ENV__`) no envía nada. Un fallo
 * de red o una respuesta distinta de 2xx se avisa en consola una sola vez por carga; nunca lanza.
 */
export async function sendClientError(
  payload: ClientErrorPayload,
  token?: string | null,
  options: SendOptions = {}
): Promise<void> {
  try {
    const base = publicEnv().apiUrl

    if (!base) return

    const headers: Record<string, string> = {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      ...options.headers,
    }

    if (token) headers.Authorization = `Bearer ${token}`

    const body = JSON.stringify(payload)
    const response = await fetch(`${base}/client-errors`, {
      method: 'POST',
      keepalive: new TextEncoder().encode(body).length <= KEEPALIVE_MAX_BYTES,
      headers,
      body,
      signal: options.timeoutMs ? AbortSignal.timeout(options.timeoutMs) : undefined,
    })

    if (!response.ok) warnOnce(new Error(`HTTP ${response.status}`))
  } catch (error) {
    warnOnce(error)
  }
}

let sessionToken: string | null = null
let sent = 0
const seen = new Set<string>()

/** Token de Sanctum de la sesión del navegador; lo mantiene `ErrorReporter`. */
export function setClientErrorToken(token: string | null | undefined): void {
  sessionToken = token || null
}

/**
 * Aviso desde el navegador: como mucho `MAX_REPORTS_PER_PAGE` por carga de página y sin repetir el mismo mensaje con
 * la misma pila (un repetido no gasta del límite). Nunca lanza.
 */
export async function reportClientError(report: ClientErrorReport): Promise<void> {
  try {
    const payload = buildClientErrorPayload(report, publicEnv().release)
    const key = `${payload.message}\n${payload.stack ?? ''}`

    if (seen.has(key) || sent >= MAX_REPORTS_PER_PAGE) return

    seen.add(key)
    sent++

    await sendClientError(payload, sessionToken)
  } catch (error) {
    warnOnce(error)
  }
}

/** Solo para las pruebas: vuelve al estado de una carga de página nueva. */
export function resetClientErrorReporter(): void {
  sessionToken = null
  sent = 0
  seen.clear()
  warned = false
}
