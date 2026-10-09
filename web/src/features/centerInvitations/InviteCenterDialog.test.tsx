import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makeCenterInvitation } from '@/test/fixtures'

import { InvitationLink } from './InvitationLink'
import { InviteCenterButton } from './InviteCenterButton'
import { InviteCenterDialog } from './InviteCenterDialog'

const create = vi.fn()
const enqueueSnackbar = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account } }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({ useCreateCenterInvitation: () => ({ mutateAsync: create, isPending: false }) }))

const t = es.centerInvitations
const label = (text: string) => new RegExp(`^${text}`)
const URL = `http://localhost:3000/invitacion-centro/${'b'.repeat(64)}`

describe('InviteCenterDialog', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    account = makeAccount({ permissions: ['centers.create'] })
  })

  it('con una sola farmacia la preselecciona, crea la invitación y muestra el enlace con el aviso de un solo uso', async () => {
    create.mockResolvedValue(makeCenterInvitation({ url: URL, email: null }))
    render(<InviteCenterDialog onClose={vi.fn()} />)

    await userEvent.click(screen.getByRole('button', { name: t.create }))

    expect(create).toHaveBeenCalledWith({ pharmacy_ids: [10], email: null })
    expect(await screen.findByDisplayValue(URL)).toBeInTheDocument()
    expect(screen.getByText(t.linkOnce)).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: t.linkTitle })).toBeInTheDocument()
  })

  it('con varias farmacias exige elegir al menos una y envía las elegidas con el email', async () => {
    account = makeAccount({
      permissions: ['centers.create'],
      pharmacies: [
        { id: 10, name: 'Farmacia Centro' },
        { id: 20, name: 'Farmacia Norte' },
      ],
    })
    create.mockResolvedValue(makeCenterInvitation({ email: 'resi@centro.es' }))
    render(<InviteCenterDialog onClose={vi.fn()} />)

    await userEvent.click(screen.getByRole('button', { name: t.create }))
    expect(await screen.findByText(t.pharmacyRequired)).toBeInTheDocument()
    expect(create).not.toHaveBeenCalled()

    await userEvent.click(screen.getByRole('combobox', { name: label(t.pharmacies) }))
    await userEvent.click(screen.getByRole('option', { name: 'Farmacia Norte' }))
    await userEvent.keyboard('{Escape}')
    await userEvent.type(screen.getByLabelText(t.email), 'resi@centro.es')
    await userEvent.click(screen.getByRole('button', { name: t.create }))

    expect(create).toHaveBeenCalledWith({ pharmacy_ids: [20], email: 'resi@centro.es' })
    expect(await screen.findByText(t.linkEmailed('resi@centro.es'))).toBeInTheDocument()
  })

  it('valida el email antes de enviar', async () => {
    render(<InviteCenterDialog onClose={vi.fn()} />)

    await userEvent.type(screen.getByLabelText(t.email), 'no-es-un-email')
    await userEvent.click(screen.getByRole('button', { name: t.create }))

    expect(await screen.findByText(es.validation.email)).toBeInTheDocument()
    expect(create).not.toHaveBeenCalled()
  })

  it('pinta en el selector el 422 de una farmacia concreta (pharmacy_ids.N)', async () => {
    create.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'Los datos enviados no son válidos.', {
        'pharmacy_ids.0': ['El valor seleccionado no es válido.'],
      })
    )
    render(<InviteCenterDialog onClose={vi.fn()} />)

    await userEvent.click(screen.getByRole('button', { name: t.create }))

    expect(await screen.findByText('El valor seleccionado no es válido.')).toBeInTheDocument()
    expect(enqueueSnackbar).not.toHaveBeenCalled()
  })

  it('al pasar el límite de invitaciones (429) avisa con un mensaje legible', async () => {
    create.mockRejectedValue(new ApiError(429, 'TOO_MANY_REQUESTS', 'Demasiadas peticiones.'))
    render(<InviteCenterDialog onClose={vi.fn()} />)

    await userEvent.click(screen.getByRole('button', { name: t.create }))

    await waitFor(() => expect(enqueueSnackbar).toHaveBeenCalledWith(t.tooMany, { variant: 'error' }))
  })
})

describe('InvitationLink', () => {
  beforeEach(() => vi.clearAllMocks())

  it('copia el enlace al portapapeles', async () => {
    const writeText = vi.fn().mockResolvedValue(undefined)
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true })
    render(<InvitationLink url={URL} email={null} />)

    fireEvent.click(screen.getByRole('button', { name: t.copy }))

    await waitFor(() => expect(writeText).toHaveBeenCalledWith(URL))
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.copied, { variant: 'success' })
  })

  it('si no puede copiar, pide copiarlo a mano', async () => {
    Object.defineProperty(navigator, 'clipboard', { value: undefined, configurable: true })
    render(<InvitationLink url={URL} email={null} />)

    fireEvent.click(screen.getByRole('button', { name: t.copy }))

    await waitFor(() => expect(enqueueSnackbar).toHaveBeenCalledWith(t.copyFailed, { variant: 'warning' }))
    expect(screen.getByDisplayValue(URL)).toBeInTheDocument()
  })
})

describe('InviteCenterButton', () => {
  it('no aparece sin centers.create', () => {
    account = makeAccount({ permissions: ['centers.view'] })
    render(<InviteCenterButton />)

    expect(screen.queryByRole('button', { name: t.invite })).not.toBeInTheDocument()
  })

  it('abre el diálogo de invitación', async () => {
    account = makeAccount({ permissions: ['centers.create'] })
    render(<InviteCenterButton />)

    await userEvent.click(screen.getByRole('button', { name: t.invite }))

    expect(screen.getByRole('heading', { name: t.dialogTitle })).toBeInTheDocument()
  })
})
