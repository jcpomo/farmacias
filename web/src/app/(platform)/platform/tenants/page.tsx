import type { Metadata } from 'next'

import { TenantsTable } from '@/features/platform/tenants/TenantsTable'
import { es } from '@/i18n/es'

export const metadata: Metadata = { title: es.platform.tenants.title }

export default function TenantsPage() {
  return <TenantsTable />
}
