import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makePharmacy } from '@/test/fixtures'

import { PharmacyForm } from './PharmacyForm'
import { emptyPharmacy, pharmacyToForm } from './schemas'

const create = vi.fn()
const save = vi.fn()
const push = vi.fn()
const update = vi.fn()
const enqueueSnackbar = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account }, update }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useCreatePharmacy: () => ({ mutateAsync: create }),
  useUpdatePharmacy: () => ({ mutateAsync: save }),
}))

const t = es.pharmacies
const submit = () => userEvent.click(screen.getByRole('button', { name: es.common.save }))

describe('PharmacyForm', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    account = makeAccount({ permissions: ['pharmacies.create', 'pharmacies.update', 'billing.manage'] })
  })

  it('crea la farmacia, refresca la sesión y abre la ficha', async () => {
    create.mockResolvedValue(makePharmacy({ id: 12 }))
    render(<PharmacyForm defaultValues={emptyPharmacy} />)

    await userEvent.type(screen.getByRole('textbox', { name: t.fields.name }), 'Farmacia Norte')
    await userEvent.click(screen.getByLabelText(t.fields.has_robot))
    await userEvent.type(screen.getByRole('textbox', { name: t.fields.num_technicians }), '3')
    await userEvent.type(screen.getByRole('combobox', { name: t.fields.pharmacy_systems }), 'Nixfarma{Enter}')
    await submit()

    expect(create).toHaveBeenCalledWith(
      expect.objectContaining({
        name: 'Farmacia Norte',
        nif: null,
        has_robot: true,
        num_technicians: 3,
        pharmacy_systems: ['Nixfarma'],
      })
    )
    expect(update).toHaveBeenCalled()
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.created, { variant: 'success' })
    expect(push).toHaveBeenCalledWith('/farmacias/12')
  })

  it('no envía sin nombre', async () => {
    render(<PharmacyForm defaultValues={emptyPharmacy} />)

    await submit()

    expect(await screen.findByText(es.validation.required)).toBeInTheDocument()
    expect(create).not.toHaveBeenCalled()
  })

  it('pinta en su campo los errores 422 de la API', async () => {
    create.mockRejectedValue(new ApiError(422, 'VALIDATION_FAILED', 'x', { nif: ['Este NIF ya existe en tu cuenta.'] }))
    render(<PharmacyForm defaultValues={emptyPharmacy} />)

    await userEvent.type(screen.getByRole('textbox', { name: t.fields.name }), 'Farmacia Norte')
    await submit()

    expect(await screen.findByText('Este NIF ya existe en tu cuenta.')).toBeInTheDocument()
  })

  it('un sistema demasiado largo muestra el error en el campo y no envía', async () => {
    render(
      <PharmacyForm defaultValues={{ ...emptyPharmacy, name: 'Farmacia Norte', pharmacy_systems: ['x'.repeat(101)] }} />
    )

    await submit()

    expect(await screen.findByText(es.validation.itemMax(100))).toBeInTheDocument()
    expect(create).not.toHaveBeenCalled()
  })

  it('si la API responde que se ha llegado al límite, enlaza a Mi suscripción', async () => {
    create.mockRejectedValue(
      new ApiError(
        422,
        'PLAN_LIMIT_REACHED',
        'Has alcanzado el máximo de farmacias de tu plan. Amplía tu plan en Mi suscripción.'
      )
    )
    render(<PharmacyForm defaultValues={emptyPharmacy} />)

    await userEvent.type(screen.getByRole('textbox', { name: t.fields.name }), 'Farmacia Norte')
    await submit()

    expect(await screen.findByText(es.plan.pharmaciesReached)).toBeInTheDocument()
    expect(screen.queryByText(/Amplía tu plan/)).not.toBeInTheDocument()
    expect(screen.getByRole('link', { name: es.plan.goToSubscription })).toHaveAttribute('href', '/suscripcion')
  })

  it('al editar parte de los datos actuales y guarda con PUT', async () => {
    save.mockResolvedValue(makePharmacy())
    render(<PharmacyForm pharmacyId={10} defaultValues={pharmacyToForm(makePharmacy())} />)

    expect(screen.getByRole('textbox', { name: t.fields.name })).toHaveValue('Farmacia Centro')
    await submit()

    expect(save).toHaveBeenCalledWith(expect.objectContaining({ name: 'Farmacia Centro', robot_space_area: 12.5 }))
    expect(create).not.toHaveBeenCalled()
    expect(push).toHaveBeenCalledWith('/farmacias/10')
  })
})
