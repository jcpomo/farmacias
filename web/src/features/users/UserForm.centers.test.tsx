import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makeUser } from '@/test/fixtures'

import { UserForm } from './UserForm'

const create = vi.fn()
const save = vi.fn()
const enqueueSnackbar = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn() }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account }, update: vi.fn() }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('@/features/roles/api', () => ({
  useRoles: () => ({
    data: [
      { id: 2, name: 'Farmacéutico', protected: false, users_count: 0, assignable: true, centers_assigned_only: false },
      { id: 4, name: 'Técnico', protected: false, users_count: 1, assignable: true, centers_assigned_only: true },
    ],
  }),
}))
vi.mock('@/features/centers/api', () => ({
  useCenterChoices: () => ({
    data: [
      { id: 5, nombre_centro: 'Residencia Los Olivos' },
      { id: 6, nombre_centro: 'Centro de Día Sol' },
    ],
    isPending: false,
  }),
}))
vi.mock('./api', () => ({
  useCreateUser: () => ({ mutateAsync: create }),
  useUpdateUser: () => ({ mutateAsync: save }),
  useUserAction: () => ({ mutateAsync: vi.fn(), isPending: false }),
}))

const t = es.users
const label = (text: string) => new RegExp(`^${text}`)
const centersField = () => screen.queryByRole('combobox', { name: label(t.fields.centers) })

async function fill(role: string) {
  await userEvent.type(screen.getByRole('textbox', { name: t.fields.name }), 'Eva')
  await userEvent.type(screen.getByRole('textbox', { name: t.fields.email }), 'eva@farmacia.com')
  await userEvent.click(screen.getByRole('combobox', { name: label(t.fields.role) }))
  await userEvent.click(screen.getByRole('option', { name: role }))
}

describe('UserForm: centros asignados', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    account = makeAccount({ permissions: ['users.create', 'users.update', 'pharmacies.access_all', 'centers.view'] })
  })

  it('con un rol limitado a centros asignados pide los centros y los envía', async () => {
    create.mockResolvedValue(makeUser({ id: 9 }))
    render(<UserForm />)

    await fill('Técnico')
    await userEvent.click(centersField() as HTMLElement)
    await userEvent.click(screen.getByRole('option', { name: 'Residencia Los Olivos' }))
    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    expect(create).toHaveBeenCalledWith(expect.objectContaining({ role: 'Técnico', center_ids: [5] }))
  })

  it('con otro rol no aparece el campo ni se envían centros', async () => {
    create.mockResolvedValue(makeUser({ id: 9 }))
    render(<UserForm />)

    await fill('Farmacéutico')
    expect(centersField()).not.toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    expect(create.mock.calls[0]?.[0]).not.toHaveProperty('center_ids')
  })

  it('sin centers.view no se ofrece el campo', async () => {
    account = makeAccount({ permissions: ['users.create', 'pharmacies.access_all'] })
    render(<UserForm />)

    await fill('Técnico')

    expect(centersField()).not.toBeInTheDocument()
  })

  it('al editar muestra los centros del técnico y pinta el 422 de un centro en el campo', async () => {
    const message = 'Ninguna farmacia de Eva Torres atiende este centro.'
    save.mockRejectedValue(new ApiError(422, 'VALIDATION_FAILED', 'Datos', { 'center_ids.0': [message] }))
    render(
      <UserForm
        user={makeUser({ id: 9, role: 'Técnico', centers: [{ id: 5, nombre_centro: 'Residencia Los Olivos' }] })}
      />
    )

    expect(screen.getByText('Residencia Los Olivos')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    expect(save).toHaveBeenCalledWith(expect.objectContaining({ center_ids: [5] }))
    expect(screen.getByText(`Residencia Los Olivos: ${message}`)).toBeInTheDocument()
    expect(enqueueSnackbar).not.toHaveBeenCalled()
  })

  it('si fallan varios centros (llegan todos a la vez) los muestra todos, cada uno con su nombre', async () => {
    const message = 'Ninguna farmacia de Eva Torres atiende este centro.'
    save.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'Datos', { 'center_ids.0': [message], 'center_ids.1': [message] })
    )
    render(
      <UserForm
        user={makeUser({
          id: 9,
          role: 'Técnico',
          centers: [
            { id: 5, nombre_centro: 'Residencia Los Olivos' },
            { id: 6, nombre_centro: 'Centro de Día Sol' },
          ],
        })}
      />
    )

    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    expect(screen.getByText(`Residencia Los Olivos: ${message} Centro de Día Sol: ${message}`)).toBeInTheDocument()
  })
})
