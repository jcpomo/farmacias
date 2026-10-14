import type { Metadata } from 'next'

import type { ShipmentFilters } from '@/features/shipments/api'
import { SHIPMENT_STATUSES } from '@/features/shipments/labels'
import { ShipmentsTable } from '@/features/shipments/ShipmentsTable'
import { es } from '@/i18n/es'
import { filtersFromSearchParams, type PageSearchParams } from '@/lib/api/urlFilters'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.shipments.title }

/** `?status=&pharmacy_id=&date_from=&date_to=` llegan de los enlaces del panel (spec 6C §5.1). */
export default async function ShipmentsPage({ searchParams }: { searchParams: Promise<PageSearchParams> }) {
  const { account } = await requireTenantPermission('shipments.view')
  const initialFilters = filtersFromSearchParams<ShipmentFilters>(
    await searchParams,
    {
      status: SHIPMENT_STATUSES,
      pharmacy_id: account.pharmacies.map(pharmacy => String(pharmacy.id)),
      date_from: 'date',
      date_to: 'date',
    },
    ['date_from', 'date_to']
  )

  // `key`: otro enlace con filtros distintos a la misma ruta vuelve a montar la tabla con ellos.
  return <ShipmentsTable key={JSON.stringify(initialFilters)} initialFilters={initialFilters} />
}
