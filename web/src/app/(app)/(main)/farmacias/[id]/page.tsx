import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { PharmacyDetail } from '@/features/pharmacies/PharmacyDetail'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'
import { parseId } from '@/lib/routeParams'

export const metadata: Metadata = { title: es.pharmacies.detailTitle }

export default async function PharmacyPage({ params }: { params: Promise<{ id: string }> }) {
  await requireTenantPermission('pharmacies.view')
  const id = parseId((await params).id)

  if (id === null) notFound()

  return <PharmacyDetail id={id} />
}
