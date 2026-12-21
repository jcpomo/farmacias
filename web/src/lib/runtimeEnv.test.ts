import {
  DEFAULT_API_URL,
  publicEnv,
  runtimeEnvScript,
  serverPublicEnv,
  TURNSTILE_TEST_SITE_KEY,
  validateApiUrl,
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

  it('sin el script, los valores de local', () => {
    vi.stubEnv('API_URL', 'https://ignorada.test/api')

    expect(publicEnv().apiUrl).toBe(DEFAULT_API_URL)
    expect(apiUrl()).toBe(DEFAULT_API_URL)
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

describe('validateApiUrl (arranque en producción)', () => {
  it('admite https y http solo con localhost o 127.0.0.1', () => {
    expect(validateApiUrl({ API_URL: 'https://api.gesfar.test/api' })).toBe('https://api.gesfar.test/api')
    expect(validateApiUrl({ API_URL: 'http://localhost:8001/api' })).toBe('http://localhost:8001/api')
    expect(validateApiUrl({ API_URL: 'http://127.0.0.1:8001/api' })).toBe('http://127.0.0.1:8001/api')
  })

  it('falla sin ella, vacía, mal formada, con http no local o con otro protocolo', () => {
    expect(() => validateApiUrl({})).toThrow(/Falta API_URL/)
    expect(() => validateApiUrl({ API_URL: '  ' })).toThrow(/Falta API_URL/)
    expect(() => validateApiUrl({ API_URL: 'api.gesfar.test' })).toThrow(/API_URL no es una URL válida/)
    expect(() => validateApiUrl({ API_URL: 'http://api.gesfar.test/api' })).toThrow(/https:\/\//)
    expect(() => validateApiUrl({ API_URL: 'ftp://api.gesfar.test' })).toThrow(/https:\/\//)
  })
})
