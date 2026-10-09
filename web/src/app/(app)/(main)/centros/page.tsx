import type { Metadata } from 'next'

import { CentersTable } from '@/features/centers/CentersTable'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.centers.title }

export default async function CentersPage() {
  await requireTenantPermission('centers.view')

  return <CentersTable />
}
