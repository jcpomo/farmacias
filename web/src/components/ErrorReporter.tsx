'use client'

import { useSession } from 'next-auth/react'
import { useEffect } from 'react'

import { ApiError } from '@/lib/api/errors'
import { reportClientError, setClientErrorToken } from '@/lib/monitoring/reportClientError'

/** Errores sin información útil o benignos: «Script error.» (script de otro origen) y el bucle del ResizeObserver. */
const IGNORED_MESSAGES = [/^Script error\.?$/i, /ResizeObserver loop/i]

function ignored(message: string): boolean {
  return IGNORED_MESSAGES.some(pattern => pattern.test(message))
}

function report(message: string, stack: string | null | undefined): void {
  if (ignored(message)) return

  void reportClientError({ source: 'web-browser', message, stack: stack ?? null, path: window.location.pathname })
}

function onError(event: ErrorEvent): void {
  const error: unknown = event.error

  report(error instanceof Error ? error.message : event.message, error instanceof Error ? error.stack : null)
}

function onRejection(event: PromiseRejectionEvent): void {
  const reason: unknown = event.reason

  // Los rechazos de la API ya los registra la API (5xx) o son esperados (4xx, red, cancelaciones).
  if (reason instanceof ApiError) return

  if (reason instanceof Error) report(reason.message, reason.stack)
  else report(`Promesa rechazada sin capturar: ${String(reason)}`, null)
}

/**
 * Avisa a la API de los errores del navegador sin capturar (`error` y `unhandledrejection`, spec §3.3) y mantiene el
 * token de la sesión para que el aviso lleve usuario y cliente. Va dentro de `SessionProvider`; no pinta nada.
 */
export function ErrorReporter() {
  const token = useSession().data?.accessToken

  useEffect(() => {
    setClientErrorToken(token ?? null)
  }, [token])

  useEffect(() => {
    window.addEventListener('error', onError)
    window.addEventListener('unhandledrejection', onRejection)

    return () => {
      window.removeEventListener('error', onError)
      window.removeEventListener('unhandledrejection', onRejection)
    }
  }, [])

  return null
}
