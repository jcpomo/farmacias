import { es } from '@/i18n/es'
import { formatDate, formatDateTime } from '@/lib/format'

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

  it('las listas se unen con comas y una vacía es «(vacío)»', () => {
    expect(formatChange({ field: 'services', label: 'Servicios', old: ['SPD', 'Robot'], new: [] })).toBe(
      'Servicios: SPD, Robot → (vacío)'
    )
    expect(formatChange({ field: 'services', label: 'Servicios', old: null, new: ['SPD'] })).toBe(
      'Servicios: (vacío) → SPD'
    )
  })

  it('las fechas con hora y las fechas solas de la API se formatean en Madrid', () => {
    const old = '2026-10-12T08:30:00+00:00'
    const next = '2026-10-13T16:05:00.000000Z'
    expect(formatChange({ field: 'scheduled_at', label: 'Programado', old, new: next })).toBe(
      `Programado: ${formatDateTime(old)} → ${formatDateTime(next)}`
    )
    expect(formatDateTime(old)).toContain('10:30')
    expect(formatChange({ field: 'incident_date', label: 'Fecha', old: '2026-10-12', new: '2026-10-14' })).toBe(
      `Fecha: ${formatDate('2026-10-12')} → ${formatDate('2026-10-14')}`
    )
    expect(formatDate('2026-10-12')).toBe('12/10/2026')
    expect(formatChange({ field: 'title', label: 'Título', old: '2026', new: 'Nevera 2026-10-12 rota' })).toBe(
      'Título: 2026 → Nevera 2026-10-12 rota'
    )
  })

  it('enlace a la ficha solo si el tipo tiene página y hay id', () => {
    expect(subjectHref({ type: 'shipment', id: 12, label: 'ALB-2026-0007' })).toBe('/albaranes/12')
    expect(subjectHref({ type: 'role', id: 3, label: 'Técnico' })).toBe('/roles/3')
    expect(subjectHref({ type: 'auth', id: 7, label: 'Ana Ruiz' })).toBeNull()
    expect(subjectHref({ type: 'tenant', id: 1, label: 'Farmacias Ruzafa' })).toBeNull()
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
    expect(SUBJECT_TYPE_OPTIONS).toContainEqual({ value: 'tenant', label: 'Cliente' })
  })
})
