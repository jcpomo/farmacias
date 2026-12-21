import {
  buildClientErrorPayload,
  CLIENT_ERROR_LIMITS,
  cleanPath,
  KEEPALIVE_MAX_BYTES,
  MAX_REPORTS_PER_PAGE,
  reportClientError,
  resetClientErrorReporter,
  sendClientError,
  setClientErrorToken,
} from './reportClientError'

const fetchMock = vi.fn()

function sentBodies(): Record<string, unknown>[] {
  return fetchMock.mock.calls.map(([, init]) => JSON.parse((init as RequestInit).body as string))
}

beforeEach(() => {
  resetClientErrorReporter()
  fetchMock.mockReset()
  fetchMock.mockResolvedValue(new Response(null, { status: 204 }))
  vi.stubGlobal('fetch', fetchMock)
  window.__GESFAR_ENV__ = { apiUrl: 'https://api.gesfar.test/api', turnstileSiteKey: 'x', release: 'abc123' }
})

afterEach(() => {
  delete window.__GESFAR_ENV__
  vi.unstubAllGlobals()
  vi.unstubAllEnvs()
  vi.restoreAllMocks()
})

describe('cleanPath', () => {
  it('quita la consulta y el fragmento', () => {
    expect(cleanPath('/albaranes/3?tab=fotos#firma')).toBe('/albaranes/3')
  })

  it('sustituye el token de la invitación pública por [token]', () => {
    expect(cleanPath('/invitacion-centro/abcDEF123_-xyz?x=1')).toBe('/invitacion-centro/[token]')
    expect(cleanPath('/invitacion-centro/abcDEF123/paso')).toBe('/invitacion-centro/[token]/paso')
  })

  it('de una URL completa se queda con la ruta', () => {
    expect(cleanPath('https://app.gesfar.test/centros/4?x=1')).toBe('/centros/4')
  })

  it('una ruta vacía o que no empieza por / es la raíz', () => {
    expect(cleanPath('')).toBe('/')
    expect(cleanPath('centros')).toBe('/')
  })

  it('recorta la ruta al límite de la API', () => {
    expect(cleanPath(`/${'a'.repeat(3000)}`)).toHaveLength(CLIENT_ERROR_LIMITS.path)
  })
})

describe('buildClientErrorPayload', () => {
  it('envía solo los campos del contrato, recortados', () => {
    const payload = buildClientErrorPayload(
      { source: 'web-browser', message: 'm'.repeat(2000), stack: 's'.repeat(20_000), path: '/x?y=1' },
      'r'.repeat(100)
    )

    expect(Object.keys(payload).sort()).toEqual(['message', 'path', 'release', 'source', 'stack'])
    expect(payload.source).toBe('web-browser')
    expect(payload.message).toHaveLength(CLIENT_ERROR_LIMITS.message)
    expect(payload.stack).toHaveLength(CLIENT_ERROR_LIMITS.stack)
    expect(payload.release).toHaveLength(CLIENT_ERROR_LIMITS.release)
    expect(payload.path).toBe('/x')
  })

  it('sin mensaje pone uno fijo y sin pila ni versión envía null', () => {
    expect(buildClientErrorPayload({ source: 'web-server', message: '  ', path: '/' }, null)).toEqual({
      source: 'web-server',
      message: 'Error sin mensaje',
      stack: null,
      path: '/',
      release: null,
    })
  })

  it('quita el token de la invitación también del mensaje y de la pila', () => {
    const payload = buildClientErrorPayload(
      {
        source: 'web-browser',
        message: 'Fallo en /invitacion-centro/tok3n-secreto',
        stack: 'at https://app.test/invitacion-centro/tok3n-secreto:1:2',
        path: '/invitacion-centro/tok3n-secreto',
      },
      null
    )

    expect(JSON.stringify(payload)).not.toContain('tok3n-secreto')
    expect(payload.message).toBe('Fallo en /invitacion-centro/[token]')
  })
})

describe('buildClientErrorPayload (cortes y consultas)', () => {
  it('recorta por caracteres sin partir un emoji en el límite', () => {
    const message = `${'a'.repeat(CLIENT_ERROR_LIMITS.message - 1)}😀😀`
    const stack = `${'s'.repeat(CLIENT_ERROR_LIMITS.stack - 1)}😀tail`
    const payload = buildClientErrorPayload({ source: 'web-browser', message, stack, path: '/' }, '😀'.repeat(70))

    expect(payload.message).toBe(`${'a'.repeat(CLIENT_ERROR_LIMITS.message - 1)}😀`)
    expect(Array.from(payload.message)).toHaveLength(CLIENT_ERROR_LIMITS.message)
    expect(payload.stack?.endsWith('😀')).toBe(true)
    expect(Array.from(payload.stack ?? '')).toHaveLength(CLIENT_ERROR_LIMITS.stack)
    expect(Array.from(payload.release ?? '')).toHaveLength(CLIENT_ERROR_LIMITS.release)
    expect(JSON.stringify(payload)).not.toMatch(/\\ud[89a-f]/i)
  })

  it('cambia las mitades sueltas de un par sustituto por U+FFFD', () => {
    const payload = buildClientErrorPayload({ source: 'web-browser', message: 'a\uD83Db', path: '/' }, null)

    expect(payload.message).toBe('a\uFFFDb')
  })

  it('quita la cadena de consulta de las URL y rutas del mensaje y de la pila, conservando línea y columna', () => {
    const payload = buildClientErrorPayload(
      {
        source: 'web-server',
        message: 'Fallo al pedir https://api.test/api/auth/reset-password?token=abc&email=a@b.es (500) ¿y ahora?',
        stack:
          'at load (https://app.test/_next/chunk.js?v=123:10:5)\n    at /centros/4?tab=1 en /invitacion-centro/sec?x=1',
        path: '/',
      },
      null
    )

    expect(payload.message).toBe('Fallo al pedir https://api.test/api/auth/reset-password (500) ¿y ahora?')
    expect(payload.stack).toBe(
      'at load (https://app.test/_next/chunk.js:10:5)\n    at /centros/4 en /invitacion-centro/[token]'
    )
    expect(JSON.stringify(payload)).not.toMatch(/abc|a@b\.es|sec/)
  })
})

describe('sendClientError', () => {
  it('hace POST con keepalive a /client-errors y el token de la sesión', async () => {
    await sendClientError({ source: 'web-browser', message: 'm', stack: null, path: '/', release: null }, 'tok')

    expect(fetchMock).toHaveBeenCalledTimes(1)
    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit]
    expect(url).toBe('https://api.gesfar.test/api/client-errors')
    expect(init).toMatchObject({ method: 'POST', keepalive: true })
    expect(init.headers).toEqual({
      'Content-Type': 'application/json',
      Accept: 'application/json',
      Authorization: 'Bearer tok',
    })
  })

  it(`sin keepalive si el cuerpo pasa de ${KEEPALIVE_MAX_BYTES} bytes (cupo de 64 KB del navegador)`, async () => {
    await sendClientError({
      source: 'web-browser',
      message: 'm',
      stack: 'ñ'.repeat(CLIENT_ERROR_LIMITS.stack),
      path: '/',
      release: null,
    })

    const [, init] = fetchMock.mock.calls[0] as [string, RequestInit]
    expect(init.keepalive).toBe(false)
    expect(JSON.parse(init.body as string).stack).toHaveLength(CLIENT_ERROR_LIMITS.stack)
  })

  it('sin token no envía Authorization', async () => {
    await sendClientError({ source: 'web-browser', message: 'm', stack: null, path: '/', release: null })

    const [, init] = fetchMock.mock.calls[0] as [string, RequestInit]
    expect(init.headers).not.toHaveProperty('Authorization')
  })

  it('no envía nada si falta la URL de la API (producción sin configuración)', async () => {
    window.__GESFAR_ENV__ = { apiUrl: '', turnstileSiteKey: '', release: null }

    await sendClientError({ source: 'web-browser', message: 'm', stack: null, path: '/', release: null })

    expect(fetchMock).not.toHaveBeenCalled()
  })

  it('nunca lanza aunque fetch falle o no exista', async () => {
    vi.spyOn(console, 'warn').mockImplementation(() => undefined)
    fetchMock.mockRejectedValue(new TypeError('Failed to fetch'))
    await expect(
      sendClientError({ source: 'web-browser', message: 'm', stack: null, path: '/', release: null })
    ).resolves.toBeUndefined()

    fetchMock.mockImplementation(() => {
      throw new Error('síncrono')
    })
    await expect(
      sendClientError({ source: 'web-browser', message: 'm', stack: null, path: '/', release: null })
    ).resolves.toBeUndefined()
  })
})

describe('reportClientError', () => {
  it('envía la versión desplegada y el token guardado', async () => {
    setClientErrorToken('sesion-1')

    await reportClientError({ source: 'web-browser', message: 'Boom', stack: 'at a', path: '/centros?x=1' })

    expect(sentBodies()).toEqual([
      { source: 'web-browser', message: 'Boom', stack: 'at a', path: '/centros', release: 'abc123' },
    ])
    const [, init] = fetchMock.mock.calls[0] as [string, RequestInit]
    expect((init.headers as Record<string, string>).Authorization).toBe('Bearer sesion-1')
  })

  it(`envía como mucho ${MAX_REPORTS_PER_PAGE} por carga de página`, async () => {
    for (let i = 0; i < 8; i++) await reportClientError({ source: 'web-browser', message: `Error ${i}`, path: '/' })

    expect(fetchMock).toHaveBeenCalledTimes(MAX_REPORTS_PER_PAGE)
  })

  it('no repite el mismo mensaje con la misma pila', async () => {
    await reportClientError({ source: 'web-browser', message: 'Boom', stack: 'at a', path: '/' })
    await reportClientError({ source: 'web-browser', message: 'Boom', stack: 'at a', path: '/otra' })
    await reportClientError({ source: 'web-browser', message: 'Boom', stack: 'at b', path: '/' })

    expect(fetchMock).toHaveBeenCalledTimes(2)
  })

  it('un repetido no gasta del límite', async () => {
    for (let i = 0; i < 10; i++) await reportClientError({ source: 'web-browser', message: 'Igual', path: '/' })
    for (let i = 0; i < 4; i++) await reportClientError({ source: 'web-browser', message: `Otro ${i}`, path: '/' })

    expect(fetchMock).toHaveBeenCalledTimes(5)
  })

  it('si el envío falla, avisa en consola una sola vez y nunca lanza', async () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => undefined)
    fetchMock.mockRejectedValue(new TypeError('Failed to fetch'))

    await expect(reportClientError({ source: 'web-browser', message: 'A', path: '/' })).resolves.toBeUndefined()
    await reportClientError({ source: 'web-browser', message: 'B', path: '/' })
    fetchMock.mockResolvedValue(new Response(null, { status: 429 }))
    await reportClientError({ source: 'web-browser', message: 'C', path: '/' })

    expect(warn).toHaveBeenCalledTimes(1)
  })

  it('no lanza con datos raros', async () => {
    await expect(
      reportClientError({
        source: 'web-browser',
        message: undefined as unknown as string,
        path: 42 as unknown as string,
      })
    ).resolves.toBeUndefined()
    expect(sentBodies()[0]).toMatchObject({ message: 'Error sin mensaje', path: '/' })
  })

  it('en producción sin configuración no envía nada', async () => {
    vi.stubEnv('NODE_ENV', 'production')
    delete window.__GESFAR_ENV__

    await reportClientError({ source: 'web-browser', message: 'Boom', path: '/' })

    expect(fetchMock).not.toHaveBeenCalled()
  })
})
