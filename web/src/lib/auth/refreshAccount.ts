import { API_URL } from '@/lib/api/client'
import type { SessionData } from '@/lib/api/types'

export const REFRESH_INTERVAL_MS = 5 * 60 * 1000

export function needsRefresh(refreshedAt: number | undefined, now: number): boolean {
  return refreshedAt === undefined || now - refreshedAt >= REFRESH_INTERVAL_MS
}

export type RefreshResult = { status: 'ok'; account: SessionData } | { status: 'unauthorized' } | { status: 'error' }

export async function refreshAccount(accessToken: string): Promise<RefreshResult> {
  try {
    const response = await fetch(`${API_URL}/auth/me`, {
      headers: { Authorization: `Bearer ${accessToken}`, Accept: 'application/json' },
      cache: 'no-store',
    })

    if (response.status === 401) return { status: 'unauthorized' }
    if (!response.ok) return { status: 'error' }

    const body = (await response.json()) as { data: SessionData }

    return { status: 'ok', account: body.data }
  } catch {
    return { status: 'error' }
  }
}
