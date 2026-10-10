import type { Metadata } from 'next'

import { ShipmentsTable } from '@/features/shipments/ShipmentsTable'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.shipments.title }

export default async function ShipmentsPage() {
  await requireTenantPermission('shipments.view')

  return <ShipmentsTable />
}
