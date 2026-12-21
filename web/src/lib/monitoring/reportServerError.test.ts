// @vitest-environment node
import { resetServerErrorReporter, reportServerError, SERVER_DEDUPE_MS, SERVER_TIMEOUT_MS } from './reportServerError'

const getToken = vi.fn()

vi.mock('next-auth/jwt', () => ({ getToken: (params: unknown) => getToken(params) }))

const fetchMock = vi.fn()

function bodies(): Record<string, unknown>[] {
  return fetchMock.mock.calls.map(([, init]) => JSON.parse((init as RequestInit).body as string))
}

const request = (path = '/centros/4?tab=1', headers: Record<string, string | string[]> = {}) => ({
  path,
  method: 'GET',
  headers,
})

beforeEach(() => {
  resetServerErrorReporter()
  fetchMock.mockReset()
  fetchMock.mockResolvedValue(new Response(null, { status: 204 }))
  getToken.mockReset()
  getToken.mockResolvedValue(null)
  vi.stubGlobal('fetch', fetchMock)
  vi.stubEnv('API_URL', 'https://api.gesfar.test/api')
  vi.stubEnv('APP_RELEASE', 'sha-1')
  vi.stubEnv('NEXT_RUNTIME', 'nodejs')
})

afterEach(() => {
  vi.unstubAllGlobals()
  vi.unstubAllEnvs()
  vi.useRealTimers()
  vi.restoreAllMocks()
})

describe('reportServerError', () => {
  it('envía el error como web-server a la API del servidor, sin consulta y con la versión', async () => {
    const error = new Error('Fallo al pintar')

    await reportServerError(error, request())

    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit]
    expect(url).toBe('https://api.gesfar.test/api/client-errors')
    expect(init.signal).toBeInstanceOf(AbortSignal)
    expect(bodies()[0]).toEqual({
      source: 'web-server',
      message: 'Fallo al pintar',
      stack: error.stack,
      path: '/centros/4',
      release: 'sha-1',
    })
  })

  it('con INTERNAL_PROXY_SECRET reenvía la IP del navegador (el limitador de la API es por IP)', async () => {
    vi.stubEnv('INTERNAL_PROXY_SECRET', 'secreto-compartido')

    await reportServerError(new Error('x'), request('/', { 'x-real-ip': '83.45.10.2' }))

    const headers = new Headers((fetchMock.mock.calls[0] as [string, RequestInit])[1].headers)
    expect(headers.get('X-Gesfar-Client-Ip')).toBe('83.45.10.2')
    expect(headers.get('X-Gesfar-Proxy-Secret')).toBe('secreto-compartido')
  })

  it('sin INTERNAL_PROXY_SECRET no envía la IP', async () => {
    await reportServerError(new Error('x'), request('/', { 'x-real-ip': '83.45.10.2' }))

    const headers = new Headers((fetchMock.mock.calls[0] as [string, RequestInit])[1].headers)
    expect(headers.has('X-Gesfar-Client-Ip')).toBe(false)
  })

  it('limpia el token de la invitación pública', async () => {
    await reportServerError(new Error('x'), request('/invitacion-centro/secreto123?a=1'))

    expect(bodies()[0]?.path).toBe('/invitacion-centro/[token]')
  })

  it('acepta valores que no son Error', async () => {
    await reportServerError('cadena', request())

    expect(bodies()[0]).toMatchObject({ message: 'cadena', stack: null })
  })

  it('añade el token de Sanctum de la cookie de sesión', async () => {
    getToken.mockResolvedValue({ accessToken: 'sanctum-1' })

    await reportServerError(new Error('x'), request('/', { cookie: 'gesfar.session-token=abc; otra=1' }))

    expect(getToken).toHaveBeenCalledWith(
      expect.objectContaining({
        req: { cookies: { 'gesfar.session-token': 'abc', otra: '1' }, headers: {} },
        cookieName: 'gesfar.session-token',
      })
    )
    const [, init] = fetchMock.mock.calls[0] as [string, RequestInit]
    expect((init.headers as Record<string, string>).Authorization).toBe('Bearer sanctum-1')
  })

  it('sin cookie no busca sesión y si leerla falla envía sin token', async () => {
    await reportServerError(new Error('a'), request())
    expect(getToken).not.toHaveBeenCalled()

    getToken.mockRejectedValue(new Error('JWE'))
    await reportServerError(new Error('b'), request('/', { cookie: 'gesfar.session-token=abc' }))

    const [, init] = fetchMock.mock.calls[1] as [string, RequestInit]
    expect(init.headers).not.toHaveProperty('Authorization')
  })

  it('fuera de Node (Edge) no lee la sesión', async () => {
    vi.stubEnv('NEXT_RUNTIME', 'edge')

    await reportServerError(new Error('x'), request('/', { cookie: 'gesfar.session-token=abc' }))

    expect(getToken).not.toHaveBeenCalled()
    expect(fetchMock).toHaveBeenCalledTimes(1)
  })

  it(`no repite el mismo error durante ${SERVER_DEDUPE_MS / 1000} s`, async () => {
    vi.useFakeTimers({ toFake: ['Date'] })
    const error = new Error('Igual')

    await reportServerError(error, request())
    await reportServerError(error, request('/otra'))
    expect(fetchMock).toHaveBeenCalledTimes(1)

    vi.setSystemTime(Date.now() + SERVER_DEDUPE_MS + 1)
    await reportServerError(error, request())
    expect(fetchMock).toHaveBeenCalledTimes(2)
  })

  it(`corta el envío a los ${SERVER_TIMEOUT_MS} ms y nunca lanza`, async () => {
    const timeout = vi.spyOn(AbortSignal, 'timeout')
    vi.spyOn(console, 'warn').mockImplementation(() => undefined)
    fetchMock.mockRejectedValue(new DOMException('timeout', 'TimeoutError'))

    await expect(reportServerError(new Error('x'), request())).resolves.toBeUndefined()
    expect(timeout).toHaveBeenCalledWith(SERVER_TIMEOUT_MS)
  })
})
