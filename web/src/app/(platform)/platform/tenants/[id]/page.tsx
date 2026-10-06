import { notFound } from 'next/navigation'

import { TenantDetail } from '@/features/platform/tenants/TenantDetail'

export default async function TenantPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params

  if (!/^\d+$/.test(id)) notFound()

  return <TenantDetail id={Number(id)} />
}
