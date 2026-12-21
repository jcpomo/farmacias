import type { Metadata } from 'next'

import { ErrorReportsTable } from '@/features/errorReports/ErrorReportsTable'
import { es } from '@/i18n/es'

export const metadata: Metadata = { title: es.platform.errorReports.title }

export default function ErrorReportsPage() {
  return <ErrorReportsTable />
}
