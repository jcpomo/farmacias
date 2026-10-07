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

  it('distingue 401 (sesión revocada) de otros fallos', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('{}', { status: 401 })))
    await expect(refreshAccount('tok')).resolves.toEqual({ status: 'unauthorized' })

    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('{}', { status: 500 })))
    await expect(refreshAccount('tok')).resolves.toEqual({ status: 'error' })

    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('network')))
    await expect(refreshAccount('tok')).resolves.toEqual({ status: 'error' })
  })

  it('una cuenta caducada (402 en otras rutas) sigue refrescando bien porque /auth/me responde 200', async () => {
    const account = { user: { id: 1 }, billing: { status: 'expired' } }
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(JSON.stringify({ data: account }), { status: 200 })))

    await expect(refreshAccount('tok')).resolves.toMatchObject({ status: 'ok' })
  })
})
