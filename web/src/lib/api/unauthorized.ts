let signingOut = false

export function resetUnauthorized(): void {
  signingOut = false
}

export function handleUnauthorized(signOutFn: () => void | Promise<unknown>): void {
  if (signingOut) return

  signingOut = true

  try {
    void Promise.resolve(signOutFn()).catch(resetUnauthorized)
  } catch {
    resetUnauthorized()
  }
}

let refreshing: Promise<void> | null = null

/** Varios 402 a la vez comparten un solo refresco de sesión (update() + router.refresh()) en curso. */
export function handleSubscriptionRequired(refreshFn: () => Promise<unknown>): Promise<void> {
  if (refreshing) return refreshing

  let run: Promise<unknown>
  try {
    run = refreshFn()
  } catch (error) {
    run = Promise.reject(error)
  }

  refreshing = run
    .then(
      () => undefined,
      () => undefined
    )
    .finally(() => {
      refreshing = null
    })

  return refreshing
}

/** URL de login que, tras volver a entrar, devuelve al usuario a donde estaba (el login la valida con safeCallbackUrl). */
export function loginCallbackUrl(location: { pathname: string; search: string }): string {
  return `/login?callbackUrl=${encodeURIComponent(location.pathname + location.search)}`
}
