import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { ShipmentDetail } from '@/features/shipments/ShipmentDetail'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'
import { parseId } from '@/lib/routeParams'

export const metadata: Metadata = { title: es.shipments.detailTitle }

export default async function ShipmentPage({ params }: { params: Promise<{ id: string }> }) {
  await requireTenantPermission('shipments.view')
  const id = parseId((await params).id)

  if (id === null) notFound()

  return <ShipmentDetail id={id} />
}
