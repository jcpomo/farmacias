import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { PermissionModule, Role, SessionData } from '@/lib/api/types'
import { makeAccount } from '@/test/fixtures'

import { RoleForm } from './RoleForm'

const create = vi.fn()
const save = vi.fn()
const remove = vi.fn()
const push = vi.fn()
const update = vi.fn()
const enqueueSnackbar = vi.fn()
let account: SessionData = makeAccount()

const catalog: PermissionModule[] = [
  {
    module: 'pharmacies',
    label: 'Farmacias',
    permissions: [
      { name: 'pharmacies.view', label: 'Ver farmacias', restriction: false },
      { name: 'pharmacies.create', label: 'Crear farmacias', restriction: false },
    ],
  },
]

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account }, update }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  usePermissionCatalog: () => ({ data: catalog, isPending: false, isError: false, error: null, refetch: vi.fn() }),
  useCreateRole: () => ({ mutateAsync: create }),
  useUpdateRole: () => ({ mutateAsync: save }),
  useDeleteRole: () => ({ mutateAsync: remove, isPending: false }),
}))

const t = es.roles
const pharmacist: Role = {
  id: 2,
  name: 'Farmacéutico',
  protected: false,
  users_count: 3,
  assignable: true,
  centers_assigned_only: false,
  permissions: ['pharmacies.view'],
}
const submit = () => userEvent.click(screen.getByRole('button', { name: es.common.save }))

describe('RoleForm', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    account = makeAccount({ roles: ['Titular'], permissions: ['roles.manage'] })
  })

  it('el rol Titular se muestra en solo lectura', () => {
    render(
      <RoleForm
        role={{
          id: 1,
          name: 'Titular',
          protected: true,
          users_count: 1,
          assignable: true,
          centers_assigned_only: false,
          permissions: ['pharmacies.view', 'pharmacies.create'],
        }}
      />
    )

    expect(screen.getByText(t.protectedNotice)).toBeInTheDocument()
    expect(screen.getByRole('textbox', { name: t.name })).toBeDisabled()
    for (const checkbox of screen.getAllByRole('checkbox')) expect(checkbox).toBeDisabled()
    expect(screen.queryByRole('button', { name: es.common.save })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: es.common.delete })).not.toBeInTheDocument()
  })

  it('al guardar un rol que tiene el propio usuario refresca la sesión', async () => {
    account = makeAccount({ roles: ['Farmacéutico'], permissions: ['roles.manage'] })
    save.mockResolvedValue({ ...pharmacist, permissions: ['pharmacies.view', 'pharmacies.create'] })
    render(<RoleForm role={pharmacist} />)

    await userEvent.click(screen.getByRole('checkbox', { name: 'Crear farmacias' }))
    await submit()

    expect(save).toHaveBeenCalledWith({ name: 'Farmacéutico', permissions: ['pharmacies.view', 'pharmacies.create'] })
    expect(update).toHaveBeenCalled()
    expect(push).toHaveBeenCalledWith('/roles')
  })

  it('al guardar un rol ajeno no refresca la sesión', async () => {
    save.mockResolvedValue(pharmacist)
    render(<RoleForm role={pharmacist} />)

    await submit()

    expect(save).toHaveBeenCalled()
    expect(update).not.toHaveBeenCalled()
  })

  it('no deja crear un rol con el nombre del Titular', async () => {
    render(<RoleForm />)

    await userEvent.type(screen.getByRole('textbox', { name: t.name }), 'titular')
    await submit()

    expect(await screen.findByText(t.reservedName)).toBeInTheDocument()
    expect(create).not.toHaveBeenCalled()
  })

  it('pinta el 422 de nombre duplicado en su campo', async () => {
    create.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'x', { name: ['Ya existe un rol con ese nombre.'] })
    )
    render(<RoleForm />)

    await userEvent.type(screen.getByRole('textbox', { name: t.name }), 'Auxiliar')
    await submit()

    expect(await screen.findByText('Ya existe un rol con ese nombre.')).toBeInTheDocument()
  })

  it('un rol con usuarios no se borra: muestra el aviso de la API', async () => {
    remove.mockRejectedValue(new ApiError(409, 'RESOURCE_IN_USE', 'El rol tiene usuarios asignados.'))
    render(<RoleForm role={pharmacist} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: es.common.delete }))

    expect(enqueueSnackbar).toHaveBeenCalledWith('El rol tiene usuarios asignados.', { variant: 'error' })
    expect(push).not.toHaveBeenCalled()
  })
})
