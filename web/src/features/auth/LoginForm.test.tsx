import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'

import { LoginForm } from './LoginForm'

const signIn = vi.fn()
const replace = vi.fn()
const refresh = vi.fn()

vi.mock('next-auth/react', () => ({ signIn: (...args: unknown[]) => signIn(...args) }))
vi.mock('next/navigation', () => ({ useRouter: () => ({ replace, refresh }) }))

const t = es.auth.twoFactor
const CHALLENGE = 'c'.repeat(64)

async function submitCredentials() {
  await userEvent.type(screen.getByLabelText(es.auth.login.email), 'ana@farmacia.com')
  await userEvent.type(screen.getByLabelText(es.auth.login.password), 'secreta1')
  await userEvent.click(screen.getByRole('button', { name: es.auth.login.submit }))
}

async function reachCodeStep() {
  signIn.mockResolvedValueOnce({ ok: false, error: `TWO_FACTOR_CHALLENGE:${CHALLENGE}` })
  render(<LoginForm callbackUrl="/albaranes" />)
  await submitCredentials()

  return screen.findByLabelText(t.codeLabel)
}

describe('LoginForm', () => {
  beforeEach(() => vi.clearAllMocks())

  it('sin verificación entra directamente y vuelve a la página de origen', async () => {
    signIn.mockResolvedValueOnce({ ok: true, error: null })
    render(<LoginForm callbackUrl="/albaranes" />)

    await submitCredentials()

    expect(signIn).toHaveBeenCalledWith('credentials', {
      email: 'ana@farmacia.com',
      password: 'secreta1',
      redirect: false,
    })
    expect(replace).toHaveBeenCalledWith('/albaranes')
    expect(refresh).toHaveBeenCalled()
  })

  it('las credenciales incorrectas siguen en el primer paso con su aviso', async () => {
    signIn.mockResolvedValueOnce({ ok: false, error: 'INVALID_CREDENTIALS' })
    render(<LoginForm />)

    await submitCredentials()

    expect(await screen.findByText(es.auth.errors.invalidCredentials)).toBeInTheDocument()
    expect(screen.queryByLabelText(t.codeLabel)).not.toBeInTheDocument()
  })

  it('con verificación pide el código y completa el acceso con el reto', async () => {
    const field = await reachCodeStep()
    expect(replace).not.toHaveBeenCalled()
    expect(field).toHaveFocus()
    expect(field).toHaveAttribute('autocomplete', 'one-time-code')

    signIn.mockResolvedValueOnce({ ok: true, error: null })
    await userEvent.type(field, '123 456')
    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(signIn).toHaveBeenLastCalledWith('two-factor', { challenge: CHALLENGE, code: '123 456', redirect: false })
    expect(replace).toHaveBeenCalledWith('/albaranes')
  })

  it('valida el formato antes de llamar y pinta el código incorrecto en el campo', async () => {
    const field = await reachCodeStep()

    await userEvent.type(field, '12345')
    await userEvent.click(screen.getByRole('button', { name: t.submit }))
    expect(await screen.findByText(t.codeFormat)).toBeInTheDocument()
    expect(signIn).toHaveBeenCalledTimes(1)

    signIn.mockResolvedValueOnce({ ok: false, error: 'INVALID_TWO_FACTOR_CODE' })
    await userEvent.type(field, '6')
    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(await screen.findByText(es.auth.errors.invalidCode)).toBeInTheDocument()
    expect(field).toHaveAttribute('aria-invalid', 'true')
    expect(replace).not.toHaveBeenCalled()
  })

  it('admite un código de recuperación y vuelve al código de la app', async () => {
    await reachCodeStep()

    await userEvent.click(screen.getByRole('button', { name: t.useRecovery }))
    signIn.mockResolvedValueOnce({ ok: true, error: null })
    await userEvent.type(screen.getByLabelText(t.recoveryLabel), 'k7mx-q2rt9p')
    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(signIn).toHaveBeenLastCalledWith('two-factor', {
      challenge: CHALLENGE,
      recovery_code: 'k7mx-q2rt9p',
      redirect: false,
    })

    await userEvent.click(screen.getByRole('button', { name: t.useApp }))
    expect(screen.getByLabelText(t.codeLabel)).toHaveValue('')
  })

  it('un código de recuperación usado se pinta en su campo', async () => {
    await reachCodeStep()
    await userEvent.click(screen.getByRole('button', { name: t.useRecovery }))

    signIn.mockResolvedValueOnce({ ok: false, error: 'INVALID_RECOVERY_CODE' })
    await userEvent.type(screen.getByLabelText(t.recoveryLabel), 'K7MXQ2RT9P')
    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(await screen.findByText(es.auth.errors.invalidRecoveryCode)).toBeInTheDocument()
  })

  it('un reto caducado vuelve al email y la contraseña con el aviso', async () => {
    const field = await reachCodeStep()

    signIn.mockResolvedValueOnce({ ok: false, error: 'TWO_FACTOR_CHALLENGE_EXPIRED' })
    await userEvent.type(field, '123456')
    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(await screen.findByText(es.auth.errors.challengeExpired)).toBeInTheDocument()
    expect(screen.getByLabelText(es.auth.login.password)).toBeInTheDocument()
    expect(screen.queryByLabelText(t.codeLabel)).not.toBeInTheDocument()
  })

  it('demasiados intentos se avisan sin salir del paso; «Volver al acceso» regresa sin aviso', async () => {
    const field = await reachCodeStep()

    signIn.mockResolvedValueOnce({ ok: false, error: 'TOO_MANY_REQUESTS' })
    await userEvent.type(field, '123456')
    await userEvent.click(screen.getByRole('button', { name: t.submit }))
    expect(await screen.findByText(es.auth.errors.tooManyRequests)).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.back }))
    expect(screen.getByLabelText(es.auth.login.password)).toBeInTheDocument()
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
  })
})
