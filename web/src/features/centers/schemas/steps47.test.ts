import { es } from '@/i18n/es'
import { makeCenter } from '@/test/fixtures'

import { collectIssues } from './fields'
import { centerToForm, type CenterForm } from './form'
import { step4Payload, step4Schema } from './step4'
import { step5Payload, step5Schema } from './step5'
import { step6Payload, step6Schema } from './step6'
import { step7Payload, step7Schema } from './step7'

const internal = { mode: 'internal' } as const
const valid = (): CenterForm => centerToForm(makeCenter())
const messageAt = (issues: { path: string; message: string }[], path: string) =>
  issues.find(issue => issue.path === path)?.message

describe('paso 4 (reglas 4 a 7)', () => {
  it('director y supervisor exigen nombre, teléfono y email válido', () => {
    const issues = collectIssues(step4Schema(), {
      ...valid(),
      director: { nombre: '', telefono: '', email: 'direccion@' },
    })

    expect(messageAt(issues, 'director.nombre')).toBe(es.validation.required)
    expect(messageAt(issues, 'director.telefono')).toBe(es.validation.required)
    expect(messageAt(issues, 'director.email')).toBe(es.validation.email)
  })

  it('cada profesión marcada exige tantas filas como su cantidad, con nombre', () => {
    const values = {
      ...valid(),
      miembros_equipo_profesional: ['medico', 'enfermero'],
      cantidad_medicos: '2',
      medicos: [
        { nombre: 'Dra. Sanz', telefono: '', email: '' },
        { nombre: '', telefono: '', email: 'mal' },
      ],
      cantidad_enfermeros: '1',
      enfermeros: [],
    }
    const issues = collectIssues(step4Schema(), values)

    expect(messageAt(issues, 'medicos.1.nombre')).toBe(es.validation.required)
    expect(messageAt(issues, 'medicos.1.email')).toBe(es.validation.email)
    expect(messageAt(issues, 'cantidad_enfermeros')).toBe(es.centers.validation.rowsMismatch)
  })

  it('conserva las filas sobrantes: no se validan ni se envían (solo las primeras «cantidad»)', () => {
    const values = {
      ...valid(),
      miembros_equipo_profesional: ['medico'],
      cantidad_medicos: '1',
      medicos: [
        { nombre: 'Dra. Sanz', telefono: '', email: '' },
        { nombre: '', telefono: '', email: 'mal' },
        { nombre: 'Dr. Ruiz', telefono: '', email: '' },
      ],
    }

    expect(collectIssues(step4Schema(), values)).toEqual([])
    expect(step4Payload(values).medicos).toEqual([{ nombre: 'Dra. Sanz', telefono: null, email: null }])
  })

  it('las profesiones no marcadas viajan como null y [] aunque tengan datos', () => {
    const payload = step4Payload({
      ...valid(),
      miembros_equipo_profesional: ['medico'],
      cantidad_otros: '1',
      otros: [{ nombre: 'Podólogo', telefono: '', email: '' }],
      otros_profesionales_descripcion: 'Podología',
    })

    expect(payload).toMatchObject({
      cantidad_medicos: 1,
      medicos: [{ nombre: 'Dra. Sanz', telefono: null, email: null }],
      cantidad_otros: null,
      otros: [],
      otros_profesionales_descripcion: null,
    })
  })

  it('una cantidad vacía de una profesión marcada es 0 filas', () => {
    expect(
      step4Payload({ ...valid(), miembros_equipo_profesional: ['dietista'], cantidad_dietistas: '' })
    ).toMatchObject({ cantidad_dietistas: 0, dietistas: [] })
  })

  it('periodicidad «otras» vacía los días y cualquier otra anula el texto', () => {
    expect(
      step4Payload({ ...valid(), periodicidad_reuniones: 'otras', periodicidad_otras: 'Bimestral' })
    ).toMatchObject({ periodicidad_otras: 'Bimestral', dias_semana: [] })
    expect(step4Payload({ ...valid(), periodicidad_otras: 'Viejo' })).toMatchObject({
      periodicidad_otras: null,
      dias_semana: ['lunes'],
    })
  })
})

describe('paso 5 (regla 8 y horario)', () => {
  it('exige al menos un día y, en cada día marcado, inicio y fin con fin posterior', () => {
    expect(messageAt(collectIssues(step5Schema(), { ...valid(), horario_dias: [] }), 'horario_dias')).toBe(
      es.validation.chooseAtLeastOne
    )

    const issues = collectIssues(step5Schema(), {
      ...valid(),
      horario_dias: ['lunes', 'martes'],
      horario: { ...valid().horario, lunes: { inicio: '14:00', fin: '09:00' }, martes: { inicio: '9', fin: '' } },
    })

    expect(messageAt(issues, 'horario.lunes.fin')).toBe(es.validation.hourOrder)
    expect(messageAt(issues, 'horario.martes.inicio')).toBe(es.validation.hour)
    expect(messageAt(issues, 'horario.martes.fin')).toBe(es.validation.required)
  })

  it('envía solo los días marcados y el centro de salud si las recetas son suyas', () => {
    const values = {
      ...valid(),
      horario: { ...valid().horario, martes: { inicio: '10:00', fin: '12:00' } },
      nombre_centro_salud: 'CS Ruzafa',
    }

    expect(step5Payload(values)).toMatchObject({
      horario: { lunes: { inicio: '09:00', fin: '14:00' } },
      nombre_centro_salud: null,
    })
    expect(collectIssues(step5Schema(), { ...valid(), recetas_centro_salud: true, nombre_centro_salud: '' })).toEqual([
      { path: 'nombre_centro_salud', message: es.validation.required },
    ])
  })
})

describe('paso 6 (regla 9 y farmacias)', () => {
  it('en el asistente interno exige al menos una farmacia; en el público no', () => {
    const values = { ...valid(), pharmacy_ids: [] }

    expect(messageAt(collectIssues(step6Schema(internal), values), 'pharmacy_ids')).toBe(
      es.centers.validation.pharmacyRequired
    )
    expect(collectIssues(step6Schema({ mode: 'public' }), values)).toEqual([])
    expect(step6Payload(values, 'public')).not.toHaveProperty('pharmacy_ids')
  })

  it('con espacio de farmacia exige ubicación en plantas del centro, acceso y señalización', () => {
    const issues = collectIssues(step6Schema(internal), {
      ...valid(),
      ubicacion_farmacia: ['planta_4'],
      acceso_sanitario: null,
      senalizado: null,
    })

    expect(messageAt(issues, 'ubicacion_farmacia')).toBe(es.validation.chooseAtLeastOne)
    expect(messageAt(issues, 'acceso_sanitario')).toBe(es.validation.required)
    expect(messageAt(issues, 'senalizado')).toBe(es.validation.required)
  })

  it('envía solo las plantas del centro que existen', () => {
    const values = { ...valid(), numero_plantas: '1', ubicacion_farmacia: ['planta_baja', 'planta_3'] }

    expect(collectIssues(step6Schema(internal), values)).toEqual([])
    expect(step6Payload(values, 'internal')).toMatchObject({ ubicacion_farmacia: ['planta_baja'] })
  })

  it('sin espacio de farmacia anula sus datos', () => {
    expect(step6Payload({ ...valid(), tiene_espacio_farmacia: false }, 'internal')).toMatchObject({
      pharmacy_ids: [10],
      ubicacion_farmacia: [],
      superficie_farmacia: null,
      acceso_sanitario: null,
      senalizado: null,
    })
  })
})

describe('paso 7 (reglas 11 a 22)', () => {
  it('cada «especificar» obligatorio aparece con su condición', () => {
    const issues = collectIssues(step7Schema(internal), {
      ...valid(),
      periodicidad_solicitud: 'cada_cierta_cantidad_dias',
      cada_cuantos_dias: '400',
      control_medicacion: ['otros_medios'],
      especificar_control_medicacion: '',
      medicacion_prepara: 'varias_veces_semana',
      dias_especificar: [],
      auto_admin: true,
      especificar_auto_admin: '',
      procedimiento: 'archivan_ordenes_meses',
      tiempo_meses: '0',
    })

    expect(messageAt(issues, 'cada_cuantos_dias')).toBe(es.validation.between(1, 365))
    expect(messageAt(issues, 'especificar_control_medicacion')).toBe(es.validation.required)
    expect(messageAt(issues, 'dias_especificar')).toBe(es.validation.chooseAtLeastOne)
    expect(messageAt(issues, 'especificar_auto_admin')).toBe(es.validation.required)
    expect(messageAt(issues, 'tiempo_meses')).toBe(es.validation.between(1, 600))
  })

  it('anula lo que deja de verse', () => {
    const payload = step7Payload({
      ...valid(),
      especificar_solicitud: 'Fax',
      cuantos_dias_entrega: '3',
      descripcion_almacenamiento: 'Por plantas',
      medicacion_prepara: 'diaria',
      registro_admin: false,
      especificar_registro_admin_valor: 'Viejo',
      tiempo_meses: '12',
    })

    expect(payload).toMatchObject({
      especificar_solicitud: null,
      cuantos_dias_entrega: null,
      descripcion_almacenamiento: null,
      dias_especificar: [],
      especificar_registro_admin: null,
      especificar_registro_admin_valor: null,
      info_registro_admin: [],
      tiempo_meses: null,
      consentimiento: false,
    })
  })

  it('el consentimiento solo es obligatorio en la invitación pública (regla 22)', () => {
    expect(collectIssues(step7Schema(internal), valid())).toEqual([])
    expect(collectIssues(step7Schema({ mode: 'public' }), valid())).toEqual([
      { path: 'consentimiento', message: es.centers.validation.consentRequired },
    ])
  })
})
