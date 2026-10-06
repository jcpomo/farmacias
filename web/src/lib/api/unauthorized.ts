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

/** URL de login que, tras volver a entrar, devuelve al usuario a donde estaba (el login la valida con safeCallbackUrl). */
export function loginCallbackUrl(location: { pathname: string; search: string }): string {
  return `/login?callbackUrl=${encodeURIComponent(location.pathname + location.search)}`
}
