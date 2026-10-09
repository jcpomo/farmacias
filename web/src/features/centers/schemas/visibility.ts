import {
  ALMACENAMIENTO_OTRO,
  AUTO_ADMIN_OTRO,
  CONTROL_OTROS_MEDIOS,
  ENTREGA_VARIOS_DIAS,
  MIEMBROS_OTROS,
  PERIODICIDAD_REUNION_OTRAS,
  PREPARA_CON_DIAS,
  PROCEDIMIENTO_MESES,
  PROFESION_OTROS,
  REGISTRO_ADMIN_OTROS,
  SOLICITUD_CADA_DIAS,
  SOLICITUD_OTROS_MEDIOS,
  TIPOLOGIA_OTROS,
} from '../options'

import { parseIntOrNull, type CenterForm } from './form'

/**
 * Reglas condicionales del anexo (el número es el de la regla): qué campos se ven, se validan y se envían.
 * Un campo no visible se envía como `null` (o `[]` si es una lista). Las usan los pasos, los esquemas, los cuerpos
 * de la petición y el resumen de la ficha.
 */
export const visible = {
  /** 1 */
  tipologia_especificar: (v: CenterForm) => v.tipologia.includes(TIPOLOGIA_OTROS),
  /** 3 */
  ubicacion_comedores: (v: CenterForm) => (parseIntOrNull(v.numero_comedores) ?? 0) >= 1,
  /** 4 */
  profession: (v: CenterForm, slug: string) => v.miembros_equipo_profesional.includes(slug),
  /** 5 */
  otros_profesionales_descripcion: (v: CenterForm) => v.miembros_equipo_profesional.includes(PROFESION_OTROS),
  /** 6 */
  otros_miembros: (v: CenterForm) => v.miembros_equipo.includes(MIEMBROS_OTROS),
  /** 7 */
  periodicidad_otras: (v: CenterForm) => v.periodicidad_reuniones === PERIODICIDAD_REUNION_OTRAS,
  /** 7 */
  dias_semana: (v: CenterForm) => v.periodicidad_reuniones !== PERIODICIDAD_REUNION_OTRAS,
  /** 8 */
  nombre_centro_salud: (v: CenterForm) => v.recetas_centro_salud === true,
  /** 9: `ubicacion_farmacia`, `superficie_farmacia`, `acceso_sanitario` y `senalizado`. */
  espacio_farmacia: (v: CenterForm) => v.tiene_espacio_farmacia === true,
  /** 10 */
  donde_otro_almacen: (v: CenterForm) => v.otro_almacen === true,
  /** 11 */
  cada_cuantos_dias: (v: CenterForm) => v.periodicidad_solicitud === SOLICITUD_CADA_DIAS,
  /** 12 */
  especificar_solicitud: (v: CenterForm) => v.solicitud_oficina === SOLICITUD_OTROS_MEDIOS,
  /** 13 */
  cuantos_dias_entrega: (v: CenterForm) => v.entrega_medicamentos === ENTREGA_VARIOS_DIAS,
  /** 14 */
  especificar_control_medicacion: (v: CenterForm) => v.control_medicacion.includes(CONTROL_OTROS_MEDIOS),
  /** 15 */
  descripcion_almacenamiento: (v: CenterForm) => v.almacenamiento === ALMACENAMIENTO_OTRO,
  /** 16 */
  dias_especificar: (v: CenterForm) => PREPARA_CON_DIAS.includes(v.medicacion_prepara),
  /** 17: `especificar_registro_admin` e `info_registro_admin`. */
  registro_admin_detalle: (v: CenterForm) => v.registro_admin === true,
  /** 18 */
  especificar_registro_admin_valor: (v: CenterForm) =>
    v.registro_admin === true && v.especificar_registro_admin === REGISTRO_ADMIN_OTROS,
  /** 19 */
  especificar_auto_admin: (v: CenterForm) => v.auto_admin === true,
  /** 20 */
  especificar_auto_admin_valor: (v: CenterForm) =>
    v.auto_admin === true && v.especificar_auto_admin === AUTO_ADMIN_OTRO,
  /** 21 */
  tiempo_meses: (v: CenterForm) => v.procedimiento === PROCEDIMIENTO_MESES,
}
