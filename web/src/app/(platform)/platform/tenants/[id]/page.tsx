import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { TenantDetail } from '@/features/platform/tenants/TenantDetail'
import { es } from '@/i18n/es'

export const metadata: Metadata = { title: es.platform.tenants.detailTitle }

export default async function TenantPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params

  if (!/^\d+$/.test(id)) notFound()

  return <TenantDetail id={Number(id)} />
}
