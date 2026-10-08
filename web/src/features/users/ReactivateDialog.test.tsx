import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount } from '@/test/fixtures'

import { ReactivateDialog } from './ReactivateDialog'

const push = vi.fn()
const runAction = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account } }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar: vi.fn() }) }))
vi.mock('./api', () => ({ useUserAction: () => ({ mutateAsync: runAction, isPending: false }) }))

const t = es.users
const user = { userId: 5, name: 'Ana López' }

describe('ReactivateDialog', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    account = makeAccount({ permissions: ['users.update', 'billing.manage'] })
  })

  it('pregunta por el usuario desactivado por su nombre', () => {
    render(<ReactivateDialog user={user} onClose={vi.fn()} />)

    expect(screen.getByText('Este email es de Ana López, que está desactivado. ¿Reactivarlo?')).toBeInTheDocument()
  })

  it('sin plazas libres muestra el límite con enlace y no navega', async () => {
    runAction.mockRejectedValue(new ApiError(422, 'PLAN_LIMIT_REACHED', 'Sin plazas libres.'))
    render(<ReactivateDialog user={user} onClose={vi.fn()} />)

    await userEvent.click(screen.getByRole('button', { name: t.reactivate }))

    expect(await screen.findByText(es.plan.usersReached)).toBeInTheDocument()
    expect(screen.queryByText('Sin plazas libres.')).not.toBeInTheDocument()
    expect(screen.getByRole('link', { name: es.plan.goToSubscription })).toHaveAttribute('href', '/suscripcion')
    expect(push).not.toHaveBeenCalled()
  })

  it('cualquier otro error se muestra dentro del diálogo', async () => {
    runAction.mockRejectedValue(new ApiError(403, 'FORBIDDEN', 'No puedes gestionar a este usuario.'))
    render(<ReactivateDialog user={user} onClose={vi.fn()} />)

    await userEvent.click(screen.getByRole('button', { name: t.reactivate }))

    expect(await screen.findByText('No puedes gestionar a este usuario.')).toBeInTheDocument()
  })
})
