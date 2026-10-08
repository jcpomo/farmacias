import { es } from '@/i18n/es'

import type { PharmacyBooleanField, PharmacyTextField } from './schemas'

const t = es.pharmacies

export type PharmacyFieldDef = {
  name: PharmacyTextField
  md: number
  type?: 'email' | 'url'
  inputMode?: 'numeric' | 'decimal'
}

export type PharmacySection = {
  title: string
  fields: PharmacyFieldDef[]
  switches?: PharmacyBooleanField[]
  /** La sección incluye la lista libre `pharmacy_systems`. */
  systems?: boolean
}

type ManagerPrefix = 'order_manager' | 'order_manager_2' | 'robot_manager' | 'robot_manager_2'

const manager = (prefix: ManagerPrefix): PharmacyFieldDef[] => [
  { name: prefix, md: 4 },
  { name: `${prefix}_phone` as const, md: 4 },
  { name: `${prefix}_email` as const, md: 4, type: 'email' },
]

/** Secciones de la spec §4: generales, titular, responsables, robot y experiencia. */
export const PHARMACY_SECTIONS: PharmacySection[] = [
  {
    title: t.sections.general,
    fields: [
      { name: 'name', md: 6 },
      { name: 'nif', md: 3 },
      { name: 'pharmacy_number', md: 3 },
      { name: 'address', md: 12 },
      { name: 'city', md: 4 },
      { name: 'province', md: 4 },
      { name: 'zip_code', md: 2 },
      { name: 'country', md: 2 },
      { name: 'phone', md: 4 },
      { name: 'website', md: 4, type: 'url' },
      { name: 'iban', md: 4 },
    ],
  },
  {
    title: t.sections.owner,
    fields: [
      { name: 'owner_name', md: 6 },
      { name: 'owner_last_name', md: 6 },
      { name: 'professional_college', md: 6 },
      { name: 'collegiate_number', md: 6 },
      { name: 'owner_phone', md: 6 },
      { name: 'owner_email', md: 6, type: 'email' },
    ],
  },
  {
    title: t.sections.managers,
    fields: [
      ...manager('order_manager'),
      ...manager('order_manager_2'),
      ...manager('robot_manager'),
      ...manager('robot_manager_2'),
    ],
  },
  {
    title: t.sections.robot,
    switches: ['has_robot', 'has_robot_space'],
    fields: [{ name: 'robot_space_area', md: 4, inputMode: 'decimal' }],
  },
  {
    title: t.sections.experience,
    switches: ['has_spd_experience', 'has_center_management_experience'],
    systems: true,
    fields: [
      { name: 'num_technicians', md: 4, inputMode: 'numeric' },
      { name: 'num_pharmacists', md: 4, inputMode: 'numeric' },
      { name: 'num_spd_patients', md: 4, inputMode: 'numeric' },
      { name: 'current_system', md: 6 },
    ],
  },
]
