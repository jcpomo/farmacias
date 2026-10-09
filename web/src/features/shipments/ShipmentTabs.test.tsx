import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { ShipmentPhoto } from '@/lib/api/types'
import { makeShipment, NO_SHIPMENT_ABILITIES } from '@/test/fixtures'

import { ShipmentDelivery } from './ShipmentDelivery'
import { ShipmentHistory } from './ShipmentHistory'
import { ShipmentItemsTable } from './ShipmentItemsTable'
import { ShipmentPhotos } from './ShipmentPhotos'
import { ShipmentSummary } from './ShipmentSummary'
import { ShipmentTemperatures } from './ShipmentTemperatures'
import { closingReason } from './summary'

const upload = vi.fn()
const openUrl = vi.fn()
const enqueueSnackbar = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({ useUploadShipmentPhoto: () => ({ mutateAsync: upload, isPending: false }) }))
vi.mock('@/features/files/api', () => ({
  useSignedFileUrl: (id: number | null) => ({
    data: id === null ? undefined : `https://files.test/${id}`,
    isError: false,
  }),
}))
vi.mock('@/features/files/openUrl', () => ({ openUrl: (url: string) => openUrl(url) }))

const t = es.shipments

const photo = (id: number): ShipmentPhoto => ({
  id,
  file_id: id,
  original_name: `foto-${id}.jpg`,
  created_at: '2026-10-10T09:00:00+00:00',
  uploaded_by: { id: 7, name: 'Ana Ruiz' },
})

describe('pestañas de la ficha del albarán', () => {
  beforeEach(() => vi.clearAllMocks())

  it('Resumen: destino, conductor, neveras con su número de serie y el motivo del cierre', () => {
    const shipment = makeShipment({
      status: 'failed',
      status_history: [
        ...makeShipment().status_history,
        {
          id: 2,
          from_status: 'in_transit',
          to_status: 'failed',
          reason: 'Centro cerrado',
          changed_at: '2026-10-10T10:00:00+00:00',
          changed_by: { id: 7, name: 'Ana Ruiz' },
        },
      ],
    })
    render(<ShipmentSummary shipment={shipment} />)

    expect(screen.getByText('Calle Mayor 10, Valencia')).toBeInTheDocument()
    expect(screen.getByText('ana@farmacia.com')).toBeInTheDocument()
    expect(screen.getByText(t.summary.withSerial('R-9'))).toBeInTheDocument()
    expect(screen.getByText('Centro cerrado')).toBeInTheDocument()
    expect(closingReason(shipment)).toBe('Centro cerrado')
    expect(closingReason(makeShipment({ status: 'delivered' }))).toBeNull()
  })

  it('Líneas: caducidad con fecha española y las devueltas con su motivo', () => {
    const [item] = makeShipment().items
    render(
      <ShipmentItemsTable
        items={[item, { ...item, id: 6, position: 1, name: 'Insulina', is_returned: true, return_reason: 'Rotura' }]}
      />
    )

    expect(screen.getAllByText('31/01/2027')).toHaveLength(2)
    expect(
      within(screen.getByRole('row', { name: /Insulina/ })).getByText(t.itemsTable.returnedWithReason('Rotura'))
    ).toBeInTheDocument()
  })

  it('Líneas: sin líneas lo dice', () => {
    render(<ShipmentItemsTable items={[]} />)

    expect(screen.getByText(t.noItems)).toBeInTheDocument()
  })

  it('Temperaturas: rangos, lecturas fuera de rango marcadas y «Añadir lectura»', async () => {
    const onAdd = vi.fn()
    const shipment = makeShipment({
      temperature_logs: [
        {
          id: 3,
          cooler_type: 'room',
          temp_celsius: 27.5,
          recorded_at: '2026-10-10T08:05:00+00:00',
          is_out_of_range: true,
          source: 'manual',
          recorded_by: { id: 7, name: 'Ana Ruiz' },
          notes: null,
        },
        {
          id: 4,
          cooler_type: 'room',
          temp_celsius: 20,
          recorded_at: '2026-10-10T09:05:00+00:00',
          is_out_of_range: false,
          source: 'manual',
          recorded_by: null,
          notes: 'Llegada',
        },
      ],
    })
    render(<ShipmentTemperatures shipment={shipment} onAdd={onAdd} />)

    expect(screen.getByText(t.temperatures.ranges('15–25 °C', '2–8 °C'))).toBeInTheDocument()
    expect(
      within(screen.getByRole('row', { name: /27,5 °C/ })).getByText(t.temperatures.outOfRange)
    ).toBeInTheDocument()
    expect(within(screen.getByRole('row', { name: /20 °C/ })).queryByText(t.temperatures.outOfRange)).toBeNull()
    expect(screen.getByText(t.temperatures.unknownUser)).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.temperatures.add }))
    expect(onAdd).toHaveBeenCalled()
  })

  it('Temperaturas: sin permiso o sin neveras no se pueden añadir', () => {
    const { unmount } = render(
      <ShipmentTemperatures shipment={makeShipment({ abilities: NO_SHIPMENT_ABILITIES })} onAdd={vi.fn()} />
    )
    expect(screen.queryByRole('button', { name: t.temperatures.add })).not.toBeInTheDocument()
    unmount()

    render(
      <ShipmentTemperatures
        shipment={makeShipment({ has_room_cooler: false, has_cold_chain_cooler: false })}
        onAdd={vi.fn()}
      />
    )
    expect(screen.queryByRole('button', { name: t.temperatures.add })).not.toBeInTheDocument()
    expect(screen.getByText(t.temperatures.noCoolers)).toBeInTheDocument()
  })

  it('Fotos: miniaturas con URL firmada que se abren en otra pestaña', async () => {
    render(<ShipmentPhotos shipment={makeShipment({ photos: [photo(40)] })} />)

    expect(screen.getByRole('img', { name: 'foto-40.jpg' })).toHaveAttribute('src', 'https://files.test/40')
    await userEvent.click(screen.getByRole('button', { name: t.photos.openAria('foto-40.jpg') }))

    expect(openUrl).toHaveBeenCalledWith('https://files.test/40')
  })

  it('Fotos: sube una imagen válida y rechaza otras sin llamar a la API', async () => {
    upload.mockResolvedValue(makeShipment())
    render(<ShipmentPhotos shipment={makeShipment()} />)
    const input = screen.getByLabelText(t.photos.upload, { selector: 'input' })

    await userEvent.setup({ applyAccept: false }).upload(input, new File(['x'], 'plano.gif', { type: 'image/gif' }))
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.validation.photoType, { variant: 'error' })
    expect(upload).not.toHaveBeenCalled()

    const jpg = new File(['x'], 'entrega.jpg', { type: 'image/jpeg' })
    await userEvent.upload(input, jpg)

    expect(upload).toHaveBeenCalledWith(jpg)
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.photos.uploaded, { variant: 'success' })
  })

  it('Fotos: muestra el error de la API (p. ej. el máximo de 20)', async () => {
    upload.mockRejectedValue(new ApiError(422, 'VALIDATION_FAILED', 'x', { photo: ['Máximo 20 fotos.'] }))
    render(<ShipmentPhotos shipment={makeShipment()} />)

    await userEvent.upload(
      screen.getByLabelText(t.photos.upload, { selector: 'input' }),
      new File(['x'], 'entrega.jpg', { type: 'image/jpeg' })
    )

    expect(enqueueSnackbar).toHaveBeenCalledWith('Máximo 20 fotos.', { variant: 'error' })
  })

  it('Fotos: con 20 fotos o sin permiso no se puede subir', () => {
    const photos = Array.from({ length: 20 }, (_, index) => photo(index + 1))
    const { unmount } = render(<ShipmentPhotos shipment={makeShipment({ photos })} />)
    expect(screen.getByRole('button', { name: t.photos.upload })).toBeDisabled()
    expect(screen.getByText(t.photos.max)).toBeInTheDocument()
    unmount()

    render(<ShipmentPhotos shipment={makeShipment({ abilities: NO_SHIPMENT_ABILITIES })} />)
    expect(screen.queryByRole('button', { name: t.photos.upload })).not.toBeInTheDocument()
    expect(screen.getByText(t.photos.empty)).toBeInTheDocument()
  })

  it('Entrega: firma con URL firmada, quién recibe y su DNI', () => {
    render(
      <ShipmentDelivery
        signature={{
          signer_name: 'Marta Gil',
          signer_id_document: '12345678Z',
          signed_at: '2026-10-10T10:00:00+00:00',
          file_id: 41,
        }}
      />
    )

    expect(screen.getByRole('img', { name: t.delivery.signatureAlt('Marta Gil') })).toHaveAttribute(
      'src',
      'https://files.test/41'
    )
    expect(screen.getByText('12345678Z')).toBeInTheDocument()
  })

  it('Historial: creación y cambios con usuario y motivo', () => {
    render(
      <ShipmentHistory
        history={[
          ...makeShipment().status_history,
          {
            id: 2,
            from_status: 'draft',
            to_status: 'cancelled',
            reason: 'Duplicado',
            changed_at: '2026-10-09T10:00:00+00:00',
            changed_by: null,
          },
        ]}
      />
    )

    expect(screen.getByText(t.history.created('Borrador'))).toBeInTheDocument()
    expect(screen.getByText(t.history.change('Borrador', 'Cancelado'))).toBeInTheDocument()
    expect(screen.getByText('Duplicado')).toBeInTheDocument()
    expect(screen.getByText(t.history.unknownUser)).toBeInTheDocument()
  })
})
