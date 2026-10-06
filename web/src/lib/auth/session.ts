import 'server-only'

import { getServerSession, type Session } from 'next-auth'
import { redirect } from 'next/navigation'
import { cache } from 'react'

import { authOptions } from './options'

/** Una sola lectura de la sesión por petición, aunque la pidan el layout raíz, los layouts de grupo y la página. */
export const getSession = cache(async (): Promise<Session | null> => {
  const session = await getServerSession(authOptions)

  return session?.account ? session : null
})

export async function requireTenantSession(): Promise<Session> {
  const session = await getSession()

  if (!session) redirect('/login')
  if (session.account.user.is_superadmin) redirect('/platform')

  return session
}

export async function requirePlatformSession(): Promise<Session> {
  const session = await getSession()

  if (!session) redirect('/login')
  if (!session.account.user.is_superadmin) redirect('/')

  return session
}

export async function redirectIfAuthenticated(): Promise<void> {
  const session = await getSession()

  if (session) redirect(session.account.user.is_superadmin ? '/platform' : '/')
}
