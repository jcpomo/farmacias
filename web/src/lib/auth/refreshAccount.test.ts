import { needsRefresh, REFRESH_INTERVAL_MS, refreshAccount } from './refreshAccount'

describe('needsRefresh', () => {
  it('refresca si nunca se ha refrescado o si ha pasado el intervalo', () => {
    expect(needsRefresh(undefined, 1000)).toBe(true)
    expect(needsRefresh(1000, 1000 + REFRESH_INTERVAL_MS - 1)).toBe(false)
    expect(needsRefresh(1000, 1000 + REFRESH_INTERVAL_MS)).toBe(true)
  })
})

describe('refreshAccount', () => {
  afterEach(() => vi.unstubAllGlobals())

  it('devuelve la sesión nueva si /auth/me responde 200', async () => {
    const account = { user: { id: 1 }, billing: { status: 'active' } }
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(JSON.stringify({ data: account }), { status: 200 })))

    await expect(refreshAccount('tok')).resolves.toEqual({ status: 'ok', account })
    expect(fetch).toHaveBeenCalledWith(
      expect.stringContaining('/auth/me'),
      expect.objectContaining({ headers: expect.objectContaining({ Authorization: 'Bearer tok' }) })
    )
  })

  it('trata 401 como sesión revocada y los fallos transitorios como error', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('{}', { status: 401 })))
    await expect(refreshAccount('tok')).resolves.toEqual({ status: 'revoked' })

    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('{}', { status: 500 })))
    await expect(refreshAccount('tok')).resolves.toEqual({ status: 'error' })

    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('network')))
    await expect(refreshAccount('tok')).resolves.toEqual({ status: 'error' })
  })

  it.each(['TENANT_SUSPENDED', 'USER_DISABLED'])('trata 403 %s como sesión revocada', async code => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(new Response(JSON.stringify({ message: 'x', code }), { status: 403 }))
    )

    await expect(refreshAccount('tok')).resolves.toEqual({ status: 'revoked' })
  })

  it('un 403 con otro código (o sin cuerpo JSON) es un error transitorio', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(new Response(JSON.stringify({ message: 'x', code: 'FORBIDDEN' }), { status: 403 }))
    )
    await expect(refreshAccount('tok')).resolves.toEqual({ status: 'error' })

    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('<html>', { status: 403 })))
    await expect(refreshAccount('tok')).resolves.toEqual({ status: 'error' })
  })

  it('corta la petición a los 5 s', async () => {
    const timeout = vi.spyOn(AbortSignal, 'timeout')
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new DOMException('timeout', 'TimeoutError')))

    await expect(refreshAccount('tok')).resolves.toEqual({ status: 'error' })
    expect(timeout).toHaveBeenCalledWith(5000)
    expect(fetch).toHaveBeenCalledWith(expect.any(String), expect.objectContaining({ signal: expect.any(AbortSignal) }))
    timeout.mockRestore()
  })

  it('una cuenta caducada (402 en otras rutas) sigue refrescando bien porque /auth/me responde 200', async () => {
    const account = { user: { id: 1 }, billing: { status: 'expired' } }
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(JSON.stringify({ data: account }), { status: 200 })))

    await expect(refreshAccount('tok')).resolves.toMatchObject({ status: 'ok' })
  })
})
