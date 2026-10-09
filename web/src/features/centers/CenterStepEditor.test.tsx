import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { Center } from '@/lib/api/types'
import { makeAccount, makeCenter, makeCenterOptions } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { CenterStepEditor } from './CenterStepEditor'

const save = vi.fn()
const replace = vi.fn()
const enqueueSnackbar = vi.fn()
let center: Center = makeCenter()

vi.mock('next/navigation', () => ({ useRouter: () => ({ replace, push: vi.fn() }) }))
vi.mock('next-auth/react', () => ({
  useSession: () => ({ data: { account: makeAccount({ permissions: ['centers.view', 'centers.update'] }) } }),
}))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useCenter: () => ({ data: center, isPending: false, error: null, refetch: vi.fn() }),
  useCenterOptions: () => ({ data: makeCenterOptions(), isPending: false, error: null, refetch: vi.fn() }),
  useUpdateCenterStep: () => ({ mutateAsync: save, isPending: false }),
}))

const t = es.centers
const f = t.fields
const title = (step: number) => screen.getByRole('heading', { name: t.stepTitles[step - 1] })
const saveStep = () => userEvent.click(screen.getByRole('button', { name: t.saveStep }))

describe('CenterStepEditor', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    center = makeCenter()
  })

  it('abre el paso de la URL y guarda solo sus campos', async () => {
    save.mockResolvedValue(
      makeCenter({ tipologia: ['mayores_autonomos', 'otros'], tipologia_especificar: 'Salud mental' })
    )
    render(<CenterStepEditor id={5} initialStep={2} />)

    expect(title(2)).toBeInTheDocument()
    await userEvent.click(screen.getByRole('checkbox', { name: 'Otros' }))
    await userEvent.type(screen.getByRole('textbox', { name: startsWith(f.tipologia_especificar) }), 'Salud mental')
    await saveStep()

    expect(save).toHaveBeenCalledWith({
      step: 2,
      payload: { tipologia: ['mayores_autonomos', 'otros'], tipologia_especificar: 'Salud mental' },
    })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.stepSaved, { variant: 'success' })
  })

  it('valida el paso antes de guardar', async () => {
    render(<CenterStepEditor id={5} initialStep={1} />)

    await userEvent.clear(screen.getByRole('textbox', { name: startsWith(f.nombre_centro) }))
    await saveStep()

    expect(save).not.toHaveBeenCalled()
    expect(screen.getByText(es.validation.required)).toBeInTheDocument()
  })

  it('pinta en su campo el 422 de la API para ese paso', async () => {
    save.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'x', {
        numero_plantas: ['Quita antes esa planta de la ubicación de la farmacia.'],
      })
    )
    render(<CenterStepEditor id={5} initialStep={3} />)

    await saveStep()

    expect(screen.getByText('Quita antes esa planta de la ubicación de la farmacia.')).toBeInTheDocument()
  })

  it('con «Solo planta baja» el 422 de numero_plantas se ve bajo el interruptor', async () => {
    center = makeCenter({ numero_plantas: 0, camas_por_planta: { planta_baja: 20 } })
    save.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'x', {
        numero_plantas: ['Quita antes esa planta de la ubicación de la farmacia.'],
      })
    )
    render(<CenterStepEditor id={5} initialStep={3} />)

    await saveStep()

    expect(screen.getByText('Quita antes esa planta de la ubicación de la farmacia.')).toBeInTheDocument()
  })

  it('pasar a «Activo» sin plazas muestra el aviso del plan', async () => {
    center = makeCenter({ status: 'pending' })
    save.mockRejectedValue(new ApiError(422, 'PLAN_LIMIT_REACHED', 'Límite'))
    render(<CenterStepEditor id={5} initialStep={1} />)

    await userEvent.click(screen.getByRole('combobox', { name: startsWith(f.status) }))
    await userEvent.click(screen.getByRole('option', { name: 'Activo' }))
    await saveStep()

    expect(screen.getByRole('alert')).toHaveTextContent(es.plan.centersReached)
    expect(screen.getByText(t.validation.statusLimit)).toBeInTheDocument()
  })

  it('al cambiar de paso con cambios pide confirmación y actualiza la URL', async () => {
    const confirm = vi.spyOn(window, 'confirm').mockReturnValueOnce(false).mockReturnValueOnce(true)
    render(<CenterStepEditor id={5} initialStep={1} />)

    await userEvent.type(screen.getByRole('textbox', { name: startsWith(f.nombre_centro) }), ' II')
    await userEvent.click(screen.getByRole('button', { name: new RegExp(t.steps[1]) }))
    expect(confirm).toHaveBeenCalledWith(t.unsavedStep)
    expect(title(1)).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: new RegExp(t.steps[1]) }))
    expect(title(2)).toBeInTheDocument()
    expect(replace).toHaveBeenCalledWith('/centros/5/editar?paso=2', { scroll: false })
    confirm.mockRestore()
  })

  it('una farmacia del centro que no está en la sesión (desfasada) se muestra desactivada y se reenvía', async () => {
    center = makeCenter({
      pharmacies: [
        { id: 10, name: 'Farmacia Centro' },
        { id: 12, name: 'Farmacia Sur' },
      ],
    })
    save.mockResolvedValue(center)
    render(<CenterStepEditor id={5} initialStep={6} />)

    expect(screen.getByText(`Farmacia Sur (${t.foreignPharmacy})`)).toBeInTheDocument()
    await saveStep()

    expect(save).toHaveBeenCalledWith({
      step: 6,
      payload: expect.objectContaining({ pharmacy_ids: [10, 12] }),
    })
  })

  it('muestra «Paso N de 7» y nombra cada botón de paso sin depender de su etiqueta visible', () => {
    render(<CenterStepEditor id={5} initialStep={3} />)

    expect(screen.getByText(t.stepCaption(3, 7, t.steps[2]))).toBeInTheDocument()
    expect(screen.getByRole('button', { name: t.steps[0] })).toHaveAttribute('aria-label', t.steps[0])
  })

  it('al guardar con un campo inválido enfoca el primer campo con error', async () => {
    render(<CenterStepEditor id={5} initialStep={1} />)

    const name = screen.getByRole('textbox', { name: startsWith(f.nombre_centro) })
    await userEvent.clear(name)
    await saveStep()

    await waitFor(() => expect(name).toHaveFocus())
  })

  it('un 422 de la API enfoca el campo con error', async () => {
    save.mockRejectedValue(new ApiError(422, 'VALIDATION_FAILED', 'x', { zip: ['El código postal no es válido.'] }))
    render(<CenterStepEditor id={5} initialStep={1} />)

    await saveStep()

    await waitFor(() => expect(screen.getByRole('textbox', { name: startsWith(f.zip) })).toHaveFocus())
  })

  it('al cambiar de paso el foco pasa al título del paso', async () => {
    render(<CenterStepEditor id={5} initialStep={1} />)

    await userEvent.click(screen.getByRole('button', { name: t.steps[1] }))

    await waitFor(() => expect(title(2)).toHaveFocus())
  })
})
