/**
 * Errores del servidor de Next (`onRequestError` de `instrumentation.ts`) con `source: web-server` (spec §3.3). El
 * proceso vive mucho, así que en lugar del límite por carga de página del navegador no repite el mismo error durante
 * `SERVER_DEDUPE_MS`. Nunca lanza y corta el envío a los `SERVER_TIMEOUT_MS`.
 *
 * Sin alias `@/`: lo importa `instrumentation.ts`.
 */
import { forwardedClientHeaders } from '../api/internalProxy'
import { authCookies, secureCookies } from '../auth/cookies'
import { publicEnv } from '../runtimeEnv'

import { buildClientErrorPayload, sendClientError } from './reportClientError'

export const SERVER_DEDUPE_MS = 60_000
export const SERVER_TIMEOUT_MS = 3000
const MAX_REMEMBERED = 200

export type ServerErrorRequest = {
  path: string
  method: string
  headers: Record<string, string | string[] | undefined>
}

const lastSent = new Map<string, number>()

function parseCookies(header: string): Record<string, string> {
  const cookies: Record<string, string> = {}

  for (const part of header.split(';')) {
    const index = part.indexOf('=')

    if (index > 0) cookies[part.slice(0, index).trim()] = part.slice(index + 1).trim()
  }

  return cookies
}

/** Token de Sanctum guardado en el JWT de next-auth de la cookie de sesión; `null` si no hay o no se puede leer. */
async function sessionToken(headers: ServerErrorRequest['headers']): Promise<string | null> {
  if (process.env.NEXT_RUNTIME !== 'nodejs') return null

  const raw = headers.cookie
  const cookie = Array.isArray(raw) ? raw.join('; ') : raw

  if (!cookie) return null

  try {
    const { getToken } = await import('next-auth/jwt')
    const secure = secureCookies()
    // Solo las cookies: sin cabeceras, getToken no toma un `Authorization` ajeno a la sesión.
    const jwt = await getToken({
      req: { cookies: parseCookies(cookie), headers: {} } as unknown as Parameters<typeof getToken>[0]['req'],
      secureCookie: secure,
      cookieName: authCookies(secure).sessionToken.name,
      logger: { error: () => undefined, warn: () => undefined, debug: () => undefined },
    })
    const token = (jwt as { accessToken?: unknown } | null)?.accessToken

    return typeof token === 'string' && token !== '' ? token : null
  } catch {
    return null
  }
}

function isRepeated(key: string): boolean {
  const now = Date.now()
  const previous = lastSent.get(key)

  if (previous !== undefined && now - previous < SERVER_DEDUPE_MS) return true

  if (lastSent.size >= MAX_REMEMBERED) lastSent.clear()
  lastSent.set(key, now)

  return false
}

export async function reportServerError(error: unknown, request: ServerErrorRequest): Promise<void> {
  try {
    const payload = buildClientErrorPayload(
      {
        source: 'web-server',
        message: error instanceof Error ? error.message : String(error),
        stack: error instanceof Error ? error.stack : null,
        path: request.path,
      },
      publicEnv().release
    )

    if (isRepeated(`${payload.message}\n${payload.stack ?? ''}`)) return

    // La IP del navegador, como en el login: el limitador de /client-errors es por IP.
    await sendClientError(payload, await sessionToken(request.headers), {
      timeoutMs: SERVER_TIMEOUT_MS,
      headers: forwardedClientHeaders(request.headers),
    })
  } catch {
    // Nunca lanza: un fallo al avisar no puede tumbar la respuesta.
  }
}

/** Solo para las pruebas. */
export function resetServerErrorReporter(): void {
  lastSent.clear()
}
