import type { NotificationPreferences, NotificationPreferencesPayload } from '@/lib/api/types'

export type PreferenceGroup = 'shipments' | 'billing' | 'incidents'

/**
 * Cuerpo completo de `PUT /me/notification-preferences` con un grupo cambiado. Los grupos que la API envía como `null`
 * (`billing` sin ser Titular, `incidents` sin `incidents.view`) no se envían: la API los ignoraría y `null` no es un
 * booleano válido.
 */
export function toPreferencesPayload(
  current: NotificationPreferences,
  group: PreferenceGroup,
  value: boolean
): NotificationPreferencesPayload {
  const pick = (name: PreferenceGroup) => (group === name ? value : current[name])
  const payload: NotificationPreferencesPayload = { shipments: group === 'shipments' ? value : current.shipments }
  const billing = pick('billing')
  const incidents = pick('incidents')

  if (billing !== null) payload.billing = billing
  if (incidents !== null) payload.incidents = incidents

  return payload
}
