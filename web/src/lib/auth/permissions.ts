export function hasAny(permissions: readonly string[], required?: string | readonly string[]): boolean {
  if (required === undefined) return true

  const list = typeof required === 'string' ? [required] : required

  return list.length === 0 || list.some(permission => permissions.includes(permission))
}
