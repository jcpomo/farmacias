import type { ChipColor } from '@/components/data/StatusChip'
import type { ErrorReportStatus } from '@/lib/api/types'

export const ERROR_REPORT_STATUS_COLOR: Record<ErrorReportStatus, ChipColor> = {
  open: 'error',
  resolved: 'success',
}
