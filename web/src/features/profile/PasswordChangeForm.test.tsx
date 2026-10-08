import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'

import { PasswordChangeForm } from './PasswordChangeForm'

const change = vi.fn()
const enqueueSnackbar = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({ useChangePassword: () => ({ mutateAsync: change }) }))

const t = es.profile

async function fill(current: string, next: string, confirmation: string) {
  await userEvent.type(screen.getByLabelText(t.currentPassword), current)
  await userEvent.type(screen.getByLabelText(t.newPassword), next)
  await userEvent.type(screen.getByLabelText(t.confirmation), confirmation)
  await userEvent.click(screen.getByRole('button', { name: t.changePassword }))
}

describe('PasswordChangeForm', () => {
  beforeEach(() => vi.clearAllMocks())

  it('cambia la contraseña, avisa y vacía el formulario', async () => {
    change.mockResolvedValue(undefined)
    render(<PasswordChangeForm />)

    await fill('Vieja1234', 'Nueva1234', 'Nueva1234')

    expect(change).toHaveBeenCalledWith({
      current_password: 'Vieja1234',
      password: 'Nueva1234',
      password_confirmation: 'Nueva1234',
    })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.passwordChanged, { variant: 'success' })
    expect(screen.getByLabelText(t.currentPassword)).toHaveValue('')
  })

  it('si la contraseña actual no es correcta lo dice en su campo', async () => {
    change.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'x', { current_password: ['La contraseña actual no es correcta.'] })
    )
    render(<PasswordChangeForm />)

    await fill('Mala1234', 'Nueva1234', 'Nueva1234')

    expect(await screen.findByText('La contraseña actual no es correcta.')).toBeInTheDocument()
  })

  it('al pasar el límite de intentos (429) avisa con un mensaje legible', async () => {
    change.mockRejectedValue(new ApiError(429, 'HTTP_ERROR', 'Too Many Attempts.'))
    render(<PasswordChangeForm />)

    await fill('Vieja1234', 'Nueva1234', 'Nueva1234')

    await vi.waitFor(() => expect(enqueueSnackbar).toHaveBeenCalledWith(t.passwordThrottled, { variant: 'error' }))
  })

  it('no envía si las contraseñas nuevas no coinciden', async () => {
    render(<PasswordChangeForm />)

    await fill('Vieja1234', 'Nueva1234', 'Otra12345')

    expect(await screen.findByText(es.validation.passwordMismatch)).toBeInTheDocument()
    expect(change).not.toHaveBeenCalled()
  })
})
