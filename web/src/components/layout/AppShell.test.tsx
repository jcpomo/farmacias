import { render, screen } from '@testing-library/react'

import { makeAccount } from '@/test/fixtures'

import { AppShell } from './AppShell'

vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account: makeAccount() } }) }))
vi.mock('next/navigation', () => ({ usePathname: () => '/' }))
vi.mock('@/features/billing/BillingBanner', () => ({ BillingBanner: () => null }))
vi.mock('./UserMenu', () => ({ UserMenu: () => null }))
vi.mock('@/features/notifications/NotificationBell', () => ({
  NotificationBell: () => <button>Campana de prueba</button>,
}))

describe('AppShell', () => {
  it('el shell del cliente lleva la campana', () => {
    render(<AppShell variant="tenant">contenido</AppShell>)

    expect(screen.getByRole('button', { name: 'Campana de prueba' })).toBeInTheDocument()
  })

  it('el de plataforma no (el Super-administrador no tiene avisos y el sondeo fallaría cada 30 s)', () => {
    render(<AppShell variant="platform">contenido</AppShell>)

    expect(screen.queryByRole('button', { name: 'Campana de prueba' })).not.toBeInTheDocument()
  })
})
