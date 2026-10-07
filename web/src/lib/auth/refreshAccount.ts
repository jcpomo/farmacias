import { API_URL } from '@/lib/api/client'
import type { SessionData } from '@/lib/api/types'

export const REFRESH_INTERVAL_MS = 5 * 60 * 1000
/** Tras un fallo transitorio de /auth/me se reintenta pasado este tiempo, no en cada render. */
export const RETRY_AFTER_ERROR_MS = 60 * 1000
const TIMEOUT_MS = 5000

/** Códigos con los que /auth/me (AccountAccess) responde 403: el usuario ya no puede entrar. */
const REVOKED_CODES = new Set(['TENANT_SUSPENDED', 'USER_DISABLED'])

export function needsRefresh(refreshedAt: number | undefined, now: number): boolean {
  return refreshedAt === undefined || now - refreshedAt >= REFRESH_INTERVAL_MS
}

export type RefreshResult = { status: 'ok'; account: SessionData } | { status: 'revoked' } | { status: 'error' }

async function errorCode(response: Response): Promise<string | null> {
  const body: unknown = await response.json().catch(() => null)

  return typeof body === 'object' && body !== null && 'code' in body && typeof body.code === 'string' ? body.code : null
}

export async function refreshAccount(accessToken: string): Promise<RefreshResult> {
  try {
    const response = await fetch(`${API_URL}/auth/me`, {
      headers: { Authorization: `Bearer ${accessToken}`, Accept: 'application/json' },
      cache: 'no-store',
      signal: AbortSignal.timeout(TIMEOUT_MS),
    })

    if (response.status === 401) return { status: 'revoked' }
    if (response.status === 403 && REVOKED_CODES.has((await errorCode(response)) ?? '')) return { status: 'revoked' }
    if (!response.ok) return { status: 'error' }

    const body = (await response.json()) as { data: SessionData }

    return { status: 'ok', account: body.data }
  } catch {
    return { status: 'error' }
  }
}
