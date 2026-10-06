import type { Metadata } from 'next'

import { ErrorScreen } from '@/components/feedback/ErrorScreen'
import { es } from '@/i18n/es'

export const metadata: Metadata = { title: es.errors.notFoundTitle }

export default function NotFound() {
  return <ErrorScreen title={es.errors.notFoundTitle} body={es.errors.notFoundBody} />
}
