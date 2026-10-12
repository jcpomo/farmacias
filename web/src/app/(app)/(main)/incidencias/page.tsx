import type { Metadata } from 'next'

import { IncidentsTable } from '@/features/incidents/IncidentsTable'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.incidents.title }

export default async function IncidentsPage() {
  await requireTenantPermission('incidents.view')

  return <IncidentsTable />
}
