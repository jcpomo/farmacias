import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData, TenantUser } from '@/lib/api/types'
import { makeAccount, makeUser } from '@/test/fixtures'

import { UserDetail } from './UserDetail'

const useUser = vi.fn()
const runAction = vi.fn()
const removeUser = vi.fn()
const resetTwoFactor = vi.fn()
const push = vi.fn()
const enqueueSnackbar = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account } }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useUser: () => useUser(),
  useUserAction: () => ({ mutateAsync: runAction, isPending: false }),
  useDeleteUser: () => ({ mutateAsync: removeUser, isPending: false }),
  useResetTwoFactor: () => ({ mutateAsync: resetTwoFactor, isPending: false }),
}))
vi.mock('@/features/files/FileList', () => ({
  FileList: ({ endpoint }: { endpoint: string }) => <div>{`files:${endpoint}`}</div>,
}))

const t = es.users

function present(overrides: Partial<TenantUser> = {}) {
  useUser.mockReturnValue({
    data: makeUser({ id: 5, ...overrides }),
    isPending: false,
    error: null,
    refetch: vi.fn(),
  })
}

describe('UserDetail', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    present()
    account = makeAccount({ permissions: ['users.view', 'users.update', 'users.delete', 'billing.manage'] })
  })

  it('muestra datos, rol, farmacias y documentos privados', () => {
    render(<UserDetail id={5} />)

    expect(screen.getByRole('heading', { name: 'Luis Pérez' })).toBeInTheDocument()
    expect(screen.getByText('luis@farmacia.com')).toBeInTheDocument()
    expect(screen.getByText('Farmacéutico')).toBeInTheDocument()
    expect(screen.getByText('Farmacia Centro')).toBeInTheDocument()
    expect(screen.getByText('files:/users/5/files')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: es.common.edit })).toHaveAttribute('href', '/usuarios/5/editar')
  })

  it('no ofrece reenviar la invitación si ya tiene contraseña', () => {
    render(<UserDetail id={5} />)

    expect(screen.queryByRole('button', { name: t.actions.resendInvite })).not.toBeInTheDocument()
  })

  it('reenvía la invitación si aún no tiene contraseña', async () => {
    present({ has_password: false })
    runAction.mockResolvedValue(null)
    render(<UserDetail id={5} />)
    await userEvent.click(screen.getByRole('button', { name: t.actions.resendInvite }))

    expect(runAction).toHaveBeenCalledWith({ id: 5, action: 'resend-invite' })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.done['resend-invite'], { variant: 'success' })
  })

  it('al pasar el límite de reenvíos (429) avisa con un mensaje legible', async () => {
    present({ has_password: false })
    runAction.mockRejectedValue(new ApiError(429, 'HTTP_ERROR', 'Too Many Attempts.'))
    render(<UserDetail id={5} />)
    await userEvent.click(screen.getByRole('button', { name: t.actions.resendInvite }))

    expect(enqueueSnackbar).toHaveBeenCalledWith(t.resendThrottled, { variant: 'error' })
  })

  it('muestra el mensaje de la API cuando rechaza la acción (403)', async () => {
    runAction.mockRejectedValue(new ApiError(403, 'FORBIDDEN', 'Solo un Titular puede gestionar a otro Titular.'))
    render(<UserDetail id={5} />)

    await userEvent.click(screen.getByRole('button', { name: t.actions.deactivate }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: t.actions.deactivate }))

    expect(enqueueSnackbar).toHaveBeenCalledWith('Solo un Titular puede gestionar a otro Titular.', {
      variant: 'error',
    })
  })

  it('desactivar pide confirmación', async () => {
    runAction.mockResolvedValue(makeUser({ id: 5, active: false }))
    render(<UserDetail id={5} />)

    await userEvent.click(screen.getByRole('button', { name: t.actions.deactivate }))
    const dialog = screen.getByRole('dialog')
    expect(dialog).toHaveTextContent(t.deactivateConfirm('Luis Pérez'))
    await userEvent.click(within(dialog).getByRole('button', { name: t.actions.deactivate }))

    expect(runAction).toHaveBeenCalledWith({ id: 5, action: 'deactivate' })
  })

  it('borrar explica que el email queda libre y vuelve al listado', async () => {
    removeUser.mockResolvedValue(undefined)
    render(<UserDetail id={5} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    const dialog = screen.getByRole('dialog')
    expect(dialog).toHaveTextContent(/su email quedará libre/)
    await userEvent.click(within(dialog).getByRole('button', { name: es.common.delete }))

    expect(removeUser).toHaveBeenCalled()
    expect(push).toHaveBeenCalledWith('/usuarios')
  })

  it('reactivar sin plazas libres enlaza a Mi suscripción', async () => {
    present({ active: false })
    runAction.mockRejectedValue(
      new ApiError(
        422,
        'PLAN_LIMIT_REACHED',
        'Has alcanzado el máximo de trabajadores de tu plan. Amplía tu plan en Mi suscripción.'
      )
    )
    render(<UserDetail id={5} />)

    await userEvent.click(screen.getByRole('button', { name: t.actions.activate }))

    expect(await screen.findByText(es.plan.usersReached)).toBeInTheDocument()
    expect(screen.queryByText(/Amplía tu plan/)).not.toBeInTheDocument()
    expect(screen.getByRole('link', { name: es.plan.goToSubscription })).toHaveAttribute('href', '/suscripcion')
  })

  it('uno mismo no puede desactivarse ni borrarse, pero ve sus documentos', () => {
    account = makeAccount({ user: { ...makeAccount().user, id: 5 }, permissions: ['users.view'] })
    render(<UserDetail id={5} />)

    expect(screen.queryByRole('button', { name: t.actions.deactivate })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: es.common.delete })).not.toBeInTheDocument()
    expect(screen.getByText('files:/users/5/files')).toBeInTheDocument()
  })

  it('sin users.update no ve los documentos privados de otros ni las acciones', () => {
    account = makeAccount({ permissions: ['users.view'] })
    render(<UserDetail id={5} />)

    expect(screen.queryByText(/files:/)).not.toBeInTheDocument()
    expect(screen.queryByRole('link', { name: es.common.edit })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.actions.deactivate })).not.toBeInTheDocument()
  })

  it('desactivar a un conductor con albaranes en curso muestra el mensaje de la API', async () => {
    const message = 'Es el conductor de 3 albaranes pendientes o en ruta. Reasígnalos antes.'
    runAction.mockRejectedValue(new ApiError(409, 'RESOURCE_IN_USE', message))
    render(<UserDetail id={5} />)

    await userEvent.click(screen.getByRole('button', { name: t.actions.deactivate }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: t.actions.deactivate }))

    expect(await screen.findByRole('alert')).toHaveTextContent(message)
    expect(enqueueSnackbar).not.toHaveBeenCalled()
  })

  it('borrar a un conductor con albaranes en curso muestra el mensaje y no sale de la ficha', async () => {
    const message = 'Es el conductor de 2 albaranes pendientes o en ruta. Reasígnalos antes.'
    removeUser.mockRejectedValue(new ApiError(409, 'RESOURCE_IN_USE', message))
    render(<UserDetail id={5} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: es.common.delete }))

    expect(await screen.findByRole('alert')).toHaveTextContent(message)
    expect(push).not.toHaveBeenCalled()
  })

  describe('restablecer la verificación en dos pasos', () => {
    it('el Titular la restablece a otro usuario que la tiene activada, con confirmación', async () => {
      present({ two_factor_enabled: true })
      resetTwoFactor.mockResolvedValue(undefined)
      render(<UserDetail id={5} />)

      expect(screen.getByText(t.twoFactorOn)).toBeInTheDocument()
      await userEvent.click(screen.getByRole('button', { name: t.actions.resetTwoFactor }))
      const dialog = screen.getByRole('dialog')
      expect(dialog).toHaveTextContent(t.resetTwoFactorConfirm('Luis Pérez'))
      await userEvent.click(within(dialog).getByRole('button', { name: t.actions.resetTwoFactor }))

      expect(resetTwoFactor).toHaveBeenCalled()
      expect(enqueueSnackbar).toHaveBeenCalledWith(t.twoFactorReset, { variant: 'success' })
    })

    it('no se ofrece sin verificación activa, a uno mismo ni a quien no es Titular', () => {
      present({ two_factor_enabled: false })
      const { unmount } = render(<UserDetail id={5} />)
      expect(screen.getByText(t.twoFactorOff)).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: t.actions.resetTwoFactor })).not.toBeInTheDocument()
      unmount()

      present({ id: 1, two_factor_enabled: true })
      const self = render(<UserDetail id={1} />)
      expect(screen.queryByRole('button', { name: t.actions.resetTwoFactor })).not.toBeInTheDocument()
      self.unmount()

      account = makeAccount({ roles: ['Farmacéutico'], permissions: ['users.view', 'users.update', 'users.delete'] })
      present({ two_factor_enabled: true })
      render(<UserDetail id={5} />)
      expect(screen.queryByRole('button', { name: t.actions.resetTwoFactor })).not.toBeInTheDocument()
    })

    it('muestra el motivo de la API si lo rechaza (403 techo, 422 ya restablecida)', async () => {
      present({ two_factor_enabled: true })
      resetTwoFactor.mockRejectedValue(
        new ApiError(422, 'INVALID_TRANSITION', 'Este usuario no tiene activada la verificación en dos pasos.')
      )
      render(<UserDetail id={5} />)

      await userEvent.click(screen.getByRole('button', { name: t.actions.resetTwoFactor }))
      await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: t.actions.resetTwoFactor }))

      expect(enqueueSnackbar).toHaveBeenCalledWith('Este usuario no tiene activada la verificación en dos pasos.', {
        variant: 'error',
      })
    })
  })
})
