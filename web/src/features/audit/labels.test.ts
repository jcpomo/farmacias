import { es } from '@/i18n/es'

import { actorOptions, formatChange, SUBJECT_TYPE_OPTIONS, subjectHref } from './labels'

describe('etiquetas de la auditoría', () => {
  it('formatea cada forma de cambio', () => {
    expect(formatChange({ field: 'status', label: 'Estado', old: 'Pendiente', new: 'En ruta' })).toBe(
      'Estado: Pendiente → En ruta'
    )
    expect(formatChange({ field: 'email', label: 'Email', redacted: true })).toBe('Email: cambiado')
    expect(
      formatChange({ field: 'permissions', label: 'Permisos', added: ['Ver albaranes'], removed: ['Ver centros'] })
    ).toBe('Permisos: +Ver albaranes, −Ver centros')
    expect(formatChange({ field: 'pharmacies', label: 'Farmacias', added: [], removed: ['Farmacia Norte'] })).toBe(
      'Farmacias: −Farmacia Norte'
    )
  })

  it('valores vacíos, booleanos y números', () => {
    expect(formatChange({ field: 'phone', label: 'Nombre', old: null, new: 'Ana' })).toBe('Nombre: (vacío) → Ana')
    expect(formatChange({ field: 'x', label: 'Robot', old: true, new: false })).toBe('Robot: Sí → No')
    expect(formatChange({ field: 'beds', label: 'Plazas', old: 40, new: '' })).toBe('Plazas: 40 → (vacío)')
  })

  it('enlace a la ficha solo si el tipo tiene página y hay id', () => {
    expect(subjectHref({ type: 'shipment', id: 12, label: 'ALB-2026-0007' })).toBe('/albaranes/12')
    expect(subjectHref({ type: 'role', id: 3, label: 'Técnico' })).toBe('/roles/3')
    expect(subjectHref({ type: 'auth', id: 7, label: 'Ana Ruiz' })).toBeNull()
    expect(subjectHref({ type: 'center', id: null, label: 'Residencia' })).toBeNull()
  })

  it('los autores borrados llevan «(eliminado)» y los tipos de ficha, su etiqueta', () => {
    expect(
      actorOptions([
        { id: 7, name: 'Ana Ruiz', deleted: false },
        { id: 8, name: 'Luis Pérez', deleted: true },
      ])
    ).toEqual([
      { value: '7', label: 'Ana Ruiz' },
      { value: '8', label: 'Luis Pérez (eliminado)' },
    ])
    expect(SUBJECT_TYPE_OPTIONS.map(option => option.label)).toEqual(Object.values(es.audit.subjectTypes))
  })
})
