import type { Tenant } from '@/lib/api/types'

export type BillingAction =
  'extendTrial' | 'makeComplimentary' | 'restartTrial' | 'editLimits' | 'postponePurge' | 'purge'

const RULES: Record<BillingAction, readonly Tenant['billing_status'][]> = {
  extendTrial: ['trialing', 'expired'],
  makeComplimentary: ['trialing', 'active', 'past_due', 'expired'],
  restartTrial: ['complimentary'],
  editLimits: ['trialing', 'complimentary'],
  postponePurge: ['expired'],
  purge: ['expired'],
}

const ORDER: BillingAction[] = [
  'extendTrial',
  'makeComplimentary',
  'restartTrial',
  'editLimits',
  'postponePurge',
  'purge',
]

export function availableBillingActions(tenant: Pick<Tenant, 'billing_status'>): BillingAction[] {
  return ORDER.filter(action => RULES[action].includes(tenant.billing_status))
}

export const BILLING_ENDPOINTS: Record<BillingAction, { method: 'post' | 'put'; path: string }> = {
  extendTrial: { method: 'post', path: 'extend-trial' },
  makeComplimentary: { method: 'post', path: 'complimentary' },
  restartTrial: { method: 'post', path: 'restart-trial' },
  editLimits: { method: 'put', path: 'limits' },
  postponePurge: { method: 'post', path: 'postpone-purge' },
  purge: { method: 'post', path: 'purge' },
}
