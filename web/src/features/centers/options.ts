import type { ChipColor } from '@/components/data/StatusChip'
import type { CenterOptionList, CenterOptions, CenterStatus } from '@/lib/api/types'

/** Listas de `GET /centers/options`, en el orden del anexo. */
export const CENTER_OPTION_LISTS = [
  'estados_centro',
  'tipos_centro',
  'publica_privada',
  'tipologias',
  'plantas',
  'profesiones_centro',
  'miembros_equipo_interdisciplinar',
  'periodicidades_reunion',
  'dias_laborables',
  'dias_semana',
  'niveles_coordinacion',
  'lugares_custodia',
  'sistemas_distribucion',
  'periodicidades_solicitud',
  'facturaciones_prestacion',
  'medios_solicitud',
  'frecuencias_entrega',
  'controles_medicacion',
  'criterios_almacenamiento',
  'frecuencias_preparacion',
  'preparadores_medicacion',
  'revisiones_medicacion',
  'administradores_medicacion',
  'tipos_registro_admin',
  'info_registro_admin',
  'tipos_auto_admin',
  'destinos_caducada',
  'procedimientos_archivo',
  'documentacion_archivo',
] as const satisfies readonly CenterOptionList[]

export const CENTER_STATUSES = ['active', 'pending', 'inactive'] as const satisfies readonly CenterStatus[]

export const STATUS_COLORS: Record<CenterStatus, ChipColor> = {
  active: 'success',
  pending: 'warning',
  inactive: 'default',
}

/** Slugs de `dias_semana` en orden: el horario del médico se pinta y se envía así. */
export const DIAS_SEMANA = ['lunes', 'martes', 'miercoles', 'jueves', 'viernes', 'sabado', 'domingo'] as const

export const PLANTA_BAJA = 'planta_baja'
export const MAX_PLANTAS = 10
export const MAX_PROFESSION_COUNT = 100

/** Regla 4 del anexo: cada profesión con su cantidad y su lista de filas `{nombre, telefono, email}`. */
export const PROFESSIONS = [
  { slug: 'medico', count: 'cantidad_medicos', rows: 'medicos' },
  { slug: 'enfermero', count: 'cantidad_enfermeros', rows: 'enfermeros' },
  { slug: 'fisioterapeuta', count: 'cantidad_fisioterapeutas', rows: 'fisioterapeutas' },
  { slug: 'terapeuta_ocupacional', count: 'cantidad_terapeutas', rows: 'terapeutas' },
  { slug: 'trabajador_social', count: 'cantidad_trabajadores_sociales', rows: 'trabajadores_sociales' },
  { slug: 'dietista', count: 'cantidad_dietistas', rows: 'dietistas' },
  { slug: 'otros', count: 'cantidad_otros', rows: 'otros' },
] as const

export type Profession = (typeof PROFESSIONS)[number]

// Slugs que intervienen en las reglas condicionales del anexo (el número es el de la regla).
/** 1 */
export const TIPOLOGIA_OTROS = 'otros'
/** 4 y 5 */
export const PROFESION_OTROS = 'otros'
/** 6 */
export const MIEMBROS_OTROS = 'otros'
/** 7 */
export const PERIODICIDAD_REUNION_OTRAS = 'otras'
/** 11 */
export const SOLICITUD_CADA_DIAS = 'cada_cierta_cantidad_dias'
/** 12 */
export const SOLICITUD_OTROS_MEDIOS = 'otros_medios'
/** 13 */
export const ENTREGA_VARIOS_DIAS = 'varios_dias_semana'
/** 14 */
export const CONTROL_OTROS_MEDIOS = 'otros_medios'
/** 15 */
export const ALMACENAMIENTO_OTRO = 'otro'
/** 16 */
export const PREPARA_CON_DIAS: readonly string[] = ['semanal', 'varias_veces_semana']
/** 18 */
export const REGISTRO_ADMIN_OTROS = 'otros'
/** 20 */
export const AUTO_ADMIN_OTRO = 'otro'
/** 21 */
export const PROCEDIMIENTO_MESES = 'archivan_ordenes_meses'

/** Plantas válidas de un centro con `count` plantas sobre la baja: `planta_baja` … `planta_{count}` (0–10). */
export function plantasFor(count: number): string[] {
  const n = Math.max(0, Math.min(MAX_PLANTAS, Math.trunc(count)))

  return [PLANTA_BAJA, ...Array.from({ length: n }, (_, index) => `planta_${index + 1}`)]
}

/** Etiqueta de un slug; si el catálogo aún no ha llegado o no lo conoce, el propio slug. */
export function optionLabel(options: CenterOptions | undefined, list: CenterOptionList, value: string): string {
  return options?.[list].find(option => option.value === value)?.label ?? value
}

export function optionLabels(
  options: CenterOptions | undefined,
  list: CenterOptionList,
  values: readonly string[] | null | undefined
): string {
  return (values ?? []).map(value => optionLabel(options, list, value)).join(', ')
}
