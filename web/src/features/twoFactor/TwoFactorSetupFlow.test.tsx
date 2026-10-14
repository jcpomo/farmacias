import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'

import { TwoFactorSetupFlow } from './TwoFactorSetupFlow'

const start = vi.fn()
const confirm = vi.fn()
const update = vi.fn()
const enqueueSnackbar = vi.fn()

const signOut = vi.fn()

vi.mock('next-auth/react', () => ({
  useSession: () => ({ update }),
  signOut: (...args: unknown[]) => signOut(...args),
}))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useStartTwoFactor: () => ({ mutateAsync: start, isPending: false }),
  useConfirmTwoFactor: () => ({ mutateAsync: confirm }),
}))

const t = es.twoFactor
const CODES = Array.from({ length: 10 }, (_, i) => `CODE${String(i).padStart(6, '0')}`)
const SETUP = { secret: 'JBSWY3DPEHPK3PXP', otpauth_url: 'otpauth://totp/x', qr: 'data:image/svg+xml;charset=utf-8,QR' }

const swapped = (accessToken: string) => ({ accessToken, account: { two_factor: { enabled: true, required: true } } })

async function reachCode() {
  start.mockResolvedValue(SETUP)
  await userEvent.click(screen.getByRole('button', { name: t.start }))

  return screen.findByLabelText(t.codeLabel)
}

describe('TwoFactorSetupFlow', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    update.mockResolvedValue(null)
    signOut.mockResolvedValue(undefined)
  })

  it('muestra el QR y la clave, confirma con el token nuevo y enseña los códigos una vez', async () => {
    const onDone = vi.fn()
    render(<TwoFactorSetupFlow onDone={onDone} />)

    const field = await reachCode()
    expect(screen.getByRole('img', { name: t.qrAlt })).toHaveAttribute('src', SETUP.qr)
    expect(screen.getByText('JBSW Y3DP EHPK 3PXP')).toBeInTheDocument()

    confirm.mockResolvedValue({ recovery_codes: CODES, token: '16|nuevo' })
    update.mockResolvedValue(swapped('16|nuevo'))
    await userEvent.type(field, '123456')
    await userEvent.click(screen.getByRole('button', { name: t.confirm }))

    expect(confirm).toHaveBeenCalledWith('123456')
    expect(update).toHaveBeenCalledWith({ accessToken: '16|nuevo' })
    expect(await screen.findByRole('list', { name: t.codesListLabel })).toHaveTextContent(CODES[0])
    expect(onDone).not.toHaveBeenCalled()

    await userEvent.click(screen.getByRole('button', { name: t.codesSaved }))
    expect(onDone).toHaveBeenCalled()
  })

  it('si el cambio de token falla reintenta una vez y, si sigue fallando, pide entrar de nuevo sin perder los códigos', async () => {
    render(<TwoFactorSetupFlow onDone={vi.fn()} />)
    const field = await reachCode()

    confirm.mockResolvedValue({ recovery_codes: CODES, token: '16|nuevo' })
    update.mockResolvedValue({ accessToken: '15|viejo', account: { two_factor: { enabled: false, required: true } } })
    await userEvent.type(field, '123456')
    await userEvent.click(screen.getByRole('button', { name: t.confirm }))

    expect(await screen.findByText(t.sessionLost)).toBeInTheDocument()
    expect(update).toHaveBeenCalledTimes(2)
    expect(screen.getByRole('list', { name: t.codesListLabel })).toHaveTextContent(CODES[0])

    await userEvent.click(screen.getByRole('button', { name: t.codesSavedRelogin }))
    expect(signOut).toHaveBeenCalledWith({ callbackUrl: '/login' })
  })

  it('si el primer cambio de token falla pero el reintento funciona, sigue con normalidad', async () => {
    const onDone = vi.fn()
    render(<TwoFactorSetupFlow onDone={onDone} />)
    const field = await reachCode()

    confirm.mockResolvedValue({ recovery_codes: CODES, token: '16|nuevo' })
    update.mockResolvedValueOnce(null).mockResolvedValueOnce(swapped('16|nuevo'))
    await userEvent.type(field, '123456')
    await userEvent.click(screen.getByRole('button', { name: t.confirm }))

    await userEvent.click(await screen.findByRole('button', { name: t.codesSaved }))
    expect(update).toHaveBeenCalledTimes(2)
    expect(screen.queryByText(t.sessionLost)).not.toBeInTheDocument()
    expect(onDone).toHaveBeenCalled()
  })

  it('si el refresco de la sesión lanza, los códigos se enseñan igual y se pide entrar de nuevo', async () => {
    render(<TwoFactorSetupFlow onDone={vi.fn()} />)
    const field = await reachCode()

    confirm.mockResolvedValue({ recovery_codes: CODES, token: '16|nuevo' })
    update.mockRejectedValue(new Error('network'))
    await userEvent.type(field, '123456')
    await userEvent.click(screen.getByRole('button', { name: t.confirm }))

    expect(await screen.findByText(t.sessionLost)).toBeInTheDocument()
    expect(screen.getByRole('list', { name: t.codesListLabel })).toHaveTextContent(CODES[0])
    expect(update).toHaveBeenCalledTimes(2)
  })

  it('un 422 en el código devuelve el foco al campo', async () => {
    render(<TwoFactorSetupFlow onDone={vi.fn()} />)
    const field = await reachCode()

    confirm.mockRejectedValue(new ApiError(422, 'VALIDATION_FAILED', 'x', { code: ['Incorrecto.'] }))
    await userEvent.type(field, '123456')
    await userEvent.click(screen.getByRole('button', { name: t.confirm }))

    expect(await screen.findByText('Incorrecto.')).toBeInTheDocument()
    expect(field).toHaveFocus()
  })

  it('con un token normal (perfil) solo refresca la sesión', async () => {
    render(<TwoFactorSetupFlow onDone={vi.fn()} />)
    const field = await reachCode()

    confirm.mockResolvedValue({ recovery_codes: CODES, token: null })
    await userEvent.type(field, '123456')
    await userEvent.click(screen.getByRole('button', { name: t.confirm }))

    expect(update).toHaveBeenCalledWith()
    expect(await screen.findByText(t.enabledDone)).toBeInTheDocument()
  })

  it('valida el formato y pinta el código incorrecto de la API en el campo', async () => {
    render(<TwoFactorSetupFlow onDone={vi.fn()} />)
    const field = await reachCode()

    await userEvent.type(field, 'abc')
    await userEvent.click(screen.getByRole('button', { name: t.confirm }))
    expect(await screen.findByText(es.auth.twoFactor.codeFormat)).toBeInTheDocument()
    expect(confirm).not.toHaveBeenCalled()

    confirm.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'x', { code: ['El código no es correcto. Comprueba la hora del móvil.'] })
    )
    await userEvent.clear(field)
    await userEvent.type(field, '654321')
    await userEvent.click(screen.getByRole('button', { name: t.confirm }))

    expect(await screen.findByText('El código no es correcto. Comprueba la hora del móvil.')).toBeInTheDocument()
    expect(update).not.toHaveBeenCalled()
  })

  it('si el secreto ya no vale (INVALID_TRANSITION) avisa y vuelve a empezar', async () => {
    render(<TwoFactorSetupFlow onDone={vi.fn()} />)
    const field = await reachCode()

    confirm.mockRejectedValue(new ApiError(422, 'INVALID_TRANSITION', 'Primero genera el código QR.'))
    await userEvent.type(field, '123456')
    await userEvent.click(screen.getByRole('button', { name: t.confirm }))

    expect(enqueueSnackbar).toHaveBeenCalledWith('Primero genera el código QR.', { variant: 'error' })
    expect(await screen.findByRole('button', { name: t.start })).toBeInTheDocument()
  })

  it('si ya estaba activada al empezar, avisa y refresca la sesión', async () => {
    start.mockRejectedValue(new ApiError(422, 'INVALID_TRANSITION', 'La verificación en dos pasos ya está activada.'))
    render(<TwoFactorSetupFlow onDone={vi.fn()} />)

    await userEvent.click(screen.getByRole('button', { name: t.start }))

    expect(enqueueSnackbar).toHaveBeenCalledWith('La verificación en dos pasos ya está activada.', { variant: 'error' })
    expect(update).toHaveBeenCalledWith()
  })

  it('«Cancelar» solo si quien lo monta lo ofrece', async () => {
    const onCancel = vi.fn()
    const { unmount } = render(<TwoFactorSetupFlow onDone={vi.fn()} onCancel={onCancel} />)
    await userEvent.click(screen.getByRole('button', { name: es.common.cancel }))
    expect(onCancel).toHaveBeenCalled()
    unmount()

    render(<TwoFactorSetupFlow onDone={vi.fn()} />)
    expect(screen.queryByRole('button', { name: es.common.cancel })).not.toBeInTheDocument()
  })

  it('al generar el QR lleva el foco a las instrucciones (no al campo del código) y, al confirmar, al título de los códigos', async () => {
    render(<TwoFactorSetupFlow onDone={vi.fn()} />)
    const field = await reachCode()

    expect(screen.getByText(t.scanStep)).toHaveFocus()
    expect(field).not.toHaveFocus()

    confirm.mockResolvedValue({ recovery_codes: CODES, token: null })
    await userEvent.type(field, '123456')
    await userEvent.click(screen.getByRole('button', { name: t.confirm }))

    expect(await screen.findByRole('heading', { name: t.codesTitle })).toHaveFocus()
  })
})
