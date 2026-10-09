import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { makeCenter } from '@/test/fixtures'

import { applyCenterErrors, stepOfField, toFormPath } from './errors'
import { centerToForm } from './form'
import { firstInvalidStep, stepPayload, toCenterPayload } from './index'

const internal = { mode: 'internal' } as const

describe('índice de pasos', () => {
  it('la ficha de ejemplo es válida en los 7 pasos', () => {
    expect(firstInvalidStep(centerToForm(makeCenter()), internal)).toBeNull()
  })

  it('devuelve el primer paso con errores', () => {
    expect(firstInvalidStep({ ...centerToForm(makeCenter()), doc_archivo: [], tipologia: [] }, internal)).toBe(2)
  })

  it('el cuerpo del alta junta los 7 pasos; el de un paso solo lleva sus campos', () => {
    const values = centerToForm(makeCenter())
    const payload = toCenterPayload(values, 'internal')

    expect(payload).toMatchObject({ nombre_centro: 'Residencia Los Olivos', numero_plantas: 1, pharmacy_ids: [10] })
    expect(payload).not.toHaveProperty('solo_planta_baja')
    expect(payload).not.toHaveProperty('horario_dias')
    expect(Object.keys(stepPayload(2, values, 'internal')).sort()).toEqual(['tipologia', 'tipologia_especificar'])
  })
})

describe('errores de la API', () => {
  it('sabe a qué paso pertenece cada clave y la lleva a su campo del formulario', () => {
    expect(stepOfField('zip')).toBe(1)
    expect(stepOfField('camas_por_planta.planta_1')).toBe(3)
    expect(stepOfField('medicos.0.nombre')).toBe(4)
    expect(stepOfField('horario.lunes.fin')).toBe(5)
    expect(stepOfField('pharmacy_ids.0')).toBe(6)
    expect(stepOfField('consentimiento')).toBe(7)
    expect(stepOfField('desconocido')).toBeNull()

    expect(toFormPath('pharmacy_ids.0')).toBe('pharmacy_ids')
    expect(toFormPath('tipos_centro.1')).toBe('tipos_centro')
    expect(toFormPath('horario')).toBe('horario_dias')
    expect(toFormPath('horario.lunes')).toBe('horario_dias')
    expect(toFormPath('horario.lunes.fin')).toBe('horario.lunes.fin')
    expect(toFormPath('director')).toBe('director.nombre')
    expect(toFormPath('medicos.0.nombre')).toBe('medicos.0.nombre')
    expect(toFormPath('medicos')).toBe('cantidad_medicos')
  })

  it('pinta los errores y devuelve el primer paso afectado', () => {
    const setError = vi.fn()
    const error = new ApiError(422, 'VALIDATION_FAILED', 'Datos no válidos', {
      'horario.lunes.fin': ['Fin anterior al inicio.'],
      zip: ['El código postal es obligatorio.'],
      otra_cosa: ['No es un campo'],
    })

    expect(applyCenterErrors(error, setError)).toBe(1)
    expect(setError).toHaveBeenCalledWith('zip', { type: 'server', message: 'El código postal es obligatorio.' })
    expect(setError).toHaveBeenCalledWith('horario.lunes.fin', { type: 'server', message: 'Fin anterior al inicio.' })
    expect(setError).toHaveBeenCalledTimes(2)
  })

  it('al guardar un paso solo pinta los de ese paso; sin campos conocidos devuelve null', () => {
    const setError = vi.fn()
    const error = new ApiError(422, 'VALIDATION_FAILED', 'x', {
      numero_plantas: [es.validation.required],
      zip: ['Otro paso'],
    })

    expect(applyCenterErrors(error, setError, 3)).toBe(3)
    expect(setError).toHaveBeenCalledTimes(1)
    expect(applyCenterErrors(new ApiError(500, 'SERVER_ERROR', 'Fallo'), setError)).toBeNull()
  })
})
