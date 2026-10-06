let signingOut = false

export function handleUnauthorized(signOutFn: () => void): void {
  if (signingOut) return

  signingOut = true
  signOutFn()
}

export function resetUnauthorized(): void {
  signingOut = false
}
