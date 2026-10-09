import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makeCenterInvitation } from '@/test/fixtures'

import type { CenterInvitationListParams } from './api'
import { CenterInvitationsTable } from './CenterInvitationsTable'

const useCenterInvitations = vi.fn()
const revoke = vi.fn()
const resend = vi.fn()
const enqueueSnackbar = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account } }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useCenterInvitations: (params: CenterInvitationListParams) => useCenterInvitations(params),
  useRevokeCenterInvitation: () => ({ mutateAsync: revoke, isPending: false }),
  useResendCenterInvitation: () => ({ mutateAsync: resend, isPending: false }),
  useCreateCenterInvitation: () => ({ mutateAsync: vi.fn(), isPending: false }),
}))

const t = es.centerInvitations
const lastParams = () => useCenterInvitations.mock.calls.at(-1)?.[0] as CenterInvitationListParams
const label = (text: string) => new RegExp(`^${text}`)

describe('CenterInvitationsTable', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    account = makeAccount({ permissions: ['centers.view', 'centers.create'] })
    useCenterInvitations.mockReturnValue({
      data: {
        data: [
          makeCenterInvitation({ id: 3 }),
          makeCenterInvitation({
            id: 4,
            status: 'used',
            email: null,
            center: { id: 40, nombre_centro: 'Residencia Los Olivos' },
          }),
        ],
        meta: { current_page: 1, per_page: 25, total: 2, last_page: 1 },
      },
      isFetching: false,
      error: null,
      refetch: vi.fn(),
    })
  })

  it('muestra estado, farmacias, email y el centro creado con enlace; las usadas no tienen acciones', () => {
    render(<CenterInvitationsTable />)

    expect(screen.getByRole('heading', { name: t.title })).toBeInTheDocument()
    expect(screen.getByText(t.status.pending)).toBeInTheDocument()
    expect(screen.getByText(t.status.used)).toBeInTheDocument()
    expect(screen.getAllByText('Farmacia Centro')).toHaveLength(2)
    expect(screen.getByText(t.noEmail)).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Residencia Los Olivos' })).toHaveAttribute('href', '/centros/40')
    expect(screen.getAllByRole('button', { name: t.resend })).toHaveLength(1)
    expect(screen.getAllByRole('button', { name: t.revoke })).toHaveLength(1)
  })

  it('pide la lista por fecha de creación descendente y solo ordena por las columnas que admite la API', () => {
    render(<CenterInvitationsTable />)

    expect(lastParams().sort).toBe('-created_at')
    const sortable = screen
      .getAllByRole('columnheader')
      .filter(header => header.classList.contains('MuiDataGrid-columnHeader--sortable'))
      .map(header => header.getAttribute('data-field'))
    expect(sortable).toEqual(['expires_at', 'created_at'])
  })

  it('filtra por estado en el servidor y vuelve a la página 1', async () => {
    render(<CenterInvitationsTable />)

    await userEvent.click(screen.getByRole('combobox', { name: label(t.fields.status) }))
    await userEvent.click(screen.getByRole('option', { name: t.status.expired }))

    expect(lastParams()).toMatchObject({ page: 1, filters: { status: 'expired' } })
  })

  it('revoca tras confirmar', async () => {
    revoke.mockResolvedValue(undefined)
    render(<CenterInvitationsTable />)

    await userEvent.click(screen.getByRole('button', { name: t.revoke }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: t.revoke }))

    expect(revoke).toHaveBeenCalledWith(3)
    await waitFor(() => expect(enqueueSnackbar).toHaveBeenCalledWith(t.revoked, { variant: 'success' }))
  })

  it('reenvía y muestra la URL nueva una sola vez', async () => {
    const url = `http://localhost:3000/invitacion-centro/${'n'.repeat(64)}`
    resend.mockResolvedValue(makeCenterInvitation({ id: 3, url }))
    render(<CenterInvitationsTable />)

    await userEvent.click(screen.getByRole('button', { name: t.resend }))

    expect(resend).toHaveBeenCalledWith(3)
    expect(await screen.findByDisplayValue(url)).toBeInTheDocument()
    expect(screen.getByText(t.linkOnce)).toBeInTheDocument()
  })

  it('al pasar el límite de reenvíos (429) avisa con un mensaje legible', async () => {
    resend.mockRejectedValue(new ApiError(429, 'TOO_MANY_REQUESTS', 'Demasiadas peticiones.'))
    render(<CenterInvitationsTable />)

    await userEvent.click(screen.getByRole('button', { name: t.resend }))

    await waitFor(() => expect(enqueueSnackbar).toHaveBeenCalledWith(t.tooMany, { variant: 'error' }))
  })
})
