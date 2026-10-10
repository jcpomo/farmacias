import type { NotificationPreferences, NotificationPreferencesPayload } from '@/lib/api/types'

export type PreferenceGroup = 'shipments' | 'billing'

/**
 * Cuerpo completo de `PUT /me/notification-preferences` con un grupo cambiado. `billing: null` (no es Titular) no se
 * envía: la API lo ignoraría y `null` no es un booleano válido.
 */
export function toPreferencesPayload(
  current: NotificationPreferences,
  group: PreferenceGroup,
  value: boolean
): NotificationPreferencesPayload {
  const shipments = group === 'shipments' ? value : current.shipments
  const billing = group === 'billing' ? value : current.billing

  return billing === null ? { shipments } : { shipments, billing }
}
