import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'

import { PasswordForm } from './PasswordForm'

const post = vi.fn()

vi.mock('@/lib/api/client', () => ({ publicApi: { post: (...args: unknown[]) => post(...args) } }))

describe('PasswordForm', () => {
  beforeEach(() => {
    post.mockReset()
  })

  it('muestra enlace no válido si faltan token o email', () => {
    render(<PasswordForm type="set" />)

    expect(screen.getByText(es.auth.password.invalidLink)).toBeInTheDocument()
  })

  it('envía la contraseña con el tipo y muestra el éxito', async () => {
    post.mockResolvedValue({ data: { data: { message: 'Contraseña guardada. Ya puedes iniciar sesión.' } } })
    render(<PasswordForm type="set" token="tok" email="ana@farmacia.com" />)

    await userEvent.type(screen.getByLabelText(es.auth.password.password), 'Clave1234')
    await userEvent.type(screen.getByLabelText(es.auth.password.confirmation), 'Clave1234')
    await userEvent.click(screen.getByRole('button', { name: es.auth.password.submit }))

    expect(post).toHaveBeenCalledWith('/auth/reset-password', {
      token: 'tok',
      email: 'ana@farmacia.com',
      password: 'Clave1234',
      password_confirmation: 'Clave1234',
      type: 'set',
    })
    expect(await screen.findByText('Contraseña guardada. Ya puedes iniciar sesión.')).toBeInTheDocument()
  })

  it('muestra el error de token caducado y ofrece pedir otro enlace', async () => {
    post.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'x', {
        token: ['El enlace no es válido o ha caducado. Solicita uno nuevo.'],
      })
    )
    render(<PasswordForm type="reset" token="tok" email="ana@farmacia.com" />)

    await userEvent.type(screen.getByLabelText(es.auth.password.password), 'Clave1234')
    await userEvent.type(screen.getByLabelText(es.auth.password.confirmation), 'Clave1234')
    await userEvent.click(screen.getByRole('button', { name: es.auth.password.submit }))

    expect(await screen.findByText('El enlace no es válido o ha caducado. Solicita uno nuevo.')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: es.auth.password.requestNew })).toHaveAttribute('href', '/forgot-password')
  })
})
