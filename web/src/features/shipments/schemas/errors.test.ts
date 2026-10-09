import { ApiError } from '@/lib/api/errors'

import { applyShipmentErrors } from './errors'

const validation = (errors: Record<string, string[]>) =>
  new ApiError(422, 'VALIDATION_FAILED', 'Datos no válidos', errors)

describe('applyShipmentErrors', () => {
  it('pinta los campos del albarán', () => {
    const setError = vi.fn()

    const painted = applyShipmentErrors(
      validation({ center_id: ['La farmacia no atiende este centro.'] }),
      setError,
      []
    )

    expect(painted).toBe(true)
    expect(setError).toHaveBeenCalledWith('center_id', {
      type: 'server',
      message: 'La farmacia no atiende este centro.',
    })
  })

  it('lleva items.N al número de fila del formulario (las filas vacías no se enviaron)', () => {
    const setError = vi.fn()

    const painted = applyShipmentErrors(
      validation({ 'items.0.name': ['El nombre es obligatorio.'], 'items.1.quantity': ['Cantidad no válida.'] }),
      setError,
      [1, 3]
    )

    expect(painted).toBe(true)
    expect(setError).toHaveBeenCalledWith('items.1.name', { type: 'server', message: 'El nombre es obligatorio.' })
    expect(setError).toHaveBeenCalledWith('items.3.quantity', { type: 'server', message: 'Cantidad no válida.' })
  })

  it('si algún error no tiene campo (o no hay errores por campo) pide el aviso general', () => {
    const setError = vi.fn()

    expect(applyShipmentErrors(validation({ items: ['Máximo 200 líneas.'], center_id: ['x'] }), setError, [])).toBe(
      false
    )
    expect(applyShipmentErrors(validation({ 'items.5.name': ['x'] }), setError, [0])).toBe(false)
    expect(applyShipmentErrors(new ApiError(422, 'INVALID_TRANSITION', 'Ya no se puede editar.'), setError, [])).toBe(
      false
    )
  })
})
