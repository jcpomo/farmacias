import type { BillingStatus } from '@/lib/api/types'

export const CONFIRMATION_TIMEOUT_MS = 60_000

export function confirmationState(
  status: BillingStatus,
  startedAt: number,
  now: number
): 'confirmed' | 'waiting' | 'slow' {
  if (status === 'active') return 'confirmed'

  return now - startedAt >= CONFIRMATION_TIMEOUT_MS ? 'slow' : 'waiting'
}
