import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { makeShipment } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { DeliverDialog } from './DeliverDialog'

const transition = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar: vi.fn() }) }))
vi.mock('@/features/shipments/api', () => ({
  useShipmentTransition: () => ({ mutateAsync: transition, isPending: false }),
}))
// Solo se simula la librería de trazos: el SignaturePad es el real.
vi.mock('signature_pad', () => ({
  default: class {
    clear = vi.fn()
    fromData = vi.fn()
    off = vi.fn()
    addEventListener = vi.fn()
    removeEventListener = vi.fn()
    isEmpty = () => true
    toDataURL = () => ''
    toData = () => []
  },
}))

class FakeResizeObserver {
  observe = vi.fn()
  disconnect = vi.fn()
}

const d = es.shipments.dialogs

describe('entrega con el lienzo de firma real', () => {
  beforeEach(() => {
    vi.stubGlobal('ResizeObserver', FakeResizeObserver)
    vi.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockReturnValue(300)
    vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(null)
  })

  afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
  })

  it('sin firma, el foco va al lienzo', async () => {
    render(
      <DeliverDialog shipment={makeShipment({ status: 'in_transit', has_room_cooler: false })} onClose={vi.fn()} />
    )

    await userEvent.type(screen.getByRole('textbox', { name: startsWith(d.signerName) }), 'Marta Gil')
    await userEvent.click(screen.getByRole('button', { name: es.shipments.actions.deliver }))

    const canvas = await screen.findByLabelText(d.signature)
    expect(canvas).toHaveAttribute('aria-invalid', 'true')
    expect(canvas).toHaveFocus()
    expect(transition).not.toHaveBeenCalled()
  })
})
