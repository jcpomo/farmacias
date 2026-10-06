import type { Metadata } from 'next'

import { DemoRequestsTable } from '@/features/platform/demo-requests/DemoRequestsTable'
import { es } from '@/i18n/es'

export const metadata: Metadata = { title: es.platform.demoRequests.title }

export default function DemoRequestsPage() {
  return <DemoRequestsTable />
}
