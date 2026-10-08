import type { Path } from 'react-hook-form'
import { z } from 'zod'

import { newPassword } from '@/features/auth/schemas'
import { es } from '@/i18n/es'
import type { ProfilePayload, TenantUser } from '@/lib/api/types'
import { emptyToNull, optionalString, requiredString } from '@/lib/forms/fields'

/** Spec §3.5: el perfil no toca email, estado ni rol. */
export const profileSchema = z.object({
  name: requiredString(),
  last_name: optionalString(),
  dni: optionalString(20),
  phone: optionalString(30),
  address: optionalString(),
  city: optionalString(100),
  province: optionalString(100),
  zip_code: optionalString(10),
})
export type ProfileInput = z.infer<typeof profileSchema>

export const PROFILE_FIELDS = [
  'name',
  'last_name',
  'dni',
  'phone',
  'address',
  'city',
  'province',
  'zip_code',
] as const satisfies readonly Path<ProfileInput>[]

export function profileToForm(user: TenantUser): ProfileInput {
  return {
    name: user.name,
    last_name: user.last_name ?? '',
    dni: user.dni ?? '',
    phone: user.phone ?? '',
    address: user.address ?? '',
    city: user.city ?? '',
    province: user.province ?? '',
    zip_code: user.zip_code ?? '',
  }
}

export function toProfilePayload(values: ProfileInput): ProfilePayload {
  return {
    name: values.name.trim(),
    last_name: emptyToNull(values.last_name),
    dni: emptyToNull(values.dni),
    phone: emptyToNull(values.phone),
    address: emptyToNull(values.address),
    city: emptyToNull(values.city),
    province: emptyToNull(values.province),
    zip_code: emptyToNull(values.zip_code),
  }
}

export const passwordChangeSchema = z
  .object({
    current_password: z.string().min(1, es.validation.required),
    password: newPassword,
    password_confirmation: z.string(),
  })
  .refine(values => values.password === values.password_confirmation, {
    path: ['password_confirmation'],
    message: es.validation.passwordMismatch,
  })
export type PasswordChangeInput = z.infer<typeof passwordChangeSchema>

export const PASSWORD_CHANGE_FIELDS = [
  'current_password',
  'password',
  'password_confirmation',
] as const satisfies readonly Path<PasswordChangeInput>[]

export const AVATAR_MAX_BYTES = 2 * 1024 * 1024
export const AVATAR_TYPES = ['image/jpeg', 'image/png', 'image/webp'] as const

export function isValidAvatar(file: { type: string; size: number }): boolean {
  return (AVATAR_TYPES as readonly string[]).includes(file.type) && file.size <= AVATAR_MAX_BYTES
}
