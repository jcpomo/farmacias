import 'server-only'

import { getServerSession, type Session } from 'next-auth'
import { notFound, redirect } from 'next/navigation'
import { cache } from 'react'

import type { SessionData } from '@/lib/api/types'

import { authOptions } from './options'
import { hasAny } from './permissions'
import { homePath, needsTwoFactorSetup, TWO_FACTOR_SETUP_PATH } from './twoFactor'

/** Sesión válida: con token y cuenta (una sesión revocada llega sin ellos). */
export type AuthenticatedSession = Session & { accessToken: string; account: SessionData }

function isAuthenticated(session: Session | null): session is AuthenticatedSession {
  return !!session?.account && !!session.accessToken
}

/** Una sola lectura de la sesión por petición, aunque la pidan el layout raíz, los layouts de grupo y la página. */
export const getSession = cache(async (): Promise<AuthenticatedSession | null> => {
  const session = await getServerSession(authOptions)

  return isAuthenticated(session) ? session : null
})

/**
 * Con el token de solo configuración (verificación obligatoria sin activar) ninguna página de cliente ni de
 * plataforma se pinta: todas llevan a `/configurar-verificacion` (spec §4.6).
 */
export async function requireTenantSession(): Promise<AuthenticatedSession> {
  const session = await getSession()

  if (!session) redirect('/login')
  if (needsTwoFactorSetup(session.account)) redirect(TWO_FACTOR_SETUP_PATH)
  if (session.account.user.is_superadmin) redirect('/platform')

  return session
}

export async function requirePlatformSession(): Promise<AuthenticatedSession> {
  const session = await getSession()

  if (!session) redirect('/login')
  if (needsTwoFactorSetup(session.account)) redirect(TWO_FACTOR_SETUP_PATH)
  if (!session.account.user.is_superadmin) redirect('/')

  return session
}

/** `/configurar-verificacion`: solo con la verificación pendiente; si ya está, a su inicio. */
export async function requireTwoFactorSetupSession(): Promise<AuthenticatedSession> {
  const session = await getSession()

  if (!session) redirect('/login')
  if (!needsTwoFactorSetup(session.account)) redirect(homePath(session.account))

  return session
}

export async function redirectIfAuthenticated(): Promise<void> {
  const session = await getSession()

  if (session) redirect(needsTwoFactorSetup(session.account) ? TWO_FACTOR_SETUP_PATH : homePath(session.account))
}

/** Página de cliente que exige un permiso (o cualquiera de una lista). Sin él responde 404, como la API. */
export async function requireTenantPermission(required: string | readonly string[]): Promise<AuthenticatedSession> {
  const session = await requireTenantSession()

  if (!hasAny(session.account.permissions, required)) notFound()

  return session
}
