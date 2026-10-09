import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { ShipmentEditView } from '@/features/shipments/ShipmentEditView'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'
import { parseId } from '@/lib/routeParams'

export const metadata: Metadata = { title: es.shipments.edit }

export default async function EditShipmentPage({ params }: { params: Promise<{ id: string }> }) {
  const { account } = await requireTenantPermission('shipments.update')
  const id = parseId((await params).id)

  if (id === null) notFound()

  return <ShipmentEditView id={id} pharmacies={account.pharmacies} />
}
