'use client'

import { CssBaseline, ThemeProvider } from '@mui/material'
import { useEffect } from 'react'

import { ErrorScreen } from '@/components/feedback/ErrorScreen'
import { es } from '@/i18n/es'
import { theme } from '@/theme/theme'

export default function GlobalError({ error, retry }: { error: Error & { digest?: string }; retry: () => void }) {
  useEffect(() => {
    console.error(error)
  }, [error])

  return (
    <html lang="es" suppressHydrationWarning>
      <body>
        <title>{`${es.errors.unexpectedTitle} · ${es.app.name}`}</title>
        <ThemeProvider theme={theme}>
          <CssBaseline />
          <ErrorScreen title={es.errors.unexpectedTitle} body={es.errors.generic} onRetry={retry} />
        </ThemeProvider>
      </body>
    </html>
  )
}
