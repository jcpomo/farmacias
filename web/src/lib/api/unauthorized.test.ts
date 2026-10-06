import { handleUnauthorized, resetUnauthorized } from './unauthorized'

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
