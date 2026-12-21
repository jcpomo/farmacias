// @vitest-environment node
import { checkStartup, validateApiUrl, validateTurnstileSiteKey } from './startupCheck'

const REAL_KEY = '0x4AAAAAAAexample'

describe('validateApiUrl', () => {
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

describe('validateTurnstileSiteKey', () => {
  it('admite una clave real', () => {
    expect(validateTurnstileSiteKey({ TURNSTILE_SITE_KEY: ` ${REAL_KEY} ` })).toBe(REAL_KEY)
  })

  it('falla sin ella o vacía', () => {
    expect(() => validateTurnstileSiteKey({})).toThrow(/Falta TURNSTILE_SITE_KEY/)
    expect(() => validateTurnstileSiteKey({ TURNSTILE_SITE_KEY: ' ' })).toThrow(/Falta TURNSTILE_SITE_KEY/)
  })

  it.each([
    '1x00000000000000000000AA',
    '1x00000000000000000000BB',
    '2x00000000000000000000AB',
    '2x00000000000000000000BB',
    '3x00000000000000000000FF',
  ])('rechaza la clave de pruebas de Cloudflare %s', key => {
    expect(() => validateTurnstileSiteKey({ TURNSTILE_SITE_KEY: key })).toThrow(/clave de pruebas/)
  })
})

describe('checkStartup', () => {
  let exit: ReturnType<typeof vi.spyOn>
  let consoleError: ReturnType<typeof vi.spyOn>

  beforeEach(() => {
    exit = vi.spyOn(process, 'exit').mockImplementation(() => undefined as never)
    consoleError = vi.spyOn(console, 'error').mockImplementation(() => undefined)
  })

  afterEach(() => vi.restoreAllMocks())

  it('en producción, sin la clave de Turnstile, avisa y termina el proceso', () => {
    checkStartup({ NODE_ENV: 'production', API_URL: 'https://api.gesfar.test/api' })

    expect(consoleError).toHaveBeenCalledWith(expect.stringMatching(/^Falta TURNSTILE_SITE_KEY/))
    expect(exit).toHaveBeenCalledWith(1)
  })

  it('en producción, con la clave de pruebas, termina el proceso', () => {
    checkStartup({
      NODE_ENV: 'production',
      API_URL: 'https://api.gesfar.test/api',
      TURNSTILE_SITE_KEY: '1x00000000000000000000AA',
    })

    expect(exit).toHaveBeenCalledWith(1)
  })

  it('avisa de todos los fallos a la vez', () => {
    checkStartup({ NODE_ENV: 'production' })

    expect(consoleError).toHaveBeenCalledWith(expect.stringMatching(/^Falta API_URL/))
    expect(consoleError).toHaveBeenCalledWith(expect.stringMatching(/^Falta TURNSTILE_SITE_KEY/))
    expect(consoleError).toHaveBeenCalledWith(expect.stringMatching(/^Falta INTERNAL_PROXY_SECRET/))
    expect(exit).toHaveBeenCalledTimes(1)
  })

  it('en producción, sin INTERNAL_PROXY_SECRET, termina el proceso', () => {
    checkStartup({ NODE_ENV: 'production', API_URL: 'https://api.gesfar.test/api', TURNSTILE_SITE_KEY: REAL_KEY })

    expect(consoleError).toHaveBeenCalledWith(expect.stringMatching(/^Falta INTERNAL_PROXY_SECRET/))
    expect(exit).toHaveBeenCalledWith(1)
  })

  it('en producción arranca con URL https, clave real y secreto compartido', () => {
    checkStartup({
      NODE_ENV: 'production',
      API_URL: 'https://api.gesfar.test/api',
      TURNSTILE_SITE_KEY: REAL_KEY,
      INTERNAL_PROXY_SECRET: 'b'.repeat(64),
    })

    expect(exit).not.toHaveBeenCalled()
  })

  it('fuera de producción o al compilar no exige nada', () => {
    checkStartup({ NODE_ENV: 'development' })
    checkStartup({ NODE_ENV: 'production', NEXT_PHASE: 'phase-production-build' })

    expect(exit).not.toHaveBeenCalled()
  })
})
