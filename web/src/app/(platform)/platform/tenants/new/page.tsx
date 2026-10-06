import { NewTenantView } from '@/features/platform/tenants/NewTenantView'

export default async function NewTenantPage({ searchParams }: { searchParams: Promise<{ demo?: string }> }) {
  const { demo } = await searchParams
  const demoId = demo && /^\d+$/.test(demo) ? Number(demo) : undefined

  return <NewTenantView demoId={demoId} />
}
