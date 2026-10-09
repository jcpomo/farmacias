import type { Center, CenterProfessional, CenterStatus } from '@/lib/api/types'

import { DIAS_SEMANA, MAX_PLANTAS, MAX_PROFESSION_COUNT, plantasFor } from '../options'

export const CENTER_STEPS = [1, 2, 3, 4, 5, 6, 7] as const
export type CenterStep = (typeof CENTER_STEPS)[number]

/** `internal`: asistente de la aplicación (con estado y farmacias). `public`: invitación (sin ellos y con consentimiento). */
export type CenterFormMode = 'internal' | 'public'

export type ContactForm = { nombre: string; telefono: string; email: string }
export type ProfessionalForm = { nombre: string; telefono: string; email: string }
export type HourRange = { inicio: string; fin: string }

/** Valores del formulario del centro: textos y números como `string`, sí/no como `boolean | null`. */
export type CenterForm = {
  // Paso 1
  nombre_centro: string
  status: CenterStatus
  direccion: string
  ciudad: string
  provincia: string
  zip: string
  pais: string
  tipos_centro: string[]
  gestion: string
  titularidad: string
  plazas_autorizadas: string
  media_ocupacion: string
  plazas_ocupadas: string
  actividad_sanitaria: boolean | null
  deposito_medicamentos: boolean | null
  servicio_farmacia: boolean | null
  // Paso 2
  tipologia: string[]
  tipologia_especificar: string
  // Paso 3 (`solo_planta_baja` es solo de la web: encendido = 0 plantas)
  solo_planta_baja: boolean
  numero_plantas: string
  camas_por_planta: Record<string, string>
  numero_comedores: string
  ubicacion_comedores: string[]
  // Paso 4
  director: ContactForm
  supervisor: ContactForm
  miembros_equipo_profesional: string[]
  cantidad_medicos: string
  medicos: ProfessionalForm[]
  cantidad_enfermeros: string
  enfermeros: ProfessionalForm[]
  cantidad_fisioterapeutas: string
  fisioterapeutas: ProfessionalForm[]
  cantidad_terapeutas: string
  terapeutas: ProfessionalForm[]
  cantidad_trabajadores_sociales: string
  trabajadores_sociales: ProfessionalForm[]
  cantidad_dietistas: string
  dietistas: ProfessionalForm[]
  cantidad_otros: string
  otros: ProfessionalForm[]
  otros_profesionales_descripcion: string
  miembros_equipo: string[]
  otros_miembros: string
  periodicidad_reuniones: string
  periodicidad_otras: string
  dias_semana: string[]
  // Paso 5 (`horario_dias` es solo de la web: los días con horario son las claves de `horario` en la API)
  horario_dias: string[]
  horario: Record<string, HourRange>
  sistema_informatico_recetas: boolean | null
  recetas_centro_salud: boolean | null
  nombre_centro_salud: string
  nivel_coordinacion: string
  // Paso 6
  pharmacy_ids: number[]
  tiene_espacio_farmacia: boolean | null
  ubicacion_farmacia: string[]
  superficie_farmacia: string
  acceso_sanitario: boolean | null
  senalizado: boolean | null
  nevera: boolean | null
  estanterias: boolean | null
  armario_estupefacientes: boolean | null
  libro_estupefacientes: boolean | null
  termometro_ambiente: boolean | null
  termometro_nevera: boolean | null
  mesa_preparacion: boolean | null
  ordenador: boolean | null
  carros_medicacion: boolean | null
  custodia: string[]
  sistema_distribucion: string[]
  otro_almacen: boolean | null
  donde_otro_almacen: string
  // Paso 7
  periodicidad_solicitud: string
  cada_cuantos_dias: string
  urgencia_medicacion: boolean | null
  nombre_responsable_pedidos: string
  cargo_responsable_pedidos: string
  facturacion_prestacion: string
  solicitud_oficina: string
  especificar_solicitud: string
  entrega_medicamentos: string
  cuantos_dias_entrega: string
  control_medicacion: string[]
  especificar_control_medicacion: string
  almacenamiento: string
  descripcion_almacenamiento: string
  distribucion_descripcion: string
  distribucion_sistema_correcto: boolean | null
  medicamentos_identificados: boolean | null
  medicacion_prepara: string
  dias_especificar: string[]
  quien_prepara: string
  revision_medicacion: string
  sistemas_liquidas: boolean | null
  admin_realiza: string[]
  registro_admin: boolean | null
  especificar_registro_admin: string
  especificar_registro_admin_valor: string
  info_registro_admin: string[]
  auto_admin: boolean | null
  especificar_auto_admin: string
  especificar_auto_admin_valor: string
  destruccion_medicacion: string
  procedimiento: string
  tiempo_meses: string
  doc_archivo: string[]
  consentimiento: boolean
}

/** Paso de la URL (`?paso=N`); si no es 1–7, el 1. */
export function parseStep(value: unknown): CenterStep {
  const step = typeof value === 'string' ? Number(value) : Number.NaN

  return CENTER_STEPS.find(candidate => candidate === step) ?? 1
}

export function parseIntOrNull(value: string): number | null {
  const trimmed = value.trim()

  return /^\d+$/.test(trimmed) ? Number(trimmed) : null
}

/** Plantas sobre la baja: 0 con «solo planta baja»; `null` si el número escrito no es 1–10. */
export function plantasCount(values: Pick<CenterForm, 'solo_planta_baja' | 'numero_plantas'>): number | null {
  if (values.solo_planta_baja) return 0

  const count = parseIntOrNull(values.numero_plantas)

  return count !== null && count >= 1 && count <= MAX_PLANTAS ? count : null
}

/** De una lista de plantas, las que existen con ese número de plantas (el formulario conserva las demás). */
export const onlyExisting = (lista: string[], count: number): string[] => {
  const plantas = plantasFor(count)

  return lista.filter(planta => plantas.includes(planta))
}

/** Cantidad de una profesión: vacía = 0 (anexo, regla 4); `null` si no es un entero 0–100. */
export function professionCount(value: string): number | null {
  if (value.trim() === '') return 0

  const count = parseIntOrNull(value)

  return count !== null && count <= MAX_PROFESSION_COUNT ? count : null
}

export const emptyRow = (): ProfessionalForm => ({ nombre: '', telefono: '', email: '' })

/** Ajusta las filas a `count` conservando las que ya había. */
export function resizeRows(rows: ProfessionalForm[], count: number): ProfessionalForm[] {
  return Array.from({ length: count }, (_, index) => rows[index] ?? emptyRow())
}

const emptyContact = (): ContactForm => ({ nombre: '', telefono: '', email: '' })

const emptySchedule = (): Record<string, HourRange> =>
  Object.fromEntries(DIAS_SEMANA.map(dia => [dia, { inicio: '', fin: '' }]))

/** Formulario vacío (cada llamada, objetos y listas nuevos). */
export function emptyCenterForm(): CenterForm {
  return {
    nombre_centro: '',
    status: 'active',
    direccion: '',
    ciudad: '',
    provincia: '',
    zip: '',
    pais: 'España',
    tipos_centro: [],
    gestion: '',
    titularidad: '',
    plazas_autorizadas: '',
    media_ocupacion: '',
    plazas_ocupadas: '',
    actividad_sanitaria: null,
    deposito_medicamentos: null,
    servicio_farmacia: null,
    tipologia: [],
    tipologia_especificar: '',
    solo_planta_baja: false,
    numero_plantas: '',
    camas_por_planta: { planta_baja: '' },
    numero_comedores: '',
    ubicacion_comedores: [],
    director: emptyContact(),
    supervisor: emptyContact(),
    miembros_equipo_profesional: [],
    cantidad_medicos: '',
    medicos: [],
    cantidad_enfermeros: '',
    enfermeros: [],
    cantidad_fisioterapeutas: '',
    fisioterapeutas: [],
    cantidad_terapeutas: '',
    terapeutas: [],
    cantidad_trabajadores_sociales: '',
    trabajadores_sociales: [],
    cantidad_dietistas: '',
    dietistas: [],
    cantidad_otros: '',
    otros: [],
    otros_profesionales_descripcion: '',
    miembros_equipo: [],
    otros_miembros: '',
    periodicidad_reuniones: '',
    periodicidad_otras: '',
    dias_semana: [],
    horario_dias: [],
    horario: emptySchedule(),
    sistema_informatico_recetas: null,
    recetas_centro_salud: null,
    nombre_centro_salud: '',
    nivel_coordinacion: '',
    pharmacy_ids: [],
    tiene_espacio_farmacia: null,
    ubicacion_farmacia: [],
    superficie_farmacia: '',
    acceso_sanitario: null,
    senalizado: null,
    nevera: null,
    estanterias: null,
    armario_estupefacientes: null,
    libro_estupefacientes: null,
    termometro_ambiente: null,
    termometro_nevera: null,
    mesa_preparacion: null,
    ordenador: null,
    carros_medicacion: null,
    custodia: [],
    sistema_distribucion: [],
    otro_almacen: null,
    donde_otro_almacen: '',
    periodicidad_solicitud: '',
    cada_cuantos_dias: '',
    urgencia_medicacion: null,
    nombre_responsable_pedidos: '',
    cargo_responsable_pedidos: '',
    facturacion_prestacion: '',
    solicitud_oficina: '',
    especificar_solicitud: '',
    entrega_medicamentos: '',
    cuantos_dias_entrega: '',
    control_medicacion: [],
    especificar_control_medicacion: '',
    almacenamiento: '',
    descripcion_almacenamiento: '',
    distribucion_descripcion: '',
    distribucion_sistema_correcto: null,
    medicamentos_identificados: null,
    medicacion_prepara: '',
    dias_especificar: [],
    quien_prepara: '',
    revision_medicacion: '',
    sistemas_liquidas: null,
    admin_realiza: [],
    registro_admin: null,
    especificar_registro_admin: '',
    especificar_registro_admin_valor: '',
    info_registro_admin: [],
    auto_admin: null,
    especificar_auto_admin: '',
    especificar_auto_admin_valor: '',
    destruccion_medicacion: '',
    procedimiento: '',
    tiempo_meses: '',
    doc_archivo: [],
    consentimiento: false,
  }
}

/** Alta desde la aplicación: si quien crea solo ve una farmacia, ya viene elegida (spec §4, paso 6). */
export function newCenterForm(visiblePharmacies: readonly { id: number }[]): CenterForm {
  const form = emptyCenterForm()

  return visiblePharmacies.length === 1 ? { ...form, pharmacy_ids: [visiblePharmacies[0].id] } : form
}

const str = (value: string | number | null | undefined) => (value === null || value === undefined ? '' : String(value))
const list = (value: string[]) => [...value]
const contact = (value: Center['director']): ContactForm => ({
  nombre: value?.nombre ?? '',
  telefono: value?.telefono ?? '',
  email: value?.email ?? '',
})
const rows = (value: CenterProfessional[]): ProfessionalForm[] =>
  value.map(row => ({ nombre: row.nombre, telefono: row.telefono ?? '', email: row.email ?? '' }))

/** Ficha de la API → valores del formulario (edición por pasos y resumen). */
export function centerToForm(center: Center): CenterForm {
  const plantas = center.numero_plantas ?? 0

  return {
    nombre_centro: center.nombre_centro,
    status: center.status,
    direccion: str(center.direccion),
    ciudad: str(center.ciudad),
    provincia: str(center.provincia),
    zip: str(center.zip),
    pais: str(center.pais),
    tipos_centro: list(center.tipos_centro),
    gestion: str(center.gestion),
    titularidad: str(center.titularidad),
    plazas_autorizadas: str(center.plazas_autorizadas),
    media_ocupacion: str(center.media_ocupacion),
    plazas_ocupadas: str(center.plazas_ocupadas),
    actividad_sanitaria: center.actividad_sanitaria,
    deposito_medicamentos: center.deposito_medicamentos,
    servicio_farmacia: center.servicio_farmacia,
    tipologia: list(center.tipologia),
    tipologia_especificar: str(center.tipologia_especificar),
    solo_planta_baja: center.numero_plantas === 0,
    numero_plantas: plantas > 0 ? String(plantas) : '',
    camas_por_planta: Object.fromEntries(
      plantasFor(plantas).map(planta => [planta, str(center.camas_por_planta?.[planta])])
    ),
    numero_comedores: str(center.numero_comedores),
    ubicacion_comedores: list(center.ubicacion_comedores),
    director: contact(center.director),
    supervisor: contact(center.supervisor),
    miembros_equipo_profesional: list(center.miembros_equipo_profesional),
    cantidad_medicos: str(center.cantidad_medicos),
    medicos: rows(center.medicos),
    cantidad_enfermeros: str(center.cantidad_enfermeros),
    enfermeros: rows(center.enfermeros),
    cantidad_fisioterapeutas: str(center.cantidad_fisioterapeutas),
    fisioterapeutas: rows(center.fisioterapeutas),
    cantidad_terapeutas: str(center.cantidad_terapeutas),
    terapeutas: rows(center.terapeutas),
    cantidad_trabajadores_sociales: str(center.cantidad_trabajadores_sociales),
    trabajadores_sociales: rows(center.trabajadores_sociales),
    cantidad_dietistas: str(center.cantidad_dietistas),
    dietistas: rows(center.dietistas),
    cantidad_otros: str(center.cantidad_otros),
    otros: rows(center.otros),
    otros_profesionales_descripcion: str(center.otros_profesionales_descripcion),
    miembros_equipo: list(center.miembros_equipo),
    otros_miembros: str(center.otros_miembros),
    periodicidad_reuniones: str(center.periodicidad_reuniones),
    periodicidad_otras: str(center.periodicidad_otras),
    dias_semana: list(center.dias_semana),
    horario_dias: DIAS_SEMANA.filter(dia => center.horario?.[dia] !== undefined),
    horario: Object.fromEntries(
      DIAS_SEMANA.map(dia => [
        dia,
        { inicio: center.horario?.[dia]?.inicio ?? '', fin: center.horario?.[dia]?.fin ?? '' },
      ])
    ),
    sistema_informatico_recetas: center.sistema_informatico_recetas,
    recetas_centro_salud: center.recetas_centro_salud,
    nombre_centro_salud: str(center.nombre_centro_salud),
    nivel_coordinacion: str(center.nivel_coordinacion),
    pharmacy_ids: center.pharmacies.map(pharmacy => pharmacy.id),
    tiene_espacio_farmacia: center.tiene_espacio_farmacia,
    ubicacion_farmacia: list(center.ubicacion_farmacia),
    superficie_farmacia: str(center.superficie_farmacia),
    acceso_sanitario: center.acceso_sanitario,
    senalizado: center.senalizado,
    nevera: center.nevera,
    estanterias: center.estanterias,
    armario_estupefacientes: center.armario_estupefacientes,
    libro_estupefacientes: center.libro_estupefacientes,
    termometro_ambiente: center.termometro_ambiente,
    termometro_nevera: center.termometro_nevera,
    mesa_preparacion: center.mesa_preparacion,
    ordenador: center.ordenador,
    carros_medicacion: center.carros_medicacion,
    custodia: list(center.custodia),
    sistema_distribucion: list(center.sistema_distribucion),
    otro_almacen: center.otro_almacen,
    donde_otro_almacen: str(center.donde_otro_almacen),
    periodicidad_solicitud: str(center.periodicidad_solicitud),
    cada_cuantos_dias: str(center.cada_cuantos_dias),
    urgencia_medicacion: center.urgencia_medicacion,
    nombre_responsable_pedidos: str(center.nombre_responsable_pedidos),
    cargo_responsable_pedidos: str(center.cargo_responsable_pedidos),
    facturacion_prestacion: str(center.facturacion_prestacion),
    solicitud_oficina: str(center.solicitud_oficina),
    especificar_solicitud: str(center.especificar_solicitud),
    entrega_medicamentos: str(center.entrega_medicamentos),
    cuantos_dias_entrega: str(center.cuantos_dias_entrega),
    control_medicacion: list(center.control_medicacion),
    especificar_control_medicacion: str(center.especificar_control_medicacion),
    almacenamiento: str(center.almacenamiento),
    descripcion_almacenamiento: str(center.descripcion_almacenamiento),
    distribucion_descripcion: str(center.distribucion_descripcion),
    distribucion_sistema_correcto: center.distribucion_sistema_correcto,
    medicamentos_identificados: center.medicamentos_identificados,
    medicacion_prepara: str(center.medicacion_prepara),
    dias_especificar: list(center.dias_especificar),
    quien_prepara: str(center.quien_prepara),
    revision_medicacion: str(center.revision_medicacion),
    sistemas_liquidas: center.sistemas_liquidas,
    admin_realiza: list(center.admin_realiza),
    registro_admin: center.registro_admin,
    especificar_registro_admin: str(center.especificar_registro_admin),
    especificar_registro_admin_valor: str(center.especificar_registro_admin_valor),
    info_registro_admin: list(center.info_registro_admin),
    auto_admin: center.auto_admin,
    especificar_auto_admin: str(center.especificar_auto_admin),
    especificar_auto_admin_valor: str(center.especificar_auto_admin_valor),
    destruccion_medicacion: str(center.destruccion_medicacion),
    procedimiento: str(center.procedimiento),
    tiempo_meses: str(center.tiempo_meses),
    doc_archivo: list(center.doc_archivo),
    consentimiento: center.consentimiento,
  }
}
