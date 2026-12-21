// @vitest-environment node
import { onRequestError, register } from './instrumentation'

const reportServerError = vi.fn()

vi.mock('./lib/monitoring/reportServerError', () => ({
  reportServerError: (...args: unknown[]) => reportServerError(...args),
}))

let exit: ReturnType<typeof vi.spyOn>
let consoleError: ReturnType<typeof vi.spyOn>

beforeEach(() => {
  vi.stubEnv('NEXT_RUNTIME', 'nodejs')
  exit = vi.spyOn(process, 'exit').mockImplementation(() => undefined as never)
  consoleError = vi.spyOn(console, 'error').mockImplementation(() => undefined)
})

afterEach(() => {
  vi.unstubAllEnvs()
  vi.restoreAllMocks()
})

describe('register (arranque)', () => {
  it('en producción, sin API_URL, avisa y termina el proceso', async () => {
    vi.stubEnv('NODE_ENV', 'production')
    vi.stubEnv('API_URL', '')

    await register()

    expect(consoleError).toHaveBeenCalledWith(expect.stringMatching(/^Falta API_URL/))
    expect(exit).toHaveBeenCalledWith(1)
  })

  it('en producción, con http no local, termina el proceso', async () => {
    vi.stubEnv('NODE_ENV', 'production')
    vi.stubEnv('API_URL', 'http://api.gesfar.test/api')
    vi.stubEnv('TURNSTILE_SITE_KEY', '0x4AAAAAAAexample')

    await register()

    expect(consoleError).toHaveBeenCalledWith(expect.stringMatching(/https:\/\//))
    expect(exit).toHaveBeenCalledWith(1)
  })

  it('en producción, con la clave de pruebas de Turnstile, termina el proceso', async () => {
    vi.stubEnv('NODE_ENV', 'production')
    vi.stubEnv('API_URL', 'https://api.gesfar.test/api')
    vi.stubEnv('TURNSTILE_SITE_KEY', '1x00000000000000000000AA')

    await register()

    expect(consoleError).toHaveBeenCalledWith(expect.stringMatching(/^TURNSTILE_SITE_KEY es una clave de pruebas/))
    expect(exit).toHaveBeenCalledWith(1)
  })

  it('en producción arranca con una URL https, la clave real de Turnstile y el secreto compartido', async () => {
    vi.stubEnv('NODE_ENV', 'production')
    vi.stubEnv('API_URL', 'https://api.gesfar.test/api')
    vi.stubEnv('TURNSTILE_SITE_KEY', '0x4AAAAAAAexample')
    vi.stubEnv('INTERNAL_PROXY_SECRET', 'b'.repeat(64))

    await register()

    expect(exit).not.toHaveBeenCalled()
  })

  it('fuera de producción no exige nada', async () => {
    vi.stubEnv('NODE_ENV', 'development')
    vi.stubEnv('API_URL', '')

    await register()

    expect(exit).not.toHaveBeenCalled()
  })

  it('en Edge no se comprueba', async () => {
    vi.stubEnv('NEXT_RUNTIME', 'edge')
    vi.stubEnv('NODE_ENV', 'production')
    vi.stubEnv('API_URL', '')

    await register()

    expect(exit).not.toHaveBeenCalled()
  })

  it('no se comprueba al compilar', async () => {
    vi.stubEnv('NODE_ENV', 'production')
    vi.stubEnv('NEXT_PHASE', 'phase-production-build')
    vi.stubEnv('API_URL', '')

    await register()

    expect(exit).not.toHaveBeenCalled()
  })
})

describe('onRequestError', () => {
  const request = { path: '/centros?x=1', method: 'GET', headers: {} }
  const context = {
    routerKind: 'App Router',
    routePath: '/centros',
    routeType: 'render',
    renderSource: 'server-rendering',
    revalidateReason: undefined,
    renderType: 'dynamic',
  } as const

  beforeEach(() => {
    reportServerError.mockReset()
  })

  it('avisa a la API del error del servidor', async () => {
    const error = new Error('Boom')

    await onRequestError(error, request, context)

    expect(reportServerError).toHaveBeenCalledWith(error, request)
  })

  it('nunca lanza aunque falle el aviso', async () => {
    reportServerError.mockRejectedValue(new Error('caído'))

    await expect(onRequestError(new Error('Boom'), request, context)).resolves.toBeUndefined()
  })
})
