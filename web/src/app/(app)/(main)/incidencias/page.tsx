import type { Metadata } from 'next'

import type { IncidentFilters } from '@/features/incidents/api'
import { IncidentsTable } from '@/features/incidents/IncidentsTable'
import { INCIDENT_STATUSES } from '@/features/incidents/labels'
import { es } from '@/i18n/es'
import { filtersFromSearchParams, type PageSearchParams } from '@/lib/api/urlFilters'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.incidents.title }

/** `?status=&pharmacy_id=` llegan de los enlaces del panel (spec 6C §5.1). */
export default async function IncidentsPage({ searchParams }: { searchParams: Promise<PageSearchParams> }) {
  const { account } = await requireTenantPermission('incidents.view')
  const initialFilters = filtersFromSearchParams<IncidentFilters>(await searchParams, {
    status: INCIDENT_STATUSES,
    pharmacy_id: account.pharmacies.map(pharmacy => String(pharmacy.id)),
  })

  return <IncidentsTable key={JSON.stringify(initialFilters)} initialFilters={initialFilters} />
}
