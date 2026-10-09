import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { CenterDetail } from '@/features/centers/CenterDetail'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'
import { parseId } from '@/lib/routeParams'

export const metadata: Metadata = { title: es.centers.detailTitle }

export default async function CenterPage({ params }: { params: Promise<{ id: string }> }) {
  await requireTenantPermission('centers.view')
  const id = parseId((await params).id)

  if (id === null) notFound()

  return <CenterDetail id={id} />
}
