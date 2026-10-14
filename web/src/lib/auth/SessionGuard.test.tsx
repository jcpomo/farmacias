import { render } from '@testing-library/react'
import type { Session } from 'next-auth'

import { resetUnauthorized } from '@/lib/api/unauthorized'

import { SessionGuard } from './SessionGuard'

const signOut = vi.fn()
const useSession = vi.fn()
let pathname = '/'
vi.mock('next-auth/react', () => ({
  signOut: (...args: unknown[]) => signOut(...args),
  useSession: () => useSession(),
}))
vi.mock('next/navigation', () => ({ usePathname: () => pathname }))

const account = { user: { id: 1 }, permissions: [] } as unknown as Session['account']

describe('SessionGuard', () => {
  beforeEach(() => {
    pathname = '/'
    resetUnauthorized()
    signOut.mockReset().mockResolvedValue(undefined)
    useSession.mockReset()
  })

  it('cierra la sesión una sola vez si está autenticada pero sin cuenta (revocada)', () => {
    useSession.mockReturnValue({ status: 'authenticated', data: { user: {}, expires: 'x' } })

    const { rerender } = render(<SessionGuard />)
    rerender(<SessionGuard />)
    render(<SessionGuard />)

    expect(signOut).toHaveBeenCalledTimes(1)
    expect(signOut).toHaveBeenCalledWith({ callbackUrl: '/login' })
  })

  it('no hace nada con una sesión válida, sin sesión o mientras carga', () => {
    useSession.mockReturnValue({ status: 'authenticated', data: { user: {}, expires: 'x', account, accessToken: 't' } })
    render(<SessionGuard />)
    useSession.mockReturnValue({ status: 'unauthenticated', data: null })
    render(<SessionGuard />)
    useSession.mockReturnValue({ status: 'loading', data: undefined })
    render(<SessionGuard />)

    expect(signOut).not.toHaveBeenCalled()
  })

  it('en las páginas públicas no expulsa al login con una sesión revocada', () => {
    useSession.mockReturnValue({ status: 'authenticated', data: { user: {}, expires: 'x' } })

    for (pathname of ['/registro', `/invitacion-centro/${'a'.repeat(64)}`, '/legal/privacidad'])
      render(<SessionGuard />)

    expect(signOut).not.toHaveBeenCalled()
  })
})
