import { handleSubscriptionRequired, handleUnauthorized, loginCallbackUrl, resetUnauthorized } from './unauthorized'

describe('handleUnauthorized', () => {
  beforeEach(() => resetUnauthorized())

  it('invoca signOut una sola vez ante varios 401 concurrentes', () => {
    const signOutFn = vi.fn()

    handleUnauthorized(signOutFn)
    handleUnauthorized(signOutFn)
    handleUnauthorized(signOutFn)

    expect(signOutFn).toHaveBeenCalledTimes(1)
  })

  it('permite volver a invocar tras el reset', () => {
    const signOutFn = vi.fn()

    handleUnauthorized(signOutFn)
    resetUnauthorized()
    handleUnauthorized(signOutFn)

    expect(signOutFn).toHaveBeenCalledTimes(2)
  })

  it('resetea el guard si signOut rechaza', async () => {
    const signOutFn = vi.fn().mockRejectedValue(new Error('fail'))

    handleUnauthorized(signOutFn)
    await Promise.resolve()
    await Promise.resolve()
    handleUnauthorized(signOutFn)

    expect(signOutFn).toHaveBeenCalledTimes(2)
  })
})

describe('loginCallbackUrl', () => {
  it('vuelve al login con la ruta actual como callbackUrl', () => {
    expect(loginCallbackUrl({ pathname: '/platform/tenants', search: '?page=2' })).toBe(
      '/login?callbackUrl=%2Fplatform%2Ftenants%3Fpage%3D2'
    )
  })
})

describe('handleSubscriptionRequired', () => {
  it('ante varios 402 concurrentes refresca la sesión una sola vez', async () => {
    let finish!: () => void
    const refresh = vi.fn(() => new Promise<void>(resolve => (finish = resolve)))

    const first = handleSubscriptionRequired(refresh)
    const second = handleSubscriptionRequired(refresh)
    expect(second).toBe(first)
    expect(refresh).toHaveBeenCalledTimes(1)

    finish()
    await first
    await handleSubscriptionRequired(() => Promise.resolve())
    expect(refresh).toHaveBeenCalledTimes(1)
  })

  it('libera el bloqueo aunque el refresco falle', async () => {
    const failing = vi.fn().mockRejectedValue(new Error('fail'))
    await handleSubscriptionRequired(failing)

    const next = vi.fn().mockResolvedValue(undefined)
    await handleSubscriptionRequired(next)

    expect(next).toHaveBeenCalledTimes(1)
  })
})
