import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { makeShipment } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { DeliverDialog } from './DeliverDialog'
import { DepartDialog } from './DepartDialog'
import { ReasonDialog } from './ReasonDialog'
import { ReturnDialog } from './ReturnDialog'
import { TemperatureDialog } from './TemperatureDialog'

const transition = vi.fn()
const addTemperature = vi.fn()
const enqueueSnackbar = vi.fn()
const onClose = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('@/features/shipments/api', () => ({
  useShipmentTransition: () => ({ mutateAsync: transition, isPending: false }),
  useAddTemperature: () => ({ mutateAsync: addTemperature, isPending: false }),
}))
// En jsdom no hay canvas: la firma se simula con un botón que «firma» y refleja aria-invalid.
vi.mock('@/features/shipments/SignaturePad', () => ({
  SignaturePad: ({ label, onChange, error }: { label: string; onChange: (value: string) => void; error?: string }) => (
    <div>
      {/* eslint-disable-next-line jsx-a11y/role-supports-aria-props -- simulacro: el real es role="img" */}
      <button
        type="button"
        aria-label={label}
        aria-invalid={error ? true : undefined}
        onClick={() => onChange('data:image/png;base64,AAA')}
      >
        firmar
      </button>
      {error && <span>{error}</span>}
    </div>
  ),
}))

const t = es.shipments
const d = t.dialogs
const v = t.validation

describe('diálogos del albarán', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    transition.mockResolvedValue(makeShipment())
    addTemperature.mockResolvedValue(makeShipment())
  })

  describe('Salida', () => {
    it('pide la temperatura de la nevera que lleva y la envía como número', async () => {
      render(<DepartDialog shipment={makeShipment({ status: 'pending' })} onClose={onClose} />)
      const dialog = screen.getByRole('dialog', { name: d.departTitle })

      expect(within(dialog).queryByRole('textbox', { name: startsWith(d.coldChainTemp) })).not.toBeInTheDocument()
      await userEvent.click(within(dialog).getByRole('button', { name: t.actions.depart }))
      expect(await within(dialog).findByText(v.temperatureRequired)).toBeInTheDocument()
      expect(within(dialog).getByRole('textbox', { name: startsWith(d.roomTemp) })).toHaveAttribute(
        'aria-invalid',
        'true'
      )
      expect(transition).not.toHaveBeenCalled()

      await userEvent.type(within(dialog).getByRole('textbox', { name: startsWith(d.roomTemp) }), '27,5')
      await userEvent.click(within(dialog).getByRole('button', { name: t.actions.depart }))

      expect(transition).toHaveBeenCalledWith({ action: 'depart', body: { room_temp: 27.5 } })
      expect(enqueueSnackbar).toHaveBeenCalledWith(t.done.depart, { variant: 'success' })
      expect(onClose).toHaveBeenCalled()
    })

    it('rechaza una temperatura imposible sin llamar a la API', async () => {
      render(<DepartDialog shipment={makeShipment({ status: 'pending' })} onClose={onClose} />)

      await userEvent.type(screen.getByRole('textbox', { name: startsWith(d.roomTemp) }), '100')
      await userEvent.click(screen.getByRole('button', { name: t.actions.depart }))

      expect(await screen.findByText(v.temperature)).toBeInTheDocument()
      expect(transition).not.toHaveBeenCalled()
    })

    it('pinta en el diálogo los 422 de la API y no se cierra', async () => {
      transition.mockRejectedValue(
        new ApiError(422, 'VALIDATION_FAILED', 'Datos', { occurred_at: ['No puede ser anterior a la publicación.'] })
      )
      render(<DepartDialog shipment={makeShipment({ status: 'pending' })} onClose={onClose} />)

      await userEvent.type(screen.getByRole('textbox', { name: startsWith(d.roomTemp) }), '20')
      await userEvent.click(screen.getByRole('button', { name: t.actions.depart }))

      expect(await screen.findByText('No puede ser anterior a la publicación.')).toBeInTheDocument()
      expect(onClose).not.toHaveBeenCalled()
    })

    it('un cambio de estado de otro usuario se avisa con el mensaje de la API', async () => {
      transition.mockRejectedValue(new ApiError(422, 'INVALID_TRANSITION', 'El albarán ya está en ruta.'))
      render(<DepartDialog shipment={makeShipment({ status: 'pending', has_room_cooler: false })} onClose={onClose} />)

      await userEvent.click(screen.getByRole('button', { name: t.actions.depart }))

      expect(enqueueSnackbar).toHaveBeenCalledWith('El albarán ya está en ruta.', { variant: 'error' })
    })
  })

  describe('Entrega', () => {
    it('sin firma marca el campo y no envía nada', async () => {
      render(
        <DeliverDialog shipment={makeShipment({ status: 'in_transit', has_room_cooler: false })} onClose={onClose} />
      )

      await userEvent.type(screen.getByRole('textbox', { name: startsWith(d.signerName) }), 'Marta Gil')
      await userEvent.click(screen.getByRole('button', { name: t.actions.deliver }))

      expect(await screen.findByText(v.signatureRequired)).toBeInTheDocument()
      expect(screen.getByRole('button', { name: d.signature })).toHaveAttribute('aria-invalid', 'true')
      expect(transition).not.toHaveBeenCalled()
    })

    it('envía en multipart el nombre, la firma, la temperatura y la foto', async () => {
      render(<DeliverDialog shipment={makeShipment({ status: 'in_transit' })} onClose={onClose} />)
      const photo = new File(['x'], 'entrega.jpg', { type: 'image/jpeg' })

      await userEvent.type(screen.getByRole('textbox', { name: startsWith(d.signerName) }), 'Marta Gil')
      await userEvent.type(screen.getByRole('textbox', { name: startsWith(d.signerId) }), '12345678Z')
      await userEvent.type(screen.getByRole('textbox', { name: startsWith(d.roomTemp) }), '21')
      await userEvent.click(screen.getByRole('button', { name: d.signature }))
      await userEvent.upload(screen.getByLabelText(d.choosePhoto, { selector: 'input' }), photo)
      expect(screen.getByText('entrega.jpg')).toBeInTheDocument()
      await userEvent.click(screen.getByRole('button', { name: t.actions.deliver }))

      const [{ action, body }] = transition.mock.calls[0] as [{ action: string; body: FormData }]
      expect(action).toBe('deliver')
      expect(Object.fromEntries(body.entries())).toEqual({
        signer_name: 'Marta Gil',
        signer_id_document: '12345678Z',
        signature: 'data:image/png;base64,AAA',
        room_temp: '21',
        photo,
      })
      expect(onClose).toHaveBeenCalled()
    })

    it('un 422 de la firma se pinta en ella', async () => {
      transition.mockRejectedValue(
        new ApiError(422, 'VALIDATION_FAILED', 'Datos', { signature: ['La firma no es válida.'] })
      )
      render(
        <DeliverDialog shipment={makeShipment({ status: 'in_transit', has_room_cooler: false })} onClose={onClose} />
      )

      await userEvent.type(screen.getByRole('textbox', { name: startsWith(d.signerName) }), 'Marta Gil')
      await userEvent.click(screen.getByRole('button', { name: d.signature }))
      await userEvent.click(screen.getByRole('button', { name: t.actions.deliver }))

      expect(await screen.findByText('La firma no es válida.')).toBeInTheDocument()
      await waitFor(() => expect(screen.getByRole('button', { name: d.signature })).toHaveFocus())
    })

    it('un 422 de la foto marca el botón y lo enlaza con su error', async () => {
      transition.mockRejectedValue(
        new ApiError(422, 'VALIDATION_FAILED', 'Datos', { photo: ['La foto no es válida.'] })
      )
      render(
        <DeliverDialog shipment={makeShipment({ status: 'in_transit', has_room_cooler: false })} onClose={onClose} />
      )

      await userEvent.type(screen.getByRole('textbox', { name: startsWith(d.signerName) }), 'Marta Gil')
      await userEvent.click(screen.getByRole('button', { name: d.signature }))
      await userEvent.click(screen.getByRole('button', { name: t.actions.deliver }))

      const message = await screen.findByText('La foto no es válida.')
      const choose = screen.getByRole('button', { name: d.choosePhoto })
      expect(choose).toHaveAttribute('aria-invalid', 'true')
      expect(choose).toHaveAttribute('aria-describedby', message.id)
    })
  })

  describe('Fallida y cancelación', () => {
    it('la fallida exige motivo', async () => {
      render(<ReasonDialog action="fail" shipment={makeShipment({ status: 'in_transit' })} onClose={onClose} />)

      await userEvent.click(screen.getByRole('button', { name: t.actions.fail }))
      expect(await screen.findByText(es.validation.required)).toBeInTheDocument()

      await userEvent.type(screen.getByRole('textbox', { name: startsWith(d.reason) }), 'Centro cerrado')
      await userEvent.click(screen.getByRole('button', { name: t.actions.fail }))

      expect(transition).toHaveBeenCalledWith({ action: 'fail', body: { reason: 'Centro cerrado' } })
      expect(enqueueSnackbar).toHaveBeenCalledWith(t.done.fail, { variant: 'success' })
    })

    it('un error de red cancelado no se avisa', async () => {
      transition.mockRejectedValue(new ApiError(0, 'CANCELED', 'Cancelado'))
      render(<ReasonDialog action="fail" shipment={makeShipment()} onClose={onClose} />)

      await userEvent.type(screen.getByRole('textbox', { name: startsWith(d.reason) }), 'Cerrado')
      await userEvent.click(screen.getByRole('button', { name: t.actions.fail }))

      await waitFor(() => expect(transition).toHaveBeenCalled())
      expect(enqueueSnackbar).not.toHaveBeenCalled()
      expect(onClose).not.toHaveBeenCalled()
    })

    it('la cancelación admite el motivo vacío', async () => {
      render(<ReasonDialog action="cancel" shipment={makeShipment()} onClose={onClose} />)
      const dialog = screen.getByRole('dialog', { name: d.cancelTitle })

      await userEvent.click(within(dialog).getByRole('button', { name: t.actions.cancel }))

      expect(transition).toHaveBeenCalledWith({ action: 'cancel', body: {} })
      expect(enqueueSnackbar).toHaveBeenCalledWith(t.done.cancel, { variant: 'success' })
      expect(onClose).toHaveBeenCalled()
    })
  })

  describe('Devolución', () => {
    it('envía el motivo y las líneas marcadas', async () => {
      const shipment = makeShipment({ status: 'in_transit' })
      render(<ReturnDialog shipment={shipment} onClose={onClose} />)

      await userEvent.type(screen.getByRole('textbox', { name: startsWith(d.reason) }), 'Rotura')
      await userEvent.click(screen.getByRole('checkbox', { name: /Omeprazol 20 mg/ }))
      await userEvent.click(screen.getByRole('button', { name: t.actions.return }))

      expect(transition).toHaveBeenCalledWith({ action: 'return', body: { reason: 'Rotura', returned_item_ids: [5] } })
    })

    it('los errores returned_item_ids.N se pintan bajo el grupo de líneas y el diálogo sigue abierto', async () => {
      transition.mockRejectedValue(
        new ApiError(422, 'VALIDATION_FAILED', 'Datos', {
          'returned_item_ids.0': ['La línea no pertenece al albarán.'],
        })
      )
      render(<ReturnDialog shipment={makeShipment({ status: 'in_transit' })} onClose={onClose} />)

      await userEvent.type(screen.getByRole('textbox', { name: startsWith(d.reason) }), 'Rotura')
      await userEvent.click(screen.getByRole('checkbox', { name: /Omeprazol 20 mg/ }))
      await userEvent.click(screen.getByRole('button', { name: t.actions.return }))

      expect(await screen.findByText('La línea no pertenece al albarán.')).toBeInTheDocument()
      expect(screen.getByRole('checkbox', { name: /Omeprazol 20 mg/ })).toHaveAttribute('aria-invalid', 'true')
      expect(onClose).not.toHaveBeenCalled()
    })

    it('no envía dos veces mientras la petición sigue en curso', async () => {
      transition.mockReturnValue(new Promise(() => {}))
      render(<ReturnDialog shipment={makeShipment({ status: 'in_transit' })} onClose={onClose} />)

      await userEvent.type(screen.getByRole('textbox', { name: startsWith(d.reason) }), 'Rotura')
      await userEvent.click(screen.getByRole('button', { name: t.actions.return }))

      expect(await screen.findByRole('button', { name: t.actions.return })).toBeDisabled()
      fireEvent.submit(screen.getByRole('dialog').querySelector('form') as HTMLFormElement)
      await new Promise(resolve => setTimeout(resolve, 50))
      expect(transition).toHaveBeenCalledTimes(1)
    })
  })

  describe('Lectura de temperatura', () => {
    it('solo ofrece las neveras que lleva y envía la lectura', async () => {
      render(
        <TemperatureDialog
          shipment={makeShipment({ status: 'in_transit', has_cold_chain_cooler: true })}
          onClose={onClose}
        />
      )

      await userEvent.click(screen.getByRole('combobox', { name: startsWith(t.temperatures.fields.cooler_type) }))
      expect(screen.getAllByRole('option').map(option => option.textContent)).toEqual([
        t.coolers.room,
        t.coolers.cold_chain,
      ])
      await userEvent.click(screen.getByRole('option', { name: t.coolers.cold_chain }))
      await userEvent.type(screen.getByRole('textbox', { name: startsWith(t.temperatures.fields.temp_celsius) }), '9,5')
      await userEvent.click(screen.getByRole('button', { name: t.temperatures.add }))

      expect(addTemperature).toHaveBeenCalledWith({ cooler_type: 'cold_chain', temp_celsius: 9.5 })
      expect(enqueueSnackbar).toHaveBeenCalledWith(t.temperatures.added, { variant: 'success' })
      expect(onClose).toHaveBeenCalled()
    })
  })
})
