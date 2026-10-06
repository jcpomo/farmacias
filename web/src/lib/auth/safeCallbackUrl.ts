const BASE = 'http://gesfar.local'

export function safeCallbackUrl(value: unknown): string {
  if (typeof value !== 'string' || !/^\/(?![/\\])/.test(value) || /[\x00-\x20\x7f\\]/.test(value)) return '/'

  try {
    return new URL(value, BASE).origin === BASE ? value : '/'
  } catch {
    return '/'
  }
}
