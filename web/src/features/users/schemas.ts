import type { Path } from 'react-hook-form'
import { z } from 'zod'

import { es } from '@/i18n/es'
import type { TenantUser, UserPayload } from '@/lib/api/types'
import { emptyToNull, optionalString, requiredEmail, requiredString } from '@/lib/forms/fields'

/** Sin `pharmacies.access_all` hay que asignar al menos una farmacia propia (spec §2). */
export function buildUserSchema({ requirePharmacy }: { requirePharmacy: boolean }) {
  const pharmacies = z.array(z.number().int().positive())

  return z.object({
    name: requiredString(),
    last_name: optionalString(),
    email: requiredEmail,
    dni: optionalString(20),
    phone: optionalString(30),
    address: optionalString(),
    city: optionalString(100),
    province: optionalString(100),
    zip_code: optionalString(10),
    role: z.string().min(1, es.validation.required),
    pharmacy_ids: requirePharmacy ? pharmacies.min(1, es.users.pharmacyRequired) : pharmacies,
    center_ids: z.array(z.number().int().positive()),
  })
}
export type UserInput = z.infer<ReturnType<typeof buildUserSchema>>

export type UserTextField =
  'name' | 'last_name' | 'email' | 'dni' | 'phone' | 'address' | 'city' | 'province' | 'zip_code'

export const emptyUser: UserInput = {
  name: '',
  last_name: '',
  email: '',
  dni: '',
  phone: '',
  address: '',
  city: '',
  province: '',
  zip_code: '',
  role: '',
  pharmacy_ids: [],
  center_ids: [],
}

export const USER_FIELDS = [
  'name',
  'last_name',
  'email',
  'dni',
  'phone',
  'address',
  'city',
  'province',
  'zip_code',
  'role',
  'pharmacy_ids',
  'center_ids',
] as const satisfies readonly Path<UserInput>[]

export function userToForm(user: TenantUser): UserInput {
  return {
    name: user.name,
    last_name: user.last_name ?? '',
    email: user.email,
    dni: user.dni ?? '',
    phone: user.phone ?? '',
    address: user.address ?? '',
    city: user.city ?? '',
    province: user.province ?? '',
    zip_code: user.zip_code ?? '',
    role: user.role ?? '',
    pharmacy_ids: user.pharmacies.map(pharmacy => pharmacy.id),
    center_ids: (user.centers ?? []).map(center => center.id),
  }
}

/**
 * `center_ids` solo se envía si el rol elegido tiene `centers.view_assigned_only` (`includeCenters`); si no, la API
 * conserva los centros asignados (quitar el rol no borra `center_user`, spec del hito 4 §3.4).
 */
export function toUserPayload(
  values: UserInput,
  { includeCenters = false }: { includeCenters?: boolean } = {}
): UserPayload {
  return {
    name: values.name.trim(),
    last_name: emptyToNull(values.last_name),
    email: values.email.trim(),
    dni: emptyToNull(values.dni),
    phone: emptyToNull(values.phone),
    address: emptyToNull(values.address),
    city: emptyToNull(values.city),
    province: emptyToNull(values.province),
    zip_code: emptyToNull(values.zip_code),
    role: values.role,
    pharmacy_ids: values.pharmacy_ids,
    ...(includeCenters ? { center_ids: values.center_ids } : {}),
  }
}
