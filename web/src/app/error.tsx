'use client'

import { useEffect } from 'react'

import { ErrorScreen } from '@/components/feedback/ErrorScreen'
import { es } from '@/i18n/es'
import { reportClientError } from '@/lib/monitoring/reportClientError'

export default function ErrorPage({ error, retry }: { error: Error & { digest?: string }; retry: () => void }) {
  useEffect(() => {
    console.error(error)
    // Con `digest` el error es del servidor y ya lo avisó `onRequestError` con su mensaje real; aquí solo llegaría el
    // mensaje genérico de Next.
    if (error.digest) return
    void reportClientError({
      source: 'web-browser',
      message: error.message,
      stack: error.stack,
      path: window.location.pathname,
    })
  }, [error])

  return <ErrorScreen title={es.errors.unexpectedTitle} body={es.errors.generic} onRetry={retry} />
}
