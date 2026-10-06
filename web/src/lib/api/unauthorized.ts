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
