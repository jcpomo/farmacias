'use client'

import { CssBaseline, ThemeProvider } from '@mui/material'
import { useEffect } from 'react'

import { ErrorScreen } from '@/components/feedback/ErrorScreen'
import { es } from '@/i18n/es'
import { theme } from '@/theme/theme'

/**
 * Sustituye al layout raíz, así que no lleva `RuntimeEnvScript` (ni puede: el nonce de la CSP solo se lee en el
 * servidor). Si se monta tras la hidratación, `window.__GESFAR_ENV__` sigue definido; si el layout falló ya en el
 * servidor, en producción `publicEnv()` devuelve `MISSING_ENV` (sin URL de la API): nada de aquí debe depender de ella.
 */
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
