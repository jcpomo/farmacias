import type { PermissionModule } from '@/lib/api/types'

/** Permisos que recortan el acceso (`centers.view_assigned_only`…): en pantalla, «Solo asignados». */
export function isRestriction(permission: string): boolean {
  return permission.endsWith('_assigned_only')
}

export type ModuleState = 'all' | 'some' | 'none'

function grantable(module: PermissionModule): string[] {
  return module.permissions.map(permission => permission.name).filter(name => !isRestriction(name))
}

export function moduleState(module: PermissionModule, selected: readonly string[]): ModuleState {
  const names = grantable(module)
  const count = names.filter(name => selected.includes(name)).length

  if (count === 0) return 'none'

  return count === names.length ? 'all' : 'some'
}

/** «Marcar todo» marca o desmarca los permisos del módulo, nunca las restricciones (marcarlas recortaría el acceso). */
export function toggleModule(module: PermissionModule, selected: readonly string[], checked: boolean): string[] {
  const names = grantable(module)

  return checked
    ? [...selected, ...names.filter(name => !selected.includes(name))]
    : selected.filter(name => !names.includes(name))
}

export function togglePermission(selected: readonly string[], permission: string, checked: boolean): string[] {
  if (!checked) return selected.filter(name => name !== permission)

  return selected.includes(permission) ? [...selected] : [...selected, permission]
}
