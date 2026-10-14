import type { TurnstileProps } from '@marsidev/react-turnstile'
import { useEffect } from 'react'

type Callbacks = Pick<TurnstileProps, 'onSuccess' | 'onExpire' | 'onError'>

let callbacks: Callbacks = {}

/**
 * Sustituto de `@marsidev/react-turnstile` en todas las pruebas (`vitest.setup.ts`): jsdom no carga el script de
 * Cloudflare. Cada widget montado resuelve la comprobación al momento: el primero con `captcha-ok` y los siguientes
 * (un `key` nuevo tras un error) con `captcha-ok-2`, `captcha-ok-3`… Con `autoSolve = false` no da token.
 */
export const fakeTurnstile = {
  autoSolve: true,
  mounts: 0,
  expire() {
    callbacks.onExpire?.('')
  },
  clear() {
    fakeTurnstile.autoSolve = true
    fakeTurnstile.mounts = 0
    callbacks = {}
  },
}

export function Turnstile({ onSuccess, onExpire, onError }: TurnstileProps) {
  useEffect(() => {
    callbacks = { onSuccess, onExpire, onError }
  }, [onSuccess, onExpire, onError])

  useEffect(() => {
    fakeTurnstile.mounts += 1
    const n = fakeTurnstile.mounts
    if (fakeTurnstile.autoSolve) onSuccess?.(n === 1 ? 'captcha-ok' : `captcha-ok-${n}`)
    // Solo al montarse, como el widget real.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  return <div data-testid="turnstile" />
}
