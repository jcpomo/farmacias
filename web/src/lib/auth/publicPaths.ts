/** Páginas del grupo `(public)`: se abren sin sesión aunque el navegador tenga una revocada. */
const PUBLIC_PREFIXES = ['/registro', '/invitacion-centro', '/legal'] as const

export function isPublicPath(pathname: string | null): boolean {
  if (!pathname) return false

  return PUBLIC_PREFIXES.some(prefix => pathname === prefix || pathname.startsWith(`${prefix}/`))
}
