import type { FilterOption } from '@/components/data/FilterSelect'
import { es } from '@/i18n/es'
import type { AuditActor, AuditChange, AuditLog, AuditSubjectType, AuditValue } from '@/lib/api/types'

const t = es.audit

export const AUDIT_SUBJECT_TYPES: readonly AuditSubjectType[] = [
  'pharmacy',
  'user',
  'role',
  'center',
  'shipment',
  'incident',
  'auth',
]

export const subjectTypeLabel = (type: AuditSubjectType): string => t.subjectTypes[type]

export const SUBJECT_TYPE_OPTIONS: FilterOption<AuditSubjectType>[] = AUDIT_SUBJECT_TYPES.map(value => ({
  value,
  label: subjectTypeLabel(value),
}))

/** Página de cada tipo de ficha; `auth` no tiene. */
const SUBJECT_PATHS: Record<Exclude<AuditSubjectType, 'auth'>, string> = {
  pharmacy: '/farmacias',
  user: '/usuarios',
  role: '/roles',
  center: '/centros',
  shipment: '/albaranes',
  incident: '/incidencias',
}

/** Enlace a la ficha, o `null` si el tipo no tiene página o no hay id. Si la ficha ya no existe, su página da 404. */
export function subjectHref(subject: AuditLog['subject']): string | null {
  if (subject.type === 'auth' || subject.id === null) return null

  return `${SUBJECT_PATHS[subject.type]}/${subject.id}`
}

export function actorOptions(actors: readonly AuditActor[]): FilterOption<string>[] {
  return actors.map(actor => ({
    value: String(actor.id),
    label: actor.deleted ? t.deletedActor(actor.name) : actor.name,
  }))
}

function formatValue(value: AuditValue): string {
  if (value === null || value === '') return t.emptyValue
  if (typeof value === 'boolean') return value ? es.common.yes : es.common.no

  return String(value)
}

/**
 * Un cambio en una línea (spec 6C §5.2): «Estado: Pendiente → En ruta», «Permisos: +X, −Y», «Email: cambiado». Los
 * valores se muestran tal como los envía la API.
 */
export function formatChange(change: AuditChange): string {
  if ('redacted' in change) return `${change.label}: ${t.changed}`

  if ('added' in change) {
    const parts = [...change.added.map(name => `+${name}`), ...change.removed.map(name => `−${name}`)]

    return `${change.label}: ${parts.join(', ')}`
  }

  return `${change.label}: ${formatValue(change.old)} → ${formatValue(change.new)}`
}
