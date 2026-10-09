import type { Path, UseFormSetError } from 'react-hook-form'

import type { ApiError } from '@/lib/api/errors'

import { PROFESSIONS } from '../options'

import type { CenterForm, CenterStep } from './form'
import { STEP_FIELDS } from './index'

/** Campos de lista: un error de la API en un elemento (`custodia.2`) se pinta en la lista. */
const LIST_FIELDS = new Set([
  'tipos_centro',
  'tipologia',
  'ubicacion_comedores',
  'miembros_equipo_profesional',
  'miembros_equipo',
  'dias_semana',
  'pharmacy_ids',
  'ubicacion_farmacia',
  'custodia',
  'sistema_distribucion',
  'control_medicacion',
  'dias_especificar',
  'admin_realiza',
  'info_registro_admin',
  'doc_archivo',
])

/** Paso al que pertenece una clave de error de la API (`camas_por_planta.planta_1` → 3), o `null`. */
export function stepOfField(key: string): CenterStep | null {
  const root = key.split('.')[0]
  const entry = Object.entries(STEP_FIELDS).find(([, fields]) => fields.includes(root))

  return entry ? (Number(entry[0]) as CenterStep) : null
}

/** Clave de la API → ruta del formulario donde se pinta. */
export function toFormPath(key: string): string {
  const segments = key.split('.')
  const root = segments[0]

  if (root === 'horario' && segments.length < 3) return 'horario_dias'
  if ((root === 'director' || root === 'supervisor') && segments.length === 1) return `${root}.nombre`
  // Las filas sin índice (`medicos`: su `size` no cuadra con la cantidad) no tienen campo: se pinta en la cantidad.
  const profession = PROFESSIONS.find(candidate => candidate.rows === root)
  if (profession && segments.length === 1) return profession.count
  if (LIST_FIELDS.has(root) && segments.length === 2 && /^\d+$/.test(segments[1])) return root

  return key
}

/**
 * Pinta los 422 de la API en el formulario del centro. Con `onlyStep` (edición de un paso) ignora los de otros pasos.
 * Devuelve el primer paso con errores pintados o `null` si ninguno correspondía a un campo.
 */
export function applyCenterErrors(
  error: ApiError,
  setError: UseFormSetError<CenterForm>,
  onlyStep?: CenterStep
): CenterStep | null {
  let first: CenterStep | null = null

  for (const [key, messages] of Object.entries(error.fieldErrors)) {
    const step = stepOfField(key)
    const message = messages[0]

    if (step === null || !message || (onlyStep !== undefined && step !== onlyStep)) continue

    setError(toFormPath(key) as Path<CenterForm>, { type: 'server', message })
    if (first === null || step < first) first = step
  }

  return first
}
