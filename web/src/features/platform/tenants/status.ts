import type { ChipColor } from '@/components/data/StatusChip'
import type { TenantStatus } from '@/lib/api/types'

export const TENANT_STATUS_COLOR: Record<TenantStatus, ChipColor> = {
  active: 'success',
  suspended: 'warning',
  cancelled: 'default',
}
