import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import type { SessionData } from '@/lib/api/types'
import { makeAccount } from '@/test/fixtures'

import { UserMenu } from './UserMenu'

let account: SessionData = makeAccount()

vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account } }), signOut: vi.fn() }))

describe('UserMenu', () => {
  it('el avatar se anuncia como «Cuenta de …» y el menú lleva a Mi perfil', async () => {
    account = makeAccount()
    render(<UserMenu />)

    await userEvent.click(screen.getByRole('button', { name: es.account.menuAria('Ana') }))

    expect(screen.getByRole('menuitem', { name: es.account.profile })).toHaveAttribute('href', '/perfil')
  })

  it('el Super-administrador no tiene perfil: su menú lleva a la seguridad de la cuenta', async () => {
    account = makeAccount({ user: { ...makeAccount().user, is_superadmin: true }, tenant: null })
    render(<UserMenu />)

    await userEvent.click(screen.getByRole('button', { name: es.account.menuAria('Ana') }))

    expect(screen.queryByRole('menuitem', { name: es.account.profile })).not.toBeInTheDocument()
    expect(screen.getByRole('menuitem', { name: es.account.security })).toHaveAttribute('href', '/platform/seguridad')
  })
})
