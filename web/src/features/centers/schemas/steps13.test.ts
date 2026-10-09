import { es } from '@/i18n/es'
import { makeCenter } from '@/test/fixtures'

import { collectIssues } from './fields'
import { centerToForm, type CenterForm } from './form'
import { step1Payload, step1Schema } from './step1'
import { step2Payload, step2Schema } from './step2'
import { step3Payload, step3Schema } from './step3'

const internal = { mode: 'internal' } as const
const valid = (): CenterForm => centerToForm(makeCenter())
const paths = (issues: { path: string }[]) => issues.map(issue => issue.path)
const messageAt = (issues: { path: string; message: string }[], path: string) =>
  issues.find(issue => issue.path === path)?.message

describe('paso 1', () => {
  it('la ficha de ejemplo es válida', () => {
    expect(collectIssues(step1Schema(internal), valid())).toEqual([])
  })

  it('exige los obligatorios con sus límites', () => {
    const issues = collectIssues(step1Schema(internal), {
      ...valid(),
      nombre_centro: 'A',
      zip: '46',
      tipos_centro: [],
      gestion: '',
      plazas_autorizadas: '',
      media_ocupacion: '4,5',
      plazas_ocupadas: '70000',
      actividad_sanitaria: null,
    })

    expect(messageAt(issues, 'nombre_centro')).toBe(es.validation.min(2))
    expect(messageAt(issues, 'zip')).toBe(es.validation.min(3))
    expect(messageAt(issues, 'tipos_centro')).toBe(es.validation.chooseAtLeastOne)
    expect(messageAt(issues, 'gestion')).toBe(es.validation.required)
    expect(messageAt(issues, 'plazas_autorizadas')).toBe(es.validation.required)
    expect(messageAt(issues, 'media_ocupacion')).toBe(es.validation.integer)
    expect(messageAt(issues, 'plazas_ocupadas')).toBe(es.validation.between(0, 65535))
    expect(messageAt(issues, 'actividad_sanitaria')).toBe(es.validation.required)
  })

  it('el cuerpo convierte números y vacíos, y solo el flujo interno envía el estado', () => {
    const values = { ...valid(), direccion: '  ', status: 'pending' as const }

    expect(step1Payload(values, 'internal')).toMatchObject({
      status: 'pending',
      direccion: null,
      plazas_autorizadas: 50,
      actividad_sanitaria: true,
    })
    expect(step1Payload(values, 'public')).not.toHaveProperty('status')
  })
})

describe('paso 2 (regla 1)', () => {
  it('«Otros» exige especificar y, si no está, el texto viaja como null', () => {
    const otros = { ...valid(), tipologia: ['otros'], tipologia_especificar: '' }

    expect(paths(collectIssues(step2Schema(), otros))).toEqual(['tipologia_especificar'])
    expect(step2Payload({ ...valid(), tipologia: ['mayores_autonomos'], tipologia_especificar: 'Viejo' })).toEqual({
      tipologia: ['mayores_autonomos'],
      tipologia_especificar: null,
    })
  })

  it('un texto oculto demasiado largo no da error', () => {
    const values = { ...valid(), tipologia: ['mayores_autonomos'], tipologia_especificar: 'x'.repeat(300) }

    expect(collectIssues(step2Schema(), values)).toEqual([])
  })
})

describe('paso 3 (reglas 2 y 3)', () => {
  it('sin «solo planta baja» exige entre 1 y 10 plantas', () => {
    const issues = collectIssues(step3Schema(), { ...valid(), numero_plantas: '11' })

    expect(messageAt(issues, 'numero_plantas')).toBe(es.validation.between(1, 10))
  })

  it('exige las camas de cada planta válida', () => {
    const values = { ...valid(), numero_plantas: '2', camas_por_planta: { planta_baja: '10', planta_1: '' } }

    expect(paths(collectIssues(step3Schema(), values))).toEqual([
      'camas_por_planta.planta_1',
      'camas_por_planta.planta_2',
    ])
  })

  it('con comedores exige ubicación en plantas que existan; sin comedores la envía vacía', () => {
    const sinUbicacion = collectIssues(step3Schema(), { ...valid(), ubicacion_comedores: [] })
    const plantaInexistente = collectIssues(step3Schema(), {
      ...valid(),
      ubicacion_comedores: ['planta_3'],
    })

    expect(messageAt(sinUbicacion, 'ubicacion_comedores')).toBe(es.validation.chooseAtLeastOne)
    // Una planta que ya no existe se ignora: queda sin ubicación válida y no viaja.
    expect(messageAt(plantaInexistente, 'ubicacion_comedores')).toBe(es.validation.chooseAtLeastOne)
    expect(
      step3Payload({
        ...valid(),
        numero_plantas: '2',
        ubicacion_comedores: ['planta_1', 'planta_3'],
        camas_por_planta: { planta_baja: '1', planta_1: '2', planta_3: '9' },
      })
    ).toMatchObject({ camas_por_planta: { planta_baja: 1, planta_1: 2 }, ubicacion_comedores: ['planta_1'] })
    expect(step3Payload({ ...valid(), numero_comedores: '0' })).toMatchObject({
      numero_comedores: 0,
      ubicacion_comedores: [],
    })
  })

  it('solo planta baja envía 0 plantas y solo las camas de la baja', () => {
    const values = {
      ...valid(),
      solo_planta_baja: true,
      numero_plantas: '4',
      camas_por_planta: { planta_baja: '12', planta_1: '30' },
    }

    expect(collectIssues(step3Schema(), values)).toEqual([])
    expect(step3Payload(values)).toEqual({
      numero_plantas: 0,
      camas_por_planta: { planta_baja: 12 },
      numero_comedores: 1,
      ubicacion_comedores: ['planta_baja'],
    })
  })
})
