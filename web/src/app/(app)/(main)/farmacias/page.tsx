import type { Metadata } from 'next'

import { PharmaciesTable } from '@/features/pharmacies/PharmaciesTable'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.pharmacies.title }

export default async function PharmaciesPage() {
  await requireTenantPermission('pharmacies.view')

  return <PharmaciesTable />
}
