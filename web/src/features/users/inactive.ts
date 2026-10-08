import type { ApiError } from '@/lib/api/errors'

export type InactiveUser = { userId: number; name: string }

/** Datos del 409 USER_EXISTS_INACTIVE (spec §3.7): el usuario desactivado que ya tiene ese email. */
export function inactiveUserFrom(error: ApiError): InactiveUser | null {
  if (error.status !== 409 || error.code !== 'USER_EXISTS_INACTIVE') return null

  const { user_id: userId, name } = error.details

  return typeof userId === 'number' && typeof name === 'string' ? { userId, name } : null
}
