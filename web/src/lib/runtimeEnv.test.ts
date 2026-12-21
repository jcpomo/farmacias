import {
  DEFAULT_API_URL,
  MISSING_ENV,
  publicEnv,
  runtimeEnvScript,
  serverPublicEnv,
  TURNSTILE_TEST_SITE_KEY,
  type PublicEnv,
} from './runtimeEnv'
import { apiUrl } from './api/url'

const sample: PublicEnv = { apiUrl: 'https://api.gesfar.test/api', turnstileSiteKey: '0xSITE', release: 'abc123' }

afterEach(() => {
  delete window.__GESFAR_ENV__
  vi.unstubAllEnvs()
})

describe('serverPublicEnv', () => {
  it('lee API_URL, TURNSTILE_SITE_KEY y APP_RELEASE', () => {
    expect(
      serverPublicEnv({ API_URL: 'https://api.gesfar.test/api', TURNSTILE_SITE_KEY: '0xSITE', APP_RELEASE: 'abc123' })
    ).toEqual(sample)
  })

  it('sin variables (o vacías) usa los valores de local', () => {
    expect(serverPublicEnv({})).toEqual({
      apiUrl: DEFAULT_API_URL,
      turnstileSiteKey: TURNSTILE_TEST_SITE_KEY,
      release: null,
    })
    expect(serverPublicEnv({ API_URL: ' ', TURNSTILE_SITE_KEY: '', APP_RELEASE: '' })).toEqual({
      apiUrl: DEFAULT_API_URL,
      turnstileSiteKey: TURNSTILE_TEST_SITE_KEY,
      release: null,
    })
    expect(DEFAULT_API_URL).toBe('http://localhost:8001/api')
  })
})

describe('publicEnv en el navegador', () => {
  it('lee window.__GESFAR_ENV__ y no process.env', () => {
    vi.stubEnv('API_URL', 'https://ignorada.test/api')
    window.__GESFAR_ENV__ = sample

    expect(publicEnv()).toEqual(sample)
    expect(apiUrl()).toBe('https://api.gesfar.test/api')
  })

  it('sin el script, fuera de producción, los valores de local', () => {
    vi.stubEnv('API_URL', 'https://ignorada.test/api')

    expect(publicEnv().apiUrl).toBe(DEFAULT_API_URL)
    expect(apiUrl()).toBe(DEFAULT_API_URL)
  })

  it('sin el script, en producción, nunca localhost: URL y clave vacías', () => {
    vi.stubEnv('NODE_ENV', 'production')

    expect(publicEnv()).toEqual(MISSING_ENV)
    expect(apiUrl()).toBe('')
  })
})

describe('runtimeEnvScript', () => {
  it('asigna window.__GESFAR_ENV__ con los valores', () => {
    const script = runtimeEnvScript(sample)
    const target: { __GESFAR_ENV__?: PublicEnv } = {}

    new Function('window', script)(target)

    expect(target.__GESFAR_ENV__).toEqual(sample)
  })

  it('un valor no puede cerrar el <script>', () => {
    const hostile = { ...sample, release: '</script><script>alert(1)</script><!--' }
    const script = runtimeEnvScript(hostile)

    expect(script).not.toContain('<')
    const target: { __GESFAR_ENV__?: PublicEnv } = {}
    new Function('window', script)(target)
    expect(target.__GESFAR_ENV__?.release).toBe(hostile.release)
  })
})
