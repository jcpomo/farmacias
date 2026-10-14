import { render } from '@testing-library/react'

import { TwoFactorSetupGuard } from './TwoFactorSetupGuard'

const replace = vi.fn()
const useSession = vi.fn()
let pathname = '/'
vi.mock('next-auth/react', () => ({ useSession: () => useSession() }))
vi.mock('next/navigation', () => ({ usePathname: () => pathname, useRouter: () => ({ replace }) }))

const session = (two_factor: { required: boolean; enabled: boolean } | undefined) => ({
  status: 'authenticated',
  data: { user: {}, expires: 'x', accessToken: 't', account: { user: { id: 1 }, permissions: [], two_factor } },
})

describe('TwoFactorSetupGuard', () => {
  beforeEach(() => {
    pathname = '/'
    replace.mockReset()
    useSession.mockReset()
  })

  it('lleva a /configurar-verificacion cuando la sesión pasa a exigir la verificación sin tenerla', () => {
    useSession.mockReturnValue(session({ required: false, enabled: false }))
    const { rerender } = render(<TwoFactorSetupGuard />)
    expect(replace).not.toHaveBeenCalled()

    useSession.mockReturnValue(session({ required: true, enabled: false }))
    rerender(<TwoFactorSetupGuard />)

    expect(replace).toHaveBeenCalledWith('/configurar-verificacion')
  })

  it('no redirige con la verificación activa, sin exigirla, sin sesión o sin two_factor', () => {
    for (const value of [
      session({ required: true, enabled: true }),
      session({ required: false, enabled: false }),
      session(undefined),
      { status: 'unauthenticated', data: null },
      { status: 'loading', data: undefined },
    ]) {
      useSession.mockReturnValue(value)
      render(<TwoFactorSetupGuard />)
    }

    expect(replace).not.toHaveBeenCalled()
  })

  it('no redirige en la propia página de configuración ni en las páginas públicas', () => {
    useSession.mockReturnValue(session({ required: true, enabled: false }))

    for (pathname of [
      '/configurar-verificacion',
      '/registro',
      `/invitacion-centro/${'a'.repeat(64)}`,
      '/legal/privacidad',
    ])
      render(<TwoFactorSetupGuard />)

    expect(replace).not.toHaveBeenCalled()
  })
})
