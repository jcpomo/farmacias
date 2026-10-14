import { getServerSession } from 'next-auth'
import type * as ReactModule from 'react'

import { makeAccount } from '@/test/fixtures'

import {
  redirectIfAuthenticated,
  requirePlatformSession,
  requireTenantPermission,
  requireTenantSession,
  requireTwoFactorSetupSession,
} from './session'

vi.mock('server-only', () => ({}))
vi.mock('react', async importOriginal => ({
  ...(await importOriginal<typeof ReactModule>()),
  cache: <T>(fn: T) => fn,
}))
vi.mock('next-auth', () => ({ getServerSession: vi.fn() }))
vi.mock('./options', () => ({ authOptions: {} }))
vi.mock('next/navigation', () => ({
  redirect: (url: string) => {
    throw new Error(`REDIRECT:${url}`)
  },
  notFound: () => {
    throw new Error('NOT_FOUND')
  },
}))

const serverSession = vi.mocked(getServerSession)

describe('requireTenantPermission', () => {
  it('devuelve la sesión si tiene alguno de los permisos pedidos', async () => {
    const account = makeAccount({ permissions: ['users.update'] })
    serverSession.mockResolvedValue({ accessToken: 't', account, expires: 'x' } as never)

    await expect(requireTenantPermission(['users.create', 'users.update'])).resolves.toMatchObject({ account })
  })

  it('responde 404 si no tiene el permiso', async () => {
    serverSession.mockResolvedValue({ accessToken: 't', account: makeAccount(), expires: 'x' } as never)

    await expect(requireTenantPermission('pharmacies.view')).rejects.toThrow('NOT_FOUND')
  })

  it('manda al login sin sesión y a la plataforma al Super-administrador', async () => {
    serverSession.mockResolvedValue(null as never)
    await expect(requireTenantPermission('pharmacies.view')).rejects.toThrow('REDIRECT:/login')

    const admin = makeAccount({ user: { ...makeAccount().user, is_superadmin: true }, tenant: null })
    serverSession.mockResolvedValue({ accessToken: 't', account: admin, expires: 'x' } as never)
    await expect(requireTenantPermission('pharmacies.view')).rejects.toThrow('REDIRECT:/platform')
  })
})

describe('verificación en dos pasos pendiente', () => {
  const pending = { required: true, enabled: false }
  const admin = (twoFactor = pending) =>
    makeAccount({ user: { ...makeAccount().user, is_superadmin: true }, tenant: null, two_factor: twoFactor })

  it('las páginas de cliente y de plataforma llevan a /configurar-verificacion', async () => {
    serverSession.mockResolvedValue({
      accessToken: 't',
      account: makeAccount({ two_factor: pending }),
      expires: 'x',
    } as never)
    await expect(requireTenantSession()).rejects.toThrow('REDIRECT:/configurar-verificacion')
    await expect(requireTenantPermission([])).rejects.toThrow('REDIRECT:/configurar-verificacion')
    await expect(redirectIfAuthenticated()).rejects.toThrow('REDIRECT:/configurar-verificacion')

    serverSession.mockResolvedValue({ accessToken: 't', account: admin(), expires: 'x' } as never)
    await expect(requirePlatformSession()).rejects.toThrow('REDIRECT:/configurar-verificacion')
  })

  it('/configurar-verificacion exige la verificación pendiente; si no, cada uno a su inicio', async () => {
    serverSession.mockResolvedValue({
      accessToken: 't',
      account: makeAccount({ two_factor: pending }),
      expires: 'x',
    } as never)
    await expect(requireTwoFactorSetupSession()).resolves.toMatchObject({ accessToken: 't' })

    const done = { required: true, enabled: true }
    serverSession.mockResolvedValue({
      accessToken: 't',
      account: makeAccount({ two_factor: done }),
      expires: 'x',
    } as never)
    await expect(requireTwoFactorSetupSession()).rejects.toThrow('REDIRECT:/')

    serverSession.mockResolvedValue({ accessToken: 't', account: admin(done), expires: 'x' } as never)
    await expect(requireTwoFactorSetupSession()).rejects.toThrow('REDIRECT:/platform')

    serverSession.mockResolvedValue(null as never)
    await expect(requireTwoFactorSetupSession()).rejects.toThrow('REDIRECT:/login')
  })

  it('activada u opcional no cambia nada', async () => {
    const account = makeAccount({ two_factor: { required: true, enabled: true } })
    serverSession.mockResolvedValue({ accessToken: 't', account, expires: 'x' } as never)

    await expect(requireTenantSession()).resolves.toMatchObject({ account })
  })
})
