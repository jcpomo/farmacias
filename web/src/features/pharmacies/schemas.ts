import type { Path } from 'react-hook-form'
import { z } from 'zod'

import { es } from '@/i18n/es'
import type { Pharmacy, PharmacyPayload } from '@/lib/api/types'
import {
  decimalString,
  emptyToNull,
  integerString,
  optionalEmail,
  optionalString,
  requiredString,
  toNumberOrNull,
} from '@/lib/forms/fields'

export const pharmacySchema = z.object({
  name: requiredString(),
  nif: optionalString(20),
  pharmacy_number: optionalString(50),
  address: optionalString(),
  city: optionalString(100),
  province: optionalString(100),
  zip_code: optionalString(10),
  country: optionalString(100),
  phone: optionalString(30),
  website: optionalString(),
  iban: optionalString(34),
  owner_name: optionalString(),
  owner_last_name: optionalString(),
  professional_college: optionalString(),
  collegiate_number: optionalString(50),
  owner_phone: optionalString(30),
  owner_email: optionalEmail,
  order_manager: optionalString(),
  order_manager_phone: optionalString(30),
  order_manager_email: optionalEmail,
  order_manager_2: optionalString(),
  order_manager_2_phone: optionalString(30),
  order_manager_2_email: optionalEmail,
  robot_manager: optionalString(),
  robot_manager_phone: optionalString(30),
  robot_manager_email: optionalEmail,
  robot_manager_2: optionalString(),
  robot_manager_2_phone: optionalString(30),
  robot_manager_2_email: optionalEmail,
  has_robot: z.boolean(),
  has_robot_space: z.boolean(),
  robot_space_area: decimalString,
  num_technicians: integerString,
  num_pharmacists: integerString,
  has_spd_experience: z.boolean(),
  num_spd_patients: integerString,
  current_system: optionalString(),
  pharmacy_systems: z
    .array(z.string().trim().min(1, es.validation.required).max(100, es.validation.itemMax(100)))
    .max(20, es.validation.maxItems(20))
    .transform(items => [...new Set(items)]),
  has_center_management_experience: z.boolean(),
})
export type PharmacyInput = z.infer<typeof pharmacySchema>

export type PharmacyBooleanField =
  'has_robot' | 'has_robot_space' | 'has_spd_experience' | 'has_center_management_experience'
export type PharmacyTextField = Exclude<keyof PharmacyInput, PharmacyBooleanField | 'pharmacy_systems'>

export const emptyPharmacy: PharmacyInput = {
  name: '',
  nif: '',
  pharmacy_number: '',
  address: '',
  city: '',
  province: '',
  zip_code: '',
  country: 'España',
  phone: '',
  website: '',
  iban: '',
  owner_name: '',
  owner_last_name: '',
  professional_college: '',
  collegiate_number: '',
  owner_phone: '',
  owner_email: '',
  order_manager: '',
  order_manager_phone: '',
  order_manager_email: '',
  order_manager_2: '',
  order_manager_2_phone: '',
  order_manager_2_email: '',
  robot_manager: '',
  robot_manager_phone: '',
  robot_manager_email: '',
  robot_manager_2: '',
  robot_manager_2_phone: '',
  robot_manager_2_email: '',
  has_robot: false,
  has_robot_space: false,
  robot_space_area: '',
  num_technicians: '',
  num_pharmacists: '',
  has_spd_experience: false,
  num_spd_patients: '',
  current_system: '',
  pharmacy_systems: [],
  has_center_management_experience: false,
}

export const PHARMACY_FIELDS = Object.keys(emptyPharmacy) as Path<PharmacyInput>[]

const NUMBER_FIELDS = new Set<string>(['robot_space_area', 'num_technicians', 'num_pharmacists', 'num_spd_patients'])

export function toPharmacyPayload(values: PharmacyInput): PharmacyPayload {
  const payload: Record<string, unknown> = {}

  for (const [key, value] of Object.entries(values)) {
    if (typeof value === 'boolean' || Array.isArray(value)) payload[key] = value
    else if (NUMBER_FIELDS.has(key)) payload[key] = toNumberOrNull(value)
    else payload[key] = emptyToNull(value)
  }

  return payload as PharmacyPayload
}

export function pharmacyToForm(pharmacy: Pharmacy): PharmacyInput {
  const source: Record<string, unknown> = pharmacy
  const form: Record<string, unknown> = {}

  for (const [key, empty] of Object.entries(emptyPharmacy)) {
    const value = source[key]

    if (typeof empty === 'boolean') form[key] = value === true
    else if (Array.isArray(empty))
      form[key] = Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string') : []
    else form[key] = value === null || value === undefined ? '' : String(value)
  }

  return form as PharmacyInput
}
