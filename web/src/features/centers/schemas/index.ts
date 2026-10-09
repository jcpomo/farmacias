import type { Path, UseFormSetError } from 'react-hook-form'
import type { z } from 'zod'

import type { CenterStepPayload } from '@/lib/api/types'

import { collectIssues, type StepIssue } from './fields'
import { CENTER_STEPS, type CenterForm, type CenterFormMode, type CenterStep } from './form'
import { STEP1_FIELDS, step1Payload, step1Schema, type StepContext } from './step1'
import { STEP2_FIELDS, step2Payload, step2Schema } from './step2'
import { STEP3_FIELDS, step3Payload, step3Schema } from './step3'
import { STEP4_FIELDS, step4Payload, step4Schema } from './step4'
import { STEP5_FIELDS, step5Payload, step5Schema } from './step5'
import { STEP6_FIELDS, step6Payload, step6Schema } from './step6'
import { STEP7_FIELDS, step7Payload, step7Schema } from './step7'

export type { StepContext } from './step1'
export type { StepIssue } from './fields'

/** Claves de la API de cada paso (las que manda `PUT /centers/{id}/steps/{n}`). */
export const STEP_FIELDS: Record<CenterStep, readonly string[]> = {
  1: STEP1_FIELDS,
  2: STEP2_FIELDS,
  3: STEP3_FIELDS,
  4: STEP4_FIELDS,
  5: STEP5_FIELDS,
  6: STEP6_FIELDS,
  7: STEP7_FIELDS,
}

const SCHEMAS: Record<CenterStep, (ctx: StepContext) => z.ZodType> = {
  1: step1Schema,
  2: step2Schema,
  3: step3Schema,
  4: step4Schema,
  5: step5Schema,
  6: step6Schema,
  7: step7Schema,
}

const PAYLOADS: Record<CenterStep, (values: CenterForm, mode: CenterFormMode) => CenterStepPayload> = {
  1: step1Payload,
  2: step2Payload,
  3: step3Payload,
  4: step4Payload,
  5: step5Payload,
  6: step6Payload,
  7: step7Payload,
}

export function stepIssues(step: CenterStep, values: CenterForm, ctx: StepContext): StepIssue[] {
  return collectIssues(SCHEMAS[step](ctx), values)
}

export function firstInvalidStep(values: CenterForm, ctx: StepContext): CenterStep | null {
  return CENTER_STEPS.find(step => stepIssues(step, values, ctx).length > 0) ?? null
}

/** Cuerpo de `PUT /centers/{id}/steps/{n}`: solo los campos del paso, con los ocultos a `null` o `[]`. */
export function stepPayload(step: CenterStep, values: CenterForm, mode: CenterFormMode): CenterStepPayload {
  return PAYLOADS[step](values, mode)
}

/** Cuerpo del alta: los 7 pasos juntos. */
export function toCenterPayload(values: CenterForm, mode: CenterFormMode): CenterStepPayload {
  return CENTER_STEPS.reduce<CenterStepPayload>(
    (payload, step) => ({ ...payload, ...stepPayload(step, values, mode) }),
    {}
  )
}

/** Pinta los errores de validación de un paso (uno por campo). */
export function showIssues(issues: StepIssue[], setError: UseFormSetError<CenterForm>): void {
  for (const issue of issues) setError(issue.path as Path<CenterForm>, { type: 'validate', message: issue.message })
}
