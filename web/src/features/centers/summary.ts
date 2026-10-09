import { es } from '@/i18n/es'
import type { Center, CenterContact, CenterOptionList, CenterOptions } from '@/lib/api/types'

import { DIAS_SEMANA, optionLabel, optionLabels, plantasFor, PROFESSIONS } from './options'
import { centerToForm, type CenterStep } from './schemas/form'
import { EQUIPMENT_FIELDS } from './schemas/step6'
import { visible } from './schemas/visibility'

export type SummaryItem = { label: string; value: string }
export type SummarySection = { step: CenterStep; title: string; items: SummaryItem[] }

const t = es.centers
const f = t.fields
const EMPTY = es.common.empty

const yesNo = (value: boolean | null) => (value === null ? EMPTY : value ? es.common.yes : es.common.no)
const text = (value: string | number | null | undefined) =>
  value === null || value === undefined || value === '' ? EMPTY : String(value)
const item = (label: string, value: string): SummaryItem => ({ label, value })
const when = (condition: boolean, ...items: SummaryItem[]) => (condition ? items : [])

type ContactLabels = { title: string; nombre: string; telefono: string; email: string }

/** Las 7 secciones de la ficha en lectura. Lo que oculta una regla condicional del anexo no aparece. */
export function centerSummary(center: Center, options: CenterOptions | undefined): SummarySection[] {
  const form = centerToForm(center)
  const one = (list: CenterOptionList, value: string | null) => (value ? optionLabel(options, list, value) : EMPTY)
  const many = (list: CenterOptionList, values: string[]) =>
    values.length > 0 ? optionLabels(options, list, values) : EMPTY
  const contact = (labels: ContactLabels, value: CenterContact | null) => [
    item(labels.nombre, text(value?.nombre)),
    item(f.contactSummary(labels.telefono, labels.title), text(value?.telefono)),
    item(f.contactSummary(labels.email, labels.title), text(value?.email)),
  ]
  const days = DIAS_SEMANA.filter(dia => center.horario?.[dia] !== undefined)

  return [
    {
      step: 1,
      title: t.stepTitles[0],
      items: [
        item(f.nombre_centro, center.nombre_centro),
        item(f.status, one('estados_centro', center.status)),
        item(f.direccion, text(center.direccion)),
        item(f.ciudad, text(center.ciudad)),
        item(f.provincia, text(center.provincia)),
        item(f.zip, text(center.zip)),
        item(f.pais, text(center.pais)),
        item(f.tipos_centro, many('tipos_centro', center.tipos_centro)),
        item(f.gestion, one('publica_privada', center.gestion)),
        item(f.titularidad, one('publica_privada', center.titularidad)),
        item(f.plazas_autorizadas, text(center.plazas_autorizadas)),
        item(f.media_ocupacion, text(center.media_ocupacion)),
        item(f.plazas_ocupadas, text(center.plazas_ocupadas)),
        item(f.actividad_sanitaria, yesNo(center.actividad_sanitaria)),
        item(f.deposito_medicamentos, yesNo(center.deposito_medicamentos)),
        item(f.servicio_farmacia, yesNo(center.servicio_farmacia)),
      ],
    },
    {
      step: 2,
      title: t.stepTitles[1],
      items: [
        item(f.tipologia, many('tipologias', center.tipologia)),
        ...when(visible.tipologia_especificar(form), item(f.tipologia_especificar, text(center.tipologia_especificar))),
      ],
    },
    {
      step: 3,
      title: t.stepTitles[2],
      items: [
        item(f.numero_plantas, text(center.numero_plantas)),
        ...plantasFor(center.numero_plantas ?? 0).map(planta =>
          item(f.camas(optionLabel(options, 'plantas', planta)), text(center.camas_por_planta?.[planta]))
        ),
        item(f.numero_comedores, text(center.numero_comedores)),
        ...when(
          visible.ubicacion_comedores(form),
          item(f.ubicacion_comedores, many('plantas', center.ubicacion_comedores))
        ),
      ],
    },
    {
      step: 4,
      title: t.stepTitles[3],
      items: [
        ...contact(f.director, center.director),
        ...contact(f.supervisor, center.supervisor),
        item(f.miembros_equipo_profesional, many('profesiones_centro', center.miembros_equipo_profesional)),
        ...PROFESSIONS.flatMap(profession => {
          if (!visible.profession(form, profession.slug)) return []

          const labels = t.professions[profession.slug]

          return [
            item(f.cantidad(labels.plural), text(center[profession.count])),
            ...center[profession.rows].map((row, index) =>
              item(
                f.rowSummary(labels.singular, index + 1),
                [row.nombre, row.telefono, row.email].filter(Boolean).join(' · ')
              )
            ),
          ]
        }),
        ...when(
          visible.otros_profesionales_descripcion(form),
          item(f.otros_profesionales_descripcion, text(center.otros_profesionales_descripcion))
        ),
        item(f.miembros_equipo, many('miembros_equipo_interdisciplinar', center.miembros_equipo)),
        ...when(visible.otros_miembros(form), item(f.otros_miembros, text(center.otros_miembros))),
        item(f.periodicidad_reuniones, one('periodicidades_reunion', center.periodicidad_reuniones)),
        ...when(visible.periodicidad_otras(form), item(f.periodicidad_otras, text(center.periodicidad_otras))),
        ...when(visible.dias_semana(form), item(f.dias_semana, many('dias_laborables', center.dias_semana))),
      ],
    },
    {
      step: 5,
      title: t.stepTitles[4],
      items: [
        ...(days.length === 0
          ? [item(f.horario, EMPTY)]
          : days.map(dia =>
              item(
                f.horarioDia(optionLabel(options, 'dias_semana', dia)),
                `${center.horario?.[dia]?.inicio ?? ''}–${center.horario?.[dia]?.fin ?? ''}`
              )
            )),
        item(f.sistema_informatico_recetas, yesNo(center.sistema_informatico_recetas)),
        item(f.recetas_centro_salud, yesNo(center.recetas_centro_salud)),
        ...when(visible.nombre_centro_salud(form), item(f.nombre_centro_salud, text(center.nombre_centro_salud))),
        item(f.nivel_coordinacion, one('niveles_coordinacion', center.nivel_coordinacion)),
      ],
    },
    {
      step: 6,
      title: t.stepTitles[5],
      items: [
        item(f.pharmacy_ids, text(center.pharmacies.map(pharmacy => pharmacy.name).join(', '))),
        item(f.tiene_espacio_farmacia, yesNo(center.tiene_espacio_farmacia)),
        ...when(
          visible.espacio_farmacia(form),
          item(f.ubicacion_farmacia, many('plantas', center.ubicacion_farmacia)),
          item(f.superficie_farmacia, text(center.superficie_farmacia)),
          item(f.acceso_sanitario, yesNo(center.acceso_sanitario)),
          item(f.senalizado, yesNo(center.senalizado))
        ),
        ...EQUIPMENT_FIELDS.map(name => item(f[name], yesNo(center[name]))),
        item(f.custodia, many('lugares_custodia', center.custodia)),
        item(f.sistema_distribucion, many('sistemas_distribucion', center.sistema_distribucion)),
        item(f.otro_almacen, yesNo(center.otro_almacen)),
        ...when(visible.donde_otro_almacen(form), item(f.donde_otro_almacen, text(center.donde_otro_almacen))),
      ],
    },
    {
      step: 7,
      title: t.stepTitles[6],
      items: [
        item(f.periodicidad_solicitud, one('periodicidades_solicitud', center.periodicidad_solicitud)),
        ...when(visible.cada_cuantos_dias(form), item(f.cada_cuantos_dias, text(center.cada_cuantos_dias))),
        item(f.urgencia_medicacion, yesNo(center.urgencia_medicacion)),
        item(f.nombre_responsable_pedidos, text(center.nombre_responsable_pedidos)),
        item(f.cargo_responsable_pedidos, text(center.cargo_responsable_pedidos)),
        item(f.facturacion_prestacion, one('facturaciones_prestacion', center.facturacion_prestacion)),
        item(f.solicitud_oficina, one('medios_solicitud', center.solicitud_oficina)),
        ...when(visible.especificar_solicitud(form), item(f.especificar_solicitud, text(center.especificar_solicitud))),
        item(f.entrega_medicamentos, one('frecuencias_entrega', center.entrega_medicamentos)),
        ...when(visible.cuantos_dias_entrega(form), item(f.cuantos_dias_entrega, text(center.cuantos_dias_entrega))),
        item(f.control_medicacion, many('controles_medicacion', center.control_medicacion)),
        ...when(
          visible.especificar_control_medicacion(form),
          item(f.especificar_control_medicacion, text(center.especificar_control_medicacion))
        ),
        item(f.almacenamiento, one('criterios_almacenamiento', center.almacenamiento)),
        ...when(
          visible.descripcion_almacenamiento(form),
          item(f.descripcion_almacenamiento, text(center.descripcion_almacenamiento))
        ),
        item(f.distribucion_descripcion, text(center.distribucion_descripcion)),
        item(f.distribucion_sistema_correcto, yesNo(center.distribucion_sistema_correcto)),
        item(f.medicamentos_identificados, yesNo(center.medicamentos_identificados)),
        item(f.medicacion_prepara, one('frecuencias_preparacion', center.medicacion_prepara)),
        ...when(visible.dias_especificar(form), item(f.dias_especificar, many('dias_semana', center.dias_especificar))),
        item(f.quien_prepara, one('preparadores_medicacion', center.quien_prepara)),
        item(f.revision_medicacion, one('revisiones_medicacion', center.revision_medicacion)),
        item(f.sistemas_liquidas, yesNo(center.sistemas_liquidas)),
        item(f.admin_realiza, many('administradores_medicacion', center.admin_realiza)),
        item(f.registro_admin, yesNo(center.registro_admin)),
        ...when(
          visible.registro_admin_detalle(form),
          item(f.especificar_registro_admin, one('tipos_registro_admin', center.especificar_registro_admin)),
          item(f.info_registro_admin, many('info_registro_admin', center.info_registro_admin))
        ),
        ...when(
          visible.especificar_registro_admin_valor(form),
          item(f.especificar_registro_admin_valor, text(center.especificar_registro_admin_valor))
        ),
        item(f.auto_admin, yesNo(center.auto_admin)),
        ...when(
          visible.especificar_auto_admin(form),
          item(f.especificar_auto_admin, one('tipos_auto_admin', center.especificar_auto_admin))
        ),
        ...when(
          visible.especificar_auto_admin_valor(form),
          item(f.especificar_auto_admin_valor, text(center.especificar_auto_admin_valor))
        ),
        item(f.destruccion_medicacion, one('destinos_caducada', center.destruccion_medicacion)),
        item(f.procedimiento, one('procedimientos_archivo', center.procedimiento)),
        ...when(visible.tiempo_meses(form), item(f.tiempo_meses, text(center.tiempo_meses))),
        item(f.doc_archivo, many('documentacion_archivo', center.doc_archivo)),
      ],
    },
  ]
}
