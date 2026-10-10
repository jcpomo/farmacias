import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { Shipment } from '@/lib/api/types'
import { makeShipment, NO_SHIPMENT_ABILITIES } from '@/test/fixtures'

import { ShipmentDetail } from './ShipmentDetail'

const transition = vi.fn()
const remove = vi.fn()
const pdf = vi.fn()
const saveBlob = vi.fn()
const push = vi.fn()
const enqueueSnackbar = vi.fn()
let shipment: Shipment = makeShipment()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useShipment: () => ({ data: shipment, isPending: false, error: null, refetch: vi.fn() }),
  useShipmentTransition: () => ({ mutateAsync: transition, isPending: false }),
  useDeleteShipment: () => ({ mutateAsync: remove, isPending: false }),
  useDownloadShipmentPdf: () => ({ mutateAsync: pdf, isPending: false }),
  useUploadShipmentPhoto: () => ({ mutateAsync: vi.fn(), isPending: false }),
}))
vi.mock('@/features/files/api', () => ({ useSignedFileUrl: () => ({ data: 'https://files.test/x', isError: false }) }))
vi.mock('@/features/files/download', () => ({ saveBlob: (...args: unknown[]) => saveBlob(...args) }))
vi.mock('./dialogs/DepartDialog', () => ({ DepartDialog: () => <div>dialog:depart</div> }))
vi.mock('./dialogs/DeliverDialog', () => ({ DeliverDialog: () => <div>dialog:deliver</div> }))
vi.mock('./dialogs/ReturnDialog', () => ({ ReturnDialog: () => <div>dialog:return</div> }))
vi.mock('./dialogs/TemperatureDialog', () => ({ TemperatureDialog: () => <div>dialog:temperature</div> }))
vi.mock('./dialogs/ReasonDialog', () => ({
  ReasonDialog: ({ action }: { action: string }) => <div>{`dialog:${action}`}</div>,
}))

const t = es.shipments
const IN_TRANSIT = {
  ...NO_SHIPMENT_ABILITIES,
  deliver: true,
  fail: true,
  return: true,
  add_temperature: true,
  add_photo: true,
  download_pdf: true,
}

describe('ShipmentDetail', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    shipment = makeShipment()
  })

  it('cabecera: código, estado, tipo, origen → destino, conductor y botones de un borrador', () => {
    render(<ShipmentDetail id={12} />)

    expect(screen.getByRole('heading', { level: 1, name: 'ALB-2026-0007' })).toBeInTheDocument()
    expect(screen.getAllByText('Borrador').length).toBeGreaterThan(0)
    expect(screen.getByText(t.route('Farmacia Centro', 'Residencia Los Olivos'))).toBeInTheDocument()
    expect(screen.getByText(/Conductor: Ana Ruiz/)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: t.actions.publish })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: t.actions.cancel })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: es.common.edit })).toHaveAttribute('href', '/albaranes/12/editar')
    expect(screen.getByRole('button', { name: t.actions.pdf })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: es.common.delete })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.actions.depart })).not.toBeInTheDocument()
    expect(screen.getByRole('group', { name: t.timeline.label })).toHaveTextContent(t.timeline.created)
  })

  it('en ruta ofrece entregar, marcar fallida y devolución, y abre su diálogo', async () => {
    shipment = makeShipment({ status: 'in_transit', abilities: IN_TRANSIT })
    render(<ShipmentDetail id={12} />)

    expect(screen.queryByRole('button', { name: t.actions.publish })).not.toBeInTheDocument()
    expect(screen.queryByRole('link', { name: es.common.edit })).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.actions.deliver }))
    expect(screen.getByText('dialog:deliver')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.actions.fail }))
    expect(screen.getByText('dialog:fail')).toBeInTheDocument()
    expect(screen.queryByText('dialog:deliver')).not.toBeInTheDocument()
  })

  it('sin permisos (o en la papelera) solo queda el PDF', () => {
    shipment = makeShipment({ abilities: { ...NO_SHIPMENT_ABILITIES, download_pdf: true } })
    render(<ShipmentDetail id={12} />)

    for (const label of Object.values(t.actions).filter(label => label !== t.actions.pdf)) {
      expect(screen.queryByRole('button', { name: label })).not.toBeInTheDocument()
    }
    expect(screen.queryByRole('button', { name: es.common.delete })).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: t.actions.pdf })).toBeInTheDocument()
  })

  it('publicar sin conductor avisa sin llamar a la API', async () => {
    shipment = makeShipment({ driver: null })
    render(<ShipmentDetail id={12} />)

    await userEvent.click(screen.getByRole('button', { name: t.actions.publish }))

    expect(enqueueSnackbar).toHaveBeenCalledWith(t.publishNeedsDriver, { variant: 'warning' })
    expect(transition).not.toHaveBeenCalled()
  })

  it('publicar pide confirmación nombrando al conductor y muestra el error de la API', async () => {
    transition.mockRejectedValueOnce(
      new ApiError(422, 'VALIDATION_FAILED', 'Datos', { driver_id: ['El conductor ya no puede entregar.'] })
    )
    render(<ShipmentDetail id={12} />)

    await userEvent.click(screen.getByRole('button', { name: t.actions.publish }))
    const dialog = screen.getByRole('dialog', { name: t.publishTitle })
    expect(dialog).toHaveTextContent(t.publishConfirm('ALB-2026-0007', 'Ana Ruiz'))
    await userEvent.click(within(dialog).getByRole('button', { name: t.actions.publish }))

    expect(transition).toHaveBeenCalledWith({ action: 'publish' })
    expect(enqueueSnackbar).toHaveBeenCalledWith('El conductor ya no puede entregar.', { variant: 'error' })
  })

  it('descarga el PDF y avisa si falla', async () => {
    const blob = new Blob(['%PDF'])
    pdf.mockResolvedValueOnce({ blob, filename: 'Albaran_ALB-2026-0007.pdf' }).mockRejectedValueOnce(new Error('x'))
    render(<ShipmentDetail id={12} />)

    await userEvent.click(screen.getByRole('button', { name: t.actions.pdf }))
    expect(pdf).toHaveBeenCalledWith('ALB-2026-0007')
    expect(saveBlob).toHaveBeenCalledWith(blob, 'Albaran_ALB-2026-0007.pdf')

    await userEvent.click(screen.getByRole('button', { name: t.actions.pdf }))
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.pdfError, { variant: 'error' })
  })

  it('eliminar pide confirmación y vuelve al listado', async () => {
    remove.mockResolvedValue(undefined)
    render(<ShipmentDetail id={12} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: es.common.delete }))

    expect(remove).toHaveBeenCalled()
    expect(push).toHaveBeenCalledWith('/albaranes')
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.deleted, { variant: 'success' })
  })

  it('la pestaña «Entrega» solo existe con firma', () => {
    const { unmount } = render(<ShipmentDetail id={12} />)
    expect(screen.queryByRole('tab', { name: t.tabs.delivery })).not.toBeInTheDocument()
    unmount()

    shipment = makeShipment({
      status: 'delivered',
      signature: {
        signer_name: 'Marta Gil',
        signer_id_document: null,
        signed_at: '2026-10-10T10:00:00+00:00',
        file_id: 41,
      },
    })
    render(<ShipmentDetail id={12} />)
    expect(screen.getByRole('tab', { name: t.tabs.delivery })).toBeInTheDocument()
  })

  it('un albarán en la papelera avisa y solo deja el PDF', () => {
    shipment = makeShipment({
      deleted_at: '2026-10-11T10:00:00+00:00',
      abilities: { ...NO_SHIPMENT_ABILITIES, download_pdf: true },
    })
    render(<ShipmentDetail id={12} />)

    expect(screen.getByText(t.trashedNotice)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: t.actions.pdf })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.actions.publish })).not.toBeInTheDocument()
  })

  it('«Añadir lectura» abre el diálogo de temperatura desde su pestaña', async () => {
    shipment = makeShipment({ status: 'in_transit', abilities: IN_TRANSIT })
    render(<ShipmentDetail id={12} />)

    await userEvent.click(screen.getByRole('tab', { name: t.tabs.temperatures }))
    await userEvent.click(screen.getByRole('button', { name: t.temperatures.add }))

    expect(screen.getByText('dialog:temperature')).toBeInTheDocument()
  })
})
