import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { CenterStepEditor } from '@/features/centers/CenterStepEditor'
import { parseStep } from '@/features/centers/schemas/form'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'
import { parseId } from '@/lib/routeParams'

export const metadata: Metadata = { title: es.centers.edit }

export default async function EditCenterPage({
  params,
  searchParams,
}: {
  params: Promise<{ id: string }>
  searchParams: Promise<{ paso?: string | string[] }>
}) {
  await requireTenantPermission('centers.update')
  const id = parseId((await params).id)

  if (id === null) notFound()

  return <CenterStepEditor id={id} initialStep={parseStep((await searchParams).paso)} />
}
