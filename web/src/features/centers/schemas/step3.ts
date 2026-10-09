import type { CenterStepPayload } from '@/lib/api/types'

import { MAX_PLANTAS, plantasFor } from '../options'

import { atLeastOne, defineStep, intField } from './fields'
import { onlyExisting, parseIntOrNull, plantasCount, type CenterForm } from './form'
import { visible } from './visibility'

export const STEP3_FIELDS = ['numero_plantas', 'camas_por_planta', 'numero_comedores', 'ubicacion_comedores'] as const

/** Paso 3 — Camas y Comedores (reglas 2 y 3). */
export const step3Schema = () =>
  defineStep<CenterForm>((v, check) => {
    if (!v.solo_planta_baja) {
      check.field('numero_plantas', intField({ min: 1, max: MAX_PLANTAS, required: true }), v.numero_plantas)
    }

    const count = plantasCount(v)

    if (count !== null) {
      for (const planta of plantasFor(count)) {
        check.field(`camas_por_planta.${planta}`, intField({ required: true }), v.camas_por_planta[planta] ?? '')
      }
    }

    check.field('numero_comedores', intField({ required: true }), v.numero_comedores)

    if (visible.ubicacion_comedores(v)) {
      // Las plantas que ya no existen se conservan en el formulario por si se vuelve a subir el número: se ignoran.
      const existentes = count === null ? v.ubicacion_comedores : onlyExisting(v.ubicacion_comedores, count)
      check.field('ubicacion_comedores', atLeastOne, existentes)
    }
  })

export function step3Payload(v: CenterForm): CenterStepPayload {
  const plantas = plantasFor(plantasCount(v) ?? 0)

  return {
    numero_plantas: plantasCount(v) ?? 0,
    camas_por_planta: Object.fromEntries(
      plantas.map(planta => [planta, parseIntOrNull(v.camas_por_planta[planta] ?? '') ?? 0])
    ),
    numero_comedores: parseIntOrNull(v.numero_comedores),
    ubicacion_comedores: visible.ubicacion_comedores(v)
      ? onlyExisting(v.ubicacion_comedores, plantasCount(v) ?? 0)
      : [],
  }
}
