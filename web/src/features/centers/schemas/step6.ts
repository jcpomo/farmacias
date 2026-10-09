import { z } from 'zod'

import { es } from '@/i18n/es'
import type { CenterStepPayload } from '@/lib/api/types'
import { emptyToNull } from '@/lib/forms/fields'

import { plantasFor } from '../options'

import { atLeastOne, defineStep, intField, onlyFrom, text, yesNo } from './fields'
import { parseIntOrNull, plantasCount, type CenterForm, type CenterFormMode } from './form'
import type { StepContext } from './step1'
import { visible } from './visibility'

export const EQUIPMENT_FIELDS = [
  'nevera',
  'estanterias',
  'armario_estupefacientes',
  'libro_estupefacientes',
  'termometro_ambiente',
  'termometro_nevera',
  'mesa_preparacion',
  'ordenador',
  'carros_medicacion',
] as const

export const STEP6_FIELDS = [
  'pharmacy_ids',
  'tiene_espacio_farmacia',
  'ubicacion_farmacia',
  'superficie_farmacia',
  'acceso_sanitario',
  'senalizado',
  ...EQUIPMENT_FIELDS,
  'custodia',
  'sistema_distribucion',
  'otro_almacen',
  'donde_otro_almacen',
] as const

const pharmacies = z.array(z.number()).min(1, es.centers.validation.pharmacyRequired)

/**
 * Paso 6 — Farmacia (regla 9). Las plantas válidas salen del paso 3 del mismo formulario: en el alta, lo que se
 * acaba de escribir; al editar un paso suelto, lo guardado (el formulario se carga con la ficha completa).
 */
export const step6Schema = ({ mode }: StepContext) =>
  defineStep<CenterForm>((v, check) => {
    if (mode === 'internal') check.field('pharmacy_ids', pharmacies, v.pharmacy_ids)
    check.field('tiene_espacio_farmacia', yesNo, v.tiene_espacio_farmacia)

    if (visible.espacio_farmacia(v)) {
      const count = plantasCount(v)

      check.field('ubicacion_farmacia', atLeastOne, v.ubicacion_farmacia)
      if (count !== null) check.field('ubicacion_farmacia', onlyFrom(plantasFor(count)), v.ubicacion_farmacia)
      check.field('superficie_farmacia', intField({ required: false }), v.superficie_farmacia)
      check.field('acceso_sanitario', yesNo, v.acceso_sanitario)
      check.field('senalizado', yesNo, v.senalizado)
    }

    for (const name of EQUIPMENT_FIELDS) check.field(name, yesNo, v[name])
    check.field('custodia', atLeastOne, v.custodia)
    check.field('sistema_distribucion', atLeastOne, v.sistema_distribucion)
    check.field('otro_almacen', yesNo, v.otro_almacen)
    if (visible.donde_otro_almacen(v)) check.field('donde_otro_almacen', text(), v.donde_otro_almacen)
  })

export function step6Payload(v: CenterForm, mode: CenterFormMode): CenterStepPayload {
  const espacio = visible.espacio_farmacia(v)

  return {
    ...(mode === 'internal' ? { pharmacy_ids: v.pharmacy_ids } : {}),
    tiene_espacio_farmacia: v.tiene_espacio_farmacia,
    ubicacion_farmacia: espacio ? v.ubicacion_farmacia : [],
    superficie_farmacia: espacio ? parseIntOrNull(v.superficie_farmacia) : null,
    acceso_sanitario: espacio ? v.acceso_sanitario : null,
    senalizado: espacio ? v.senalizado : null,
    nevera: v.nevera,
    estanterias: v.estanterias,
    armario_estupefacientes: v.armario_estupefacientes,
    libro_estupefacientes: v.libro_estupefacientes,
    termometro_ambiente: v.termometro_ambiente,
    termometro_nevera: v.termometro_nevera,
    mesa_preparacion: v.mesa_preparacion,
    ordenador: v.ordenador,
    carros_medicacion: v.carros_medicacion,
    custodia: v.custodia,
    sistema_distribucion: v.sistema_distribucion,
    otro_almacen: v.otro_almacen,
    donde_otro_almacen: visible.donde_otro_almacen(v) ? emptyToNull(v.donde_otro_almacen) : null,
  }
}
