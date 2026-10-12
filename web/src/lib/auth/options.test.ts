import type { JWT } from 'next-auth/jwt'

import type { SessionData } from '@/lib/api/types'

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

type JwtParams = { token: JWT; user?: unknown; trigger?: 'signIn' | 'signUp' | 'update' }

function jwt({ token, user, trigger }: JwtParams): Promise<JWT> {
  const callback = authOptions.callbacks!.jwt! as unknown as (params: JwtParams) => Promise<JWT>

  return callback({ token, user, trigger })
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

describe('authOptions.cookies', () => {
  it('usa nombres propios (gesfar.*) para no chocar con otra app de next-auth en otro puerto de localhost', () => {
    expect(authOptions.cookies?.sessionToken?.name).toMatch(/^(__Secure-)?gesfar\.session-token$/)
    expect(authOptions.cookies?.callbackUrl?.name).toMatch(/^(__Secure-)?gesfar\.callback-url$/)
    expect(authOptions.cookies?.csrfToken?.name).toMatch(/^(__Host-)?gesfar\.csrf-token$/)
    expect(authOptions.useSecureCookies).toBe(authOptions.cookies?.sessionToken?.options.secure)
  })
})
