import type { Metadata } from 'next'

import type { CenterFilters } from '@/features/centers/api'
import { CentersTable } from '@/features/centers/CentersTable'
import { CENTER_STATUSES } from '@/features/centers/options'
import { es } from '@/i18n/es'
import { filtersFromSearchParams, type PageSearchParams } from '@/lib/api/urlFilters'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.centers.title }

/** `?status=&pharmacy=` llegan del enlace «Centros activos» del panel (spec 6C §5.1). */
export default async function CentersPage({ searchParams }: { searchParams: Promise<PageSearchParams> }) {
  const { account } = await requireTenantPermission('centers.view')
  const initialFilters = filtersFromSearchParams<CenterFilters>(await searchParams, {
    status: CENTER_STATUSES,
    pharmacy: account.pharmacies.map(pharmacy => String(pharmacy.id)),
  })

  return <CentersTable key={JSON.stringify(initialFilters)} initialFilters={initialFilters} />
}
