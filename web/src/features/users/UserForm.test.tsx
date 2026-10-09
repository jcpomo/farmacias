import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makeUser } from '@/test/fixtures'

import { UserForm } from './UserForm'

const push = vi.fn()
const create = vi.fn()
const save = vi.fn()
const runAction = vi.fn()
const update = vi.fn()
const enqueueSnackbar = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account }, update }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('@/features/roles/api', () => ({
  useRoles: () => ({
    data: [
      { id: 1, name: 'Titular', protected: true, users_count: 1, assignable: false },
      { id: 2, name: 'Farmacéutico', protected: false, users_count: 0, assignable: true },
      { id: 3, name: 'Administración', protected: false, users_count: 1, assignable: false },
    ],
  }),
}))
vi.mock('@/features/centers/api', () => ({ useCenterChoices: () => ({ data: [], isPending: false }) }))
vi.mock('./api', () => ({
  useCreateUser: () => ({ mutateAsync: create }),
  useUpdateUser: () => ({ mutateAsync: save }),
  useUserAction: () => ({ mutateAsync: runAction, isPending: false }),
}))

const t = es.users
const label = (text: string) => new RegExp(`^${text}`)
const submit = () => userEvent.click(screen.getByRole('button', { name: es.common.save }))

async function fillRequired() {
  await userEvent.type(screen.getByRole('textbox', { name: t.fields.name }), 'Luis')
  await userEvent.type(screen.getByRole('textbox', { name: t.fields.email }), 'luis@farmacia.com')
  await userEvent.click(screen.getByRole('combobox', { name: label(t.fields.role) }))
  await userEvent.click(screen.getByRole('option', { name: 'Farmacéutico' }))
}

async function pickPharmacy(name: string) {
  await userEvent.click(screen.getByRole('combobox', { name: label(t.fields.pharmacies) }))
  await userEvent.click(screen.getByRole('option', { name }))
  await userEvent.keyboard('{Escape}')
}

describe('UserForm', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    account = makeAccount({
      permissions: ['users.create', 'users.update', 'pharmacies.access_all', 'billing.manage'],
    })
  })

  it('crea el usuario con rol y farmacias y lleva a su ficha', async () => {
    create.mockResolvedValue(makeUser({ id: 9 }))
    render(<UserForm />)

    await fillRequired()
    await pickPharmacy('Farmacia Centro')
    await submit()

    expect(create).toHaveBeenCalledWith(
      expect.objectContaining({
        name: 'Luis',
        last_name: null,
        email: 'luis@farmacia.com',
        role: 'Farmacéutico',
        pharmacy_ids: [10],
      })
    )
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.created, { variant: 'success' })
    expect(push).toHaveBeenCalledWith('/usuarios/9')
  })

  it('si el email es de un usuario desactivado ofrece reactivarlo y lleva a su ficha', async () => {
    create.mockRejectedValue(new ApiError(409, 'USER_EXISTS_INACTIVE', 'x', {}, { user_id: 5, name: 'Ana López' }))
    runAction.mockResolvedValue(makeUser({ id: 5 }))
    render(<UserForm />)

    await fillRequired()
    await submit()

    expect(await screen.findByText(t.reactivateBody('Ana López'))).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: t.reactivate }))

    expect(runAction).toHaveBeenCalledWith({ id: 5, action: 'activate' })
    expect(push).toHaveBeenCalledWith('/usuarios/5')
  })

  it('sin pharmacies.access_all exige una de sus farmacias', async () => {
    account = makeAccount({ roles: ['Farmacéutico'], permissions: ['users.create'] })
    render(<UserForm />)

    await fillRequired()
    await submit()

    expect(await screen.findByText(t.pharmacyRequired)).toBeInTheDocument()
    expect(create).not.toHaveBeenCalled()
  })

  it('solo ofrece los roles que la API marca como asignables', async () => {
    account = makeAccount({ roles: ['Farmacéutico'], permissions: ['users.create', 'pharmacies.access_all'] })
    render(<UserForm />)

    await userEvent.click(screen.getByRole('combobox', { name: label(t.fields.role) }))

    expect(screen.getByRole('option', { name: 'Farmacéutico' })).toBeInTheDocument()
    expect(screen.queryByRole('option', { name: 'Titular' })).not.toBeInTheDocument()
    expect(screen.queryByRole('option', { name: 'Administración' })).not.toBeInTheDocument()
  })

  it('nadie cambia su propio rol', () => {
    render(<UserForm user={makeUser({ id: account.user.id, role: 'Titular' })} />)

    expect(screen.getByRole('combobox', { name: label(t.fields.role) })).toHaveAttribute('aria-disabled', 'true')
    expect(screen.getByText(t.ownRoleLocked)).toBeInTheDocument()
  })

  it('conserva, desactivadas, las farmacias del usuario que no gestiono', async () => {
    account = makeAccount({ roles: ['Farmacéutico'], permissions: ['users.update'] })
    const user = makeUser({
      id: 7,
      pharmacies: [
        { id: 10, name: 'Farmacia Centro' },
        { id: 20, name: 'Farmacia Norte' },
      ],
    })
    save.mockResolvedValue(user)
    render(<UserForm user={user} />)

    await userEvent.click(screen.getByRole('combobox', { name: label(t.fields.pharmacies) }))
    expect(screen.getByRole('option', { name: label('Farmacia Norte') })).toHaveAttribute('aria-disabled', 'true')
    await userEvent.keyboard('{Escape}')
    await submit()

    expect(save).toHaveBeenCalledWith(expect.objectContaining({ pharmacy_ids: [10, 20] }))
  })

  it('al editarse a uno mismo refresca la sesión', async () => {
    const me = makeUser({ id: account.user.id, role: 'Titular' })
    save.mockResolvedValue(me)
    render(<UserForm user={me} />)

    await submit()

    expect(save).toHaveBeenCalled()
    expect(update).toHaveBeenCalled()
  })

  it('si el email ya está en uso (422) lo muestra en el campo', async () => {
    create.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'Datos no válidos.', { email: ['Este email ya está en uso.'] })
    )
    render(<UserForm />)

    await fillRequired()
    await submit()

    expect(await screen.findByText('Este email ya está en uso.')).toBeInTheDocument()
    expect(screen.getByRole('textbox', { name: t.fields.email })).toHaveAttribute('aria-invalid', 'true')
    expect(push).not.toHaveBeenCalled()
  })

  it('sin plazas de trabajadores muestra el aviso con el enlace a Mi suscripción', async () => {
    create.mockRejectedValue(
      new ApiError(
        422,
        'PLAN_LIMIT_REACHED',
        'Has alcanzado el máximo de trabajadores de tu plan. Amplía tu plan en Mi suscripción.'
      )
    )
    render(<UserForm />)

    await fillRequired()
    await submit()

    expect(await screen.findByText(es.plan.usersReached)).toBeInTheDocument()
    expect(screen.queryByText(/Amplía tu plan/)).not.toBeInTheDocument()
    expect(screen.getByRole('link', { name: es.plan.goToSubscription })).toHaveAttribute('href', '/suscripcion')
  })
})
