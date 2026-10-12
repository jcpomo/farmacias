import type { FilterOption } from '@/components/data/FilterSelect'
import type { ChipColor } from '@/components/data/StatusChip'
import { es } from '@/i18n/es'
import type { IncidentStatus } from '@/lib/api/types'

const t = es.incidents

export const INCIDENT_STATUSES: readonly IncidentStatus[] = ['open', 'in_progress', 'resolved']

/** Spec §6.1: abierta `warning`, en curso `info`, resuelta `success`. */
export const STATUS_COLORS: Record<IncidentStatus, ChipColor> = {
  open: 'warning',
  in_progress: 'info',
  resolved: 'success',
}

export const statusLabel = (status: IncidentStatus): string => t.statuses[status]

export const STATUS_OPTIONS: FilterOption<IncidentStatus>[] = INCIDENT_STATUSES.map(value => ({
  value,
  label: statusLabel(value),
}))

/** Hasta 10 adjuntos por incidencia o comentario (spec §3.1). */
export const MAX_ATTACHMENTS = 10
