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

function authorize(id: string, req: unknown = {}): (credentials: Record<string, string>) => Promise<unknown> {
  const provider = authOptions.providers
    .map(entry => entry as unknown as { options: { id: string; authorize: Authorize } })
    .find(entry => entry.options.id === id)

  if (!provider) throw new Error(`Sin proveedor ${id}`)

  return credentials => provider.options.authorize(credentials, req)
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
  afterEach(() => {
    vi.unstubAllGlobals()
    vi.unstubAllEnvs()
  })

  const sentHeaders = (call = 0) => new Headers((fetchMock.mock.calls[call]?.[1] as RequestInit).headers)

  it('con INTERNAL_PROXY_SECRET, el login y el segundo paso envían la IP del navegador y el secreto', async () => {
    vi.stubEnv('INTERNAL_PROXY_SECRET', 'secreto-compartido')
    const req = { headers: { 'x-real-ip': '83.45.10.2', 'x-forwarded-for': '10.0.0.1' } }
    reply(200, sessionBody)
    reply(200, sessionBody)

    await authorize('credentials', req)({ email: 'ana@farmacia.com', password: 'secreta1' })
    await authorize('two-factor', req)({ challenge: 'r', code: '123456' })

    for (const call of [0, 1]) {
      expect(sentHeaders(call).get('X-Gesfar-Client-Ip')).toBe('83.45.10.2')
      expect(sentHeaders(call).get('X-Gesfar-Proxy-Secret')).toBe('secreto-compartido')
      expect(sentHeaders(call).get('Content-Type')).toBe('application/json')
    }
  })

  it('sin INTERNAL_PROXY_SECRET (local) no envía esas cabeceras', async () => {
    vi.stubEnv('INTERNAL_PROXY_SECRET', '')
    reply(200, sessionBody)

    await authorize('credentials', { headers: { 'x-real-ip': '83.45.10.2' } })({ email: 'a@b.es', password: 'p' })

    expect(sentHeaders().has('X-Gesfar-Client-Ip')).toBe(false)
    expect(sentHeaders().has('X-Gesfar-Proxy-Secret')).toBe(false)
  })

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

describe('authOptions.pages', () => {
  it('lleva los errores de next-auth al login (con CSP) y no a /api/auth/error', () => {
    expect(authOptions.pages).toEqual({ signIn: '/login', error: '/login' })
  })
})
