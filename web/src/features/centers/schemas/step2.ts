import type { CenterStepPayload } from '@/lib/api/types'
import { emptyToNull } from '@/lib/forms/fields'

import { atLeastOne, defineStep, requiredText } from './fields'
import type { CenterForm } from './form'
import { visible } from './visibility'

export const STEP2_FIELDS = ['tipologia', 'tipologia_especificar'] as const

/** Paso 2 — Tipología (regla 1). */
export const step2Schema = () =>
  defineStep<CenterForm>((v, check) => {
    check.field('tipologia', atLeastOne, v.tipologia)
    if (visible.tipologia_especificar(v)) check.field('tipologia_especificar', requiredText(), v.tipologia_especificar)
  })

export function step2Payload(v: CenterForm): CenterStepPayload {
  return {
    tipologia: v.tipologia,
    tipologia_especificar: visible.tipologia_especificar(v) ? emptyToNull(v.tipologia_especificar) : null,
  }
}
