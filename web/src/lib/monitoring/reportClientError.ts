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

const NO_MESSAGE = 'Error sin mensaje'
const INVITATION_TOKEN = /(\/invitacion-centro\/)[^/?#\s'"):]+/g

function text(value: unknown): string {
  return typeof value === 'string' ? value : ''
}

function withoutInvitationToken(value: string): string {
  return value.replace(INVITATION_TOKEN, '$1[token]')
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

  return withoutInvitationToken(path).slice(0, CLIENT_ERROR_LIMITS.path)
}

export function buildClientErrorPayload(report: ClientErrorReport, release: string | null): ClientErrorPayload {
  const message = withoutInvitationToken(text(report.message).trim()) || NO_MESSAGE
  const stack = withoutInvitationToken(text(report.stack).trim())

  return {
    source: report.source,
    message: message.slice(0, CLIENT_ERROR_LIMITS.message),
    stack: stack ? stack.slice(0, CLIENT_ERROR_LIMITS.stack) : null,
    path: cleanPath(report.path),
    release: release ? release.slice(0, CLIENT_ERROR_LIMITS.release) : null,
  }
}

type SendOptions = { timeoutMs?: number }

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
 * Envía el aviso. Sin URL de la API (navegador de producción sin `window.__GESFAR_ENV__`) no envía nada. Un fallo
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

    const headers: Record<string, string> = { 'Content-Type': 'application/json', Accept: 'application/json' }

    if (token) headers.Authorization = `Bearer ${token}`

    const response = await fetch(`${base}/client-errors`, {
      method: 'POST',
      keepalive: true,
      headers,
      body: JSON.stringify(payload),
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
