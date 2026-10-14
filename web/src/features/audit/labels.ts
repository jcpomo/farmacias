import type { FilterOption } from '@/components/data/FilterSelect'
import { es } from '@/i18n/es'
import type { AuditActor, AuditChange, AuditLog, AuditSubjectType, AuditValue } from '@/lib/api/types'
import { formatDate, formatDateTime } from '@/lib/format'

const t = es.audit

export const AUDIT_SUBJECT_TYPES: readonly AuditSubjectType[] = [
  'pharmacy',
  'user',
  'role',
  'center',
  'shipment',
  'incident',
  'auth',
  'tenant',
]

export const subjectTypeLabel = (type: AuditSubjectType): string => t.subjectTypes[type]

export const SUBJECT_TYPE_OPTIONS: FilterOption<AuditSubjectType>[] = AUDIT_SUBJECT_TYPES.map(value => ({
  value,
  label: subjectTypeLabel(value),
}))

/** Tipos de ficha sin página en la web: accesos y el propio cliente (`tenant.exported`). */
type SubjectWithoutPage = 'auth' | 'tenant'

/** Página de cada tipo de ficha; `auth` y `tenant` no tienen. */
const SUBJECT_PATHS: Record<Exclude<AuditSubjectType, SubjectWithoutPage>, string> = {
  pharmacy: '/farmacias',
  user: '/usuarios',
  role: '/roles',
  center: '/centros',
  shipment: '/albaranes',
  incident: '/incidencias',
}

/** Enlace a la ficha, o `null` si el tipo no tiene página o no hay id. Si la ficha ya no existe, su página da 404. */
export function subjectHref(subject: AuditLog['subject']): string | null {
  if (subject.type === 'auth' || subject.type === 'tenant' || subject.id === null) return null

  return `${SUBJECT_PATHS[subject.type]}/${subject.id}`
}

export function actorOptions(actors: readonly AuditActor[]): FilterOption<string>[] {
  return actors.map(actor => ({
    value: String(actor.id),
    label: actor.deleted ? t.deletedActor(actor.name) : actor.name,
  }))
}

/** Fechas de la API: `YYYY-MM-DD` sola o ISO con hora (en UTC, con `Z` o desfase). */
const DATE_ONLY = /^\d{4}-\d{2}-\d{2}$/
const DATE_TIME = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/

function formatValue(value: AuditValue): string {
  if (value === null || value === '') return t.emptyValue
  if (typeof value === 'boolean') return value ? es.common.yes : es.common.no
  if (Array.isArray(value)) return value.length === 0 ? t.emptyValue : value.join(', ')
  if (typeof value === 'string' && DATE_TIME.test(value)) return formatDateTime(value)
  if (typeof value === 'string' && DATE_ONLY.test(value)) return formatDate(value)

  return String(value)
}

/**
 * Un cambio en una línea (spec 6C §5.2): «Estado: Pendiente → En ruta», «Permisos: +X, −Y», «Email: cambiado». Las
 * listas se unen con comas y las fechas de la API se muestran en la hora de Madrid; el resto, tal como llega.
 */
export function formatChange(change: AuditChange): string {
  if ('redacted' in change) return `${change.label}: ${t.changed}`

  if ('added' in change) {
    const parts = [...change.added.map(name => `+${name}`), ...change.removed.map(name => `−${name}`)]

    return `${change.label}: ${parts.join(', ')}`
  }

  return `${change.label}: ${formatValue(change.old)} → ${formatValue(change.new)}`
}
