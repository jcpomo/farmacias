import type { DemoRequest } from '@/lib/api/types'

import { demoToTenantDefaults, emptyTenantCreate, tenantCreateSchema } from './schemas'

describe('tenantCreateSchema', () => {
  it('acepta el mínimo: nombre, email de contacto, farmacia y titular', () => {
    const input = {
      ...emptyTenantCreate,
      tenant: { ...emptyTenantCreate.tenant, name: 'Farmacia Sol', contact_email: 'sol@f.es' },
      pharmacy: { ...emptyTenantCreate.pharmacy, name: 'Farmacia Sol' },
      owner: { ...emptyTenantCreate.owner, name: 'Ana', email: 'ana@f.es' },
    }

    expect(tenantCreateSchema.safeParse(input).success).toBe(true)
  })

  it('marca los obligatorios con su ruta anidada', () => {
    const result = tenantCreateSchema.safeParse(emptyTenantCreate)
    const paths = result.error?.issues.map(issue => issue.path.join('.'))

    expect(paths).toEqual(
      expect.arrayContaining(['tenant.name', 'tenant.contact_email', 'pharmacy.name', 'owner.name', 'owner.email'])
    )
  })
})

const demo: DemoRequest = {
  id: 7,
  contact_name: 'Lucía Pérez',
  pharmacy_name: 'Farmacia Pérez',
  email: 'lucia@perez.es',
  phone: '600111222',
  province: 'Valencia',
  num_pharmacies: 2,
  message: null,
  status: 'contacted',
  internal_notes: null,
  tenant_id: null,
  created_at: '2026-10-01T10:00:00Z',
}

it('el alta incluye plan y modo de facturación', () => {
  expect(emptyTenantCreate.billing_mode).toBe('trial')
  expect(emptyTenantCreate.plan).toEqual({ pharmacies: 1, centers: 0, users: 1 })
})

describe('demoToTenantDefaults', () => {
  it('la demo rellena el número de farmacias', () => {
    expect(demoToTenantDefaults({ ...demo, num_pharmacies: 3 }).plan.pharmacies).toBe(3)
  })

  it('rellena el alta a partir de la solicitud de demo', () => {
    const defaults = demoToTenantDefaults(demo)

    expect(defaults.tenant).toMatchObject({
      name: 'Farmacia Pérez',
      contact_email: 'lucia@perez.es',
      contact_phone: '600111222',
    })
    expect(defaults.pharmacy).toMatchObject({ name: 'Farmacia Pérez', province: 'Valencia', phone: '600111222' })
    expect(defaults.owner).toMatchObject({ name: 'Lucía Pérez', email: 'lucia@perez.es' })
    expect(defaults.demo_request_id).toBe(7)
  })
})
