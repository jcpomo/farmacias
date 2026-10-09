import { makeCenterOptions } from '@/test/fixtures'

import { CENTER_OPTION_LISTS, optionLabel, optionLabels, plantasFor, PROFESSIONS } from './options'

describe('opciones del centro', () => {
  it('el catálogo de prueba tiene exactamente las listas del anexo', () => {
    expect(Object.keys(makeCenterOptions()).sort()).toEqual([...CENTER_OPTION_LISTS].sort())
  })

  it('las plantas válidas van de la baja a la n, con un máximo de 10', () => {
    expect(plantasFor(0)).toEqual(['planta_baja'])
    expect(plantasFor(2)).toEqual(['planta_baja', 'planta_1', 'planta_2'])
    expect(plantasFor(12)).toHaveLength(11)
    expect(plantasFor(-1)).toEqual(['planta_baja'])
  })

  it('traduce slugs a etiquetas y deja el slug si no lo conoce', () => {
    const options = makeCenterOptions()

    expect(optionLabel(options, 'publica_privada', 'publica')).toBe('Pública')
    expect(optionLabel(options, 'publica_privada', 'desconocido')).toBe('desconocido')
    expect(optionLabel(undefined, 'publica_privada', 'publica')).toBe('publica')
    expect(optionLabels(options, 'dias_semana', ['lunes', 'miercoles'])).toBe('Lunes, Miércoles')
    expect(optionLabels(options, 'dias_semana', null)).toBe('')
  })

  it('cada profesión tiene su cantidad y su lista de filas (regla 4 del anexo)', () => {
    expect(PROFESSIONS.map(p => [p.slug, p.count, p.rows])).toEqual([
      ['medico', 'cantidad_medicos', 'medicos'],
      ['enfermero', 'cantidad_enfermeros', 'enfermeros'],
      ['fisioterapeuta', 'cantidad_fisioterapeutas', 'fisioterapeutas'],
      ['terapeuta_ocupacional', 'cantidad_terapeutas', 'terapeutas'],
      ['trabajador_social', 'cantidad_trabajadores_sociales', 'trabajadores_sociales'],
      ['dietista', 'cantidad_dietistas', 'dietistas'],
      ['otros', 'cantidad_otros', 'otros'],
    ])
    expect(PROFESSIONS.map(p => p.slug)).toEqual(makeCenterOptions().profesiones_centro.map(o => o.value))
  })
})
