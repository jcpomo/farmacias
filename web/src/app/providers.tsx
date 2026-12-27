'use client'

import { CssBaseline, ThemeProvider } from '@mui/material'
import { AppRouterCacheProvider } from '@mui/material-nextjs/v16-appRouter'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { Session } from 'next-auth'
import { SessionProvider } from 'next-auth/react'
import { SnackbarProvider } from 'notistack'
import { useState, type ReactNode } from 'react'

import { ErrorReporter } from '@/components/ErrorReporter'
import { shouldRetry } from '@/lib/api/retry'
import { REFRESH_INTERVAL_MS } from '@/lib/auth/refreshAccount'
import { SessionGuard } from '@/lib/auth/SessionGuard'
import { TwoFactorSetupGuard } from '@/lib/auth/TwoFactorSetupGuard'
import { theme } from '@/theme/theme'

export function Providers({ session, children }: { session: Session | null; children: ReactNode }) {
  const [queryClient] = useState(
    () =>
      new QueryClient({
        defaultOptions: {
          queries: {
            staleTime: 30_000,
            retry: shouldRetry,
          },
        },
      })
  )

  return (
    <AppRouterCacheProvider>
      <ThemeProvider theme={theme}>
        <CssBaseline enableColorScheme />
        {/* Cada 5 min el cliente pide /api/auth/session: el callback jwt refresca la cuenta y persiste la cookie. */}
        <SessionProvider session={session} refetchInterval={REFRESH_INTERVAL_MS / 1000} refetchOnWindowFocus>
          <ErrorReporter />
          <SessionGuard />
          <TwoFactorSetupGuard />
          <QueryClientProvider client={queryClient}>
            <SnackbarProvider maxSnack={3} anchorOrigin={{ vertical: 'bottom', horizontal: 'right' }}>
              {children}
            </SnackbarProvider>
          </QueryClientProvider>
        </SessionProvider>
      </ThemeProvider>
    </AppRouterCacheProvider>
  )
}
