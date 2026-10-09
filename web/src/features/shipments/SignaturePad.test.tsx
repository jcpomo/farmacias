import { act, fireEvent, render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'

import { SignaturePad } from './SignaturePad'

type FakePad = {
  stroke: () => void
  clear: ReturnType<typeof vi.fn>
  fromData: ReturnType<typeof vi.fn>
  off: ReturnType<typeof vi.fn>
}

const { pads } = vi.hoisted(() => ({ pads: [] as FakePad[] }))

vi.mock('signature_pad', () => ({
  default: class {
    private empty = true
    private listeners: (() => void)[] = []
    clear = vi.fn(() => {
      this.empty = true
    })
    fromData = vi.fn()
    off = vi.fn()

    constructor() {
      pads.push(this)
    }

    addEventListener(_type: string, listener: () => void) {
      this.listeners.push(listener)
    }

    removeEventListener(_type: string, listener: () => void) {
      this.listeners = this.listeners.filter(item => item !== listener)
    }

    isEmpty() {
      return this.empty
    }

    toDataURL() {
      return 'data:image/png;base64,iVBORw0KGgo='
    }

    toData() {
      return [{ points: [] }]
    }

    /** Simula que el usuario termina un trazo. */
    stroke() {
      this.empty = false
      this.listeners.forEach(listener => listener())
    }
  },
}))

const { observers } = vi.hoisted(() => ({
  observers: [] as { callback: () => void; observe: ReturnType<typeof vi.fn>; disconnect: ReturnType<typeof vi.fn> }[],
}))

class FakeResizeObserver {
  observe = vi.fn()
  disconnect = vi.fn()
  constructor(public callback: () => void) {
    observers.push(this)
  }
}

const d = es.shipments.dialogs

describe('SignaturePad', () => {
  beforeEach(() => {
    pads.length = 0
    observers.length = 0
    vi.stubGlobal('ResizeObserver', FakeResizeObserver)
    vi.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockReturnValue(300)
    vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(null)
  })

  afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
  })

  it('emite el PNG en base64 al terminar un trazo', () => {
    const onChange = vi.fn()
    render(<SignaturePad label={d.signature} onChange={onChange} />)

    act(() => pads[0].stroke())

    expect(onChange).toHaveBeenLastCalledWith('data:image/png;base64,iVBORw0KGgo=')
  })

  it('«Borrar firma» limpia el lienzo y emite vacío', async () => {
    const onChange = vi.fn()
    render(<SignaturePad label={d.signature} onChange={onChange} />)
    pads[0].clear.mockClear()
    act(() => pads[0].stroke())

    await userEvent.click(screen.getByRole('button', { name: d.clearSignature }))

    expect(pads[0].clear).toHaveBeenCalled()
    expect(onChange).toHaveBeenLastCalledWith('')
  })

  it('con error marca el lienzo con aria-invalid y muestra el mensaje', () => {
    const { rerender } = render(<SignaturePad label={d.signature} onChange={vi.fn()} />)
    expect(screen.getByLabelText(d.signature)).not.toHaveAttribute('aria-invalid')

    rerender(<SignaturePad label={d.signature} onChange={vi.fn()} error={es.shipments.validation.signatureRequired} />)

    expect(screen.getByLabelText(d.signature)).toHaveAttribute('aria-invalid', 'true')
    expect(screen.getByText(es.shipments.validation.signatureRequired)).toBeInTheDocument()
  })

  it('al cambiar de tamaño (girar el móvil) redibuja lo firmado en vez de perderlo', () => {
    render(<SignaturePad label={d.signature} onChange={vi.fn()} />)
    pads[0].fromData.mockClear()

    act(() => observers[0].callback())

    expect(pads[0].fromData).toHaveBeenCalledWith([{ points: [] }])
  })

  it('observa el contenedor al montar y deja de observarlo al desmontar', () => {
    const { unmount } = render(<SignaturePad label={d.signature} onChange={vi.fn()} />)

    expect(observers[0].observe).toHaveBeenCalledTimes(1)
    unmount()

    expect(observers[0].disconnect).toHaveBeenCalled()
  })

  it('con ancho 0 (diálogo en transición) no toca el lienzo', () => {
    vi.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockReturnValue(0)
    render(<SignaturePad label={d.signature} onChange={vi.fn()} />)

    expect(pads[0].fromData).not.toHaveBeenCalled()
    expect(pads[0].clear).not.toHaveBeenCalled()
  })

  it('sin ResizeObserver recurre al evento resize de la ventana', () => {
    vi.stubGlobal('ResizeObserver', undefined)
    render(<SignaturePad label={d.signature} onChange={vi.fn()} />)
    pads[0].fromData.mockClear()

    fireEvent(window, new Event('resize'))

    expect(pads[0].fromData).toHaveBeenCalledWith([{ points: [] }])
  })

  it('el lienzo es una imagen con nombre y el error se anuncia', () => {
    render(<SignaturePad label={d.signature} onChange={vi.fn()} error="Falta" />)

    expect(screen.getByRole('img', { name: d.signature })).toBeInTheDocument()
    expect(screen.getByRole('alert')).toHaveTextContent('Falta')
  })

  it('al desmontarse suelta los eventos del lienzo', () => {
    const { unmount } = render(<SignaturePad label={d.signature} onChange={vi.fn()} />)

    unmount()

    expect(pads[0].off).toHaveBeenCalled()
  })

  it('usa siempre el último onChange', () => {
    const first = vi.fn()
    const second = vi.fn()
    const { rerender } = render(<SignaturePad label={d.signature} onChange={first} />)
    rerender(<SignaturePad label={d.signature} onChange={second} />)

    act(() => pads[0].stroke())

    expect(first).not.toHaveBeenCalled()
    expect(second).toHaveBeenCalled()
    expect(pads).toHaveLength(1)
  })
})
