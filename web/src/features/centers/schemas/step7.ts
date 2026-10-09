import { z } from 'zod'

import { es } from '@/i18n/es'
import type { CenterStepPayload } from '@/lib/api/types'
import { emptyToNull } from '@/lib/forms/fields'

import { atLeastOne, choice, defineStep, intField, requiredText, text, yesNo } from './fields'
import { parseIntOrNull, type CenterForm } from './form'
import type { StepContext } from './step1'
import { visible } from './visibility'

export const STEP7_FIELDS = [
  'periodicidad_solicitud',
  'cada_cuantos_dias',
  'urgencia_medicacion',
  'nombre_responsable_pedidos',
  'cargo_responsable_pedidos',
  'facturacion_prestacion',
  'solicitud_oficina',
  'especificar_solicitud',
  'entrega_medicamentos',
  'cuantos_dias_entrega',
  'control_medicacion',
  'especificar_control_medicacion',
  'almacenamiento',
  'descripcion_almacenamiento',
  'distribucion_descripcion',
  'distribucion_sistema_correcto',
  'medicamentos_identificados',
  'medicacion_prepara',
  'dias_especificar',
  'quien_prepara',
  'revision_medicacion',
  'sistemas_liquidas',
  'admin_realiza',
  'registro_admin',
  'especificar_registro_admin',
  'especificar_registro_admin_valor',
  'info_registro_admin',
  'auto_admin',
  'especificar_auto_admin',
  'especificar_auto_admin_valor',
  'destruccion_medicacion',
  'procedimiento',
  'tiempo_meses',
  'doc_archivo',
  'consentimiento',
] as const

const accepted = z.literal(true, { error: es.centers.validation.consentRequired })

/** Paso 7 — Procedimientos (reglas 11 a 22). */
export const step7Schema = ({ mode }: StepContext) =>
  defineStep<CenterForm>((v, check) => {
    // 7.1 Obtención
    check.field('periodicidad_solicitud', choice, v.periodicidad_solicitud)
    if (visible.cada_cuantos_dias(v)) {
      check.field('cada_cuantos_dias', intField({ min: 1, max: 365, required: true }), v.cada_cuantos_dias)
    }
    check.field('urgencia_medicacion', yesNo, v.urgencia_medicacion)
    check.field('nombre_responsable_pedidos', requiredText(), v.nombre_responsable_pedidos)
    check.field('cargo_responsable_pedidos', requiredText(), v.cargo_responsable_pedidos)
    check.field('facturacion_prestacion', choice, v.facturacion_prestacion)
    check.field('solicitud_oficina', choice, v.solicitud_oficina)
    if (visible.especificar_solicitud(v)) check.field('especificar_solicitud', text(), v.especificar_solicitud)
    check.field('entrega_medicamentos', choice, v.entrega_medicamentos)
    if (visible.cuantos_dias_entrega(v)) {
      check.field('cuantos_dias_entrega', intField({ min: 1, max: 7, required: false }), v.cuantos_dias_entrega)
    }
    check.field('control_medicacion', atLeastOne, v.control_medicacion)
    if (visible.especificar_control_medicacion(v)) {
      check.field('especificar_control_medicacion', requiredText(), v.especificar_control_medicacion)
    }
    check.field('almacenamiento', choice, v.almacenamiento)
    if (visible.descripcion_almacenamiento(v)) {
      check.field('descripcion_almacenamiento', text(5000), v.descripcion_almacenamiento)
    }
    // 7.2 Distribución
    check.field('distribucion_descripcion', text(5000), v.distribucion_descripcion)
    check.field('distribucion_sistema_correcto', yesNo, v.distribucion_sistema_correcto)
    check.field('medicamentos_identificados', yesNo, v.medicamentos_identificados)
    check.field('medicacion_prepara', choice, v.medicacion_prepara)
    if (visible.dias_especificar(v)) check.field('dias_especificar', atLeastOne, v.dias_especificar)
    check.field('quien_prepara', choice, v.quien_prepara)
    check.field('revision_medicacion', choice, v.revision_medicacion)
    check.field('sistemas_liquidas', yesNo, v.sistemas_liquidas)
    // 7.3 Administración
    check.field('admin_realiza', atLeastOne, v.admin_realiza)
    check.field('registro_admin', yesNo, v.registro_admin)
    if (visible.especificar_registro_admin_valor(v)) {
      check.field('especificar_registro_admin_valor', text(), v.especificar_registro_admin_valor)
    }
    check.field('auto_admin', yesNo, v.auto_admin)
    if (visible.especificar_auto_admin(v)) check.field('especificar_auto_admin', choice, v.especificar_auto_admin)
    if (visible.especificar_auto_admin_valor(v)) {
      check.field('especificar_auto_admin_valor', text(), v.especificar_auto_admin_valor)
    }
    // 7.4 Destrucción y 7.5 Archivo
    check.field('destruccion_medicacion', choice, v.destruccion_medicacion)
    check.field('procedimiento', choice, v.procedimiento)
    if (visible.tiempo_meses(v)) {
      check.field('tiempo_meses', intField({ min: 1, max: 600, required: false }), v.tiempo_meses)
    }
    check.field('doc_archivo', atLeastOne, v.doc_archivo)
    if (mode === 'public') check.field('consentimiento', accepted, v.consentimiento)
  })

/**
 * `consentimiento` viaja siempre con el valor del formulario: en el alta interna es `false` y al editar el paso 7
 * se reenvía el guardado, para no perder el que dio el centro en la invitación.
 */
export function step7Payload(v: CenterForm): CenterStepPayload {
  const registro = visible.registro_admin_detalle(v)

  return {
    periodicidad_solicitud: v.periodicidad_solicitud,
    cada_cuantos_dias: visible.cada_cuantos_dias(v) ? parseIntOrNull(v.cada_cuantos_dias) : null,
    urgencia_medicacion: v.urgencia_medicacion,
    nombre_responsable_pedidos: emptyToNull(v.nombre_responsable_pedidos),
    cargo_responsable_pedidos: emptyToNull(v.cargo_responsable_pedidos),
    facturacion_prestacion: v.facturacion_prestacion,
    solicitud_oficina: v.solicitud_oficina,
    especificar_solicitud: visible.especificar_solicitud(v) ? emptyToNull(v.especificar_solicitud) : null,
    entrega_medicamentos: v.entrega_medicamentos,
    cuantos_dias_entrega: visible.cuantos_dias_entrega(v) ? parseIntOrNull(v.cuantos_dias_entrega) : null,
    control_medicacion: v.control_medicacion,
    especificar_control_medicacion: visible.especificar_control_medicacion(v)
      ? emptyToNull(v.especificar_control_medicacion)
      : null,
    almacenamiento: v.almacenamiento,
    descripcion_almacenamiento: visible.descripcion_almacenamiento(v)
      ? emptyToNull(v.descripcion_almacenamiento)
      : null,
    distribucion_descripcion: emptyToNull(v.distribucion_descripcion),
    distribucion_sistema_correcto: v.distribucion_sistema_correcto,
    medicamentos_identificados: v.medicamentos_identificados,
    medicacion_prepara: v.medicacion_prepara,
    dias_especificar: visible.dias_especificar(v) ? v.dias_especificar : [],
    quien_prepara: v.quien_prepara,
    revision_medicacion: v.revision_medicacion,
    sistemas_liquidas: v.sistemas_liquidas,
    admin_realiza: v.admin_realiza,
    registro_admin: v.registro_admin,
    especificar_registro_admin: registro ? emptyToNull(v.especificar_registro_admin) : null,
    especificar_registro_admin_valor: visible.especificar_registro_admin_valor(v)
      ? emptyToNull(v.especificar_registro_admin_valor)
      : null,
    info_registro_admin: registro ? v.info_registro_admin : [],
    auto_admin: v.auto_admin,
    especificar_auto_admin: visible.especificar_auto_admin(v) ? emptyToNull(v.especificar_auto_admin) : null,
    especificar_auto_admin_valor: visible.especificar_auto_admin_valor(v)
      ? emptyToNull(v.especificar_auto_admin_valor)
      : null,
    destruccion_medicacion: v.destruccion_medicacion,
    procedimiento: v.procedimiento,
    tiempo_meses: visible.tiempo_meses(v) ? parseIntOrNull(v.tiempo_meses) : null,
    doc_archivo: v.doc_archivo,
    consentimiento: v.consentimiento,
  }
}
