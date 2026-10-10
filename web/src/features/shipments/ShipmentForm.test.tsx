import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makeShipment } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { emptyItem, emptyShipmentForm, shipmentToForm } from './schemas/form'
import { ShipmentForm } from './ShipmentForm'

const create = vi.fn()
const update = vi.fn()
const push = vi.fn()
const enqueueSnackbar = vi.fn()
const guard = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account } }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('@/features/centers/useUnsavedChangesGuard', () => ({
  useUnsavedChangesGuard: (active: boolean, message: string) => guard(active, message),
}))
vi.mock('./api', () => ({
  useCreateShipment: () => ({ mutateAsync: create }),
  useUpdateShipment: () => ({ mutateAsync: update }),
  usePharmacyCenterChoices: () => ({ data: [{ id: 5, nombre_centro: 'Residencia Los Olivos' }], isError: false }),
  useDriverCandidates: () => ({ data: [{ id: 7, name: 'Ana Ruiz' }], isError: false }),
}))

const t = es.shipments
const f = t.fields
const PHARMACIES = [{ id: 10, name: 'Farmacia Centro' }]

async function pick(label: string, option: string) {
  await userEvent.click(screen.getByRole('combobox', { name: startsWith(label) }))
  await userEvent.click(screen.getByRole('option', { name: option }))
}

function renderNew() {
  render(<ShipmentForm pharmacies={PHARMACIES} defaultValues={emptyShipmentForm(10)} />)
}

describe('ShipmentForm', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    create.mockResolvedValue(makeShipment())
    update.mockResolvedValue(makeShipment())
    account = makeAccount({ permissions: ['shipments.view', 'shipments.create', 'shipments.publish'] })
  })

  it('«Guardar borrador» crea el albarán sin publicar, sin las filas vacías, y abre la ficha', async () => {
    renderNew()

    await pick(f.center_id, 'Residencia Los Olivos')
    await userEvent.type(screen.getByRole('textbox', { name: startsWith(t.item.name) }), 'Omeprazol')
    await userEvent.click(screen.getByRole('button', { name: t.addItem }))
    await userEvent.click(screen.getByRole('button', { name: t.saveDraft }))

    expect(create).toHaveBeenCalledWith(
      expect.objectContaining({
        pharmacy_id: 10,
        center_id: 5,
        driver_id: null,
        publish: false,
        items: [expect.objectContaining({ name: 'Omeprazol', quantity: 1 })],
      })
    )
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.savedDraft, { variant: 'success' })
    expect(push).toHaveBeenCalledWith('/albaranes/12')
  })

  it('«Guardar y publicar» sin conductor marca el campo y no llama a la API', async () => {
    renderNew()

    await pick(f.center_id, 'Residencia Los Olivos')
    await userEvent.click(screen.getByRole('button', { name: t.saveAndPublish }))

    expect(await screen.findByText(t.driverRequiredToPublish)).toBeInTheDocument()
    expect(create).not.toHaveBeenCalled()
  })

  it('«Guardar y publicar» con conductor publica en la misma petición', async () => {
    renderNew()

    await pick(f.center_id, 'Residencia Los Olivos')
    await pick(f.driver_id, 'Ana Ruiz')
    await userEvent.click(screen.getByRole('button', { name: t.saveAndPublish }))

    expect(create).toHaveBeenCalledWith(expect.objectContaining({ driver_id: 7, publish: true }))
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.savedPublished, { variant: 'success' })
  })

  it('sin shipments.publish solo se guarda como borrador', () => {
    account = makeAccount({ permissions: ['shipments.view', 'shipments.create'] })
    renderNew()

    expect(screen.getByRole('button', { name: t.saveDraft })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.saveAndPublish })).not.toBeInTheDocument()
  })

  it('un 422 de una línea se pinta en su fila aunque haya filas vacías delante', async () => {
    create.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'Datos no válidos', { 'items.0.name': ['El nombre es demasiado largo.'] })
    )
    renderNew()

    await pick(f.center_id, 'Residencia Los Olivos')
    await userEvent.click(screen.getByRole('button', { name: t.addItem }))
    const second = screen.getByRole('group', { name: t.itemTitle(2) })
    await userEvent.type(within(second).getByRole('textbox', { name: startsWith(t.item.name) }), 'Omeprazol')
    await userEvent.click(screen.getByRole('button', { name: t.saveDraft }))

    expect(await within(second).findByText('El nombre es demasiado largo.')).toBeInTheDocument()
    expect(enqueueSnackbar).not.toHaveBeenCalled()
    expect(push).not.toHaveBeenCalled()
  })

  it('tras guardar los botones siguen desactivados y no se crea dos veces', async () => {
    renderNew()

    await pick(f.center_id, 'Residencia Los Olivos')
    const draft = screen.getByRole('button', { name: t.saveDraft })
    await userEvent.click(draft)
    await userEvent.click(draft, { pointerEventsCheck: 0 })

    expect(draft).toBeDisabled()
    expect(screen.getByRole('button', { name: t.saveAndPublish })).toBeDisabled()
    expect(create).toHaveBeenCalledTimes(1)
  })

  it('con un 422 a medias enfoca el campo pintado y avisa del resto', async () => {
    create.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'Datos no válidos', {
        notes: ['Las observaciones no valen.'],
        'items.9.name': ['Línea desconocida.'],
      })
    )
    renderNew()

    await pick(f.center_id, 'Residencia Los Olivos')
    await userEvent.click(screen.getByRole('button', { name: t.saveDraft }))

    expect(await screen.findByText('Las observaciones no valen.')).toBeInTheDocument()
    await waitFor(() => expect(screen.getByRole('textbox', { name: f.notes })).toHaveFocus())
    expect(enqueueSnackbar).toHaveBeenCalledWith('Datos no válidos', { variant: 'error' })
  })

  it('un 422 en un campo del albarán se pinta en él', async () => {
    create.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'Datos no válidos', { driver_id: ['Este conductor no ve la farmacia.'] })
    )
    renderNew()

    await pick(f.center_id, 'Residencia Los Olivos')
    await pick(f.driver_id, 'Ana Ruiz')
    await userEvent.click(screen.getByRole('button', { name: t.saveDraft }))

    expect(await screen.findByText('Este conductor no ve la farmacia.')).toBeInTheDocument()
  })

  it('un albarán pendiente solo ofrece «Guardar cambios» y no se queda sin conductor', async () => {
    const shipment = makeShipment({ status: 'pending' })
    account = makeAccount({ permissions: ['shipments.view', 'shipments.update', 'shipments.publish'] })
    render(<ShipmentForm pharmacies={PHARMACIES} shipment={shipment} defaultValues={shipmentToForm(shipment)} />)

    expect(screen.queryByRole('button', { name: t.saveDraft })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.saveAndPublish })).not.toBeInTheDocument()

    await pick(f.driver_id, t.noDriver)
    await userEvent.click(screen.getByRole('button', { name: t.saveChanges }))
    expect(await screen.findByText(t.driverRequiredPending)).toBeInTheDocument()
    expect(update).not.toHaveBeenCalled()

    await pick(f.driver_id, 'Ana Ruiz')
    await userEvent.click(screen.getByRole('button', { name: t.saveChanges }))
    expect(update).toHaveBeenCalledWith(
      expect.objectContaining({
        publish: false,
        scheduled_at: shipment.scheduled_at,
        items: [expect.objectContaining({ id: 5 })],
      })
    )
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.savedChanges, { variant: 'success' })
  })

  it('si el albarán ya no se puede editar muestra el mensaje de la API', async () => {
    const shipment = makeShipment()
    update.mockRejectedValue(new ApiError(422, 'INVALID_TRANSITION', 'Este albarán ya está en ruta.'))
    account = makeAccount({ permissions: ['shipments.view', 'shipments.update'] })
    render(<ShipmentForm pharmacies={PHARMACIES} shipment={shipment} defaultValues={shipmentToForm(shipment)} />)

    await userEvent.click(screen.getByRole('button', { name: t.saveDraft }))

    expect(enqueueSnackbar).toHaveBeenCalledWith('Este albarán ya está en ruta.', { variant: 'error' })
  })

  it('con una sola farmacia visible llega elegida', () => {
    renderNew()

    expect(screen.getByRole('combobox', { name: startsWith(f.pharmacy_id) })).toHaveTextContent('Farmacia Centro')
  })

  it('tras un 422 el foco va al primer control inválido de la línea que falló', async () => {
    create.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'Datos no válidos', { 'items.0.name': ['El nombre es demasiado largo.'] })
    )
    renderNew()

    await pick(f.center_id, 'Residencia Los Olivos')
    await userEvent.click(screen.getByRole('button', { name: t.addItem }))
    const second = screen.getByRole('group', { name: t.itemTitle(2) })
    const name = within(second).getByRole('textbox', { name: startsWith(t.item.name) })
    await userEvent.type(name, 'Omeprazol')
    await userEvent.click(screen.getByRole('button', { name: t.saveDraft }))

    await within(second).findByText('El nombre es demasiado largo.')
    await waitFor(() => expect(name).toHaveFocus())
  })

  it('si falta un desplegable obligatorio, el foco va a él', async () => {
    renderNew()

    await userEvent.click(screen.getByRole('button', { name: t.saveDraft }))

    const center = screen.getByRole('combobox', { name: startsWith(f.center_id) })
    expect(center).toHaveAttribute('aria-invalid', 'true')
    await waitFor(() => expect(center).toHaveFocus())
  })

  it('con más de 200 líneas rellenas avisa del máximo y no llama a la API', async () => {
    const items = Array.from({ length: 201 }, () => ({ ...emptyItem(), name: 'Omeprazol' }))
    render(<ShipmentForm pharmacies={PHARMACIES} defaultValues={{ ...emptyShipmentForm(10), center_id: '5', items }} />)

    await userEvent.click(screen.getByRole('button', { name: t.saveDraft }))

    expect(await screen.findByRole('alert')).toHaveTextContent(t.validation.maxItems)
    expect(create).not.toHaveBeenCalled()
  }, 30000)

  it('avisa de los cambios sin guardar en cuanto se toca algo', async () => {
    renderNew()
    expect(guard).toHaveBeenLastCalledWith(false, t.unsavedConfirm)

    await userEvent.type(screen.getByRole('textbox', { name: f.notes }), 'Llamar al llegar')

    expect(guard).toHaveBeenLastCalledWith(true, t.unsavedConfirm)
  })
})
