import type { CenterStepPayload } from '@/lib/api/types'
import { emptyToNull } from '@/lib/forms/fields'

import { atLeastOne, choice, defineStep, intField, requiredText, text, yesNo } from './fields'
import { parseIntOrNull, type CenterForm, type CenterFormMode } from './form'

export type StepContext = { mode: CenterFormMode }

export const STEP1_FIELDS = [
  'nombre_centro',
  'status',
  'direccion',
  'ciudad',
  'provincia',
  'zip',
  'pais',
  'tipos_centro',
  'gestion',
  'titularidad',
  'plazas_autorizadas',
  'media_ocupacion',
  'plazas_ocupadas',
  'actividad_sanitaria',
  'deposito_medicamentos',
  'servicio_farmacia',
] as const

const PLACES = ['plazas_autorizadas', 'media_ocupacion', 'plazas_ocupadas'] as const
const AUTHORIZATIONS = ['actividad_sanitaria', 'deposito_medicamentos', 'servicio_farmacia'] as const

/** Paso 1 — Datos del Centro. El estado solo existe en el asistente interno (la invitación crea pendientes). */
export const step1Schema = ({ mode }: StepContext) =>
  defineStep<CenterForm>((v, check) => {
    check.field('nombre_centro', requiredText(255, 2), v.nombre_centro)
    if (mode === 'internal') check.field('status', choice, v.status)
    check.field('direccion', text(), v.direccion)
    check.field('ciudad', text(), v.ciudad)
    check.field('provincia', text(), v.provincia)
    check.field('zip', requiredText(10, 3), v.zip)
    check.field('pais', text(), v.pais)
    check.field('tipos_centro', atLeastOne, v.tipos_centro)
    check.field('gestion', choice, v.gestion)
    check.field('titularidad', choice, v.titularidad)
    for (const name of PLACES) check.field(name, intField({ required: true }), v[name])
    for (const name of AUTHORIZATIONS) check.field(name, yesNo, v[name])
  })

export function step1Payload(v: CenterForm, mode: CenterFormMode): CenterStepPayload {
  return {
    nombre_centro: v.nombre_centro.trim(),
    ...(mode === 'internal' ? { status: v.status } : {}),
    direccion: emptyToNull(v.direccion),
    ciudad: emptyToNull(v.ciudad),
    provincia: emptyToNull(v.provincia),
    zip: emptyToNull(v.zip),
    pais: emptyToNull(v.pais),
    tipos_centro: v.tipos_centro,
    gestion: v.gestion,
    titularidad: v.titularidad,
    plazas_autorizadas: parseIntOrNull(v.plazas_autorizadas),
    media_ocupacion: parseIntOrNull(v.media_ocupacion),
    plazas_ocupadas: parseIntOrNull(v.plazas_ocupadas),
    actividad_sanitaria: v.actividad_sanitaria,
    deposito_medicamentos: v.deposito_medicamentos,
    servicio_farmacia: v.servicio_farmacia,
  }
}
