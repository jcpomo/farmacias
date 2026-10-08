import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { PharmacyEditView } from '@/features/pharmacies/PharmacyEditView'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'
import { parseId } from '@/lib/routeParams'

export const metadata: Metadata = { title: es.pharmacies.edit }

export default async function EditPharmacyPage({ params }: { params: Promise<{ id: string }> }) {
  await requireTenantPermission('pharmacies.update')
  const id = parseId((await params).id)

  if (id === null) notFound()

  return <PharmacyEditView id={id} />
}
