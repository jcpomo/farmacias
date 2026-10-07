import type { Path } from 'react-hook-form'
import { z } from 'zod'

import { es } from '@/i18n/es'
import type { DemoRequest } from '@/lib/api/types'

const required = (max = 255) => z.string().trim().min(1, es.validation.required).max(max, es.validation.max(max))
const optional = (max = 255) => z.string().trim().max(max, es.validation.max(max))
const email = z.string().trim().min(1, es.validation.required).email(es.validation.email)

export const tenantUpdateSchema = z.object({
  name: required(),
  cif: optional(20),
  contact_email: email,
  contact_phone: optional(30),
  notes: optional(5000),
})
export type TenantUpdateInput = z.infer<typeof tenantUpdateSchema>
export const TENANT_UPDATE_FIELDS = [
  'name',
  'cif',
  'contact_email',
  'contact_phone',
  'notes',
] as const satisfies readonly Path<TenantUpdateInput>[]

export const tenantCreateSchema = z.object({
  tenant: tenantUpdateSchema,
  pharmacy: z.object({
    name: required(),
    nif: optional(20),
    address: optional(),
    city: optional(100),
    province: optional(100),
    zip_code: optional(10),
    phone: optional(30),
  }),
  owner: z.object({ name: required(), last_name: optional(), email, phone: optional(30) }),
  plan: z.object({
    pharmacies: z.number().int().min(1),
    centers: z.number().int().min(0),
    users: z.number().int().min(1),
  }),
  billing_mode: z.enum(['trial', 'complimentary']),
  demo_request_id: z.number().int().positive().optional(),
})
export type TenantCreateInput = z.infer<typeof tenantCreateSchema>

export const TENANT_CREATE_FIELDS = [
  'tenant.name',
  'tenant.cif',
  'tenant.contact_email',
  'tenant.contact_phone',
  'tenant.notes',
  'pharmacy.name',
  'pharmacy.nif',
  'pharmacy.address',
  'pharmacy.city',
  'pharmacy.province',
  'pharmacy.zip_code',
  'pharmacy.phone',
  'owner.name',
  'owner.last_name',
  'owner.email',
  'owner.phone',
  'plan.pharmacies',
  'plan.centers',
  'plan.users',
  'billing_mode',
] as const satisfies readonly Path<TenantCreateInput>[]

export const emptyTenantCreate: TenantCreateInput = {
  tenant: { name: '', cif: '', contact_email: '', contact_phone: '', notes: '' },
  pharmacy: { name: '', nif: '', address: '', city: '', province: '', zip_code: '', phone: '' },
  owner: { name: '', last_name: '', email: '', phone: '' },
  plan: { pharmacies: 1, centers: 0, users: 1 },
  billing_mode: 'trial',
}

export function demoToTenantDefaults(demo: DemoRequest): TenantCreateInput {
  return {
    tenant: {
      ...emptyTenantCreate.tenant,
      name: demo.pharmacy_name,
      contact_email: demo.email,
      contact_phone: demo.phone,
    },
    pharmacy: {
      ...emptyTenantCreate.pharmacy,
      name: demo.pharmacy_name,
      province: demo.province ?? '',
      phone: demo.phone,
    },
    owner: { ...emptyTenantCreate.owner, name: demo.contact_name, email: demo.email, phone: demo.phone },
    plan: { pharmacies: demo.num_pharmacies ?? 1, centers: 0, users: 1 },
    billing_mode: 'trial',
    demo_request_id: demo.id,
  }
}
