'use client'

import { CssBaseline, ThemeProvider } from '@mui/material'
import { useEffect } from 'react'

import { ErrorScreen } from '@/components/feedback/ErrorScreen'
import { es } from '@/i18n/es'
import { reportClientError } from '@/lib/monitoring/reportClientError'
import { theme } from '@/theme/theme'

/**
 * Sustituye al layout raíz, así que no lleva `RuntimeEnvScript` (ni puede: el nonce de la CSP solo se lee en el
 * servidor). En el servidor, `publicEnv()` lee las variables del proceso (`serverPublicEnv()`). En el navegador, si
 * se monta tras la hidratación, `window.__GESFAR_ENV__` sigue definido; si el layout raíz falló ya en el servidor, la
 * página llega sin el script y, en producción, `publicEnv()` devuelve `MISSING_ENV` (sin URL de la API). Por eso nada
 * de aquí depende de ella: `reportClientError` no envía nada si falta.
 */
export default function GlobalError({ error, retry }: { error: Error & { digest?: string }; retry: () => void }) {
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

  return (
    <html lang="es" suppressHydrationWarning>
      <body>
        <title>{`${es.errors.unexpectedTitle} · ${es.app.name}`}</title>
        <ThemeProvider theme={theme}>
          <CssBaseline enableColorScheme />
          <ErrorScreen title={es.errors.unexpectedTitle} body={es.errors.generic} onRetry={retry} />
        </ThemeProvider>
      </body>
    </html>
  )
}
