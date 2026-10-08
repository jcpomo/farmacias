import type { PermissionModule } from '@/lib/api/types'

import { isRestriction, moduleState, toggleModule, togglePermission } from './matrix'

const centers: PermissionModule = {
  module: 'centers',
  label: 'Centros',
  permissions: [
    { name: 'centers.view', label: 'Ver centros', restriction: false },
    { name: 'centers.create', label: 'Crear centros', restriction: false },
    { name: 'centers.view_assigned_only', label: 'Solo centros asignados', restriction: true },
  ],
}

describe('matriz de permisos', () => {
  it('reconoce las restricciones «solo asignados»', () => {
    expect(isRestriction('centers.view_assigned_only')).toBe(true)
    expect(isRestriction('centers.view')).toBe(false)
  })

  it('el estado del módulo ignora las restricciones', () => {
    expect(moduleState(centers, [])).toBe('none')
    expect(moduleState(centers, ['centers.view'])).toBe('some')
    expect(moduleState(centers, ['centers.view', 'centers.create'])).toBe('all')
    expect(moduleState(centers, ['centers.view_assigned_only'])).toBe('none')
  })

  it('«marcar todo» marca y desmarca el módulo sin tocar las restricciones ni otros módulos', () => {
    expect(toggleModule(centers, ['users.view'], true)).toEqual(['users.view', 'centers.view', 'centers.create'])
    expect(
      toggleModule(centers, ['users.view', 'centers.view', 'centers.create', 'centers.view_assigned_only'], false)
    ).toEqual(['users.view', 'centers.view_assigned_only'])
  })

  it('marca un permiso sin duplicarlo y lo desmarca', () => {
    expect(togglePermission(['a'], 'b', true)).toEqual(['a', 'b'])
    expect(togglePermission(['a', 'b'], 'b', true)).toEqual(['a', 'b'])
    expect(togglePermission(['a', 'b'], 'a', false)).toEqual(['b'])
  })
})
