import { es } from '@/i18n/es'
import type { CenterStepPayload } from '@/lib/api/types'
import { emptyToNull } from '@/lib/forms/fields'

import { DIAS_SEMANA } from '../options'

import { atLeastOne, choice, defineStep, hour, isHour, requiredText, yesNo } from './fields'
import type { CenterForm } from './form'
import { visible } from './visibility'

export const STEP5_FIELDS = [
  'horario',
  'sistema_informatico_recetas',
  'recetas_centro_salud',
  'nombre_centro_salud',
  'nivel_coordinacion',
] as const

/** Paso 5 — Atención Médica (regla 8; `horario` con al menos un día y `fin` > `inicio`). */
export const step5Schema = () =>
  defineStep<CenterForm>((v, check) => {
    check.field('horario_dias', atLeastOne, v.horario_dias)

    for (const dia of DIAS_SEMANA) {
      if (!v.horario_dias.includes(dia)) continue

      const slot = v.horario[dia] ?? { inicio: '', fin: '' }
      check.field(`horario.${dia}.inicio`, hour, slot.inicio)
      check.field(`horario.${dia}.fin`, hour, slot.fin)
      // «HH:MM» en 24 h se compara bien como texto.
      if (isHour(slot.inicio) && isHour(slot.fin) && slot.fin <= slot.inicio) {
        check.fail(`horario.${dia}.fin`, es.validation.hourOrder)
      }
    }

    check.field('sistema_informatico_recetas', yesNo, v.sistema_informatico_recetas)
    check.field('recetas_centro_salud', yesNo, v.recetas_centro_salud)
    if (visible.nombre_centro_salud(v)) check.field('nombre_centro_salud', requiredText(), v.nombre_centro_salud)
    check.field('nivel_coordinacion', choice, v.nivel_coordinacion)
  })

export function step5Payload(v: CenterForm): CenterStepPayload {
  return {
    horario: Object.fromEntries(
      DIAS_SEMANA.filter(dia => v.horario_dias.includes(dia)).map(dia => [
        dia,
        { inicio: v.horario[dia]?.inicio ?? '', fin: v.horario[dia]?.fin ?? '' },
      ])
    ),
    sistema_informatico_recetas: v.sistema_informatico_recetas,
    recetas_centro_salud: v.recetas_centro_salud,
    nombre_centro_salud: visible.nombre_centro_salud(v) ? emptyToNull(v.nombre_centro_salud) : null,
    nivel_coordinacion: v.nivel_coordinacion,
  }
}
