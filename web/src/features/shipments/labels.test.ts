import { es } from '@/i18n/es'

import {
  FINAL_STATUSES,
  isFinal,
  SHIPMENT_STATUSES,
  STATUS_COLORS,
  STATUS_OPTIONS,
  statusLabel,
  TYPE_OPTIONS,
  typeLabel,
} from './labels'

describe('etiquetas de los albaranes', () => {
  it('cada estado tiene etiqueta en español y color', () => {
    for (const status of SHIPMENT_STATUSES) {
      expect(statusLabel(status)).toBe(es.shipments.statuses[status])
      expect(STATUS_COLORS[status]).toBeDefined()
    }
    expect(STATUS_OPTIONS.map(option => option.label)).toEqual([
      'Borrador',
      'Pendiente',
      'En ruta',
      'Entregado',
      'Fallido',
      'Cancelado',
      'Devuelto',
    ])
  })

  it('solo se ofrecen Residencia y Clínica: domicilio queda fuera del hito', () => {
    expect(TYPE_OPTIONS).toEqual([
      { value: 'residencia', label: 'Residencia' },
      { value: 'clinica', label: 'Clínica' },
    ])
    expect(typeLabel('domicilio')).toBe('Domicilio')
  })

  it('distingue los estados finales', () => {
    expect(FINAL_STATUSES).toEqual(['delivered', 'failed', 'cancelled', 'returned'])
    expect(isFinal('delivered')).toBe(true)
    expect(isFinal('in_transit')).toBe(false)
    expect(isFinal('draft')).toBe(false)
  })
})
