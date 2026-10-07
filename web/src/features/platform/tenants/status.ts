import type { ChipColor } from '@/components/data/StatusChip'
import type { BillingStatus, TenantStatus } from '@/lib/api/types'

export const TENANT_STATUS_COLOR: Record<TenantStatus, ChipColor> = {
  active: 'success',
  suspended: 'warning',
  cancelled: 'default',
}

export const BILLING_STATUS_COLOR: Record<BillingStatus, ChipColor> = {
  trialing: 'info',
  active: 'success',
  past_due: 'warning',
  expired: 'error',
  complimentary: 'default',
}
