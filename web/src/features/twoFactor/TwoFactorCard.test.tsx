import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount } from '@/test/fixtures'

import { TwoFactorCard } from './TwoFactorCard'

const regenerate = vi.fn()
const disable = vi.fn()
const update = vi.fn()
const enqueueSnackbar = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account }, update }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useRegenerateRecoveryCodes: () => ({ mutateAsync: regenerate }),
  useDisableTwoFactor: () => ({ mutateAsync: disable }),
}))
vi.mock('./TwoFactorSetupFlow', () => ({
  TwoFactorSetupFlow: ({ onDone, onCancel }: { onDone: () => void; onCancel?: () => void }) => (
    <div>
      <button onClick={onDone}>flujo terminado</button>
      <button onClick={onCancel}>flujo cancelado</button>
    </div>
  ),
}))

const t = es.twoFactor
const CODES = Array.from({ length: 10 }, (_, i) => `NEW${String(i).padStart(7, '0')}`)

async function openDialog(button: string) {
  await userEvent.click(screen.getByRole('button', { name: button }))

  return screen.getByRole('dialog')
}

describe('TwoFactorCard', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    update.mockResolvedValue(null)
  })

  it('desactivada: «Activar» abre el flujo y al terminar avisa', async () => {
    account = makeAccount({ two_factor: { enabled: false, required: false } })
    render(<TwoFactorCard />)

    expect(screen.getByText(t.off)).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: t.activate }))
    await userEvent.click(screen.getByRole('button', { name: 'flujo terminado' }))

    expect(enqueueSnackbar).toHaveBeenCalledWith(t.enabledDone, { variant: 'success' })
    expect(screen.getByRole('button', { name: t.activate })).toBeInTheDocument()
  })

  it('obligatoria: se puede regenerar pero no desactivar', () => {
    account = makeAccount({ two_factor: { enabled: true, required: true } })
    render(<TwoFactorCard />)

    expect(screen.getByText(t.on)).toBeInTheDocument()
    expect(screen.getByText(t.requiredHelp)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: t.regenerate })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.disable })).not.toBeInTheDocument()
  })

  it('regenerar pide la contraseña y enseña los códigos nuevos', async () => {
    account = makeAccount({ two_factor: { enabled: true, required: true } })
    regenerate.mockResolvedValue(CODES)
    render(<TwoFactorCard />)

    const dialog = await openDialog(t.regenerate)
    await userEvent.type(within(dialog).getByLabelText(t.password), 'secreta1')
    await userEvent.click(within(dialog).getByRole('button', { name: t.regenerate }))

    expect(regenerate).toHaveBeenCalledWith('secreta1')
    expect(await screen.findByRole('list', { name: t.codesListLabel })).toHaveTextContent(CODES[9])
    await userEvent.click(screen.getByRole('button', { name: t.codesSaved }))
  })

  it('una contraseña incorrecta se pinta en el campo y el diálogo sigue abierto', async () => {
    account = makeAccount({ two_factor: { enabled: true, required: false } })
    disable.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'x', { password: ['La contraseña no es correcta.'] })
    )
    render(<TwoFactorCard />)

    const dialog = await openDialog(t.disable)
    await userEvent.type(within(dialog).getByLabelText(t.password), 'mala')
    await userEvent.click(within(dialog).getByRole('button', { name: t.disable }))

    expect(await within(dialog).findByText('La contraseña no es correcta.')).toBeInTheDocument()
    expect(screen.getByRole('dialog')).toBeInTheDocument()
    expect(update).not.toHaveBeenCalled()
  })

  it('desactivar con la contraseña refresca la sesión', async () => {
    account = makeAccount({ two_factor: { enabled: true, required: false } })
    disable.mockResolvedValue(undefined)
    render(<TwoFactorCard />)

    const dialog = await openDialog(t.disable)
    await userEvent.type(within(dialog).getByLabelText(t.password), 'secreta1')
    await userEvent.click(within(dialog).getByRole('button', { name: t.disable }))

    expect(disable).toHaveBeenCalledWith('secreta1')
    expect(update).toHaveBeenCalled()
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.disabledDone, { variant: 'success' })
  })

  it('si falla el refresco de la sesión tras desactivar, no se muestra como un error de desactivar', async () => {
    account = makeAccount({ two_factor: { enabled: true, required: false } })
    disable.mockResolvedValue(undefined)
    update.mockRejectedValue(new Error('network'))
    render(<TwoFactorCard />)

    const dialog = await openDialog(t.disable)
    await userEvent.type(within(dialog).getByLabelText(t.password), 'secreta1')
    await userEvent.click(within(dialog).getByRole('button', { name: t.disable }))

    expect(enqueueSnackbar).toHaveBeenCalledWith(t.disabledDone, { variant: 'success' })
    expect(enqueueSnackbar).not.toHaveBeenCalledWith(expect.anything(), { variant: 'error' })
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
  })

  it('si la API la declara obligatoria (403) avisa, cierra y refresca la sesión', async () => {
    account = makeAccount({ two_factor: { enabled: true, required: false } })
    disable.mockRejectedValue(
      new ApiError(403, 'FORBIDDEN', 'La verificación en dos pasos es obligatoria para tu rol.')
    )
    render(<TwoFactorCard />)

    const dialog = await openDialog(t.disable)
    await userEvent.type(within(dialog).getByLabelText(t.password), 'secreta1')
    await userEvent.click(within(dialog).getByRole('button', { name: t.disable }))

    expect(enqueueSnackbar).toHaveBeenCalledWith('La verificación en dos pasos es obligatoria para tu rol.', {
      variant: 'error',
    })
    expect(update).toHaveBeenCalled()
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
  })

  it('sin la contraseña no llama a la API', async () => {
    account = makeAccount({ two_factor: { enabled: true, required: false } })
    render(<TwoFactorCard />)

    const dialog = await openDialog(t.disable)
    await userEvent.click(within(dialog).getByRole('button', { name: t.disable }))

    expect(await within(dialog).findByText(es.validation.required)).toBeInTheDocument()
    expect(disable).not.toHaveBeenCalled()
  })
})
