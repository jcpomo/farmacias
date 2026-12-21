// @vitest-environment node
import { register } from './instrumentation'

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

    await register()

    expect(consoleError).toHaveBeenCalledWith(expect.stringMatching(/https:\/\//))
    expect(exit).toHaveBeenCalledWith(1)
  })

  it('en producción arranca con una URL https', async () => {
    vi.stubEnv('NODE_ENV', 'production')
    vi.stubEnv('API_URL', 'https://api.gesfar.test/api')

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
