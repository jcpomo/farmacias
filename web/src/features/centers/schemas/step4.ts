import { es } from '@/i18n/es'
import type { CenterStepPayload } from '@/lib/api/types'
import { emptyToNull, optionalEmail, optionalString, requiredEmail } from '@/lib/forms/fields'

import { MAX_PROFESSION_COUNT, PROFESSIONS } from '../options'

import { atLeastOne, choice, defineStep, intField, requiredText, text } from './fields'
import { professionCount, type CenterForm, type ContactForm } from './form'
import { visible } from './visibility'

export const STEP4_FIELDS = [
  'director',
  'supervisor',
  'miembros_equipo_profesional',
  ...PROFESSIONS.flatMap(profession => [profession.count, profession.rows]),
  'otros_profesionales_descripcion',
  'miembros_equipo',
  'otros_miembros',
  'periodicidad_reuniones',
  'periodicidad_otras',
  'dias_semana',
] as const

const CONTACTS = ['director', 'supervisor'] as const

/** Paso 4 — Equipo (reglas 4 a 7 y regla de filas de profesionales). */
export const step4Schema = () =>
  defineStep<CenterForm>((v, check) => {
    for (const who of CONTACTS) {
      check.field(`${who}.nombre`, requiredText(), v[who].nombre)
      check.field(`${who}.telefono`, requiredText(30), v[who].telefono)
      check.field(`${who}.email`, requiredEmail, v[who].email)
    }

    check.field('miembros_equipo_profesional', atLeastOne, v.miembros_equipo_profesional)

    for (const profession of PROFESSIONS) {
      if (!visible.profession(v, profession.slug)) continue

      check.field(profession.count, intField({ max: MAX_PROFESSION_COUNT, required: false }), v[profession.count])

      const count = professionCount(v[profession.count])
      if (count === null) continue

      const rows = v[profession.rows]
      if (rows.length !== count) check.fail(profession.count, es.centers.validation.rowsMismatch)

      rows.slice(0, count).forEach((row, index) => {
        check.field(`${profession.rows}.${index}.nombre`, requiredText(), row.nombre)
        check.field(`${profession.rows}.${index}.telefono`, optionalString(30), row.telefono)
        check.field(`${profession.rows}.${index}.email`, optionalEmail, row.email)
      })
    }

    if (visible.otros_profesionales_descripcion(v)) {
      check.field('otros_profesionales_descripcion', text(5000), v.otros_profesionales_descripcion)
    }
    check.field('miembros_equipo', atLeastOne, v.miembros_equipo)
    if (visible.otros_miembros(v)) check.field('otros_miembros', text(5000), v.otros_miembros)
    check.field('periodicidad_reuniones', choice, v.periodicidad_reuniones)
    if (visible.periodicidad_otras(v)) check.field('periodicidad_otras', text(), v.periodicidad_otras)
  })

const contactPayload = (contact: ContactForm) => ({
  nombre: contact.nombre.trim(),
  telefono: contact.telefono.trim(),
  email: contact.email.trim(),
})

export function step4Payload(v: CenterForm): CenterStepPayload {
  const payload: CenterStepPayload = {
    director: contactPayload(v.director),
    supervisor: contactPayload(v.supervisor),
    miembros_equipo_profesional: v.miembros_equipo_profesional,
    otros_profesionales_descripcion: visible.otros_profesionales_descripcion(v)
      ? emptyToNull(v.otros_profesionales_descripcion)
      : null,
    miembros_equipo: v.miembros_equipo,
    otros_miembros: visible.otros_miembros(v) ? emptyToNull(v.otros_miembros) : null,
    periodicidad_reuniones: v.periodicidad_reuniones,
    periodicidad_otras: visible.periodicidad_otras(v) ? emptyToNull(v.periodicidad_otras) : null,
    dias_semana: visible.dias_semana(v) ? v.dias_semana : [],
  }

  for (const profession of PROFESSIONS) {
    const count = visible.profession(v, profession.slug) ? (professionCount(v[profession.count]) ?? 0) : null

    payload[profession.count] = count
    payload[profession.rows] =
      count === null
        ? []
        : v[profession.rows].slice(0, count).map(row => ({
            nombre: row.nombre.trim(),
            telefono: emptyToNull(row.telefono),
            email: emptyToNull(row.email),
          }))
  }

  return payload
}
