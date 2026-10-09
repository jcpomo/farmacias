import type { Path } from 'react-hook-form'
import { z } from 'zod'

import { es } from '@/i18n/es'
import type { FieldErrors } from '@/lib/api/errors'
import type { CenterInvitationPayload } from '@/lib/api/types'
import { emptyToNull, optionalEmail } from '@/lib/forms/fields'

export const inviteSchema = z.object({
  pharmacy_ids: z.array(z.number().int().positive()).min(1, es.centerInvitations.pharmacyRequired),
  email: optionalEmail,
})

export type InviteInput = z.infer<typeof inviteSchema>

export const INVITE_FIELDS = ['pharmacy_ids', 'email'] as const satisfies readonly Path<InviteInput>[]

/** Con una sola farmacia visible, viene elegida. */
export function emptyInvite(pharmacies: readonly { id: number }[]): InviteInput {
  const [only] = pharmacies

  return { pharmacy_ids: pharmacies.length === 1 && only ? [only.id] : [], email: '' }
}

export function toInvitePayload(values: InviteInput): CenterInvitationPayload {
  return { pharmacy_ids: values.pharmacy_ids, email: emptyToNull(values.email) }
}

/** La API valida cada farmacia como `pharmacy_ids.N`: el error se pinta en el selector (`pharmacy_ids`). */
export function collapseIndexedErrors(errors: FieldErrors): FieldErrors {
  const result: FieldErrors = {}

  for (const [key, messages] of Object.entries(errors)) {
    const field = key.replace(/\.\d+$/, '')
    result[field] = [...(result[field] ?? []), ...messages]
  }

  return result
}
