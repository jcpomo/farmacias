import type { Metadata } from 'next'

import { NewTenantView } from '@/features/platform/tenants/NewTenantView'
import { es } from '@/i18n/es'

export const metadata: Metadata = { title: es.platform.tenants.new }

export default async function NewTenantPage({ searchParams }: { searchParams: Promise<{ demo?: string }> }) {
  const { demo } = await searchParams
  const demoId = demo && /^\d+$/.test(demo) ? Number(demo) : undefined

  return <NewTenantView demoId={demoId} />
}
