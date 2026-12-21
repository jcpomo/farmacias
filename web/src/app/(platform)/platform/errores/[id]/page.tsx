import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { ErrorReportDetail } from '@/features/errorReports/ErrorReportDetail'
import { es } from '@/i18n/es'

export const metadata: Metadata = { title: es.platform.errorReports.detailTitle }

export default async function ErrorReportPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params

  if (!/^\d+$/.test(id)) notFound()

  return <ErrorReportDetail id={Number(id)} />
}
